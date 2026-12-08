<?php
/**
 * teacher/homework.php
 * Homework, Notes, and Announcements CRUD management for Teachers.
 *
 * VIVA CONCEPTS IMPLEMENTED:
 *  1 – PHP Includes: header.php, footer.php, auth.php, functions.php
 *  2 – Database / PDO: Prepared statements for all SELECT, INSERT, UPDATE, Soft Delete
 *  3 – Session: $_SESSION['user_id'] identifies the authoring teacher
 *  5 – HTTP Methods: GET for listing, searching, filtering; POST for Add, Edit, Delete
 *  7 – Validation & CSRF: verify_csrf(), csrf_token(), required field checks, h() escaping
 *  8 – Authorization: require_role(['teacher']), ownership verification before edit/delete
 *  9 – File Upload: handle_upload($_FILES['attachment'], 'homework') with MIME whitelist
 * 10 – Logging: log_activity() records all homework additions, edits, and deletions
 */

require_once __DIR__ . '/../includes/auth.php';

// VIVA CONCEPT 8 – Authorization: Restrict strictly to teacher role
require_role(['teacher']);

$pdo = db();
$teacherId = (int)$_SESSION['user_id'];

// ── Fetch Classes and Sections for form dropdowns ───────────────────────────
$classesStmt = $pdo->query("SELECT id, name FROM classes ORDER BY id ASC");
$classList = $classesStmt ? $classesStmt->fetchAll() : [];

$sectionsStmt = $pdo->query("SELECT id, name FROM sections ORDER BY name ASC");
$sectionList = $sectionsStmt ? $sectionsStmt->fetchAll() : [];

// ═══════════════════════════════════════════════════════════════════════════
// POST REQUESTS: Handle ADD, EDIT, and DELETE (VIVA CONCEPTS 5 & 7)
// ═══════════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf(); // VIVA CONCEPT 7 – CSRF verification on all POST actions

    $action = $_POST['action'] ?? '';

    // ── 1. ADD NEW HOMEWORK / NOTES / ANNOUNCEMENT ───────────────────────────
    if ($action === 'add') {
        $classId     = (int)($_POST['class_id'] ?? 0);
        $sectionId   = !empty($_POST['section_id']) ? (int)$_POST['section_id'] : null;
        $subject     = trim($_POST['subject'] ?? '');
        $title       = trim($_POST['title'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $dueDate     = !empty($_POST['due_date']) ? $_POST['due_date'] : null;
        $type        = trim($_POST['type'] ?? 'Homework');

        $allowedTypes = ['Homework', 'Notes', 'Announcement'];
        if (!in_array($type, $allowedTypes, true)) {
            $type = 'Homework';
        }

        // Form Validation
        if ($classId <= 0 || empty($subject) || empty($title)) {
            flash('danger', 'Please select Class, and provide Subject and Title.');
            redirect(BASE_URL . '/teacher/homework.php?action=add');
        }

        // VIVA CONCEPT 9 – File Upload via handle_upload()
        $uploadedAttachment = null;
        if (!empty($_FILES['attachment']['name'])) {
            $uploadResult = handle_upload($_FILES['attachment'], 'homework');
            if ($uploadResult['success']) {
                $uploadedAttachment = $uploadResult;
                $uploadedAttachment['file_size'] = (int)$_FILES['attachment']['size'];
            } else {
                flash('danger', 'File upload failed: ' . $uploadResult['error']);
                redirect(BASE_URL . '/teacher/homework.php?action=add');
            }
        }

        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare(
                "INSERT INTO homework (teacher_id, class_id, section_id, subject, title, description, due_date, type, is_active)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)"
            );
            $stmt->execute([
                $teacherId, $classId, $sectionId, $subject, $title, $description, $dueDate, $type
            ]);
            $newHwId = (int)$pdo->lastInsertId();

            if ($uploadedAttachment) {
                $attachmentStmt = $pdo->prepare(
                    "INSERT INTO attachments
                        (homework_id, filename_stored, filename_original, mime_type,
                         file_size, subdir, uploaded_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?)"
                );
                $attachmentStmt->execute([
                    $newHwId,
                    $uploadedAttachment['filename'],
                    $uploadedAttachment['original'],
                    $uploadedAttachment['mime'],
                    $uploadedAttachment['file_size'],
                    $uploadedAttachment['subdir'],
                    $teacherId
                ]);
            }

            $notifSql = "SELECT id FROM users WHERE role = 'student' AND is_active = 1 AND class_id = ?";
            $notifParams = [$classId];
            if ($sectionId) {
                $notifSql .= " AND (section_id = ? OR section_id IS NULL)";
                $notifParams[] = $sectionId;
            }
            $notifStmt = $pdo->prepare($notifSql);
            $notifStmt->execute($notifParams);
            foreach ($notifStmt->fetchAll() as $studentRow) {
                send_notification(
                    (int)$studentRow['id'],
                    "New {$type}: {$title}",
                    "Teacher posted new {$type} for {$subject}. Due: " . ($dueDate ?? 'N/A'),
                    BASE_URL . '/student/homework.php'
                );
            }

            $pdo->commit();
            log_activity('HOMEWORK_ADD', "Created {$type} '{$title}' for Class ID {$classId}", $teacherId);

            flash('success', "{$type} '{$title}' was successfully posted!");
            redirect(BASE_URL . '/teacher/homework.php');
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($uploadedAttachment) {
                $uploadedPath = UPLOAD_DIR . 'homework/' . $uploadedAttachment['filename'];
                if (is_file($uploadedPath) && !unlink($uploadedPath)) {
                    error_log('Could not remove unregistered homework upload: ' . $uploadedPath);
                }
            }
            error_log('Insert homework failed: ' . $e->getMessage());
            flash('danger', 'Database error saving homework. Please try again.');
            redirect(BASE_URL . '/teacher/homework.php?action=add');
        }
    }

    // ── 2. EDIT EXISTING HOMEWORK ───────────────────────────────────────────
    if ($action === 'edit') {
        $hwId        = (int)($_POST['id'] ?? 0);
        $classId     = (int)($_POST['class_id'] ?? 0);
        $sectionId   = !empty($_POST['section_id']) ? (int)$_POST['section_id'] : null;
        $subject     = trim($_POST['subject'] ?? '');
        $title       = trim($_POST['title'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $dueDate     = !empty($_POST['due_date']) ? $_POST['due_date'] : null;
        $type        = trim($_POST['type'] ?? 'Homework');

        // VIVA CONCEPT 8 – Authorization: Verify ownership
        $checkStmt = $pdo->prepare(
            "SELECT id FROM homework WHERE id = ? AND teacher_id = ? AND is_active = 1"
        );
        $checkStmt->execute([$hwId, $teacherId]);
        $existing = $checkStmt->fetch();

        if (!$existing) {
            flash('danger', 'Homework item not found or you do not have permission to edit it.');
            redirect(BASE_URL . '/teacher/homework.php');
        }

        $attachmentStmt = $pdo->prepare(
            "SELECT * FROM attachments WHERE homework_id = ? ORDER BY id DESC LIMIT 1"
        );
        $attachmentStmt->execute([$hwId]);
        $existingAttachment = $attachmentStmt->fetch();

        // VIVA CONCEPT 9 – Optional new file upload replacement
        $uploadedAttachment = null;
        if (!empty($_FILES['attachment']['name'])) {
            $uploadResult = handle_upload($_FILES['attachment'], 'homework');
            if ($uploadResult['success']) {
                $uploadedAttachment = $uploadResult;
                $uploadedAttachment['file_size'] = (int)$_FILES['attachment']['size'];
            } else {
                flash('danger', 'File upload failed: ' . $uploadResult['error']);
                redirect(BASE_URL . '/teacher/homework.php?edit=' . $hwId);
            }
        }

        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare(
                "UPDATE homework 
                 SET class_id = ?, section_id = ?, subject = ?, title = ?, description = ?, 
                     due_date = ?, type = ?, updated_at = NOW()
                 WHERE id = ? AND teacher_id = ?"
            );
            $stmt->execute([
                $classId, $sectionId, $subject, $title, $description, $dueDate, $type,
                $hwId, $teacherId
            ]);

            if ($uploadedAttachment) {
                if ($existingAttachment) {
                    $attachmentStmt = $pdo->prepare(
                        "UPDATE attachments
                         SET filename_stored = ?, filename_original = ?, mime_type = ?,
                             file_size = ?, subdir = ?, uploaded_by = ?, created_at = NOW()
                         WHERE id = ? AND homework_id = ?"
                    );
                    $attachmentStmt->execute([
                        $uploadedAttachment['filename'],
                        $uploadedAttachment['original'],
                        $uploadedAttachment['mime'],
                        $uploadedAttachment['file_size'],
                        $uploadedAttachment['subdir'],
                        $teacherId,
                        $existingAttachment['id'],
                        $hwId
                    ]);
                } else {
                    $attachmentStmt = $pdo->prepare(
                        "INSERT INTO attachments
                            (homework_id, filename_stored, filename_original, mime_type,
                             file_size, subdir, uploaded_by)
                         VALUES (?, ?, ?, ?, ?, ?, ?)"
                    );
                    $attachmentStmt->execute([
                        $hwId,
                        $uploadedAttachment['filename'],
                        $uploadedAttachment['original'],
                        $uploadedAttachment['mime'],
                        $uploadedAttachment['file_size'],
                        $uploadedAttachment['subdir'],
                        $teacherId
                    ]);
                }
            }

            $pdo->commit();

            log_activity('HOMEWORK_EDIT', "Updated {$type} '{$title}' (ID: {$hwId})", $teacherId);

            if ($uploadedAttachment && $existingAttachment) {
                $oldSubdir = trim($existingAttachment['subdir'] ?? '', '/\\');
                $oldPath = UPLOAD_DIR
                    . ($oldSubdir !== '' ? $oldSubdir . DIRECTORY_SEPARATOR : '')
                    . $existingAttachment['filename_stored'];
                if (is_file($oldPath) && !unlink($oldPath)) {
                    error_log('Could not remove replaced homework attachment: ' . $oldPath);
                }
            }

            flash('success', "{$type} updated successfully!");
            redirect(BASE_URL . '/teacher/homework.php');
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($uploadedAttachment) {
                $uploadedPath = UPLOAD_DIR . 'homework/' . $uploadedAttachment['filename'];
                if (is_file($uploadedPath) && !unlink($uploadedPath)) {
                    error_log('Could not remove unregistered homework upload: ' . $uploadedPath);
                }
            }
            error_log('Update homework failed: ' . $e->getMessage());
            flash('danger', 'Database error updating homework. Please try again.');
            redirect(BASE_URL . '/teacher/homework.php?edit=' . $hwId);
        }
    }

    // ── 3. DELETE (SOFT DELETE is_active = 0) ────────────────────────────────
    if ($action === 'delete') {
        $hwId = (int)($_POST['id'] ?? 0);

        // VIVA CONCEPT 8 – Verify ownership before deleting
        $stmt = $pdo->prepare(
            "UPDATE homework 
             SET is_active = 0, updated_at = NOW() 
             WHERE id = ? AND teacher_id = ?"
        );
        $stmt->execute([$hwId, $teacherId]);

        if ($stmt->rowCount() > 0) {
            // VIVA CONCEPT 10 – Activity Logging
            log_activity('HOMEWORK_DELETE', "Soft deleted homework record ID: {$hwId}", $teacherId);
            flash('success', 'Homework item deleted successfully.');
        } else {
            flash('danger', 'Record could not be deleted or does not belong to you.');
        }

        redirect(BASE_URL . '/teacher/homework.php');
    }
}

// ═══════════════════════════════════════════════════════════════════════════
// GET REQUEST: Check if rendering Add Form, Edit Form, or Listing
// ═══════════════════════════════════════════════════════════════════════════
$actionView = $_GET['action'] ?? '';
$editId     = isset($_GET['edit']) ? (int)$_GET['edit'] : 0;

// ── Render ADD or EDIT Form ─────────────────────────────────────────────────
if ($actionView === 'add' || $editId > 0) {
    $isEdit = ($editId > 0);
    $itemData = [
        'id'          => 0,
        'class_id'    => $_SESSION['class_id'] ?? 0,
        'section_id'  => $_SESSION['section_id'] ?? 0,
        'subject'     => '',
        'title'       => '',
        'description' => '',
        'due_date'    => '',
        'type'        => 'Homework',
        'filename_stored' => '',
        'filename_original' => ''
    ];

    if ($isEdit) {
        $fetchStmt = $pdo->prepare(
            "SELECT h.*, a.id AS attachment_id, a.filename_stored,
                    a.filename_original, a.subdir
             FROM homework h
             LEFT JOIN attachments a ON a.homework_id = h.id
             WHERE h.id = ? AND h.teacher_id = ? AND h.is_active = 1
             ORDER BY a.id DESC LIMIT 1"
        );
        $fetchStmt->execute([$editId, $teacherId]);
        $fetched = $fetchStmt->fetch();
        if (!$fetched) {
            flash('danger', 'Homework item not found.');
            redirect(BASE_URL . '/teacher/homework.php');
        }
        $itemData = $fetched;
    }

    $pageTitle = $isEdit ? 'Edit Material' : 'Post New Homework / Notes';
    include __DIR__ . '/../includes/header.php';
    ?>

    <div class="row justify-content-center">
        <div class="col-lg-9">
            <div class="card shadow-sm border-0">
                <div class="card-header bg-primary text-white py-3 d-flex justify-content-between align-items-center">
                    <h5 class="card-title mb-0 fw-bold">
                        <i class="bi <?= $isEdit ? 'bi-pencil-square' : 'bi-plus-circle-fill' ?> me-2"></i>
                        <?= $isEdit ? 'Edit Homework / Notes / Announcement' : 'Post New Homework / Notes / Announcement' ?>
                    </h5>
                    <a href="<?= BASE_URL ?>/teacher/homework.php" class="btn btn-sm btn-light">
                        <i class="bi bi-x-lg me-1"></i>Back to List
                    </a>
                </div>
                <div class="card-body p-4">
                    <!-- VIVA CONCEPT 9: enctype="multipart/form-data" for file upload -->
                    <!-- VIVA CONCEPT 5 & 7: POST method with CSRF Token -->
                    <form method="POST" action="<?= BASE_URL ?>/teacher/homework.php" enctype="multipart/form-data">
                        <?= csrf_token() ?>
                        <input type="hidden" name="action" value="<?= $isEdit ? 'edit' : 'add' ?>">
                        <?php if ($isEdit): ?>
                            <input type="hidden" name="id" value="<?= (int)$itemData['id'] ?>">
                        <?php endif; ?>

                        <div class="row g-3 mb-3">
                            <!-- Type -->
                            <div class="col-md-4">
                                <label for="type" class="form-label fw-bold">Type <span class="text-danger">*</span></label>
                                <select name="type" id="type" class="form-select" required>
                                    <option value="Homework" <?= $itemData['type'] === 'Homework' ? 'selected' : '' ?>>Homework</option>
                                    <option value="Notes" <?= $itemData['type'] === 'Notes' ? 'selected' : '' ?>>Study Notes</option>
                                    <option value="Announcement" <?= $itemData['type'] === 'Announcement' ? 'selected' : '' ?>>Announcement</option>
                                </select>
                            </div>

                            <!-- Class -->
                            <div class="col-md-4">
                                <label for="class_id" class="form-label fw-bold">Class <span class="text-danger">*</span></label>
                                <select name="class_id" id="class_id" class="form-select" required>
                                    <option value="">-- Select Class --</option>
                                    <?php foreach ($classList as $cls): ?>
                                        <option value="<?= (int)$cls['id'] ?>" <?= (int)$itemData['class_id'] === (int)$cls['id'] ? 'selected' : '' ?>>
                                            <?= h($cls['name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <!-- Section -->
                            <div class="col-md-4">
                                <label for="section_id" class="form-label fw-bold">Section (Optional)</label>
                                <select name="section_id" id="section_id" class="form-select">
                                    <option value="">All Sections</option>
                                    <?php foreach ($sectionList as $sec): ?>
                                        <option value="<?= (int)$sec['id'] ?>" <?= (int)$itemData['section_id'] === (int)$sec['id'] ? 'selected' : '' ?>>
                                            Section <?= h($sec['name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="row g-3 mb-3">
                            <!-- Subject -->
                            <div class="col-md-6">
                                <label for="subject" class="form-label fw-bold">Subject <span class="text-danger">*</span></label>
                                <input type="text" name="subject" id="subject" class="form-control" 
                                       placeholder="e.g. Mathematics, Science, Marathi, English" 
                                       value="<?= h($itemData['subject']) ?>" required>
                            </div>

                            <!-- Due Date -->
                            <div class="col-md-6">
                                <label for="due_date" class="form-label fw-bold">Submission / Due Date</label>
                                <input type="date" name="due_date" id="due_date" class="form-control"
                                       value="<?= h($itemData['due_date'] ?? '') ?>">
                                <div class="form-text">Leave blank if this is general study notes or announcement.</div>
                            </div>
                        </div>

                        <!-- Title -->
                        <div class="mb-3">
                            <label for="title" class="form-label fw-bold">Title / Topic <span class="text-danger">*</span></label>
                            <input type="text" name="title" id="title" class="form-control" 
                                   placeholder="e.g. Chapter 4 Practice Problems, Formula Sheet, Science Fair Notice" 
                                   value="<?= h($itemData['title']) ?>" required>
                        </div>

                        <!-- Description / Instructions -->
                        <div class="mb-3">
                            <label for="description" class="form-label fw-bold">Detailed Instructions / Description</label>
                            <textarea name="description" id="description" rows="5" class="form-control" 
                                      placeholder="Write questions, page numbers, instructions, or notice details here..."><?= h($itemData['description'] ?? '') ?></textarea>
                        </div>

                        <!-- VIVA CONCEPT 9 – File Upload Field -->
                        <div class="mb-4">
                            <label for="attachment" class="form-label fw-bold">
                                <i class="bi bi-paperclip me-1"></i>Attach Document or Worksheet (PDF, DOCX, PNG, JPG - max 2MB)
                            </label>
                            <input type="file" name="attachment" id="attachment" class="form-control" 
                                   accept=".pdf,.docx,.doc,.jpg,.jpeg,.png">
                            <?php if (!empty($itemData['filename_stored'])): ?>
                                <div class="mt-2 text-success small">
                                    <i class="bi bi-check-circle-fill me-1"></i>Current attached file: 
                                    <a href="<?= BASE_URL ?>/download.php?file=<?= urlencode($itemData['filename_stored']) ?>&amp;type=homework" class="fw-bold">
                                        <?= h($itemData['filename_original']) ?>
                                    </a> 
                                    (Upload new file only if you wish to replace it).
                                </div>
                            <?php endif; ?>
                        </div>

                        <div class="d-flex justify-content-end gap-2">
                            <a href="<?= BASE_URL ?>/teacher/homework.php" class="btn btn-outline-secondary">Cancel</a>
                            <button type="submit" class="btn btn-primary px-4 fw-bold">
                                <i class="bi bi-cloud-arrow-up-fill me-1"></i>
                                <?= $isEdit ? 'Save Changes' : 'Post to Students & Parents' ?>
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <?php
    include __DIR__ . '/../includes/footer.php';
    exit;
}

// ═══════════════════════════════════════════════════════════════════════════
// HOMEWORK LISTING VIEW (VIVA CONCEPT 5: GET for filtering and searching)
// ═══════════════════════════════════════════════════════════════════════════
$filterType  = trim($_GET['type'] ?? '');
$filterClass = !empty($_GET['class_id']) ? (int)$_GET['class_id'] : 0;
$searchQuery = trim($_GET['search'] ?? '');

$sql = "SELECT h.*, c.name AS class_name, s.name AS section_name,
               a.filename_stored, a.filename_original
        FROM homework h
        LEFT JOIN classes c ON c.id = h.class_id
        LEFT JOIN sections s ON s.id = h.section_id
        LEFT JOIN attachments a ON a.homework_id = h.id
        WHERE h.teacher_id = ? AND h.is_active = 1";

$params = [$teacherId];

if (!empty($filterType)) {
    $sql .= " AND h.type = ?";
    $params[] = $filterType;
}

if ($filterClass > 0) {
    $sql .= " AND h.class_id = ?";
    $params[] = $filterClass;
}

if (!empty($searchQuery)) {
    $sql .= " AND (h.title LIKE ? OR h.subject LIKE ? OR h.description LIKE ?)";
    $term = '%' . $searchQuery . '%';
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
}

$sql .= " ORDER BY h.created_at DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$homeworkList = $stmt->fetchAll();

$pageTitle = 'Homework, Notes & Announcements';
include __DIR__ . '/../includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
    <div>
        <h2 class="fw-bold mb-1">
            <i class="bi bi-journal-plus text-primary me-2"></i>Homework, Notes &amp; Announcements
        </h2>
        <p class="text-muted mb-0">Publish daily study material and notices for students and parents.</p>
    </div>
    <a href="<?= BASE_URL ?>/teacher/homework.php?action=add" class="btn btn-primary fw-bold shadow-sm">
        <i class="bi bi-plus-lg me-1"></i>Post New Item
    </a>
</div>

<!-- ═══ FILTER & SEARCH FORM (VIVA CONCEPT 5 – GET Form) ════════════════════ -->
<div class="card mb-4 shadow-sm border-0">
    <div class="card-body p-3">
        <form method="GET" action="<?= BASE_URL ?>/teacher/homework.php" class="row g-2 align-items-center">
            <div class="col-md-4">
                <div class="input-group">
                    <span class="input-group-text"><i class="bi bi-search"></i></span>
                    <input type="text" name="search" class="form-control" 
                           placeholder="Search title, subject, notes..." 
                           value="<?= h($searchQuery) ?>">
                </div>
            </div>
            <div class="col-md-3">
                <select name="type" class="form-select" onchange="this.form.submit()">
                    <option value="">All Types</option>
                    <option value="Homework" <?= $filterType === 'Homework' ? 'selected' : '' ?>>Homework</option>
                    <option value="Notes" <?= $filterType === 'Notes' ? 'selected' : '' ?>>Study Notes</option>
                    <option value="Announcement" <?= $filterType === 'Announcement' ? 'selected' : '' ?>>Announcement</option>
                </select>
            </div>
            <div class="col-md-3">
                <select name="class_id" class="form-select" onchange="this.form.submit()">
                    <option value="">All Classes</option>
                    <?php foreach ($classList as $cls): ?>
                        <option value="<?= (int)$cls['id'] ?>" <?= $filterClass === (int)$cls['id'] ? 'selected' : '' ?>>
                            <?= h($cls['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2 d-flex gap-2">
                <button type="submit" class="btn btn-primary w-100">Filter</button>
                <?php if ($filterType || $filterClass || $searchQuery): ?>
                    <a href="<?= BASE_URL ?>/teacher/homework.php" class="btn btn-outline-secondary" title="Reset Filters">
                        <i class="bi bi-arrow-counterclockwise"></i>
                    </a>
                <?php endif; ?>
            </div>
        </form>
    </div>
</div>

<!-- ═══ DATA TABLE ═══════════════════════════════════════════════════════════ -->
<div class="card shadow-sm border-0">
    <div class="card-body p-0">
        <?php if (empty($homeworkList)): ?>
            <div class="text-center py-5 text-muted">
                <i class="bi bi-journal-x text-secondary" style="font-size:3.5rem;"></i>
                <h5 class="mt-3">No study material or homework posted yet</h5>
                <p class="text-muted">Use the "Post New Item" button above to publish homework for your students.</p>
                <a href="<?= BASE_URL ?>/teacher/homework.php?action=add" class="btn btn-primary btn-sm">
                    <i class="bi bi-plus-lg me-1"></i>Post First Item
                </a>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Type</th>
                            <th>Class &amp; Section</th>
                            <th>Subject &amp; Title</th>
                            <th>Due Date</th>
                            <th>Attachment</th>
                            <th>Posted On</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($homeworkList as $row): ?>
                            <?php 
                            $badgeClass = match($row['type']) {
                                'Notes' => 'bg-info text-dark',
                                'Announcement' => 'bg-warning text-dark',
                                default => 'bg-primary'
                            };
                            $filePath = $row['filename_stored'];
                            ?>
                            <tr>
                                <td>
                                    <span class="badge <?= $badgeClass ?>"><?= h($row['type']) ?></span>
                                </td>
                                <td>
                                    <strong><?= h($row['class_name'] ?? 'Class') ?></strong>
                                    <div class="small text-muted">
                                        <?= $row['section_name'] ? 'Section ' . h($row['section_name']) : 'All Sections' ?>
                                    </div>
                                </td>
                                <td>
                                    <div class="fw-bold text-primary"><?= h($row['title']) ?></div>
                                    <div class="small text-muted">
                                        <i class="bi bi-book me-1"></i><strong><?= h($row['subject']) ?></strong>
                                    </div>
                                    <?php if (!empty($row['description'])): ?>
                                        <div class="small text-secondary text-truncate" style="max-width: 280px;">
                                            <?= h($row['description']) ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (!empty($row['due_date'])): ?>
                                        <span class="badge bg-light text-dark border">
                                            <i class="bi bi-calendar2-check me-1"></i><?= h(date('d M Y', strtotime($row['due_date']))) ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="text-muted small">No deadline</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($filePath): ?>
                                        <a href="<?= BASE_URL ?>/download.php?file=<?= urlencode($filePath) ?>&amp;type=homework" 
                                           class="btn btn-sm btn-outline-success" 
                                           title="Download Attached Document">
                                            <i class="bi bi-file-earmark-arrow-down-fill me-1"></i>File
                                        </a>
                                    <?php else: ?>
                                        <span class="text-muted small">None</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <small class="text-muted"><?= h(date('d M Y', strtotime($row['created_at']))) ?></small>
                                </td>
                                <td class="text-end">
                                    <div class="d-inline-flex gap-1">
                                        <a href="<?= BASE_URL ?>/teacher/homework.php?edit=<?= (int)$row['id'] ?>" 
                                           class="btn btn-sm btn-outline-primary" title="Edit">
                                            <i class="bi bi-pencil"></i>
                                        </a>

                                        <!-- VIVA CONCEPT 5 & 7 – POST form for state deletion with CSRF token -->
                                        <form method="POST" action="<?= BASE_URL ?>/teacher/homework.php" 
                                              onsubmit="return confirm('Are you sure you want to delete this <?= h($row['type']) ?>?');" 
                                              class="d-inline">
                                            <?= csrf_token() ?>
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
