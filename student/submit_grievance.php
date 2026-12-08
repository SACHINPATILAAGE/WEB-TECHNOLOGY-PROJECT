<?php
/**
 * submit_grievance.php - Student Grievance Submission Portal
 * Shrinath Vidyalay, Tarangphal
 *
 * VIVA CONCEPTS IMPLEMENTED:
 *  1 - PHP Includes: header.php, footer.php, auth.php, functions.php
 *  2 - Database / PDO: Prepared statements for category loading and grievance insertion
 *  3 - Session Management: Fetch student ID and profile details from session
 *  5 - HTTP GET vs POST: GET renders form; POST processes, validates, and stores complaint
 *  6 - Encryption: Sensitive complaints ('Bullying/Ragging' or Anonymous) encrypted with AES-256-CBC
 *  7 - Form Validation & CSRF: Client-side JS validation + Server-side validation + CSRF verification
 *  8 - Role Authorization: require_role(['student']) prevents unauthorized access
 *  9 - File Upload: Optional evidence upload (jpg, png, pdf, docx <= 2MB) via handle_upload()
 *  10 - Activity Logging: log_activity('SUBMIT_GRIEVANCE') records complete audit trail
 */

// ── Application and Authentication Bootstrap ──────────────────────────────────
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

// VIVA CONCEPT 8: Role Authorization - Only students can submit from this page
require_role(['student']);

$pdo = db();
$student = current_user();
$studentId = (int) $_SESSION['user_id'];
$classId   = $student['class_id'] ?? null;
$sectionId = $student['section_id'] ?? null;
$className = $student['class_name'] ?? '';

// ── Fetch active grievance categories from DB (VIVA CONCEPT 2: PDO Prepared) ──
$categoriesStmt = $pdo->query("SELECT id, name, description, default_assignee_role FROM categories ORDER BY id ASC");
$categories = $categoriesStmt->fetchAll();

// Form default values and error collector
$errors = [];
$formData = [
    'category_id'   => '',
    'title'         => '',
    'description'   => '',
    'incident_date' => date('Y-m-d'),
    'priority'      => 'Medium',
    'is_anonymous'  => 0,
];

// ══════════════════════════════════════════════════════════════════════════════
// VIVA CONCEPT 5: HTTP POST Processing for Data Modification
// ══════════════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // VIVA CONCEPT 7: CSRF Token Verification - Aborts with HTTP 403 on invalid token
    verify_csrf();

    // ── Sanitize and collect input ───────────────────────────────────────────
    $formData['category_id']   = filter_input(INPUT_POST, 'category_id', FILTER_VALIDATE_INT) ?: 0;
    $formData['title']         = trim($_POST['title'] ?? '');
    $formData['description']   = trim($_POST['description'] ?? '');
    $formData['incident_date'] = trim($_POST['incident_date'] ?? '');
    $formData['priority']      = trim($_POST['priority'] ?? 'Medium');
    $formData['is_anonymous']  = isset($_POST['is_anonymous']) ? 1 : 0;

    // Optional paper submission / staff delegate: for student self-submission, submitted_by is null
    $submittedBy = null;

    // ── VIVA CONCEPT 7: Server-Side Validation ───────────────────────────────
    // 1. Validate Category
    $selectedCategory = null;
    foreach ($categories as $cat) {
        if ($cat['id'] == $formData['category_id']) {
            $selectedCategory = $cat;
            break;
        }
    }
    if (!$selectedCategory) {
        $errors['category_id'] = 'Please select a valid grievance category.';
    }

    // 2. Validate Title
    if (empty($formData['title'])) {
        $errors['title'] = 'Please provide a short summary/title for your complaint.';
    } elseif (mb_strlen($formData['title']) < 5 || mb_strlen($formData['title']) > 250) {
        $errors['title'] = 'Complaint title must be between 5 and 250 characters.';
    }

    // 3. Validate Description
    if (empty($formData['description'])) {
        $errors['description'] = 'Please describe the incident in detail.';
    } elseif (mb_strlen($formData['description']) < 15) {
        $errors['description'] = 'Please write at least 15 characters to explain the problem clearly.';
    }

    // 4. Validate Incident Date (Cannot be in the future)
    if (!empty($formData['incident_date'])) {
        $dateObj = DateTime::createFromFormat('Y-m-d', $formData['incident_date']);
        if (!$dateObj || $dateObj->format('Y-m-d') !== $formData['incident_date']) {
            $errors['incident_date'] = 'Invalid incident date format.';
        } elseif ($formData['incident_date'] > date('Y-m-d')) {
            $errors['incident_date'] = 'Incident date cannot be in the future.';
        }
    } else {
        $formData['incident_date'] = date('Y-m-d');
    }

    // 5. Validate Priority
    $allowedPriorities = ['Low', 'Medium', 'High', 'Critical'];
    if (!in_array($formData['priority'], $allowedPriorities, true)) {
        $errors['priority'] = 'Invalid priority selection.';
    }

    // ── VIVA CONCEPT 9: File Attachment Validation ───────────────────────────
    $uploadedAttachment = null;
    if (isset($_FILES['attachment']) && $_FILES['attachment']['error'] !== UPLOAD_ERR_NO_FILE) {
        $uploadResult = handle_upload($_FILES['attachment'], 'grievances');
        if ($uploadResult['success']) {
            $uploadedAttachment = $uploadResult;
            $uploadedAttachment['file_size'] = $_FILES['attachment']['size'];
        } else {
            $errors['attachment'] = 'Attachment error: ' . $uploadResult['error'];
        }
    }

    // ── If validation succeeds, process insertion inside a transaction ───────
    if (empty($errors)) {
        try {
            $pdo->beginTransaction();

            // 1. Generate unique ticket identifier: GRV-YYYY-XXXX
            $ticketId = generate_ticket_id();

            // 2. VIVA CONCEPT 6: Encryption logic
            // If grievance is anonymous OR category is 'Bullying/Ragging', encrypt description
            $shouldEncrypt = ($formData['is_anonymous'] === 1 || ($selectedCategory && strcasecmp($selectedCategory['name'], 'Bullying/Ragging') === 0));
            $isEncryptedFlag = $shouldEncrypt ? 1 : 0;
            $storedDescription = $shouldEncrypt ? encrypt_field($formData['description']) : $formData['description'];

            // 3. Automatic routing & assignee assignment
            $assigneeRole = $selectedCategory['default_assignee_role'] ?? 'teacher';
            $assignedTo = null;

            if ($assigneeRole === 'teacher' && $classId) {
                // Find class teacher assigned to this student's class and section
                $teacherStmt = $pdo->prepare(
                    "SELECT id FROM users 
                     WHERE role = 'teacher' AND class_id = ? AND (section_id = ? OR section_id IS NULL)
                     LIMIT 1"
                );
                $teacherStmt->execute([$classId, $sectionId]);
                $assignedTo = $teacherStmt->fetchColumn() ?: null;
            }

            // Fallback to Principal if no teacher was assigned or if role is principal
            if (!$assignedTo) {
                $principalStmt = $pdo->query("SELECT id FROM users WHERE role = 'principal' LIMIT 1");
                $assignedTo = $principalStmt->fetchColumn() ?: null;
            }

            // 4. VIVA CONCEPT 2: Insert into grievances table via PDO prepared statement
            $insertGrievance = $pdo->prepare(
                "INSERT INTO grievances (
                    ticket_id, user_id, submitted_by, category_id, title, 
                    description, description_encrypted, incident_date, priority, 
                    status, is_anonymous, assigned_to, escalated, class_id, section_id, created_at
                ) VALUES (
                    ?, ?, ?, ?, ?, 
                    ?, ?, ?, ?, 
                    'Submitted', ?, ?, 0, ?, ?, NOW()
                )"
            );

            $insertGrievance->execute([
                $ticketId,
                $studentId,
                $submittedBy,
                $formData['category_id'],
                $formData['title'],
                $storedDescription,
                $isEncryptedFlag,
                $formData['incident_date'],
                $formData['priority'],
                $formData['is_anonymous'],
                $assignedTo,
                $classId,
                $sectionId
            ]);

            $grievanceId = (int) $pdo->lastInsertId();

            // 5. Insert initial status record into grievance_updates table
            $updateHistoryStmt = $pdo->prepare(
                "INSERT INTO grievance_updates (grievance_id, updated_by, status, remarks, created_at)
                 VALUES (?, ?, 'Submitted', 'Complaint submitted by student.', NOW())"
            );
            $updateHistoryStmt->execute([$grievanceId, $studentId]);

            // 6. VIVA CONCEPT 9: Insert attachment record into attachments table if uploaded
            if ($uploadedAttachment) {
                $attachStmt = $pdo->prepare(
                    "INSERT INTO attachments (
                        grievance_id, homework_id, filename_stored, filename_original, 
                        mime_type, file_size, subdir, uploaded_by, created_at
                    ) VALUES (
                        ?, NULL, ?, ?, 
                        ?, ?, ?, ?, NOW()
                    )"
                );
                $attachStmt->execute([
                    $grievanceId,
                    $uploadedAttachment['filename'],
                    $uploadedAttachment['original'],
                    $uploadedAttachment['mime'],
                    $uploadedAttachment['file_size'],
                    $uploadedAttachment['subdir'],
                    $studentId
                ]);
            }

            // 7. Send In-App Notification to Assigned Teacher/Principal
            if ($assignedTo) {
                $notifMsg = "New grievance " . $ticketId . " (" . $selectedCategory['name'] . "): " . $formData['title'];
                send_notification(
                    $assignedTo,
                    'New Grievance Assigned',
                    $notifMsg,
                    BASE_URL . '/student/track.php?id=' . $grievanceId
                );
            }

            // 8. Notify Parents if student belongs to Classes 5 through 10
            // Check if class name contains 5, 6, 7, 8, 9, or 10
            $isJunior = false;
            if (preg_match('/\b(5|6|7|8|9|10)\b/i', $className)) {
                $isJunior = true;
            } elseif ($classId && $classId >= 1 && $classId <= 6) {
                // Classes 5 to 10 in standard seed ID structure
                $isJunior = true;
            }

            if ($isJunior) {
                $parentStmt = $pdo->prepare("SELECT parent_id FROM parent_student WHERE student_id = ?");
                $parentStmt->execute([$studentId]);
                $parents = $parentStmt->fetchAll();

                foreach ($parents as $p) {
                    send_notification(
                        (int) $p['parent_id'],
                        'Grievance Submitted for Child',
                        "A grievance ticket (" . $ticketId . ") was lodged for your child regarding " . $selectedCategory['name'] . ".",
                        BASE_URL . '/parent/dashboard.php'
                    );
                }
            }

            // 9. VIVA CONCEPT 10: Security & Audit Logging
            log_activity(
                'SUBMIT_GRIEVANCE',
                'Submitted grievance ticket ' . $ticketId . ($formData['is_anonymous'] ? ' (Anonymous)' : '') . ' in category ' . $selectedCategory['name'],
                $studentId
            );

            // Commit the entire transaction safely
            $pdo->commit();

            // Set success flash message and redirect to track page
            flash('success', 'Your grievance has been submitted successfully! Ticket ID: ' . $ticketId);
            redirect(BASE_URL . '/student/track.php?id=' . $grievanceId);

        } catch (Exception $ex) {
            $pdo->rollBack();
            error_log('Error saving grievance: ' . $ex->getMessage());
            $errors['general'] = 'An unexpected server error occurred. Please try submitting again.';
        }
    }
}

$pageTitle = 'Submit Complaint';
include __DIR__ . '/../includes/header.php';
?>

<!-- ═══ BREADCRUMB & HEADER ══════════════════════════════════════════════════ -->
<div class="row mb-3">
    <div class="col-12">
        <nav aria-label="breadcrumb">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a href="<?= BASE_URL ?>/student/dashboard.php">Dashboard</a></li>
                <li class="breadcrumb-item active" aria-current="page">Submit Grievance</li>
            </ol>
        </nav>
        <div class="d-flex align-items-center justify-content-between">
            <div>
                <h3 class="fw-bold mb-1 text-primary">
                    <i class="bi bi-megaphone-fill me-2"></i> Submit a Grievance / Complaint
                </h3>
                <p class="text-muted mb-0">
                    We listen to your concerns. Submit your problem below and the school administration will take prompt action.
                </p>
            </div>
            <a href="<?= BASE_URL ?>/student/my_grievances.php" class="btn btn-outline-secondary">
                <i class="bi bi-list-check me-1"></i> My Grievances
            </a>
        </div>
    </div>
</div>

<?php if (!empty($errors['general'])): ?>
    <div class="alert alert-danger alert-dismissible fade show" role="alert">
        <i class="bi bi-exclamation-triangle-fill me-2"></i> <?= h($errors['general']) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
<?php endif; ?>

<!-- ═══ SUBMISSION FORM CARD ═════════════════════════════════════════════════ -->
<div class="row justify-content-center">
    <div class="col-12 col-lg-9 col-xl-8">
        <div class="card border-0 shadow-sm mb-5" style="border-radius: 1.2rem;">
            <div class="card-header bg-primary text-white py-3 px-4" style="border-radius: 1.2rem 1.2rem 0 0;">
                <h5 class="fw-bold mb-0">
                    <i class="bi bi-pencil-square me-2"></i> Complaint Details Form
                </h5>
            </div>
            <div class="card-body p-4 p-md-5">

                <!-- VIVA CONCEPT 5: POST Form with enctype for file upload -->
                <form action="<?= BASE_URL ?>/student/submit_grievance.php" 
                      method="POST" 
                      enctype="multipart/form-data" 
                      id="grievanceForm" 
                      novalidate>

                    <!-- VIVA CONCEPT 7: CSRF Hidden Token -->
                    <?= csrf_token() ?>

                    <!-- Category Selection -->
                    <div class="mb-4">
                        <label for="category_id" class="form-label fw-bold">
                            <i class="bi bi-tag-fill text-primary me-1"></i> Grievance Category <span class="text-danger">*</span>
                        </label>
                        <select class="form-select form-select-lg <?= isset($errors['category_id']) ? 'is-invalid' : '' ?>" 
                                id="category_id" 
                                name="category_id" 
                                required>
                            <option value="">-- Choose Category --</option>
                            <?php foreach ($categories as $cat): ?>
                                <option value="<?= (int) $cat['id'] ?>" 
                                    data-name="<?= h($cat['name']) ?>"
                                    <?= ($formData['category_id'] == $cat['id']) ? 'selected' : '' ?>>
                                    <?= h($cat['name']) ?> &ndash; <?= h($cat['description']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <div class="invalid-feedback">
                            <?= h($errors['category_id'] ?? 'Please select a complaint category.') ?>
                        </div>
                        <div id="bullyingNotice" class="form-text text-danger d-none mt-2">
                            <i class="bi bi-shield-lock-fill me-1"></i> 
                            <strong>Safety Protection:</strong> Bullying and ragging complaints are strictly confidential and encrypted automatically!
                        </div>
                    </div>

                    <!-- Title / Short Summary -->
                    <div class="mb-4">
                        <label for="title" class="form-label fw-bold">
                            <i class="bi bi-type-h1 text-primary me-1"></i> Short Title / Summary <span class="text-danger">*</span>
                        </label>
                        <input type="text" 
                               class="form-control form-control-lg <?= isset($errors['title']) ? 'is-invalid' : '' ?>" 
                               id="title" 
                               name="title" 
                               placeholder="e.g. Broken bench in room 12 or Math homework difficulty" 
                               value="<?= h($formData['title']) ?>" 
                               minlength="5" 
                               maxlength="250" 
                               required>
                        <div class="invalid-feedback">
                            <?= h($errors['title'] ?? 'Please provide a title between 5 and 250 characters.') ?>
                        </div>
                    </div>

                    <!-- Detailed Description -->
                    <div class="mb-4">
                        <label for="description" class="form-label fw-bold">
                            <i class="bi bi-chat-left-text-fill text-primary me-1"></i> Detailed Description <span class="text-danger">*</span>
                        </label>
                        <textarea class="form-control <?= isset($errors['description']) ? 'is-invalid' : '' ?>" 
                                  id="description" 
                                  name="description" 
                                  rows="6" 
                                  placeholder="Describe the problem clearly. Mention what happened, where, and who was involved (if applicable)..." 
                                  minlength="15" 
                                  required><?= h($formData['description']) ?></textarea>
                        <div class="d-flex justify-content-between align-items-center mt-1">
                            <small class="text-muted">Minimum 15 characters.</small>
                            <small id="charCount" class="text-muted">0 chars</small>
                        </div>
                        <div class="invalid-feedback">
                            <?= h($errors['description'] ?? 'Please write at least 15 characters to explain the problem.') ?>
                        </div>
                    </div>

                    <!-- Row: Incident Date & Priority -->
                    <div class="row g-3 mb-4">
                        <div class="col-12 col-md-6">
                            <label for="incident_date" class="form-label fw-bold">
                                <i class="bi bi-calendar-event text-primary me-1"></i> Date of Incident <span class="text-danger">*</span>
                            </label>
                            <input type="date" 
                                   class="form-control form-control-lg <?= isset($errors['incident_date']) ? 'is-invalid' : '' ?>" 
                                   id="incident_date" 
                                   name="incident_date" 
                                   value="<?= h($formData['incident_date']) ?>" 
                                   max="<?= date('Y-m-d') ?>" 
                                   required>
                            <div class="invalid-feedback">
                                <?= h($errors['incident_date'] ?? 'Incident date cannot be in the future.') ?>
                            </div>
                        </div>

                        <div class="col-12 col-md-6">
                            <label for="priority" class="form-label fw-bold">
                                <i class="bi bi-flag-fill text-primary me-1"></i> Priority Level
                            </label>
                            <select class="form-select form-select-lg <?= isset($errors['priority']) ? 'is-invalid' : '' ?>" 
                                    id="priority" 
                                    name="priority">
                                <option value="Low" <?= ($formData['priority'] === 'Low') ? 'selected' : '' ?>>Low - Can wait a few days</option>
                                <option value="Medium" <?= ($formData['priority'] === 'Medium') ? 'selected' : '' ?>>Medium - Normal urgency</option>
                                <option value="High" <?= ($formData['priority'] === 'High') ? 'selected' : '' ?>>High - Needs quick attention</option>
                                <option value="Critical" <?= ($formData['priority'] === 'Critical') ? 'selected' : '' ?>>Critical - Urgent safety issue</option>
                            </select>
                            <div class="invalid-feedback">
                                <?= h($errors['priority'] ?? 'Please choose a priority.') ?>
                            </div>
                        </div>
                    </div>

                    <!-- VIVA CONCEPT 9: File Attachment -->
                    <div class="mb-4">
                        <label for="attachment" class="form-label fw-bold">
                            <i class="bi bi-paperclip text-primary me-1"></i> Optional Attachment / Photo Proof
                        </label>
                        <div class="card p-3 border-2 border-dashed bg-light">
                            <input type="file" 
                                   class="form-control <?= isset($errors['attachment']) ? 'is-invalid' : '' ?>" 
                                   id="attachment" 
                                   name="attachment" 
                                   accept=".jpg,.jpeg,.png,.pdf,.docx,.doc">
                            <div class="form-text mt-2">
                                <i class="bi bi-info-circle me-1"></i> 
                                Allowed formats: <strong>JPG, PNG, PDF, DOCX</strong>. Maximum file size: <strong>2 MB</strong>.
                            </div>
                            <div class="invalid-feedback">
                                <?= h($errors['attachment'] ?? 'File error.') ?>
                            </div>
                        </div>
                    </div>

                    <!-- VIVA CONCEPT 6: Anonymous Submission Checkbox -->
                    <div class="card bg-light border-0 p-3 mb-4">
                        <div class="form-check form-switch fs-5">
                            <input class="form-check-input" 
                                   type="checkbox" 
                                   role="switch" 
                                   id="is_anonymous" 
                                   name="is_anonymous" 
                                   value="1" 
                                   <?= $formData['is_anonymous'] ? 'checked' : '' ?>>
                            <label class="form-check-label fw-bold text-dark ms-2" for="is_anonymous">
                                Submit Anonymously (Hide my name &amp; identity)
                            </label>
                        </div>
                        <small class="text-muted ms-5 mt-1 d-block">
                            <i class="bi bi-shield-check text-success me-1"></i>
                            Your name and roll number will not be disclosed to classmates or staff. Your description is encrypted with AES-256-CBC.
                        </small>
                    </div>

                    <!-- Submit Button -->
                    <div class="d-grid gap-2 d-md-flex justify-content-md-end mt-4">
                        <a href="<?= BASE_URL ?>/student/dashboard.php" class="btn btn-outline-secondary btn-lg px-4 me-md-2">
                            Cancel
                        </a>
                        <button type="submit" class="btn btn-primary btn-lg px-5 fw-bold shadow-sm" id="submitBtn">
                            <i class="bi bi-send-fill me-2"></i> Submit Complaint
                        </button>
                    </div>

                </form>

            </div>
        </div>
    </div>
</div>

<!-- ═══ VIVA CONCEPT 7: Client-side Form Validation & Security Scripts ═══════ -->
<script>
document.addEventListener('DOMContentLoaded', function () {
    const form        = document.getElementById('grievanceForm');
    const categorySel = document.getElementById('category_id');
    const descText    = document.getElementById('description');
    const charCount   = document.getElementById('charCount');
    const bullyingBox = document.getElementById('bullyingNotice');
    const fileInput   = document.getElementById('attachment');

    // Update live character counter
    function updateCharCount() {
        const count = descText.value.length;
        charCount.textContent = count + ' chars';
        if (count < 15) {
            charCount.className = 'text-danger fw-bold';
        } else {
            charCount.className = 'text-success';
        }
    }
    descText.addEventListener('input', updateCharCount);
    updateCharCount();

    // Check Bullying/Ragging selection to alert student about automatic encryption
    categorySel.addEventListener('change', function () {
        const selectedOpt = categorySel.options[categorySel.selectedIndex];
        const catName = selectedOpt.getAttribute('data-name') || '';
        if (catName.toLowerCase().includes('bullying') || catName.toLowerCase().includes('ragging')) {
            bullyingBox.classList.remove('d-none');
        } else {
            bullyingBox.classList.add('d-none');
        }
    });

    // File validation: Size <= 2MB and extension check
    fileInput.addEventListener('change', function () {
        const file = this.files[0];
        if (file) {
            const maxBytes = 2 * 1024 * 1024; // 2MB
            const allowedExts = ['jpg', 'jpeg', 'png', 'pdf', 'docx', 'doc'];
            const fileExt = file.name.split('.').pop().toLowerCase();

            if (file.size > maxBytes) {
                alert('File is too large! Maximum allowed size is 2 MB.');
                this.value = '';
                return;
            }
            if (!allowedExts.includes(fileExt)) {
                alert('Invalid file format. Allowed: JPG, PNG, PDF, DOCX.');
                this.value = '';
                return;
            }
        }
    });

    // Client-side HTML5 Bootstrap validation check on submission
    form.addEventListener('submit', function (event) {
        let valid = true;

        if (descText.value.trim().length < 15) {
            descText.classList.add('is-invalid');
            valid = false;
        } else {
            descText.classList.remove('is-invalid');
        }

        if (!form.checkValidity() || !valid) {
            event.preventDefault();
            event.stopPropagation();
            form.classList.add('was-validated');
        }
    }, false);
});
</script>

<?php
include __DIR__ . '/../includes/footer.php';
?>
