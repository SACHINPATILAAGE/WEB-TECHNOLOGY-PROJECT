<?php
/**
 * teacher/dashboard.php
 * Teacher Dashboard for Shrinath Vidyalay Grievance and Communication System.
 *
 * VIVA CONCEPTS IMPLEMENTED:
 *  1 – PHP Includes: header.php, footer.php, auth.php
 *  2 – Database / PDO: Prepared statements for stats and recent records
 *  3 – Session: Identifying logged-in teacher ($_SESSION['user_id'], $_SESSION['role'])
 *  5 – HTTP Methods: GET request to display overview dashboard
 *  7 – Output Sanitisation: h() used for all dynamic output (XSS defense)
 *  8 – Authorization: require_role(['teacher']) restricts access exclusively to staff
 * 10 – Logging: User access tracked
 */

require_once __DIR__ . '/../includes/auth.php';

// VIVA CONCEPT 8 – Authorization: Only teacher role is allowed
require_role(['teacher']);

$pdo = db();
$teacherId = (int)$_SESSION['user_id'];
$teacher = current_user();

// ── 1. Fetch Class and Section managed by Teacher ───────────────────────────
// Teachers may be assigned as class teachers to a specific class and section
$managedClass = $teacher['class_name'] ?? 'Not Assigned';
$managedSection = $teacher['section_name'] ?? '-';

// ── 2. Statistics Queries (PDO Prepared Statements) ─────────────────────────
// Pending Grievances assigned to this teacher
$stmtPending = $pdo->prepare(
    "SELECT COUNT(*) FROM grievances 
     WHERE assigned_to = ? AND status IN ('Submitted', 'Under Review', 'In Progress')"
);
$stmtPending->execute([$teacherId]);
$pendingGrievanceCount = (int)$stmtPending->fetchColumn();

// Resolved Grievances
$stmtResolved = $pdo->prepare(
    "SELECT COUNT(*) FROM grievances 
     WHERE assigned_to = ? AND status IN ('Resolved', 'Closed')"
);
$stmtResolved->execute([$teacherId]);
$resolvedGrievanceCount = (int)$stmtResolved->fetchColumn();

// Homework posted today
$stmtHwToday = $pdo->prepare(
    "SELECT COUNT(*) FROM homework 
     WHERE teacher_id = ? AND DATE(created_at) = CURDATE() AND is_active = 1"
);
$stmtHwToday->execute([$teacherId]);
$hwTodayCount = (int)$stmtHwToday->fetchColumn();

// Total Active Homework/Notes
$stmtHwTotal = $pdo->prepare(
    "SELECT COUNT(*) FROM homework 
     WHERE teacher_id = ? AND is_active = 1"
);
$stmtHwTotal->execute([$teacherId]);
$hwTotalCount = (int)$stmtHwTotal->fetchColumn();

// ── 3. Recent Grievances Needing Attention ──────────────────────────────────
// Pending grievances assigned to this teacher with student details
$stmtRecent = $pdo->prepare(
    "SELECT g.id, g.ticket_id, g.title, g.priority, g.status, g.created_at,
            u.name AS student_name, u.roll_number, c.name AS class_name, s.name AS section_name
     FROM grievances g
     JOIN users u ON u.id = g.user_id
     LEFT JOIN classes c ON c.id = u.class_id
     LEFT JOIN sections s ON s.id = u.section_id
     WHERE g.assigned_to = ? AND g.status IN ('Submitted', 'Under Review', 'In Progress')
     ORDER BY CASE g.priority 
                WHEN 'Critical' THEN 1 
                WHEN 'High' THEN 2 
                WHEN 'Medium' THEN 3 
                ELSE 4 
              END, g.created_at DESC
     LIMIT 5"
);
$stmtRecent->execute([$teacherId]);
$recentGrievances = $stmtRecent->fetchAll();

// ── 4. Recent Homework Posted by Teacher ────────────────────────────────────
$stmtRecentHw = $pdo->prepare(
    "SELECT h.id, h.title, h.subject, h.type, h.due_date, h.created_at,
            c.name AS class_name, s.name AS section_name
     FROM homework h
     LEFT JOIN classes c ON c.id = h.class_id
     LEFT JOIN sections s ON s.id = h.section_id
     WHERE h.teacher_id = ? AND h.is_active = 1
     ORDER BY h.created_at DESC
     LIMIT 4"
);
$stmtRecentHw->execute([$teacherId]);
$recentHomeworkList = $stmtRecentHw->fetchAll();

$pageTitle = 'Teacher Dashboard';
include __DIR__ . '/../includes/header.php';
?>

<div class="row mb-4 align-items-center">
    <div class="col-md-8">
        <h2 class="fw-bold mb-1">
            <i class="bi bi-person-workspace text-primary me-2"></i>Welcome, <?= h($teacher['name']) ?>!
        </h2>
        <p class="text-muted mb-0">
            <span class="badge bg-primary me-2"><i class="bi bi-award me-1"></i>Teacher</span>
            <strong>Class Teacher of:</strong> 
            <span class="badge bg-secondary"><?= h($managedClass) ?> - Section <?= h($managedSection) ?></span>
            <span class="ms-2 text-secondary">| Email: <?= h($teacher['email'] ?? 'N/A') ?></span>
        </p>
    </div>
    <div class="col-md-4 text-md-end mt-3 mt-md-0">
        <a href="<?= BASE_URL ?>/teacher/enter_complaint.php" class="btn btn-warning fw-bold shadow-sm">
            <i class="bi bi-pencil-square me-1"></i>Enter Student Complaint
        </a>
    </div>
</div>

<!-- ═══ STATS ROW ═══════════════════════════════════════════════════════════ -->
<!-- VIVA CONCEPT 2 – Database queries aggregate metrics for quick visibility -->
<div class="row g-3 mb-4">
    <div class="col-12 col-sm-6 col-xl-3">
        <div class="card stat-card red p-3 h-100">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <div class="text-muted small fw-semibold text-uppercase">Pending Grievances</div>
                    <div class="stat-number text-danger"><?= $pendingGrievanceCount ?></div>
                    <small class="text-muted">Awaiting your review</small>
                </div>
                <div class="stat-icon text-danger">
                    <i class="bi bi-exclamation-octagon"></i>
                </div>
            </div>
        </div>
    </div>
    <div class="col-12 col-sm-6 col-xl-3">
        <div class="card stat-card green p-3 h-100">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <div class="text-muted small fw-semibold text-uppercase">Resolved Cases</div>
                    <div class="stat-number text-success"><?= $resolvedGrievanceCount ?></div>
                    <small class="text-muted">Successfully closed</small>
                </div>
                <div class="stat-icon text-success">
                    <i class="bi bi-check-circle"></i>
                </div>
            </div>
        </div>
    </div>
    <div class="col-12 col-sm-6 col-xl-3">
        <div class="card stat-card yellow p-3 h-100">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <div class="text-muted small fw-semibold text-uppercase">Posted Today</div>
                    <div class="stat-number text-warning"><?= $hwTodayCount ?></div>
                    <small class="text-muted">Homework / Notes today</small>
                </div>
                <div class="stat-icon text-warning">
                    <i class="bi bi-calendar2-day"></i>
                </div>
            </div>
        </div>
    </div>
    <div class="col-12 col-sm-6 col-xl-3">
        <div class="card stat-card p-3 h-100">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <div class="text-muted small fw-semibold text-uppercase">Total Study Items</div>
                    <div class="stat-number text-primary"><?= $hwTotalCount ?></div>
                    <small class="text-muted">Active study materials</small>
                </div>
                <div class="stat-icon text-primary">
                    <i class="bi bi-journal-bookmark"></i>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- ═══ QUICK ACTION SHORTCUTS ══════════════════════════════════════════════ -->
<div class="card mb-4 border-0 shadow-sm">
    <div class="card-body p-3">
        <div class="row g-2 align-items-center">
            <div class="col-md-3">
                <span class="fw-bold text-secondary"><i class="bi bi-lightning-charge me-1"></i>Quick Actions:</span>
            </div>
            <div class="col-md-9 d-flex flex-wrap gap-2 justify-content-md-end">
                <a href="<?= BASE_URL ?>/teacher/homework.php?action=add" class="btn btn-outline-primary btn-sm">
                    <i class="bi bi-plus-circle me-1"></i>Post Homework / Notes
                </a>
                <a href="<?= BASE_URL ?>/teacher/grievances.php" class="btn btn-outline-danger btn-sm">
                    <i class="bi bi-inbox me-1"></i>View Assigned Grievances
                </a>
                <a href="<?= BASE_URL ?>/teacher/enter_complaint.php" class="btn btn-outline-warning text-dark btn-sm">
                    <i class="bi bi-file-earmark-plus me-1"></i>Enter Student Complaint (Paper Form)
                </a>
                <a href="<?= BASE_URL ?>/teacher/homework.php" class="btn btn-outline-secondary btn-sm">
                    <i class="bi bi-list-ul me-1"></i>Manage Study Material
                </a>
                <a href="<?= BASE_URL ?>/admin/biometric_attendance.php" class="btn btn-outline-success btn-sm">
                    <i class="bi bi-fingerprint me-1"></i>Biometric Attendance
                </a>
            </div>
        </div>
    </div>
</div>

<!-- ═══ MAIN DASHBOARD CONTENT: 2 COLUMNS ═══════════════════════════════════ -->
<div class="row g-4 mb-4">
    <!-- Left Column: Pending Grievances -->
    <div class="col-lg-7">
        <div class="card h-100">
            <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                <h5 class="card-title mb-0 fw-bold text-danger">
                    <i class="bi bi-shield-exclamation me-2"></i>Urgent Grievances Needing Attention
                </h5>
                <a href="<?= BASE_URL ?>/teacher/grievances.php?status=Pending" class="btn btn-sm btn-outline-danger">
                    View All
                </a>
            </div>
            <div class="card-body p-0">
                <?php if (empty($recentGrievances)): ?>
                    <div class="text-center py-5 text-muted">
                        <i class="bi bi-check2-circle text-success" style="font-size:3rem;"></i>
                        <p class="mt-2 mb-0">No pending grievances assigned to you right now. Great job!</p>
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>Ticket</th>
                                    <th>Student</th>
                                    <th>Title</th>
                                    <th>Priority</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($recentGrievances as $grv): ?>
                                    <tr>
                                        <td>
                                            <span class="badge bg-dark font-monospace"><?= h($grv['ticket_id']) ?></span>
                                            <div class="small text-muted"><?= h(time_ago($grv['created_at'])) ?></div>
                                        </td>
                                        <td>
                                            <strong><?= h($grv['student_name']) ?></strong>
                                            <div class="small text-muted">
                                                Roll: <?= h($grv['roll_number'] ?? 'N/A') ?> 
                                                (<?= h($grv['class_name'] ?? '') ?>-<?= h($grv['section_name'] ?? '') ?>)
                                            </div>
                                        </td>
                                        <td>
                                            <div class="fw-semibold text-truncate" style="max-width: 180px;">
                                                <?= h($grv['title']) ?>
                                            </div>
                                            <?= status_badge($grv['status']) ?>
                                        </td>
                                        <td>
                                            <?= priority_badge($grv['priority']) ?>
                                        </td>
                                        <td>
                                            <a href="<?= BASE_URL ?>/teacher/grievances.php?id=<?= (int)$grv['id'] ?>" 
                                               class="btn btn-sm btn-primary">
                                                <i class="bi bi-eye"></i> View &amp; Resolve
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
    </div>

    <!-- Right Column: Recent Homework / Announcements Posted -->
    <div class="col-lg-5">
        <div class="card h-100">
            <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                <h5 class="card-title mb-0 fw-bold text-primary">
                    <i class="bi bi-journal-text me-2"></i>Recent Material Posted
                </h5>
                <a href="<?= BASE_URL ?>/teacher/homework.php" class="btn btn-sm btn-outline-primary">
                    View All
                </a>
            </div>
            <div class="card-body">
                <?php if (empty($recentHomeworkList)): ?>
                    <div class="text-center py-4 text-muted">
                        <i class="bi bi-journal-x" style="font-size:2.5rem;"></i>
                        <p class="mt-2 mb-3">You have not posted any homework or notes yet.</p>
                        <a href="<?= BASE_URL ?>/teacher/homework.php?action=add" class="btn btn-sm btn-primary">
                            <i class="bi bi-plus-lg me-1"></i>Post First Item
                        </a>
                    </div>
                <?php else: ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($recentHomeworkList as $hw): ?>
                            <div class="list-group-item px-0 py-2 border-bottom">
                                <div class="d-flex w-100 justify-content-between align-items-center">
                                    <h6 class="mb-1 text-primary fw-bold"><?= h($hw['title']) ?></h6>
                                    <span class="badge bg-info text-dark"><?= h($hw['type']) ?></span>
                                </div>
                                <div class="small text-muted mb-1">
                                    <i class="bi bi-book me-1"></i><strong><?= h($hw['subject']) ?></strong> | 
                                    <?= h($hw['class_name'] ?? 'Class') ?> - <?= h($hw['section_name'] ?? 'Sec') ?>
                                </div>
                                <div class="d-flex justify-content-between align-items-center small text-muted">
                                    <span>
                                        <i class="bi bi-calendar-event me-1"></i>Due: 
                                        <?= $hw['due_date'] ? h(date('d M Y', strtotime($hw['due_date']))) : 'No due date' ?>
                                    </span>
                                    <a href="<?= BASE_URL ?>/teacher/homework.php?edit=<?= (int)$hw['id'] ?>" class="text-decoration-none">
                                        <i class="bi bi-pencil-square"></i> Edit
                                    </a>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="mt-3 text-center">
                        <a href="<?= BASE_URL ?>/teacher/homework.php?action=add" class="btn btn-outline-primary btn-sm w-100">
                            <i class="bi bi-plus-circle me-1"></i>Add New Homework / Notes
                        </a>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
