<?php
/**
 * parent/grievances.php
 * View and track all grievances submitted by or on behalf of the parent's children.
 *
 * VIVA CONCEPTS IMPLEMENTED:
 *  1 – PHP Includes: header.php, footer.php, auth.php, functions.php
 *  2 – Database / PDO: Multi-table JOIN queries with prepared statements
 *  3 – Session: $_SESSION['user_id'] identifies parent
 *  5 – HTTP Methods: GET request for filtering, searching, and viewing grievance progress
 *  6 – Encryption: AES-256 decryption via decrypt_field() for complaint confidentiality
 *  7 – Output Sanitisation: h() escaping on all user content
 *  8 – Authorization: require_role(['parent']) + Linked children restriction
 * 10 – Activity Tracking
 */

require_once __DIR__ . '/../includes/auth.php';

// VIVA CONCEPT 8 – Authorization: Parent role only
require_role(['parent']);

$pdo = db();
$parentId = (int)$_SESSION['user_id'];

// ── Fetch linked children for filter dropdown ───────────────────────────────
$cStmt = $pdo->prepare(
    "SELECT u.id, u.name, u.roll_number 
     FROM parent_student ps 
     JOIN users u ON u.id = ps.student_id 
     WHERE ps.parent_id = ? AND u.is_active = 1 
     ORDER BY u.name ASC"
);
$cStmt->execute([$parentId]);
$linkedChildren = $cStmt->fetchAll();

// ── GET Filter Parameters (VIVA CONCEPT 5) ──────────────────────────────────
$studentFilter = !empty($_GET['student_id']) ? (int)$_GET['student_id'] : 0;
$statusFilter  = trim($_GET['status'] ?? '');
$searchQuery   = trim($_GET['search'] ?? '');
$viewId        = !empty($_GET['id']) ? (int)$_GET['id'] : 0;

// ═══════════════════════════════════════════════════════════════════════════
// SINGLE GRIEVANCE DETAIL VIEW (If ?id=X is present)
// ═══════════════════════════════════════════════════════════════════════════
if ($viewId > 0) {
    // VIVA CONCEPT 8 – Verify this grievance belongs to one of parent's children
    $detailStmt = $pdo->prepare(
        "SELECT g.*, cat.name AS category_name,
                a.filename_stored, a.filename_original,
                u.name AS student_name, u.roll_number,
                c.name AS class_name, sec.name AS section_name,
                sub.name AS submitter_name, sub.role AS submitter_role,
                tea.name AS teacher_assigned_name
         FROM grievances g
         JOIN users u ON u.id = g.user_id
         JOIN parent_student ps ON ps.student_id = u.id AND ps.parent_id = ?
         LEFT JOIN categories cat ON cat.id = g.category_id
         LEFT JOIN attachments a ON a.grievance_id = g.id
         LEFT JOIN classes c ON c.id = u.class_id
         LEFT JOIN sections sec ON sec.id = u.section_id
         LEFT JOIN users sub ON sub.id = g.submitted_by
         LEFT JOIN users tea ON tea.id = g.assigned_to
         WHERE g.id = ?
         LIMIT 1"
    );
    $detailStmt->execute([$parentId, $viewId]);
    $grievance = $detailStmt->fetch();

    if (!$grievance) {
        flash('danger', 'Grievance not found or you are not authorized to view it.');
        redirect(BASE_URL . '/parent/grievances.php');
    }

    // VIVA CONCEPT 6 – Decrypt description (AES-256-CBC)
    $decryptedDescription = decrypt_field($grievance['description'] ?? '');

    // Fetch timeline of grievance_updates
    $timelineStmt = $pdo->prepare(
        "SELECT gu.*, u.name AS updater_name, u.role AS updater_role
         FROM grievance_updates gu
         LEFT JOIN users u ON u.id = gu.updated_by
         WHERE gu.grievance_id = ?
         ORDER BY gu.created_at ASC"
    );
    $timelineStmt->execute([$viewId]);
    $timeline = $timelineStmt->fetchAll();

    $pageTitle = 'Grievance ' . $grievance['ticket_id'];
    include __DIR__ . '/../includes/header.php';
    ?>

    <div class="mb-3">
        <a href="<?= BASE_URL ?>/parent/grievances.php" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-arrow-left me-1"></i>Back to Complaints List
        </a>
    </div>

    <div class="row g-4 justify-content-center">
        <div class="col-lg-9">
            <div class="card shadow-sm border-0 mb-4">
                <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                        <span class="badge bg-dark font-monospace fs-6"><?= h($grievance['ticket_id']) ?></span>
                        <?= priority_badge($grievance['priority']) ?>
                        <?= status_badge($grievance['status']) ?>
                        <?php if (!empty($grievance['escalated'])): ?>
                            <span class="badge bg-danger"><i class="bi bi-arrow-up-circle me-1"></i>Escalated to Principal</span>
                        <?php endif; ?>
                    </div>
                    <small class="text-muted">
                        Filed: <?= h(date('d M Y, h:i A', strtotime($grievance['created_at']))) ?>
                    </small>
                </div>
                <div class="card-body p-4">
                    <h3 class="fw-bold mb-3"><?= h($grievance['title']) ?></h3>

                    <div class="row g-2 mb-3 small text-muted border-bottom pb-3">
                        <div class="col-sm-4">
                            <strong>Child:</strong> 
                            <span class="text-body fw-bold"><?= h($grievance['student_name']) ?></span> 
                            (Roll: <?= h($grievance['roll_number'] ?? 'N/A') ?>)
                        </div>
                        <div class="col-sm-4">
                            <strong>Class &amp; Section:</strong> 
                            <span class="text-body"><?= h($grievance['class_name'] ?? 'Class') ?> - Section <?= h($grievance['section_name'] ?? '-') ?></span>
                        </div>
                        <div class="col-sm-4">
                            <strong>Category:</strong> 
                            <span class="text-body"><?= h($grievance['category_name'] ?? 'General') ?></span>
                        </div>
                        <div class="col-sm-4">
                            <strong>Incident Date:</strong> 
                            <span class="text-body"><?= !empty($grievance['incident_date']) ? h(date('d M Y', strtotime($grievance['incident_date']))) : 'Not specified' ?></span>
                        </div>
                        <div class="col-sm-4">
                            <strong>Submitted By:</strong> 
                            <span class="text-body"><?= h($grievance['submitter_name'] ?? 'Self') ?> (<?= h(ucfirst($grievance['submitter_role'] ?? 'parent')) ?>)</span>
                        </div>
                        <div class="col-sm-4">
                            <strong>Assigned Teacher / Staff:</strong> 
                            <span class="text-body"><?= h($grievance['teacher_assigned_name'] ?? 'Administration') ?></span>
                        </div>
                    </div>

                    <!-- VIVA CONCEPT 6 – Decrypted Description -->
                    <h6 class="fw-bold text-secondary mb-2">
                        <i class="bi bi-shield-lock me-1"></i>Complaint Description:
                    </h6>
                    <div class="p-3 bg-light rounded border mb-4">
                        <p class="mb-0" style="white-space: pre-wrap;"><?= h($decryptedDescription) ?></p>
                    </div>

                    <?php if (!empty($grievance['filename_stored'])): ?>
                        <div class="p-3 bg-light rounded border mb-4">
                            <h6 class="fw-bold mb-1"><i class="bi bi-paperclip me-1"></i>Attached File / Evidence:</h6>
                            <a href="<?= BASE_URL ?>/download.php?file=<?= urlencode($grievance['filename_stored']) ?>&amp;type=attachment" class="btn btn-outline-primary btn-sm mt-1">
                                <i class="bi bi-download me-1"></i>Download <?= h($grievance['filename_original']) ?>
                            </a>
                        </div>
                    <?php endif; ?>

                    <!-- Resolution Timeline -->
                    <h5 class="fw-bold text-primary mb-3">
                        <i class="bi bi-clock-history me-2"></i>Investigation &amp; Resolution Progress
                    </h5>
                    <?php if (empty($timeline)): ?>
                        <div class="alert alert-info small mb-0">
                            The grievance has been recorded and is waiting for teacher/administrative action.
                        </div>
                    <?php else: ?>
                        <div class="timeline ps-3">
                            <?php foreach ($timeline as $t): ?>
                                <div class="timeline-item mb-3">
                                    <div class="d-flex justify-content-between align-items-center mb-1">
                                        <div>
                                            <strong><?= h($t['updater_name'] ?? 'Staff') ?></strong>
                                            <span class="badge bg-secondary ms-1"><?= h(ucfirst($t['updater_role'] ?? 'staff')) ?></span>
                                            <?= status_badge($t['status']) ?>
                                        </div>
                                        <small class="text-muted"><?= h(date('d M Y, h:i A', strtotime($t['created_at']))) ?></small>
                                    </div>
                                    <div class="p-3 bg-light rounded border small">
                                        <?= h($t['remarks']) ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <?php
    include __DIR__ . '/../includes/footer.php';
    exit;
}

// ═══════════════════════════════════════════════════════════════════════════
// GRIEVANCES LIST VIEW (With Multi-Filter & Search)
// ═══════════════════════════════════════════════════════════════════════════
$sql = "SELECT g.id, g.ticket_id, g.title, cat.name AS category_name,
               g.priority, g.status, g.escalated, g.created_at,
               u.name AS student_name, u.roll_number,
               c.name AS class_name, sec.name AS section_name
        FROM grievances g
        JOIN users u ON u.id = g.user_id
        JOIN parent_student ps ON ps.student_id = u.id AND ps.parent_id = ?
        LEFT JOIN categories cat ON cat.id = g.category_id
        LEFT JOIN classes c ON c.id = u.class_id
        LEFT JOIN sections sec ON sec.id = u.section_id
        WHERE 1=1";

$params = [$parentId];

if ($studentFilter > 0) {
    $sql .= " AND g.user_id = ?";
    $params[] = $studentFilter;
}

if (!empty($statusFilter)) {
    if ($statusFilter === 'Pending') {
        $sql .= " AND g.status IN ('Submitted', 'Under Review', 'In Progress')";
    } else {
        $sql .= " AND g.status = ?";
        $params[] = $statusFilter;
    }
}

if (!empty($searchQuery)) {
    $sql .= " AND (g.ticket_id LIKE ? OR g.title LIKE ? OR u.name LIKE ?)";
    $term = '%' . $searchQuery . '%';
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
}

$sql .= " ORDER BY g.created_at DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$grievancesList = $stmt->fetchAll();

$pageTitle = 'Children Complaints & Grievances';
include __DIR__ . '/../includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
    <div>
        <h2 class="fw-bold mb-1">
            <i class="bi bi-shield-exclamation text-danger me-2"></i>Children Complaints &amp; Grievances
        </h2>
        <p class="text-muted mb-0">Track all grievances submitted by or registered for your children.</p>
    </div>
    <a href="<?= BASE_URL ?>/parent/submit_grievance.php" class="btn btn-primary fw-bold shadow-sm">
        <i class="bi bi-megaphone-fill me-1"></i>Submit New Complaint
    </a>
</div>

<!-- ═══ FILTER & SEARCH FORM (VIVA CONCEPT 5 – GET Form) ════════════════════ -->
<div class="card mb-4 shadow-sm border-0">
    <div class="card-body p-3">
        <form method="GET" action="<?= BASE_URL ?>/parent/grievances.php" class="row g-2 align-items-center">
            <div class="col-md-4">
                <div class="input-group">
                    <span class="input-group-text"><i class="bi bi-search"></i></span>
                    <input type="text" name="search" class="form-control" 
                           placeholder="Search Ticket, Subject, Child..." 
                           value="<?= h($searchQuery) ?>">
                </div>
            </div>
            <div class="col-md-3">
                <select name="student_id" class="form-select" onchange="this.form.submit()">
                    <option value="">All Children</option>
                    <?php foreach ($linkedChildren as $ch): ?>
                        <option value="<?= (int)$ch['id'] ?>" <?= $studentFilter === (int)$ch['id'] ? 'selected' : '' ?>>
                            <?= h($ch['name']) ?> (Roll: <?= h($ch['roll_number']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <select name="status" class="form-select" onchange="this.form.submit()">
                    <option value="">All Statuses</option>
                    <option value="Pending" <?= $statusFilter === 'Pending' ? 'selected' : '' ?>>Active / In Progress</option>
                    <option value="Submitted" <?= $statusFilter === 'Submitted' ? 'selected' : '' ?>>Submitted</option>
                    <option value="Under Review" <?= $statusFilter === 'Under Review' ? 'selected' : '' ?>>Under Review</option>
                    <option value="In Progress" <?= $statusFilter === 'In Progress' ? 'selected' : '' ?>>In Progress</option>
                    <option value="Resolved" <?= $statusFilter === 'Resolved' ? 'selected' : '' ?>>Resolved</option>
                    <option value="Closed" <?= $statusFilter === 'Closed' ? 'selected' : '' ?>>Closed</option>
                    <option value="Rejected" <?= $statusFilter === 'Rejected' ? 'selected' : '' ?>>Rejected</option>
                </select>
            </div>
            <div class="col-md-2 d-flex gap-2">
                <button type="submit" class="btn btn-primary w-100">Filter</button>
                <?php if ($studentFilter || $statusFilter || $searchQuery): ?>
                    <a href="<?= BASE_URL ?>/parent/grievances.php" class="btn btn-outline-secondary" title="Reset Filters">
                        <i class="bi bi-arrow-counterclockwise"></i>
                    </a>
                <?php endif; ?>
            </div>
        </form>
    </div>
</div>

<!-- ═══ TABLE OF GRIEVANCES ═════════════════════════════════════════════════ -->
<div class="card shadow-sm border-0">
    <div class="card-body p-0">
        <?php if (empty($grievancesList)): ?>
            <div class="text-center py-5 text-muted">
                <i class="bi bi-inbox text-secondary" style="font-size:3.5rem;"></i>
                <h5 class="mt-3">No grievances found matching your selection</h5>
                <p class="text-muted">You can submit a new complaint anytime using the button above.</p>
                <a href="<?= BASE_URL ?>/parent/submit_grievance.php" class="btn btn-outline-primary btn-sm">
                    Submit a Complaint
                </a>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Ticket ID</th>
                            <th>Child</th>
                            <th>Subject &amp; Category</th>
                            <th>Priority</th>
                            <th>Status</th>
                            <th>Date Filed</th>
                            <th class="text-end">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($grievancesList as $row): ?>
                            <tr>
                                <td>
                                    <span class="badge bg-dark font-monospace"><?= h($row['ticket_id']) ?></span>
                                    <?php if (!empty($row['escalated'])): ?>
                                        <div class="mt-1"><span class="badge bg-danger small">Escalated</span></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <strong><?= h($row['student_name']) ?></strong>
                                    <div class="small text-muted">
                                        Roll: <?= h($row['roll_number'] ?? 'N/A') ?> 
                                        (<?= h($row['class_name'] ?? '') ?>-<?= h($row['section_name'] ?? '') ?>)
                                    </div>
                                </td>
                                <td>
                                    <div class="fw-semibold text-truncate" style="max-width: 260px;">
                                        <?= h($row['title']) ?>
                                    </div>
                                    <small class="text-muted"><?= h($row['category_name'] ?? 'General') ?></small>
                                </td>
                                <td><?= priority_badge($row['priority']) ?></td>
                                <td><?= status_badge($row['status']) ?></td>
                                <td>
                                    <small class="text-muted"><?= h(date('d M Y', strtotime($row['created_at']))) ?></small>
                                    <div class="small text-secondary"><?= h(time_ago($row['created_at'])) ?></div>
                                </td>
                                <td class="text-end">
                                    <a href="<?= BASE_URL ?>/parent/grievances.php?id=<?= (int)$row['id'] ?>" 
                                       class="btn btn-sm btn-outline-primary">
                                        <i class="bi bi-eye-fill me-1"></i>Track Progress
                                    </a>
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
