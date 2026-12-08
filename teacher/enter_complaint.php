<?php
/**
 * teacher/enter_complaint.php
 * Paper Grievance Digitization: Teacher enters complaint on behalf of a student.
 *
 * BUSINESS RULE IMPLEMENTATION:
 *  Students in classes 5-10 are not permitted to use mobile phones at school.
 *  When students submit paper complaint slips or report issues verbally to staff,
 *  the teacher enters it into the portal on their behalf.
 *
 * VIVA CONCEPTS IMPLEMENTED:
 *  1 – PHP Includes: header.php, footer.php, auth.php, functions.php
 *  2 – Database / PDO: Prepared statements for student lookup and grievance insertion
 *  3 – Session: $_SESSION['user_id'] captures the teacher as submitted_by
 *  5 – HTTP Methods: POST to submit complaint, GET to render form
 *  6 – Encryption: AES-256-CBC encryption via encrypt_field() for complaint confidentiality
 *  7 – Validation & CSRF: verify_csrf(), csrf_token(), roll number validation, required fields
 *  8 – Authorization: require_role(['teacher']) ensures authorized staff only
 *  9 – File Upload: handle_upload() for scanned complaint slip or photo proof
 * 10 – Logging: log_activity() auditing the submission on behalf of the student
 */

require_once __DIR__ . '/../includes/auth.php';

// VIVA CONCEPT 8 – Authorization: Teacher role only
require_role(['teacher']);

$pdo = db();
$teacherId = (int)$_SESSION['user_id'];
$teacher   = current_user();

$categoriesStmt = $pdo->query(
    "SELECT id, name FROM categories ORDER BY id ASC"
);
$categories = $categoriesStmt->fetchAll();

// Form sticky values
$rollNumber   = trim($_GET['roll'] ?? ($_POST['roll_number'] ?? ''));
$categoryId   = (int)($_POST['category_id'] ?? ($categories[0]['id'] ?? 0));
$title        = trim($_POST['title'] ?? '');
$description  = trim($_POST['description'] ?? '');
$incidentDate = trim($_POST['incident_date'] ?? date('Y-m-d'));
$priority     = trim($_POST['priority'] ?? 'Medium');

// Student info if pre-looked up
$studentFound = null;
if (!empty($rollNumber)) {
    $stmtLook = $pdo->prepare(
        "SELECT u.id, u.name, u.roll_number, u.email, u.mobile,
                c.name AS class_name, s.name AS section_name
         FROM users u
         LEFT JOIN classes c ON c.id = u.class_id
         LEFT JOIN sections s ON s.id = u.section_id
         WHERE u.roll_number = ? AND u.role = 'student' AND u.is_active = 1
         LIMIT 1"
    );
    $stmtLook->execute([$rollNumber]);
    $studentFound = $stmtLook->fetch();
}

// ═══════════════════════════════════════════════════════════════════════════
// POST REQUEST: Process Complaint Submission (VIVA CONCEPTS 5 & 7)
// ═══════════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf(); // VIVA CONCEPT 7 – CSRF check

    $rollNumber   = trim($_POST['roll_number'] ?? '');
    $categoryId   = (int)($_POST['category_id'] ?? 0);
    $title        = trim($_POST['title'] ?? '');
    $description  = trim($_POST['description'] ?? '');
    $incidentDate = !empty($_POST['incident_date']) ? $_POST['incident_date'] : date('Y-m-d');
    $priority     = trim($_POST['priority'] ?? 'Medium');

    $allowedPriorities = ['Low', 'Medium', 'High', 'Critical'];
    $selectedCategory = null;
    foreach ($categories as $category) {
        if ((int)$category['id'] === $categoryId) {
            $selectedCategory = $category;
            break;
        }
    }

    // 1. Validation
    if (empty($rollNumber)) {
        flash('danger', 'Please provide the student roll number.');
    } elseif (!$selectedCategory) {
        flash('danger', 'Please select a valid grievance category.');
    } elseif (mb_strlen($title) < 5 || mb_strlen($title) > 250) {
        flash('danger', 'The complaint title must be between 5 and 250 characters.');
    } elseif (mb_strlen($description) < 15) {
        flash('danger', 'Please provide at least 15 characters describing the complaint.');
    } elseif (!in_array($priority, $allowedPriorities, true)) {
        flash('danger', 'Please select a valid priority.');
    } elseif (
        !($dateObj = DateTime::createFromFormat('Y-m-d', $incidentDate))
        || $dateObj->format('Y-m-d') !== $incidentDate
        || $incidentDate > date('Y-m-d')
    ) {
        flash('danger', 'Please provide a valid incident date that is not in the future.');
    } else {
        // Look up student by Roll Number
        $stmtStudent = $pdo->prepare(
            "SELECT id, name, roll_number, class_id, section_id FROM users 
             WHERE roll_number = ? AND role = 'student' AND is_active = 1 
             LIMIT 1"
        );
        $stmtStudent->execute([$rollNumber]);
        $student = $stmtStudent->fetch();

        if (!$student) {
            flash('danger', "Student with Roll Number '{$rollNumber}' was not found. Please verify the roll number.");
        } else {
            $studentId = (int)$student['id'];

            // VIVA CONCEPT 9 – Handle Optional Attachment (Scanned paper slip, photograph)
            $uploadedAttachment = null;
            if (!empty($_FILES['attachment']['name'])) {
                $uploadResult = handle_upload($_FILES['attachment'], 'grievances');
                if ($uploadResult['success']) {
                    $uploadedAttachment = $uploadResult;
                    $uploadedAttachment['file_size'] = (int)$_FILES['attachment']['size'];
                } else {
                    flash('danger', 'File upload error: ' . $uploadResult['error']);
                    redirect(BASE_URL . '/teacher/enter_complaint.php?roll=' . urlencode($rollNumber));
                }
            }

            // VIVA CONCEPT 6 – Encrypt Description with AES-256-CBC
            $encryptedDescription = encrypt_field($description);

            // Generate Ticket ID e.g. GRV-2026-0001
            $ticketId = generate_ticket_id();

            try {
                // VIVA CONCEPT 2 – Database Transaction
                $pdo->beginTransaction();

                // Insert into grievances:
                // user_id = student's ID (the subject)
                // submitted_by = teacher's ID (staff acting on student's behalf)
                // assigned_to = teacher's ID for immediate follow-up
                $insGrievance = $pdo->prepare(
                    "INSERT INTO grievances
                        (ticket_id, user_id, submitted_by, category_id, title, description,
                         description_encrypted, incident_date, priority, status, is_anonymous,
                         assigned_to, escalated, class_id, section_id)
                     VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?, 'Submitted', 0, ?, 0, ?, ?)"
                );
                $insGrievance->execute([
                    $ticketId,
                    $studentId,
                    $teacherId,
                    $categoryId,
                    $title,
                    $encryptedDescription,
                    $incidentDate,
                    $priority,
                    $teacherId,
                    $student['class_id'],
                    $student['section_id']
                ]);
                $newGrievanceId = (int)$pdo->lastInsertId();

                if ($uploadedAttachment) {
                    $attachmentStmt = $pdo->prepare(
                        "INSERT INTO attachments
                            (grievance_id, filename_stored, filename_original, mime_type,
                             file_size, subdir, uploaded_by)
                         VALUES (?, ?, ?, ?, ?, ?, ?)"
                    );
                    $attachmentStmt->execute([
                        $newGrievanceId,
                        $uploadedAttachment['filename'],
                        $uploadedAttachment['original'],
                        $uploadedAttachment['mime'],
                        $uploadedAttachment['file_size'],
                        $uploadedAttachment['subdir'],
                        $teacherId
                    ]);
                }

                // Initial update log in grievance_updates
                $insUpdate = $pdo->prepare(
                    "INSERT INTO grievance_updates (grievance_id, updated_by, status, remarks, created_at)
                     VALUES (?, ?, 'Submitted', ?, NOW())"
                );
                $remarks = "Paper complaint entered digitally on behalf of {$student['name']} (Roll: {$student['roll_number']}) by Teacher {$teacher['name']}.";
                $insUpdate->execute([$newGrievanceId, $teacherId, $remarks]);

                // Notify Student
                send_notification(
                    $studentId,
                    "Complaint Registered: {$ticketId}",
                    "Teacher {$teacher['name']} registered your grievance '{$title}' on your behalf.",
                    BASE_URL . '/student/my_grievances.php'
                );

                // Notify Parent(s) if linked
                $parentStmt = $pdo->prepare("SELECT parent_id FROM parent_student WHERE student_id = ?");
                $parentStmt->execute([$studentId]);
                $parents = $parentStmt->fetchAll();

                foreach ($parents as $p) {
                    send_notification(
                        (int)$p['parent_id'],
                        "Child Grievance Registered: {$ticketId}",
                        "A grievance regarding {$student['name']} has been submitted by Teacher {$teacher['name']}: {$title}.",
                        BASE_URL . '/parent/child_detail.php?student_id=' . $studentId
                    );
                }

                // VIVA CONCEPT 10 – Log Activity
                log_activity(
                    'GRIEVANCE_ENTER_PAPER',
                    "Teacher entered grievance {$ticketId} on behalf of student {$student['name']} (Roll: {$rollNumber})",
                    $teacherId
                );

                $pdo->commit();

                flash('success', "Grievance {$ticketId} has been successfully registered for {$student['name']}! Notifications were dispatched to student and parents.");
                redirect(BASE_URL . '/teacher/grievances.php?id=' . $newGrievanceId);
            } catch (Exception $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($uploadedAttachment) {
                    $uploadedPath = UPLOAD_DIR . 'grievances/' . $uploadedAttachment['filename'];
                    if (is_file($uploadedPath) && !unlink($uploadedPath)) {
                        error_log('Could not remove unregistered grievance upload: ' . $uploadedPath);
                    }
                }
                error_log('Enter paper complaint error: ' . $e->getMessage());
                flash('danger', 'The complaint could not be recorded. Please try again.');
            }
        }
    }
}

$pageTitle = 'Enter Student Complaint (Paper Slip)';
include __DIR__ . '/../includes/header.php';
?>

<div class="row justify-content-center">
    <div class="col-lg-9">
        <!-- Explanatory Banner for Viva Presentation -->
        <div class="alert alert-primary d-flex align-items-center mb-4 shadow-sm" role="alert">
            <i class="bi bi-info-circle-fill fs-3 me-3 flex-shrink-0"></i>
            <div>
                <strong class="d-block">Business Rule: Smartphone Restriction for Classes 5–10</strong>
                Students in primary and secondary classes are prohibited from bringing smartphones to school.
                Teachers use this official intake module to digitize physical paper slips, verbal reports, or classroom complaints on behalf of students.
            </div>
        </div>

        <div class="card shadow-sm border-0 mb-4">
            <div class="card-header bg-warning text-dark py-3">
                <h5 class="card-title mb-0 fw-bold">
                    <i class="bi bi-file-earmark-text-fill me-2"></i>Enter Grievance on Behalf of Student
                </h5>
            </div>
            <div class="card-body p-4">
                <!-- VIVA CONCEPT 5 & 7: POST form with CSRF token -->
                <!-- VIVA CONCEPT 9: multipart/form-data for attachment -->
                <form method="POST" action="<?= BASE_URL ?>/teacher/enter_complaint.php" enctype="multipart/form-data">
                    <?= csrf_token() ?>

                    <!-- ── Step 1: Student Roll Number Lookup ── -->
                    <div class="card bg-light border-0 mb-4 p-3">
                        <label for="roll_number" class="form-label fw-bold text-primary">
                            <i class="bi bi-search me-1"></i>Student Roll Number <span class="text-danger">*</span>
                        </label>
                        <div class="input-group">
                            <input type="text" name="roll_number" id="roll_number" class="form-control form-control-lg"
                                   placeholder="e.g. 101, 102, 2026-05" 
                                   value="<?= h($rollNumber) ?>" required>
                            <button class="btn btn-outline-primary" type="button" id="btnLookup" onclick="lookupStudent()">
                                <i class="bi bi-person-check me-1"></i>Verify Student
                            </button>
                        </div>
                        <div class="form-text">Enter the student's unique school roll number to associate the grievance with their profile.</div>

                        <!-- Live Student Verification Card -->
                        <div id="studentInfoBox" class="mt-3 <?= $studentFound ? '' : 'd-none' ?>">
                            <div class="alert alert-success mb-0 d-flex align-items-center">
                                <i class="bi bi-check-circle-fill fs-4 me-2"></i>
                                <div>
                                    <strong>Verified Student:</strong> <span id="studentNameDisplay"><?= h($studentFound['name'] ?? '') ?></span> | 
                                    Class: <span id="studentClassDisplay"><?= h($studentFound['class_name'] ?? '') ?> - <?= h($studentFound['section_name'] ?? '') ?></span>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- ── Step 2: Grievance Details ── -->
                    <div class="row g-3 mb-3">
                        <!-- Category -->
                        <div class="col-md-6">
                            <label for="category_id" class="form-label fw-bold">Grievance Category <span class="text-danger">*</span></label>
                            <select name="category_id" id="category_id" class="form-select" required>
                                <option value="">-- Select a category --</option>
                                <?php foreach ($categories as $category): ?>
                                    <option value="<?= (int)$category['id'] ?>" <?= $categoryId === (int)$category['id'] ? 'selected' : '' ?>>
                                        <?= h($category['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <!-- Priority -->
                        <div class="col-md-6">
                            <label for="priority" class="form-label fw-bold">Priority Level <span class="text-danger">*</span></label>
                            <select name="priority" id="priority" class="form-select" required>
                                <option value="Low" <?= $priority === 'Low' ? 'selected' : '' ?>>Low (Routine matter)</option>
                                <option value="Medium" <?= $priority === 'Medium' ? 'selected' : '' ?>>Medium (Normal turnaround)</option>
                                <option value="High" <?= $priority === 'High' ? 'selected' : '' ?>>High (Needs prompt attention)</option>
                                <option value="Critical" <?= $priority === 'Critical' ? 'selected' : '' ?>>Critical (Safety / Harassment / Emergency)</option>
                            </select>
                        </div>
                    </div>

                    <div class="row g-3 mb-3">
                        <!-- Title -->
                        <div class="col-md-8">
                            <label for="title" class="form-label fw-bold">Complaint Title / Summary <span class="text-danger">*</span></label>
                            <input type="text" name="title" id="title" class="form-control" 
                                   placeholder="Brief title summarizing the grievance" 
                                   value="<?= h($title) ?>" required>
                        </div>

                        <!-- Incident Date -->
                        <div class="col-md-4">
                            <label for="incident_date" class="form-label fw-bold">Date of Incident <span class="text-danger">*</span></label>
                            <input type="date" name="incident_date" id="incident_date" class="form-control" 
                                   value="<?= h($incidentDate) ?>" max="<?= date('Y-m-d') ?>" required>
                        </div>
                    </div>

                    <!-- Description (Encrypted via AES-256) -->
                    <div class="mb-3">
                        <label for="description" class="form-label fw-bold">
                            Detailed Description of Complaint <span class="text-danger">*</span>
                        </label>
                        <textarea name="description" id="description" rows="5" class="form-control" 
                                  placeholder="Transcribe the student's written complaint slip or report in full detail. Include locations, individuals involved, and specific incidents..." required><?= h($description) ?></textarea>
                        <div class="form-text text-muted">
                            <i class="bi bi-shield-lock-fill text-success me-1"></i>
                            <strong>VIVA CONCEPT 6 (AES-256):</strong> This field is encrypted with AES-256-CBC before storage in the database to safeguard student confidentiality.
                        </div>
                    </div>

                    <!-- VIVA CONCEPT 9 – Optional Scanned Paper Slip Attachment -->
                    <div class="mb-4">
                        <label for="attachment" class="form-label fw-bold">
                            <i class="bi bi-paperclip me-1"></i>Upload Photo of Handwritten Slip / Evidence (Optional)
                        </label>
                        <input type="file" name="attachment" id="attachment" class="form-control" 
                               accept=".jpg,.jpeg,.png,.pdf">
                        <div class="form-text">Attach a photo or scan of the physical paper slip submitted by the student (Max: 2MB).</div>
                    </div>

                    <div class="d-flex justify-content-end gap-2">
                        <a href="<?= BASE_URL ?>/teacher/dashboard.php" class="btn btn-outline-secondary">Cancel</a>
                        <button type="submit" class="btn btn-warning text-dark fw-bold btn-lg px-4">
                            <i class="bi bi-send-fill me-1"></i>Register Grievance
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<script>
function lookupStudent() {
    const roll = document.getElementById('roll_number').value.trim();
    if (!roll) {
        alert('Please enter a roll number first.');
        return;
    }
    // Perform simple redirect with GET param for robust PHP verification
    window.location.href = '<?= BASE_URL ?>/teacher/enter_complaint.php?roll=' + encodeURIComponent(roll);
}
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
