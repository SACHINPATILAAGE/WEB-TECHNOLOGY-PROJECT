<?php
/**
 * parent/child_detail.php
 * Detailed profile, grievances, homework, and announcements for a selected child.
 *
 * VIVA CONCEPTS IMPLEMENTED:
 *  1 – PHP Includes: header.php, footer.php, auth.php, functions.php
 *  2 – Database / PDO: Multi-table relational queries with prepared statements
 *  3 – Session: $_SESSION['user_id'] ensures parent context
 *  5 – HTTP Methods: GET request to view child profile and academic materials
 *  6 – Encryption: AES-256 decryption via decrypt_field() for grievance details
 *  7 – Output Sanitisation: h() prevents XSS attacks
 *  8 – Authorization: require_role(['parent']) + Strict IDOR check verifying parent-child link
 *  9 – File Upload: Viewing and downloading attached materials
 */

require_once __DIR__ . '/../includes/auth.php';

// VIVA CONCEPT 8 – Authorization: Parent role only
require_role(['parent']);

$pdo = db();
$parentId  = (int)$_SESSION['user_id'];
$studentId = isset($_GET['student_id']) ? (int)$_GET['student_id'] : 0;

if ($studentId <= 0) {
    flash('danger', 'Please select a valid student.');
    redirect(BASE_URL . '/parent/children.php');
}

// ── VIVA CONCEPT 8 – IDOR Prevention: Verify parent is linked to this student ──
$checkStmt = $pdo->prepare(
    "SELECT u.id, u.name, u.roll_number, u.email, u.mobile, u.class_id, u.section_id,
            c.name AS class_name, s.name AS section_name
     FROM parent_student ps
     JOIN users u ON u.id = ps.student_id
     LEFT JOIN classes c ON c.id = u.class_id
     LEFT JOIN sections s ON s.id = u.section_id
     WHERE ps.parent_id = ? AND ps.student_id = ? AND u.is_active = 1
     LIMIT 1"
);
$checkStmt->execute([$parentId, $studentId]);
$child = $checkStmt->fetch();

if (!$child) {
    flash('danger', 'Access denied. You do not have permission to view this student profile.');
    redirect(BASE_URL . '/parent/children.php');
}

$classId   = (int)$child['class_id'];
$sectionId = !empty($child['section_id']) ? (int)$child['section_id'] : null;

// ── 1. Fetch Child's Grievances ─────────────────────────────────────────────
$gStmt = $pdo->prepare(
    "SELECT g.*, cat.name AS category_name,
            a.filename_stored, a.filename_original,
            sub.name AS submitter_name, sub.role AS submitter_role,
            tea.name AS teacher_assigned_name
     FROM grievances g
     LEFT JOIN categories cat ON cat.id = g.category_id
     LEFT JOIN attachments a ON a.grievance_id = g.id
     LEFT JOIN users sub ON sub.id = g.submitted_by
     LEFT JOIN users tea ON tea.id = g.assigned_to
     WHERE g.user_id = ?
     ORDER BY g.created_at DESC"
);
$gStmt->execute([$studentId]);
$grievances = $gStmt->fetchAll();

// ── 2. Fetch Child's Homework Items ─────────────────────────────────────────
$hwSql = "SELECT h.*, u.name AS teacher_name,
                 a.filename_stored, a.filename_original, a.file_size
          FROM homework h
          JOIN users u ON u.id = h.teacher_id
          LEFT JOIN attachments a ON a.homework_id = h.id
          WHERE h.class_id = ? AND h.type = 'Homework' AND h.is_active = 1";
$hwParams = [$classId];

if ($sectionId) {
    $hwSql .= " AND (h.section_id = ? OR h.section_id IS NULL)";
    $hwParams[] = $sectionId;
}
$hwSql .= " ORDER BY h.due_date ASC, h.created_at DESC";

$hwStmt = $pdo->prepare($hwSql);
$hwStmt->execute($hwParams);
$homeworkList = $hwStmt->fetchAll();

// ── 3. Fetch Child's Notes & Announcements ──────────────────────────────────
$annSql = "SELECT h.*, u.name AS teacher_name,
                  a.filename_stored, a.filename_original, a.file_size
           FROM homework h
           JOIN users u ON u.id = h.teacher_id
           LEFT JOIN attachments a ON a.homework_id = h.id
           WHERE h.class_id = ? AND h.type IN ('Notes', 'Announcement') AND h.is_active = 1";
$annParams = [$classId];

if ($sectionId) {
    $annSql .= " AND (h.section_id = ? OR h.section_id IS NULL)";
    $annParams[] = $sectionId;
}
$annSql .= " ORDER BY h.created_at DESC";

$annStmt = $pdo->prepare($annSql);
$annStmt->execute($annParams);
$announcementsList = $annStmt->fetchAll();

$pageTitle = $child['name'] . ' – Student Profile';
include __DIR__ . '/../includes/header.php';
?>

<!-- ═══ HEADER PROFILE BANNER ═══════════════════════════════════════════════ -->
<div class="card shadow-sm border-0 mb-4 bg-light">
    <div class="card-body p-4">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div class="d-flex align-items-center gap-3">
                <div class="bg-primary text-white rounded-circle d-flex align-items-center justify-content-center shadow-sm"
                     style="width: 65px; height: 65px; font-size: 2rem;">
                    <i class="bi bi-person-fill"></i>
                </div>
                <div>
                    <h3 class="fw-bold mb-1 text-primary"><?= h($child['name']) ?></h3>
                    <div class="text-muted">
                        <span class="badge bg-dark me-2">Roll No: <?= h($child['roll_number'] ?? 'N/A') ?></span>
                        <span class="badge bg-primary me-2">
                            <?= h($child['class_name'] ?? 'Class') ?> - Section <?= h($child['section_name'] ?? '-') ?>
                        </span>
                        <?php if (!empty($child['mobile'])): ?>
                            <small class="text-secondary"><i class="bi bi-telephone me-1"></i><?= h($child['mobile']) ?></small>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <div class="d-flex gap-2">
                <a href="<?= BASE_URL ?>/parent/submit_grievance.php?student_id=<?= $studentId ?>" class="btn btn-danger fw-bold shadow-sm">
                    <i class="bi bi-megaphone-fill me-1"></i>Submit Complaint
                </a>
                <a href="<?= BASE_URL ?>/parent/children.php" class="btn btn-outline-secondary">
                    <i class="bi bi-arrow-left me-1"></i>All Children
                </a>
            </div>
        </div>
    </div>
</div>

<!-- ═══ NAVIGATION TABS ═════════════════════════════════════════════════════ -->
<ul class="nav nav-pills mb-4 nav-justified bg-white p-2 rounded shadow-sm" id="childTab" role="tablist">
    <li class="nav-item" role="presentation">
        <button class="nav-link active fw-bold py-2" id="grievances-tab" data-bs-toggle="pill" 
                data-bs-target="#tab-grievances" type="button" role="tab">
            <i class="bi bi-shield-exclamation me-1"></i>Complaints &amp; Grievances 
            <span class="badge bg-danger ms-1"><?= count($grievances) ?></span>
        </button>
    </li>
    <li class="nav-item" role="presentation">
        <button class="nav-link fw-bold py-2" id="homework-tab" data-bs-toggle="pill" 
                data-bs-target="#tab-homework" type="button" role="tab">
            <i class="bi bi-journal-check me-1"></i>Homework &amp; Tasks 
            <span class="badge bg-primary ms-1"><?= count($homeworkList) ?></span>
        </button>
    </li>
    <li class="nav-item" role="presentation">
        <button class="nav-link fw-bold py-2" id="announcements-tab" data-bs-toggle="pill" 
                data-bs-target="#tab-announcements" type="button" role="tab">
            <i class="bi bi-megaphone me-1"></i>Notes &amp; Notices 
            <span class="badge bg-info text-dark ms-1"><?= count($announcementsList) ?></span>
        </button>
    </li>
</ul>

<div class="tab-content" id="childTabContent">
    <!-- ════ TAB 1: GRIEVANCES ════════════════════════════════════════════════ -->
    <div class="tab-pane fade show active" id="tab-grievances" role="tabpanel">
        <div class="card shadow-sm border-0">
            <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                <h5 class="card-title mb-0 fw-bold text-danger">
                    <i class="bi bi-shield-exclamation me-2"></i>Complaints Filed For <?= h($child['name']) ?>
                </h5>
                <a href="<?= BASE_URL ?>/parent/submit_grievance.php?student_id=<?= $studentId ?>" class="btn btn-sm btn-outline-danger">
                    <i class="bi bi-plus-lg me-1"></i>Raise New Issue
                </a>
            </div>
            <div class="card-body p-0">
                <?php if (empty($grievances)): ?>
                    <div class="text-center py-5 text-muted">
                        <i class="bi bi-check-circle text-success" style="font-size:3.5rem;"></i>
                        <h5 class="mt-3">No Complaints Filed</h5>
                        <p class="text-muted">There are no grievances registered for <?= h($child['name']) ?>.</p>
                    </div>
                <?php else: ?>
                    <div class="accordion accordion-flush" id="accordionGrievances">
                        <?php foreach ($grievances as $idx => $g): ?>
                            <?php 
                            // VIVA CONCEPT 6 – Decrypt description for presentation
                            $desc = decrypt_field($g['description'] ?? '');
                            $collapseId = 'collapseGrv' . $g['id'];

                            // Fetch timeline updates for this specific grievance
                            $uStmt = $pdo->prepare(
                                "SELECT gu.*, u.name AS updater_name, u.role AS updater_role
                                 FROM grievance_updates gu
                                 LEFT JOIN users u ON u.id = gu.updated_by
                                 WHERE gu.grievance_id = ?
                                 ORDER BY gu.created_at ASC"
                            );
                            $uStmt->execute([(int)$g['id']]);
                            $updates = $uStmt->fetchAll();
                            ?>
                            <div class="accordion-item border-bottom">
                                <h2 class="accordion-header" id="heading<?= $g['id'] ?>">
                                    <button class="accordion-button <?= $idx === 0 ? '' : 'collapsed' ?>" type="button" 
                                            data-bs-toggle="collapse" data-bs-target="#<?= $collapseId ?>">
                                        <div class="d-flex flex-wrap align-items-center justify-content-between w-100 me-3 gap-2">
                                            <div>
                                                <span class="badge bg-dark font-monospace me-2"><?= h($g['ticket_id']) ?></span>
                                                <strong class="text-body"><?= h($g['title']) ?></strong>
                                                <small class="text-muted ms-2">(<?= h($g['category_name'] ?? 'General') ?>)</small>
                                            </div>
                                            <div class="d-flex align-items-center gap-2">
                                                <?= priority_badge($g['priority']) ?>
                                                <?= status_badge($g['status']) ?>
                                                <small class="text-muted"><?= h(date('d M Y', strtotime($g['created_at']))) ?></small>
                                            </div>
                                        </div>
                                    </button>
                                </h2>
                                <div id="<?= $collapseId ?>" class="accordion-collapse collapse <?= $idx === 0 ? 'show' : '' ?>" 
                                     data-bs-parent="#accordionGrievances">
                                    <div class="accordion-body bg-light p-4">
                                        <div class="row g-2 mb-3 small text-muted">
                                            <div class="col-sm-4">
                                                <strong>Submitted By:</strong> 
                                                <?= h($g['submitter_name'] ?? 'Self') ?> 
                                                (<?= h(ucfirst($g['submitter_role'] ?? 'parent')) ?>)
                                            </div>
                                            <div class="col-sm-4">
                                                <strong>Assigned To:</strong> 
                                                <?= h($g['teacher_assigned_name'] ?? 'School Administration') ?>
                                            </div>
                                            <div class="col-sm-4">
                                                <strong>Incident Date:</strong> 
                                                <?= !empty($g['incident_date']) ? h(date('d M Y', strtotime($g['incident_date']))) : 'Not specified' ?>
                                            </div>
                                        </div>

                                        <!-- Encrypted description display -->
                                        <h6 class="fw-bold text-secondary mb-1">
                                            <i class="bi bi-file-text me-1"></i>Complaint Description:
                                        </h6>
                                        <div class="p-3 bg-white border rounded mb-3">
                                            <p class="mb-0" style="white-space: pre-wrap;"><?= h($desc) ?></p>
                                        </div>

                                        <?php if (!empty($g['filename_stored'])): ?>
                                            <div class="mb-3">
                                                <a href="<?= BASE_URL ?>/download.php?file=<?= urlencode($g['filename_stored']) ?>&amp;type=attachment" class="btn btn-sm btn-outline-primary">
                                                    <i class="bi bi-paperclip me-1"></i>View Attachment (<?= h($g['filename_original']) ?>)
                                                </a>
                                            </div>
                                        <?php endif; ?>

                                        <!-- Timeline of remarks -->
                                        <h6 class="fw-bold text-primary mb-2">
                                            <i class="bi bi-clock-history me-1"></i>Resolution Progress &amp; School Remarks:
                                        </h6>
                                        <?php if (empty($updates)): ?>
                                            <p class="text-muted small">No updates recorded yet. The school will review your complaint shortly.</p>
                                        <?php else: ?>
                                            <div class="timeline ps-3">
                                                <?php foreach ($updates as $upd): ?>
                                                    <div class="timeline-item mb-2">
                                                        <div class="d-flex justify-content-between align-items-center">
                                                            <strong><?= h($upd['updater_name'] ?? 'Staff') ?></strong>
                                                            <small class="text-muted"><?= h(date('d M Y, h:i A', strtotime($upd['created_at']))) ?></small>
                                                        </div>
                                                        <div class="bg-white p-2 rounded border small mt-1">
                                                            <span class="badge bg-secondary mb-1"><?= h($upd['status']) ?></span>
                                                            <div><?= h($upd['remarks']) ?></div>
                                                        </div>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- ════ TAB 2: HOMEWORK ══════════════════════════════════════════════════ -->
    <div class="tab-pane fade" id="tab-homework" role="tabpanel">
        <div class="card shadow-sm border-0">
            <div class="card-header bg-white py-3">
                <h5 class="card-title mb-0 fw-bold text-primary">
                    <i class="bi bi-journal-bookmark-fill me-2"></i>Assigned Homework for <?= h($child['class_name'] ?? 'Class') ?>
                </h5>
            </div>
            <div class="card-body p-0">
                <?php if (empty($homeworkList)): ?>
                    <div class="text-center py-5 text-muted">
                        <i class="bi bi-journal-check text-success" style="font-size:3.5rem;"></i>
                        <h5 class="mt-3">No Active Homework</h5>
                        <p class="text-muted">No pending homework has been assigned for this class currently.</p>
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>Subject</th>
                                    <th>Topic / Title</th>
                                    <th>Teacher</th>
                                    <th>Due Date</th>
                                    <th>Worksheet / File</th>
                                    <th>Posted</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($homeworkList as $hw): ?>
                                    <tr>
                                        <td>
                                            <span class="badge bg-light text-primary border fw-bold fs-6">
                                                <?= h($hw['subject']) ?>
                                            </span>
                                        </td>
                                        <td>
                                            <div class="fw-bold text-body"><?= h($hw['title']) ?></div>
                                            <?php if (!empty($hw['description'])): ?>
                                                <div class="small text-muted text-truncate" style="max-width: 350px;">
                                                    <?= h($hw['description']) ?>
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= h($hw['teacher_name']) ?></td>
                                        <td>
                                            <?php if (!empty($hw['due_date'])): ?>
                                                <span class="badge bg-warning text-dark">
                                                    <i class="bi bi-calendar-event me-1"></i><?= h(date('d M Y', strtotime($hw['due_date']))) ?>
                                                </span>
                                            <?php else: ?>
                                                <span class="text-muted small">No deadline</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if (!empty($hw['filename_stored'])): ?>
                                                <a href="<?= BASE_URL ?>/download.php?file=<?= urlencode($hw['filename_stored']) ?>&amp;type=homework" class="btn btn-sm btn-outline-success">
                                                    <i class="bi bi-download me-1"></i>Download
                                                </a>
                                            <?php else: ?>
                                                <span class="text-muted small">-</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <small class="text-muted"><?= h(date('d M Y', strtotime($hw['created_at']))) ?></small>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- ════ TAB 3: NOTES & ANNOUNCEMENTS ══════════════════════════════════════ -->
    <div class="tab-pane fade" id="tab-announcements" role="tabpanel">
        <div class="card shadow-sm border-0">
            <div class="card-header bg-white py-3">
                <h5 class="card-title mb-0 fw-bold text-info">
                    <i class="bi bi-broadcast me-2"></i>Class Notes &amp; School Announcements
                </h5>
            </div>
            <div class="card-body">
                <?php if (empty($announcementsList)): ?>
                    <div class="text-center py-5 text-muted">
                        <i class="bi bi-info-circle text-info" style="font-size:3.5rem;"></i>
                        <h5 class="mt-3">No Notes or Announcements</h5>
                        <p class="text-muted">There are no study notes or announcements posted for this class yet.</p>
                    </div>
                <?php else: ?>
                    <div class="row g-3">
                        <?php foreach ($announcementsList as $item): ?>
                            <?php 
                            $isNotice = ($item['type'] === 'Announcement');
                            $cardBorder = $isNotice ? 'border-warning' : 'border-info';
                            ?>
                            <div class="col-md-6">
                                <div class="card h-100 <?= $cardBorder ?> shadow-sm">
                                    <div class="card-body">
                                        <div class="d-flex justify-content-between align-items-center mb-2">
                                            <span class="badge <?= $isNotice ? 'bg-warning text-dark' : 'bg-info text-dark' ?>">
                                                <?= h($item['type']) ?>
                                            </span>
                                            <small class="text-muted"><?= h(date('d M Y', strtotime($item['created_at']))) ?></small>
                                        </div>
                                        <h5 class="card-title fw-bold text-primary"><?= h($item['title']) ?></h5>
                                        <h6 class="card-subtitle mb-2 text-muted">
                                            <i class="bi bi-tag me-1"></i><?= h($item['subject']) ?> | Teacher: <?= h($item['teacher_name']) ?>
                                        </h6>
                                        <p class="card-text text-secondary mt-2" style="white-space: pre-wrap;"><?= h($item['description'] ?? '') ?></p>
                                        <?php if (!empty($item['filename_stored'])): ?>
                                            <div class="mt-3">
                                                <a href="<?= BASE_URL ?>/download.php?file=<?= urlencode($item['filename_stored']) ?>&amp;type=homework" class="btn btn-sm btn-outline-primary">
                                                    <i class="bi bi-file-earmark-arrow-down-fill me-1"></i>Download Attached Material
                                                </a>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
