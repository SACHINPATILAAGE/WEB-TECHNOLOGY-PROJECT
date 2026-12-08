<?php
/**
 * parent/submit_grievance.php
 * Parent submits a grievance on behalf of their child.
 *
 * VIVA CONCEPTS IMPLEMENTED:
 *  1 – PHP Includes: header.php, footer.php, auth.php, functions.php
 *  2 – Database / PDO: Prepared statements for child verification, assignment, and grievance insertion
 *  3 – Session: $_SESSION['user_id'] identifies the parent
 *  5 – HTTP Methods: GET renders form, POST submits data
 *  6 – Encryption: AES-256-CBC encrypt_field() protects sensitive grievance details in database
 *  7 – Validation & CSRF: verify_csrf(), csrf_token(), required field checks, h() escaping
 *  8 – Authorization: require_role(['parent']) + Child ownership verification (IDOR protection)
 *  9 – File Upload: handle_upload() for photo/document evidence
 * 10 – Logging: log_activity() logs the submission
 */

require_once __DIR__ . '/../includes/auth.php';

// VIVA CONCEPT 8 – Authorization: Parent role only
require_role(['parent']);

$pdo = db();
$parentId = (int)$_SESSION['user_id'];
$parent   = current_user();

// ── 1. Fetch children linked to this parent ─────────────────────────────────
$stmtChildren = $pdo->prepare(
    "SELECT u.id, u.name, u.roll_number, u.class_id, u.section_id,
            c.name AS class_name, s.name AS section_name
     FROM parent_student ps
     JOIN users u ON u.id = ps.student_id
     LEFT JOIN classes c ON c.id = u.class_id
     LEFT JOIN sections s ON s.id = u.section_id
     WHERE ps.parent_id = ? AND u.is_active = 1
     ORDER BY u.name ASC"
);
$stmtChildren->execute([$parentId]);
$childrenList = $stmtChildren->fetchAll();

// Load categories from the same table used by grievance records.
$categoriesStmt = $pdo->query(
    "SELECT id, name, default_assignee_role FROM categories ORDER BY id ASC"
);
$categories = $categoriesStmt->fetchAll();

// Pre-selected child from GET param
$selectedStudentId = isset($_GET['student_id']) ? (int)$_GET['student_id'] : 0;

// Sticky form values
$categoryId   = (int)($_POST['category_id'] ?? ($categories[0]['id'] ?? 0));
$title        = trim($_POST['title'] ?? '');
$description  = trim($_POST['description'] ?? '');
$incidentDate = trim($_POST['incident_date'] ?? date('Y-m-d'));
$priority     = trim($_POST['priority'] ?? 'Medium');

// ═══════════════════════════════════════════════════════════════════════════
// POST REQUEST: Process Parent Grievance Submission
// ═══════════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf(); // VIVA CONCEPT 7 – CSRF check

    $studentId    = (int)($_POST['student_id'] ?? 0);
    $selectedStudentId = $studentId;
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

    // ── VIVA CONCEPT 8 – Authorization: Verify parent owns this child (Prevent IDOR) ──
    $verifyStmt = $pdo->prepare(
        "SELECT u.id, u.name, u.class_id, u.section_id, u.roll_number
         FROM parent_student ps
         JOIN users u ON u.id = ps.student_id
         WHERE ps.parent_id = ? AND ps.student_id = ? AND u.is_active = 1
         LIMIT 1"
    );
    $verifyStmt->execute([$parentId, $studentId]);
    $verifiedChild = $verifyStmt->fetch();

    if (!$verifiedChild) {
        flash('danger', 'Invalid student selected. You can only submit complaints for your linked children.');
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
    } elseif (empty($title) || empty($description)) {
        flash('danger', 'Please provide both Title and Complaint Description.');
    } else {
        // VIVA CONCEPT 9 – Optional File Upload
        $uploadedAttachment = null;
        if (!empty($_FILES['attachment']['name'])) {
            $uploadResult = handle_upload($_FILES['attachment'], 'grievances');
            if ($uploadResult['success']) {
                $uploadedAttachment = $uploadResult;
                $uploadedAttachment['file_size'] = (int)$_FILES['attachment']['size'];
            } else {
                flash('danger', 'File upload error: ' . $uploadResult['error']);
                redirect(BASE_URL . '/parent/submit_grievance.php?student_id=' . $studentId);
            }
        }

        // VIVA CONCEPT 6 – Encrypt Description with AES-256-CBC
        $encryptedDescription = encrypt_field($description);

        // Generate Ticket ID
        $ticketId = generate_ticket_id();

        // Route to the category's configured role and fall back to the principal.
        $assignedTo = null;
        if ($selectedCategory['default_assignee_role'] === 'teacher' && !empty($verifiedChild['class_id'])) {
            $tStmt = $pdo->prepare(
                "SELECT id FROM users 
                 WHERE role = 'teacher' AND class_id = ? AND is_active = 1
                   AND (section_id = ? OR section_id IS NULL)
                 ORDER BY id ASC LIMIT 1"
            );
            $tStmt->execute([$verifiedChild['class_id'], $verifiedChild['section_id']]);
            $assignedTeacher = $tStmt->fetch();
            if ($assignedTeacher) {
                $assignedTo = (int)$assignedTeacher['id'];
            }
        }

        // If the category's role has no available assignee, fall back to principal/admin.
        if (!$assignedTo) {
            $adminStmt = $pdo->query("SELECT id FROM users WHERE role IN ('principal','admin') AND is_active = 1 LIMIT 1");
            $adminUser = $adminStmt ? $adminStmt->fetch() : null;
            if ($adminUser) {
                $assignedTo = (int)$adminUser['id'];
            }
        }

        try {
            $pdo->beginTransaction();

            // Insert into grievances:
            // user_id = child's ID (the grievance subject)
            // submitted_by = parent's ID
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
                $parentId,
                $categoryId,
                $title,
                $encryptedDescription,
                $incidentDate,
                $priority,
                $assignedTo,
                $verifiedChild['class_id'],
                $verifiedChild['section_id']
            ]);
            $newGrievanceId = (int)$pdo->lastInsertId();

            if ($uploadedAttachment) {
                $attachStmt = $pdo->prepare(
                    "INSERT INTO attachments
                        (grievance_id, filename_stored, filename_original, mime_type,
                         file_size, subdir, uploaded_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?)"
                );
                $attachStmt->execute([
                    $newGrievanceId,
                    $uploadedAttachment['filename'],
                    $uploadedAttachment['original'],
                    $uploadedAttachment['mime'],
                    $uploadedAttachment['file_size'],
                    $uploadedAttachment['subdir'],
                    $parentId
                ]);
            }

            // Initial timeline remark
            $insUpdate = $pdo->prepare(
                "INSERT INTO grievance_updates (grievance_id, updated_by, status, remarks, created_at)
                 VALUES (?, ?, 'Submitted', ?, NOW())"
            );
            $remarks = "Complaint submitted by parent {$parent['name']} on behalf of child {$verifiedChild['name']}.";
            $insUpdate->execute([$newGrievanceId, $parentId, $remarks]);

            // Notify Assigned Teacher / Admin
            if ($assignedTo) {
                $assignedRole = $selectedCategory['default_assignee_role'] === 'teacher'
                    && $assignedTo !== (int)($adminUser['id'] ?? 0)
                    ? 'teacher'
                    : 'admin';
                send_notification(
                    $assignedTo,
                    "New Grievance Filed: {$ticketId}",
                    "Parent {$parent['name']} submitted a complaint regarding {$verifiedChild['name']}: {$title}",
                    BASE_URL . ($assignedRole === 'teacher' ? '/teacher/grievances.php' : '/admin/grievances.php')
                        . '?id=' . $newGrievanceId
                );
            }

            // Notify Child (in-app)
            send_notification(
                $studentId,
                "Complaint Filed on Your Behalf: {$ticketId}",
                "Your parent submitted a grievance: {$title}",
                BASE_URL . '/student/my_grievances.php'
            );

            // VIVA CONCEPT 10 – Log Activity
            log_activity(
                'PARENT_GRIEVANCE_SUBMIT',
                "Parent {$parent['name']} filed grievance {$ticketId} for child {$verifiedChild['name']}",
                $parentId
            );

            $pdo->commit();

            flash('success', "Grievance {$ticketId} has been successfully submitted! The school administration and teacher have been notified.");
            redirect(BASE_URL . '/parent/grievances.php');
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
            error_log('Parent grievance submit error: ' . $e->getMessage());
            flash('danger', 'The grievance could not be saved. Please try again.');
        }
    }
}

$pageTitle = 'Submit Complaint for Child';
include __DIR__ . '/../includes/header.php';
?>

<div class="row justify-content-center">
    <div class="col-lg-9">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <div>
                <h2 class="fw-bold mb-1">
                    <i class="bi bi-megaphone-fill text-primary me-2"></i>Submit Complaint
                </h2>
                <p class="text-muted mb-0">File a grievance with the school on behalf of your child.</p>
            </div>
            <a href="<?= BASE_URL ?>/parent/dashboard.php" class="btn btn-outline-secondary">
                <i class="bi bi-arrow-left me-1"></i>Back to Dashboard
            </a>
        </div>

        <?php if (empty($childrenList)): ?>
            <div class="card shadow-sm border-0 py-5 text-center">
                <div class="card-body">
                    <i class="bi bi-exclamation-triangle text-warning" style="font-size:3.5rem;"></i>
                    <h4 class="mt-3">No Children Linked to Your Account</h4>
                    <p class="text-muted max-w-md mx-auto">
                        You need at least one linked child to submit a complaint.
                        Please contact the school office to link your children to your mobile number.
                    </p>
                </div>
            </div>
        <?php else: ?>
            <div class="card shadow-sm border-0 mb-4">
                <div class="card-header bg-primary text-white py-3">
                    <h5 class="card-title mb-0 fw-bold">
                        <i class="bi bi-clipboard2-plus-fill me-2"></i>New Grievance Form
                    </h5>
                </div>
                <div class="card-body p-4">
                    <!-- VIVA CONCEPT 5 & 7: POST form with CSRF token -->
                    <!-- VIVA CONCEPT 9: enctype="multipart/form-data" for file upload -->
                    <form method="POST" action="<?= BASE_URL ?>/parent/submit_grievance.php" enctype="multipart/form-data">
                        <?= csrf_token() ?>

                        <!-- ── Select Child ── -->
                        <div class="mb-4">
                            <label for="student_id" class="form-label fw-bold fs-6 text-primary">
                                <i class="bi bi-person-fill me-1"></i>Select Your Child <span class="text-danger">*</span>
                            </label>
                            <select name="student_id" id="student_id" class="form-select form-select-lg" required>
                                <option value="">-- Choose Child --</option>
                                <?php foreach ($childrenList as $c): ?>
                                    <option value="<?= (int)$c['id'] ?>" 
                                            <?= ((int)$selectedStudentId === (int)$c['id'] || count($childrenList) === 1) ? 'selected' : '' ?>>
                                        <?= h($c['name']) ?> (Roll: <?= h($c['roll_number'] ?? 'N/A') ?> - <?= h($c['class_name'] ?? 'Class') ?> Section <?= h($c['section_name'] ?? '-') ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <div class="form-text">Choose which of your enrolled children this grievance pertains to.</div>
                        </div>

                        <!-- ── Category & Priority ── -->
                        <div class="row g-3 mb-3">
                            <div class="col-md-6">
                                <label for="category_id" class="form-label fw-bold">Category <span class="text-danger">*</span></label>
                                <select name="category_id" id="category_id" class="form-select" required>
                                    <option value="">-- Select a category --</option>
                                    <?php foreach ($categories as $category): ?>
                                        <option value="<?= (int)$category['id'] ?>" <?= $categoryId === (int)$category['id'] ? 'selected' : '' ?>>
                                            <?= h($category['name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="col-md-6">
                                <label for="priority" class="form-label fw-bold">Priority <span class="text-danger">*</span></label>
                                <select name="priority" id="priority" class="form-select" required>
                                    <option value="Low" <?= $priority === 'Low' ? 'selected' : '' ?>>Low - General inquiry or suggestion</option>
                                    <option value="Medium" <?= $priority === 'Medium' ? 'selected' : '' ?>>Medium - Standard grievance</option>
                                    <option value="High" <?= $priority === 'High' ? 'selected' : '' ?>>High - Significant impact on student</option>
                                    <option value="Critical" <?= $priority === 'Critical' ? 'selected' : '' ?>>Critical - Immediate safety or health concern</option>
                                </select>
                            </div>
                        </div>

                        <!-- ── Title & Incident Date ── -->
                        <div class="row g-3 mb-3">
                            <div class="col-md-8">
                                <label for="title" class="form-label fw-bold">Subject / Title <span class="text-danger">*</span></label>
                                <input type="text" name="title" id="title" class="form-control" 
                                       placeholder="Short description of the issue" 
                                       value="<?= h($title) ?>" required>
                            </div>
                            <div class="col-md-4">
                                <label for="incident_date" class="form-label fw-bold">Incident Date <span class="text-danger">*</span></label>
                                <input type="date" name="incident_date" id="incident_date" class="form-control" 
                                       value="<?= h($incidentDate) ?>" max="<?= date('Y-m-d') ?>" required>
                            </div>
                        </div>

                        <!-- ── Description (Encrypted via AES-256) ── -->
                        <div class="mb-3">
                            <label for="description" class="form-label fw-bold">
                                Detailed Complaint <span class="text-danger">*</span>
                            </label>
                            <textarea name="description" id="description" rows="5" class="form-control" 
                                      placeholder="Please describe the grievance in detail. Include dates, names of persons involved, location, and desired outcome..." required><?= h($description) ?></textarea>
                            <div class="form-text text-muted">
                                <i class="bi bi-shield-check text-success me-1"></i>
                                <strong>Privacy Protected:</strong> Your description is encrypted with AES-256-CBC and kept strictly confidential.
                            </div>
                        </div>

                        <!-- ── VIVA CONCEPT 9 – Optional File Upload ── -->
                        <div class="mb-4">
                            <label for="attachment" class="form-label fw-bold">
                                <i class="bi bi-paperclip me-1"></i>Supporting Document / Photo (Optional)
                            </label>
                            <input type="file" name="attachment" id="attachment" class="form-control" 
                                   accept=".pdf,.jpg,.jpeg,.png,.docx">
                            <div class="form-text">Attach photos, fee slips, or medical notes if relevant (Max: 2MB).</div>
                        </div>

                        <div class="d-flex justify-content-end gap-2">
                            <a href="<?= BASE_URL ?>/parent/dashboard.php" class="btn btn-outline-secondary">Cancel</a>
                            <button type="submit" class="btn btn-primary btn-lg px-4 fw-bold">
                                <i class="bi bi-send-fill me-1"></i>Submit Grievance
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
