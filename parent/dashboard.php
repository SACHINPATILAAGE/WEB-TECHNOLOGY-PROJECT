<?php
/**
 * parent/dashboard.php
 * Parent Dashboard for Shrinath Vidyalay Grievance and Communication System.
 *
 * VIVA CONCEPTS IMPLEMENTED:
 *  1 – PHP Includes: header.php, footer.php, auth.php, functions.php
 *  2 – Database / PDO: Multi-table relational queries joining parent_student, users, classes, grievances, homework
 *  3 – Session: $_SESSION['user_id'] identifies logged-in parent
 *  5 – HTTP Methods: GET request for dashboard view
 *  7 – Output Sanitisation: h() for all student, grievance, and homework attributes
 *  8 – Authorization: require_role(['parent']) restricts page to parent accounts
 * 10 – Logging: User access tracked
 */

require_once __DIR__ . '/../includes/auth.php';

// VIVA CONCEPT 8 – Authorization: Parent role only
require_role(['parent']);

$pdo = db();
$parentId = (int)$_SESSION['user_id'];
$parent   = current_user();

// ── Ensure parent_student table exists defensively ──────────────────────────
try {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS parent_student (
            id INT AUTO_INCREMENT PRIMARY KEY,
            parent_id INT NOT NULL,
            student_id INT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY unique_parent_student (parent_id, student_id),
            INDEX idx_parent (parent_id),
            INDEX idx_student (student_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
} catch (PDOException $e) {
    // Table already exists
}

// ── Fetch all children linked to this parent ────────────────────────────────
$stmtChildren = $pdo->prepare(
    "SELECT u.id, u.name, u.roll_number, u.email, u.mobile, u.class_id, u.section_id,
            c.name AS class_name, s.name AS section_name
     FROM parent_student ps
     JOIN users u ON u.id = ps.student_id
     LEFT JOIN classes c ON c.id = u.class_id
     LEFT JOIN sections s ON s.id = u.section_id
     WHERE ps.parent_id = ? AND u.is_active = 1
     ORDER BY u.name ASC"
);
$stmtChildren->execute([$parentId]);
$children = $stmtChildren->fetchAll();

// ── Fetch child-specific statistics and recent items ────────────────────────
$childrenData = [];
$totalChildGrievances = 0;
$pendingChildGrievances = 0;

foreach ($children as $child) {
    $cId = (int)$child['id'];
    $classId = (int)$child['class_id'];
    $sectionId = !empty($child['section_id']) ? (int)$child['section_id'] : null;

    // Grievance Counts for this child
    $stmtGCount = $pdo->prepare(
        "SELECT 
            COUNT(*) AS total,
            SUM(CASE WHEN status IN ('Submitted', 'Under Review', 'In Progress') THEN 1 ELSE 0 END) AS pending
         FROM grievances WHERE user_id = ?"
    );
    $stmtGCount->execute([$cId]);
    $gCounts = $stmtGCount->fetch();
    $totalChildGrievances += (int)($gCounts['total'] ?? 0);
    $pendingChildGrievances += (int)($gCounts['pending'] ?? 0);

    // Last 3 Grievances for this child
    $stmtLastG = $pdo->prepare(
        "SELECT id, ticket_id, title, priority, status, created_at
         FROM grievances
         WHERE user_id = ?
         ORDER BY created_at DESC
         LIMIT 3"
    );
    $stmtLastG->execute([$cId]);
    $lastGrievances = $stmtLastG->fetchAll();

    // Recent Homework / Notes for this child's class and section
    $hwSql = "SELECT h.id, h.title, h.subject, h.type, h.due_date, h.created_at,
                     a.filename_stored, a.filename_original,
                     u.name AS teacher_name
              FROM homework h
              JOIN users u ON u.id = h.teacher_id
              LEFT JOIN attachments a ON a.homework_id = h.id
              WHERE h.class_id = ? AND h.is_active = 1";
    $hwParams = [$classId];

    if ($sectionId) {
        $hwSql .= " AND (h.section_id = ? OR h.section_id IS NULL)";
        $hwParams[] = $sectionId;
    }
    $hwSql .= " ORDER BY h.created_at DESC LIMIT 3";

    $stmtHw = $pdo->prepare($hwSql);
    $stmtHw->execute($hwParams);
    $recentHomework = $stmtHw->fetchAll();

    $childrenData[] = [
        'profile'         => $child,
        'counts'          => $gCounts,
        'last_grievances' => $lastGrievances,
        'recent_homework' => $recentHomework
    ];
}

$pageTitle = 'Parent Dashboard';
include __DIR__ . '/../includes/header.php';
?>

<div class="row mb-4 align-items-center">
    <div class="col-md-8">
        <h2 class="fw-bold mb-1">
            <i class="bi bi-people-fill text-primary me-2"></i>Welcome, <?= h($parent['name']) ?>!
        </h2>
        <p class="text-muted mb-0">
            <span class="badge bg-warning text-dark me-2"><i class="bi bi-person-heart me-1"></i>Parent / Guardian</span>
            Linked Children: <span class="badge bg-primary"><?= count($children) ?></span>
            <span class="ms-2 text-secondary">| Mobile: <?= h($parent['mobile'] ?? 'N/A') ?></span>
        </p>
    </div>
    <div class="col-md-4 text-md-end mt-3 mt-md-0">
        <a href="<?= BASE_URL ?>/parent/submit_grievance.php" class="btn btn-primary fw-bold shadow-sm">
            <i class="bi bi-megaphone-fill me-1"></i>Submit Complaint for Child
        </a>
    </div>
</div>

<!-- ═══ METRICS OVERVIEW ═════════════════════════════════════════════════════ -->
<div class="row g-3 mb-4">
    <div class="col-12 col-sm-4">
        <div class="card stat-card p-3 h-100">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <div class="text-muted small fw-semibold text-uppercase">Linked Children</div>
                    <div class="stat-number text-primary"><?= count($children) ?></div>
                    <small class="text-muted">Enrolled students</small>
                </div>
                <div class="stat-icon text-primary"><i class="bi bi-people"></i></div>
            </div>
        </div>
    </div>
    <div class="col-12 col-sm-4">
        <div class="card stat-card red p-3 h-100">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <div class="text-muted small fw-semibold text-uppercase">Pending Complaints</div>
                    <div class="stat-number text-danger"><?= $pendingChildGrievances ?></div>
                    <small class="text-muted">Currently under review</small>
                </div>
                <div class="stat-icon text-danger"><i class="bi bi-hourglass-split"></i></div>
            </div>
        </div>
    </div>
    <div class="col-12 col-sm-4">
        <div class="card stat-card green p-3 h-100">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <div class="text-muted small fw-semibold text-uppercase">Total Complaints</div>
                    <div class="stat-number text-success"><?= $totalChildGrievances ?></div>
                    <small class="text-muted">Recorded lifetime</small>
                </div>
                <div class="stat-icon text-success"><i class="bi bi-check-circle"></i></div>
            </div>
        </div>
    </div>
</div>

<!-- ═══ QUICK LINKS BAR ══════════════════════════════════════════════════════ -->
<div class="card mb-4 border-0 shadow-sm">
    <div class="card-body p-3">
        <div class="row g-2 align-items-center">
            <div class="col-md-3">
                <span class="fw-bold text-secondary"><i class="bi bi-lightning-charge me-1"></i>Quick Links:</span>
            </div>
            <div class="col-md-9 d-flex flex-wrap gap-2 justify-content-md-end">
                <a href="<?= BASE_URL ?>/parent/submit_grievance.php" class="btn btn-outline-primary btn-sm">
                    <i class="bi bi-plus-circle me-1"></i>Submit New Complaint
                </a>
                <a href="<?= BASE_URL ?>/parent/children.php" class="btn btn-outline-success btn-sm">
                    <i class="bi bi-person-lines-fill me-1"></i>My Children Profiles
                </a>
                <a href="<?= BASE_URL ?>/parent/grievances.php" class="btn btn-outline-danger btn-sm">
                    <i class="bi bi-list-check me-1"></i>View All Complaints
                </a>
            </div>
        </div>
    </div>
</div>

<!-- ═══ CHILDREN DETAILS & RECENT ACTIVITY ══════════════════════════════════ -->
<?php if (empty($children)): ?>
    <div class="card shadow-sm border-0 py-5 text-center">
        <div class="card-body">
            <i class="bi bi-people text-secondary" style="font-size:3.5rem;"></i>
            <h4 class="mt-3">No Student Accounts Linked</h4>
            <p class="text-muted max-w-md mx-auto">
                Your parent account is currently not linked to any student roll number. 
                Please contact school administration with your child's roll number to link your account.
            </p>
        </div>
    </div>
<?php else: ?>
    <?php foreach ($childrenData as $c): ?>
        <?php $child = $c['profile']; ?>
        <div class="card shadow-sm border-0 mb-4">
            <div class="card-header bg-light py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div>
                    <h5 class="mb-0 fw-bold text-primary">
                        <i class="bi bi-mortarboard-fill me-2"></i><?= h($child['name']) ?>
                    </h5>
                    <small class="text-muted">
                        Roll No: <strong><?= h($child['roll_number'] ?? 'N/A') ?></strong> | 
                        Class: <strong><?= h($child['class_name'] ?? 'Class') ?> - Section <?= h($child['section_name'] ?? '-') ?></strong>
                    </small>
                </div>
                <div class="d-flex gap-2">
                    <a href="<?= BASE_URL ?>/parent/child_detail.php?student_id=<?= (int)$child['id'] ?>" class="btn btn-sm btn-outline-primary">
                        <i class="bi bi-card-text me-1"></i>View Full Profile &amp; Homework
                    </a>
                    <a href="<?= BASE_URL ?>/parent/submit_grievance.php?student_id=<?= (int)$child['id'] ?>" class="btn btn-sm btn-danger">
                        <i class="bi bi-megaphone me-1"></i>Raise Complaint
                    </a>
                </div>
            </div>
            <div class="card-body">
                <div class="row g-4">
                    <!-- Left: Last 3 Grievances -->
                    <div class="col-lg-6">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <h6 class="fw-bold mb-0 text-danger">
                                <i class="bi bi-shield-exclamation me-1"></i>Recent Complaints (Last 3)
                            </h6>
                            <a href="<?= BASE_URL ?>/parent/child_detail.php?student_id=<?= (int)$child['id'] ?>#grievances" class="small text-decoration-none">
                                View all (<?= (int)($c['counts']['total'] ?? 0) ?>)
                            </a>
                        </div>
                        <?php if (empty($c['last_grievances'])): ?>
                            <div class="p-3 bg-light rounded text-center text-muted small">
                                <i class="bi bi-check-circle text-success me-1"></i>No complaints filed for <?= h($child['name']) ?>.
                            </div>
                        <?php else: ?>
                            <div class="list-group list-group-flush border rounded">
                                <?php foreach ($c['last_grievances'] as $grv): ?>
                                    <div class="list-group-item p-2">
                                        <div class="d-flex justify-content-between align-items-center">
                                            <span class="badge bg-dark font-monospace"><?= h($grv['ticket_id']) ?></span>
                                            <?= status_badge($grv['status']) ?>
                                        </div>
                                        <div class="fw-semibold text-truncate mt-1" style="max-width: 320px;">
                                            <?= h($grv['title']) ?>
                                        </div>
                                        <div class="d-flex justify-content-between align-items-center small text-muted mt-1">
                                            <span><?= priority_badge($grv['priority']) ?></span>
                                            <span><?= h(date('d M Y', strtotime($grv['created_at']))) ?></span>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <!-- Right: Recent Homework & Study Notes -->
                    <div class="col-lg-6">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <h6 class="fw-bold mb-0 text-primary">
                                <i class="bi bi-book me-1"></i>Recent Homework &amp; Notes
                            </h6>
                            <a href="<?= BASE_URL ?>/parent/child_detail.php?student_id=<?= (int)$child['id'] ?>#homework" class="small text-decoration-none">
                                View all
                            </a>
                        </div>
                        <?php if (empty($c['recent_homework'])): ?>
                            <div class="p-3 bg-light rounded text-center text-muted small">
                                <i class="bi bi-journal-check text-info me-1"></i>No recent homework posted for this class.
                            </div>
                        <?php else: ?>
                            <div class="list-group list-group-flush border rounded">
                                <?php foreach ($c['recent_homework'] as $hw): ?>
                                    <div class="list-group-item p-2">
                                        <div class="d-flex justify-content-between align-items-center">
                                            <strong class="text-primary text-truncate" style="max-width: 250px;">
                                                <?= h($hw['title']) ?>
                                            </strong>
                                            <span class="badge bg-info text-dark"><?= h($hw['type']) ?></span>
                                        </div>
                                        <div class="small text-muted mt-1">
                                            <i class="bi bi-tag me-1"></i><?= h($hw['subject']) ?> | Teacher: <?= h($hw['teacher_name']) ?>
                                        </div>
                                        <div class="d-flex justify-content-between align-items-center small text-muted mt-1">
                                            <span>Due: <?= $hw['due_date'] ? h(date('d M Y', strtotime($hw['due_date']))) : 'No due date' ?></span>
                                            <?php if (!empty($hw['filename_stored'])): ?>
                                                <a href="<?= BASE_URL ?>/download.php?file=<?= urlencode($hw['filename_stored']) ?>&amp;type=homework" class="text-success fw-bold text-decoration-none">
                                                    <i class="bi bi-download me-1"></i>Attachment
                                                </a>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
<?php endif; ?>

<?php include __DIR__ . '/../includes/footer.php'; ?>
