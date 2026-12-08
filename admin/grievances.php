<?php
/**
 * admin/grievances.php
 * Master Grievance Management for Shrinath Vidyalay Grievance & Communication System.
 * Accessible by: admin, principal
 *
 * VIVA CONCEPTS IMPLEMENTED:
 *  1  – Modular Includes (header.php, footer.php, auth.php, functions.php)
 *  2  – Database / PDO Prepared Statements (Parameterized SQL queries)
 *  3  – Session Management (Role and user ID resolution)
 *  5  – HTTP GET & Search Filtering (status, category, class, date range, keyword)
 *  6  – Cryptography / Encryption (AES-256 decrypt_field() for encrypted complaints)
 *  7  – Validation & CSRF Protection (csrf_token() & verify_csrf())
 *  8  – Role-Based Access Control (Admin and Principal privileges)
 *  10 – Security Audit Logging (log_activity() on view, status update, reassign)
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

// VIVA CONCEPT 8: RBAC Authorization
require_role(['admin', 'principal']);

$pdo = db();
$currentUserRole = $_SESSION['role'];
$currentUserId   = $_SESSION['user_id'];

// ═══════════════════════════════════════════════════════════════════════════
// POST ACTION 1: SINGLE GRIEVANCE UPDATE / REASSIGN / ESCALATE
// ═══════════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_single') {
    // VIVA CONCEPT 7: CSRF Token Verification
    verify_csrf();

    $grievanceId = filter_input(INPUT_POST, 'grievance_id', FILTER_VALIDATE_INT);
    $newStatus   = trim($_POST['status'] ?? '');
    $remarks     = trim($_POST['remarks'] ?? '');
    $assignTo    = filter_input(INPUT_POST, 'assigned_to', FILTER_VALIDATE_INT) ?: null;
    $escalate    = isset($_POST['escalate']) ? 1 : null;

    if (!$grievanceId) {
        flash('danger', 'Invalid grievance ID provided.');
        redirect(BASE_URL . '/admin/grievances.php');
    }

    // Verify grievance exists
    $stmtG = $pdo->prepare("SELECT * FROM grievances WHERE id = ?");
    $stmtG->execute([$grievanceId]);
    $grv = $stmtG->fetch();

    if (!$grv) {
        flash('danger', 'Grievance not found.');
        redirect(BASE_URL . '/admin/grievances.php');
    }

    // Role-based status transition checks:
    // Allowed statuses in enum: 'Submitted', 'Under Review', 'In Progress', 'Resolved', 'Closed', 'Rejected'
    $validStatuses = ['Submitted', 'Under Review', 'In Progress', 'Resolved', 'Closed', 'Rejected'];
    if (!in_array($newStatus, $validStatuses, true)) {
        $newStatus = $grv['status']; // Keep current status if invalid
    }

    // Principal restrictions vs Admin:
    // Both can escalate, resolve, close, reject, or mark in progress.
    $isEscalated = ($escalate !== null) ? $escalate : $grv['escalated'];
    if ($escalate === 1) {
        $isEscalated = 1;
        if (empty($remarks)) {
            $remarks = 'Grievance manually marked as escalated by ' . ucfirst($currentUserRole) . '.';
        }
    }

    // Update grievance record
    $updSql = "UPDATE grievances 
               SET status = ?, assigned_to = ?, escalated = ?, updated_at = NOW() 
               WHERE id = ?";
    $stmtUpd = $pdo->prepare($updSql);
    $stmtUpd->execute([$newStatus, $assignTo, $isEscalated, $grievanceId]);

    // Insert into grievance_updates timeline
    $stmtHistory = $pdo->prepare("
        INSERT INTO grievance_updates (grievance_id, updated_by, status, remarks, created_at)
        VALUES (?, ?, ?, ?, NOW())
    ");
    $stmtHistory->execute([
        $grievanceId,
        $currentUserId,
        $newStatus,
        $remarks ?: 'Status updated to ' . $newStatus
    ]);

    // Send in-app notification to the student/parent who filed it
    send_notification(
        $grv['user_id'],
        'Complaint Update: ' . $grv['ticket_id'],
        'Your complaint status has been updated to "' . $newStatus . '". Remarks: ' . ($remarks ?: 'None'),
        BASE_URL . '/student/my_grievances.php'
    );

    // If reassigned to a teacher/principal, notify the assignee
    if ($assignTo && $assignTo != $grv['assigned_to']) {
        send_notification(
            $assignTo,
            'Grievance Reassigned: ' . $grv['ticket_id'],
            'You have been assigned to handle grievance ' . $grv['ticket_id'] . '.',
            BASE_URL . '/admin/grievances.php?view_id=' . $grievanceId
        );
    }

    // VIVA CONCEPT 10: Activity Logging
    log_activity(
        'GRIEVANCE_UPDATE',
        "Grievance {$grv['ticket_id']} updated to status: {$newStatus}" . ($isEscalated ? ' (Escalated)' : '')
    );

    flash('success', "Ticket {$grv['ticket_id']} updated successfully!");
    redirect(BASE_URL . '/admin/grievances.php?view_id=' . $grievanceId);
}

// ═══════════════════════════════════════════════════════════════════════════
// POST ACTION 2: BULK STATUS UPDATE
// ═══════════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'bulk_update') {
    // VIVA CONCEPT 7: CSRF Token Verification
    verify_csrf();

    $selectedIds = $_POST['selected_ids'] ?? [];
    $bulkStatus  = trim($_POST['bulk_status'] ?? '');
    $bulkRemarks = trim($_POST['bulk_remarks'] ?? 'Bulk status update by administration.');

    $validStatuses = ['Under Review', 'In Progress', 'Resolved', 'Closed', 'Rejected'];

    if (empty($selectedIds) || !is_array($selectedIds)) {
        flash('warning', 'No grievances were selected for bulk action.');
        redirect(BASE_URL . '/admin/grievances.php');
    }

    if (!in_array($bulkStatus, $validStatuses, true)) {
        flash('danger', 'Invalid target status chosen for bulk action.');
        redirect(BASE_URL . '/admin/grievances.php');
    }

    $updatedCount = 0;
    foreach ($selectedIds as $rawId) {
        $gid = (int)$rawId;
        if ($gid <= 0) continue;

        // Fetch ticket detail
        $s = $pdo->prepare("SELECT ticket_id, user_id FROM grievances WHERE id = ?");
        $s->execute([$gid]);
        $row = $s->fetch();
        if (!$row) continue;

        // Update status
        $up = $pdo->prepare("UPDATE grievances SET status = ?, updated_at = NOW() WHERE id = ?");
        $up->execute([$bulkStatus, $gid]);

        // Insert history record
        $ins = $pdo->prepare("
            INSERT INTO grievance_updates (grievance_id, updated_by, status, remarks, created_at)
            VALUES (?, ?, ?, ?, NOW())
        ");
        $ins->execute([$gid, $currentUserId, $bulkStatus, $bulkRemarks]);

        // Notify complainant
        send_notification(
            $row['user_id'],
            'Grievance Updated: ' . $row['ticket_id'],
            'Your grievance status has been changed to "' . $bulkStatus . '".',
            BASE_URL . '/student/my_grievances.php'
        );

        $updatedCount++;
    }

    // VIVA CONCEPT 10: Activity Log
    log_activity('BULK_GRIEVANCE_UPDATE', "Bulk updated {$updatedCount} grievances to status: {$bulkStatus}");

    flash('success', "Successfully updated {$updatedCount} grievance(s) to '{$bulkStatus}'.");
    redirect(BASE_URL . '/admin/grievances.php');
}

// ═══════════════════════════════════════════════════════════════════════════
// DETAIL VIEW HANDLER: ?view_id=X
// ═══════════════════════════════════════════════════════════════════════════
$viewId = filter_input(INPUT_GET, 'view_id', FILTER_VALIDATE_INT);
$singleGrievance = null;
$grievanceUpdates = [];
$grievanceAttachments = [];

if ($viewId) {
    // VIVA CONCEPT 2: PDO Prepared Statement with multiple joins
    $stmtView = $pdo->prepare("
        SELECT g.*, 
               u.name AS student_name, u.email AS student_email, u.mobile AS student_mobile, u.roll_number,
               sub.name AS submitted_by_name, sub.role AS submitted_by_role,
               c.name AS class_name,
               s.name AS section_name,
               cat.name AS category_name,
               t.name AS assignee_name, t.id AS assignee_id, t.role AS assignee_role
        FROM grievances g
        JOIN users u ON u.id = g.user_id
        LEFT JOIN users sub ON sub.id = g.submitted_by
        JOIN categories cat ON cat.id = g.category_id
        LEFT JOIN classes c ON c.id = g.class_id
        LEFT JOIN sections s ON s.id = g.section_id
        LEFT JOIN users t ON t.id = g.assigned_to
        WHERE g.id = ?
    ");
    $stmtView->execute([$viewId]);
    $singleGrievance = $stmtView->fetch();

    if ($singleGrievance) {
        // VIVA CONCEPT 6: Encryption / Decryption
        // If description_encrypted is 1, decrypt using decrypt_field()
        if ((int)$singleGrievance['description_encrypted'] === 1) {
            $singleGrievance['display_description'] = decrypt_field($singleGrievance['description']);
            $singleGrievance['is_decrypted'] = true;
        } else {
            $singleGrievance['display_description'] = $singleGrievance['description'];
            $singleGrievance['is_decrypted'] = false;
        }

        // Fetch updates history
        $stmtHistory = $pdo->prepare("
            SELECT gu.*, u.name AS updater_name, u.role AS updater_role
            FROM grievance_updates gu
            LEFT JOIN users u ON u.id = gu.updated_by
            WHERE gu.grievance_id = ?
            ORDER BY gu.created_at ASC
        ");
        $stmtHistory->execute([$viewId]);
        $grievanceUpdates = $stmtHistory->fetchAll();

        // Fetch attachments
        $stmtAtt = $pdo->prepare("
            SELECT * FROM attachments 
            WHERE grievance_id = ?
            ORDER BY created_at ASC
        ");
        $stmtAtt->execute([$viewId]);
        $grievanceAttachments = $stmtAtt->fetchAll();
    }
}

// ═══════════════════════════════════════════════════════════════════════════
// VIVA CONCEPT 5: HTTP GET SEARCH & FILTER CRITERIA
// ═══════════════════════════════════════════════════════════════════════════
$filterStatus     = trim($_GET['status'] ?? '');
$filterClassId    = filter_input(INPUT_GET, 'class_id', FILTER_VALIDATE_INT) ?: null;
$filterCategoryId = filter_input(INPUT_GET, 'category_id', FILTER_VALIDATE_INT) ?: null;
$filterDateFrom   = trim($_GET['date_from'] ?? '');
$filterDateTo     = trim($_GET['date_to'] ?? '');
$filterSearch     = trim($_GET['search'] ?? '');

// Build dynamic WHERE clause using prepared statements
$whereClauses = [];
$params       = [];

if ($filterStatus !== '') {
    $whereClauses[] = "g.status = ?";
    $params[] = $filterStatus;
}
if ($filterClassId) {
    $whereClauses[] = "g.class_id = ?";
    $params[] = $filterClassId;
}
if ($filterCategoryId) {
    $whereClauses[] = "g.category_id = ?";
    $params[] = $filterCategoryId;
}
if ($filterDateFrom !== '') {
    $whereClauses[] = "DATE(g.created_at) >= ?";
    $params[] = $filterDateFrom;
}
if ($filterDateTo !== '') {
    $whereClauses[] = "DATE(g.created_at) <= ?";
    $params[] = $filterDateTo;
}
if ($filterSearch !== '') {
    $whereClauses[] = "(g.ticket_id LIKE ? OR g.title LIKE ? OR u.name LIKE ? OR u.roll_number LIKE ?)";
    $term = "%{$filterSearch}%";
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
}

$whereSql = !empty($whereClauses) ? 'WHERE ' . implode(' AND ', $whereClauses) : '';

// Fetch all grievances for listing
$queryGrievances = "
    SELECT g.id, g.ticket_id, g.title, g.priority, g.status, g.escalated, g.is_anonymous, g.created_at,
           u.name AS student_name, u.roll_number,
           c.name AS class_name,
           s.name AS section_name,
           cat.name AS category_name,
           t.name AS assignee_name
    FROM grievances g
    JOIN users u ON u.id = g.user_id
    JOIN categories cat ON cat.id = g.category_id
    LEFT JOIN classes c ON c.id = g.class_id
    LEFT JOIN sections s ON s.id = g.section_id
    LEFT JOIN users t ON t.id = g.assigned_to
    {$whereSql}
    ORDER BY g.created_at DESC
";
$stmtList = $pdo->prepare($queryGrievances);
$stmtList->execute($params);
$grievancesList = $stmtList->fetchAll();

// Fetch filter options (classes, categories, staff list for assignment)
$classesList = $pdo->query("SELECT id, name FROM classes ORDER BY name ASC")->fetchAll();
$categoriesList = $pdo->query("SELECT id, name FROM categories ORDER BY name ASC")->fetchAll();
$staffList = $pdo->query("
    SELECT id, name, role FROM users 
    WHERE role IN ('teacher', 'principal', 'admin') AND is_active = 1 
    ORDER BY role ASC, name ASC
")->fetchAll();

$pageTitle = 'Manage Grievances';
require_once __DIR__ . '/../includes/header.php';
?>

<?php if ($viewId && $singleGrievance): ?>
    <!-- ═══════════════════════════════════════════════════════════════════ -->
    <!-- DETAILED VIEW OF SINGLE GRIEVANCE -->
    <!-- ═══════════════════════════════════════════════════════════════════ -->
    <div class="mb-4">
        <a href="<?= BASE_URL ?>/admin/grievances.php" class="btn btn-outline-secondary mb-3">
            <i class="bi bi-arrow-left me-1"></i> Back to All Grievances
        </a>

        <div class="card shadow-sm border-0">
            <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div>
                    <span class="fs-4 fw-bold me-2"><?= h($singleGrievance['ticket_id']) ?></span>
                    <?= status_badge($singleGrievance['status']) ?>
                    <?= priority_badge($singleGrievance['priority']) ?>
                    <?php if ((int)$singleGrievance['escalated'] === 1): ?>
                        <span class="badge bg-danger ms-1"><i class="bi bi-fire"></i> Escalated to Principal</span>
                    <?php endif; ?>
                </div>
                <div class="text-muted small">
                    <i class="bi bi-calendar3 me-1"></i> Filed on <?= date('d M Y, h:i A', strtotime($singleGrievance['created_at'])) ?>
                </div>
            </div>

            <div class="card-body">
                <div class="row g-4">
                    <!-- Left: Grievance Content & Timeline -->
                    <div class="col-lg-8">
                        <div class="mb-4">
                            <h4 class="fw-bold mb-3"><?= h($singleGrievance['title']) ?></h4>
                            <div class="p-3 bg-light rounded-3 mb-3">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <span class="text-muted small fw-bold text-uppercase">Grievance Description</span>
                                    <?php if ($singleGrievance['is_decrypted']): ?>
                                        <span class="badge bg-dark" title="AES-256-CBC Decrypted"><i class="bi bi-lock-fill"></i> Decrypted via AES-256</span>
                                    <?php endif; ?>
                                </div>
                                <p class="mb-0" style="white-space: pre-wrap;"><?= nl2br(h($singleGrievance['display_description'])) ?></p>
                            </div>

                            <?php if (!empty($singleGrievance['incident_date'])): ?>
                                <div class="mb-3 text-muted">
                                    <i class="bi bi-calendar-event me-1"></i>
                                    <strong>Incident Date:</strong> <?= date('d M Y', strtotime($singleGrievance['incident_date'])) ?>
                                </div>
                            <?php endif; ?>
                        </div>

                        <!-- Attachments Section (VIVA CONCEPT 9) -->
                        <div class="mb-4">
                            <h5 class="fw-bold mb-3"><i class="bi bi-paperclip me-1"></i> Attachments</h5>
                            <?php if (empty($grievanceAttachments)): ?>
                                <p class="text-muted small">No attachments uploaded for this grievance.</p>
                            <?php else: ?>
                                <div class="list-group">
                                    <?php foreach ($grievanceAttachments as $att): ?>
                                        <?php 
                                        $fileSubdir = !empty($att['subdir']) ? trim($att['subdir'], '/') . '/' : '';
                                        $fileUrl = BASE_URL . '/uploads/' . $fileSubdir . $att['filename_stored'];
                                        ?>
                                        <a href="<?= $fileUrl ?>" target="_blank" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center">
                                            <div>
                                                <i class="bi bi-file-earmark-arrow-down-fill text-primary me-2"></i>
                                                <strong><?= h($att['filename_original']) ?></strong>
                                                <span class="text-muted small ms-2">(<?= round($att['file_size'] / 1024, 1) ?> KB)</span>
                                            </div>
                                            <span class="btn btn-sm btn-outline-primary"><i class="bi bi-download"></i> View / Download</span>
                                        </a>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>

                        <!-- Timeline / Grievance Updates -->
                        <div>
                            <h5 class="fw-bold mb-3"><i class="bi bi-clock-history me-1"></i> Action Timeline & Remarks</h5>
                            <?php if (empty($grievanceUpdates)): ?>
                                <p class="text-muted small">No updates recorded yet.</p>
                            <?php else: ?>
                                <div class="timeline ps-3">
                                    <?php foreach ($grievanceUpdates as $upd): ?>
                                        <div class="timeline-item pb-3 mb-3 border-start ps-3 border-2 border-primary position-relative">
                                            <div class="d-flex justify-content-between">
                                                <strong><?= status_badge($upd['status']) ?></strong>
                                                <small class="text-muted"><?= date('d M Y, h:i A', strtotime($upd['created_at'])) ?></small>
                                            </div>
                                            <p class="mb-1 mt-1 text-dark"><?= nl2br(h($upd['remarks'])) ?></p>
                                            <small class="text-muted">
                                                By: <?= h($upd['updater_name'] ?? 'System/Automated Escalation') ?>
                                                <?php if (!empty($upd['updater_role'])): ?>
                                                    (<?= h(ucfirst($upd['updater_role'])) ?>)
                                                <?php endif; ?>
                                            </small>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Right: Complainant Metadata & Action Control Form -->
                    <div class="col-lg-4">
                        <!-- Complainant Info Card -->
                        <div class="card bg-light border-0 mb-4 p-3 rounded-3">
                            <h6 class="fw-bold mb-3 text-secondary text-uppercase small">Complainant Details</h6>
                            <?php if ((int)$singleGrievance['is_anonymous'] === 1): ?>
                                <div class="alert alert-dark py-2 mb-2">
                                    <i class="bi bi-incognito me-1"></i> <strong>Anonymous Grievance</strong>
                                </div>
                                <p class="text-muted small mb-0">Student chose to keep personal identity confidential from public displays.</p>
                            <?php else: ?>
                                <p class="mb-1"><strong>Name:</strong> <?= h($singleGrievance['student_name']) ?></p>
                                <?php if (!empty($singleGrievance['roll_number'])): ?>
                                    <p class="mb-1"><strong>Roll No:</strong> <?= h($singleGrievance['roll_number']) ?></p>
                                <?php endif; ?>
                                <p class="mb-1"><strong>Class:</strong> <?= h($singleGrievance['class_name'] ?? 'N/A') ?> <?= h($singleGrievance['section_name'] ?? '') ?></p>
                                <p class="mb-1"><strong>Email:</strong> <?= h($singleGrievance['student_email'] ?? 'N/A') ?></p>
                                <p class="mb-1"><strong>Mobile:</strong> <?= h($singleGrievance['student_mobile'] ?? 'N/A') ?></p>
                                <?php if (!empty($singleGrievance['submitted_by_name']) && $singleGrievance['submitted_by'] != $singleGrievance['user_id']): ?>
                                    <hr class="my-2">
                                    <small class="text-muted d-block">
                                        Submitted by Parent: <strong><?= h($singleGrievance['submitted_by_name']) ?></strong>
                                    </small>
                                <?php endif; ?>
                            <?php endif; ?>

                            <hr class="my-3">
                            <p class="mb-1"><strong>Category:</strong> <?= h($singleGrievance['category_name']) ?></p>
                            <p class="mb-0"><strong>Assigned To:</strong> <?= h($singleGrievance['assignee_name'] ?? 'Unassigned') ?></p>
                        </div>

                        <!-- Status Update & Assignment Form (VIVA CONCEPT 7) -->
                        <div class="card border border-primary-subtle shadow-sm p-3 rounded-3">
                            <h6 class="fw-bold mb-3 text-primary">
                                <i class="bi bi-pencil-square me-1"></i> Manage Ticket
                            </h6>
                            <form method="POST" action="<?= BASE_URL ?>/admin/grievances.php">
                                <?= csrf_token() ?>
                                <input type="hidden" name="action" value="update_single">
                                <input type="hidden" name="grievance_id" value="<?= (int)$singleGrievance['id'] ?>">

                                <!-- Status Dropdown -->
                                <div class="mb-3">
                                    <label class="form-label fw-semibold small">Update Status</label>
                                    <select name="status" class="form-select" required>
                                        <?php 
                                        $statuses = ['Submitted', 'Under Review', 'In Progress', 'Resolved', 'Closed', 'Rejected'];
                                        foreach ($statuses as $st): 
                                        ?>
                                            <option value="<?= $st ?>" <?= $singleGrievance['status'] === $st ? 'selected' : '' ?>>
                                                <?= $st ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <!-- Assignee Dropdown -->
                                <div class="mb-3">
                                    <label class="form-label fw-semibold small">Assign / Reassign To</label>
                                    <select name="assigned_to" class="form-select">
                                        <option value="">-- Unassigned --</option>
                                        <?php foreach ($staffList as $stf): ?>
                                            <option value="<?= (int)$stf['id'] ?>" <?= ((int)$singleGrievance['assigned_to'] === (int)$stf['id']) ? 'selected' : '' ?>>
                                                <?= h($stf['name']) ?> (<?= h(ucfirst($stf['role'])) ?>)
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <!-- Escalation Checkbox (Principal/Admin) -->
                                <div class="form-check mb-3">
                                    <input class="form-check-input" type="checkbox" name="escalate" value="1" id="chkEscalate" <?= (int)$singleGrievance['escalated'] === 1 ? 'checked' : '' ?>>
                                    <label class="form-check-label text-danger fw-bold small" for="chkEscalate">
                                        <i class="bi bi-exclamation-octagon-fill"></i> Flag as Escalated (Principal Priority)
                                    </label>
                                </div>

                                <!-- Remarks -->
                                <div class="mb-3">
                                    <label class="form-label fw-semibold small">Resolution Remarks / Notes</label>
                                    <textarea name="remarks" class="form-control" rows="3" placeholder="Provide reason, actions taken, or investigation findings..." required></textarea>
                                </div>

                                <button type="submit" class="btn btn-primary w-100 py-2 fw-bold">
                                    <i class="bi bi-check-lg me-1"></i> Save Changes
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
<?php endif; ?>

<!-- ═══════════════════════════════════════════════════════════════════ -->
<!-- MASTER LIST OF ALL GRIEVANCES -->
<!-- ═══════════════════════════════════════════════════════════════════ -->
<div class="row align-items-center mb-3">
    <div class="col-md-7">
        <h3 class="fw-bold mb-0">
            <i class="bi bi-clipboard2-check text-primary me-2"></i>Grievance Directory
        </h3>
        <p class="text-muted small mb-0">Review, filter, bulk update and resolve student complaints.</p>
    </div>
    <div class="col-md-5 text-md-end mt-2 mt-md-0">
        <span class="badge bg-primary fs-6"><?= count($grievancesList) ?> Records Found</span>
    </div>
</div>

<!-- ═══ VIVA CONCEPT 5: FILTER BAR (GET METHOD) ═══════════════════════════ -->
<div class="card mb-4 shadow-sm border-0">
    <div class="card-body bg-light rounded-3">
        <form method="GET" action="<?= BASE_URL ?>/admin/grievances.php" class="row g-2 align-items-end">
            <!-- Search Keyword -->
            <div class="col-md-3 col-sm-6">
                <label class="form-label small fw-semibold text-muted">Search Ticket / Student</label>
                <input type="text" name="search" class="form-control" placeholder="Ticket ID, name, roll..." value="<?= h($filterSearch) ?>">
            </div>

            <!-- Status Filter -->
            <div class="col-md-2 col-sm-6">
                <label class="form-label small fw-semibold text-muted">Status</label>
                <select name="status" class="form-select">
                    <option value="">All Statuses</option>
                    <?php 
                    $statList = ['Submitted', 'Under Review', 'In Progress', 'Resolved', 'Closed', 'Rejected'];
                    foreach ($statList as $s): 
                    ?>
                        <option value="<?= $s ?>" <?= $filterStatus === $s ? 'selected' : '' ?>><?= $s ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <!-- Category Filter -->
            <div class="col-md-2 col-sm-6">
                <label class="form-label small fw-semibold text-muted">Category</label>
                <select name="category_id" class="form-select">
                    <option value="">All Categories</option>
                    <?php foreach ($categoriesList as $cat): ?>
                        <option value="<?= (int)$cat['id'] ?>" <?= $filterCategoryId === (int)$cat['id'] ? 'selected' : '' ?>>
                            <?= h($cat['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <!-- Class Filter -->
            <div class="col-md-2 col-sm-6">
                <label class="form-label small fw-semibold text-muted">Class</label>
                <select name="class_id" class="form-select">
                    <option value="">All Classes</option>
                    <?php foreach ($classesList as $cls): ?>
                        <option value="<?= (int)$cls['id'] ?>" <?= $filterClassId === (int)$cls['id'] ? 'selected' : '' ?>>
                            <?= h($cls['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <!-- Date Range From -->
            <div class="col-md-1 col-sm-6">
                <label class="form-label small fw-semibold text-muted">From Date</label>
                <input type="date" name="date_from" class="form-control" value="<?= h($filterDateFrom) ?>">
            </div>

            <!-- Date Range To -->
            <div class="col-md-1 col-sm-6">
                <label class="form-label small fw-semibold text-muted">To Date</label>
                <input type="date" name="date_to" class="form-control" value="<?= h($filterDateTo) ?>">
            </div>

            <!-- Buttons -->
            <div class="col-md-1 col-sm-12 d-flex gap-1">
                <button type="submit" class="btn btn-primary w-100" title="Apply Filter">
                    <i class="bi bi-funnel-fill"></i>
                </button>
                <a href="<?= BASE_URL ?>/admin/grievances.php" class="btn btn-outline-secondary" title="Reset Filters">
                    <i class="bi bi-arrow-counterclockwise"></i>
                </a>
            </div>
        </form>
    </div>
</div>

<!-- ═══ BULK STATUS UPDATE & MASTER TABLE ═════════════════════════════════ -->
<form method="POST" action="<?= BASE_URL ?>/admin/grievances.php" id="bulkForm">
    <?= csrf_token() ?>
    <input type="hidden" name="action" value="bulk_update">

    <!-- Bulk Action Toolbar -->
    <div class="card mb-3 border-0 bg-white shadow-sm p-3">
        <div class="row g-2 align-items-center">
            <div class="col-md-4">
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" id="selectAll">
                    <label class="form-check-label fw-bold text-muted small" for="selectAll">
                        Select All Visible Records
                    </label>
                </div>
            </div>
            <div class="col-md-8">
                <div class="d-flex flex-wrap gap-2 justify-content-md-end align-items-center">
                    <span class="small fw-semibold text-muted">Bulk Actions:</span>
                    <select name="bulk_status" class="form-select form-select-sm w-auto" required>
                        <option value="">-- Choose Status --</option>
                        <option value="Under Review">Mark Under Review</option>
                        <option value="In Progress">Mark In Progress</option>
                        <option value="Resolved">Mark Resolved</option>
                        <option value="Rejected">Mark Rejected</option>
                        <option value="Closed">Mark Closed</option>
                    </select>
                    <input type="text" name="bulk_remarks" class="form-control form-select-sm w-auto" placeholder="Bulk action remarks (optional)">
                    <button type="submit" class="btn btn-sm btn-dark" onclick="return confirm('Apply bulk status update to selected items?');">
                        <i class="bi bi-lightning-charge-fill me-1"></i> Apply
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Grievance Table -->
    <div class="card border-0 shadow-sm">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th width="40" class="text-center">#</th>
                            <th>Ticket ID</th>
                            <th>Student / Class</th>
                            <th>Category</th>
                            <th>Title</th>
                            <th>Priority</th>
                            <th>Status</th>
                            <th>Assigned To</th>
                            <th>Date</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($grievancesList)): ?>
                            <tr>
                                <td colspan="10" class="text-center text-muted py-5">
                                    <i class="bi bi-inbox fs-1 d-block mb-2"></i>
                                    No grievances found matching the selected filter criteria.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($grievancesList as $row): ?>
                                <tr>
                                    <td class="text-center">
                                        <input type="checkbox" name="selected_ids[]" value="<?= (int)$row['id'] ?>" class="form-check-input item-checkbox">
                                    </td>
                                    <td>
                                        <a href="<?= BASE_URL ?>/admin/grievances.php?view_id=<?= (int)$row['id'] ?>" class="fw-bold text-decoration-none">
                                            <?= h($row['ticket_id']) ?>
                                        </a>
                                        <?php if ((int)$row['escalated'] === 1): ?>
                                            <span class="badge bg-danger ms-1" title="Escalated to Principal">ESC</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ((int)$row['is_anonymous'] === 1): ?>
                                            <span class="badge bg-secondary"><i class="bi bi-incognito"></i> Anonymous</span>
                                        <?php else: ?>
                                            <div class="fw-semibold"><?= h($row['student_name']) ?></div>
                                            <small class="text-muted">
                                                <?= h($row['class_name'] ?? 'Class') ?> <?= h($row['section_name'] ?? '') ?>
                                                <?= !empty($row['roll_number']) ? '• Roll #' . h($row['roll_number']) : '' ?>
                                            </small>
                                        <?php endif; ?>
                                    </td>
                                    <td><span class="badge bg-light text-dark border"><?= h($row['category_name']) ?></span></td>
                                    <td class="text-truncate" style="max-width: 200px;" title="<?= h($row['title']) ?>">
                                        <?= h($row['title']) ?>
                                    </td>
                                    <td><?= priority_badge($row['priority']) ?></td>
                                    <td><?= status_badge($row['status']) ?></td>
                                    <td>
                                        <small class="text-muted"><?= h($row['assignee_name'] ?? 'Unassigned') ?></small>
                                    </td>
                                    <td>
                                        <small class="text-muted"><?= date('d M Y', strtotime($row['created_at'])) ?></small>
                                    </td>
                                    <td class="text-end">
                                        <a href="<?= BASE_URL ?>/admin/grievances.php?view_id=<?= (int)$row['id'] ?>" class="btn btn-sm btn-primary">
                                            <i class="bi bi-pencil-square"></i> Manage
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</form>

<script>
// Select All Checkbox Handler
document.getElementById('selectAll')?.addEventListener('change', function() {
    const checkboxes = document.querySelectorAll('.item-checkbox');
    checkboxes.forEach(cb => cb.checked = this.checked);
});
</script>

<?php
require_once __DIR__ . '/../includes/footer.php';
