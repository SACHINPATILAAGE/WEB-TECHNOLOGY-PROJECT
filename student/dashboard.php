<?php
/**
 * dashboard.php - Student Portal Dashboard
 * Shrinath Vidyalay, Tarangphal
 *
 * VIVA CONCEPTS IMPLEMENTED:
 *  1 - PHP Includes: header.php, footer.php, auth.php, functions.php
 *  2 - Database / PDO: Prepared statements for stats, homework, and notification queries
 *  3 - Session Management: Student identity verification from active session
 *  7 - Output Sanitisation: h() helper used on all user data to prevent XSS
 *  8 - Role-Based Authorization: require_role(['student']) ensures only students access this page
 */

// ── Include authentication and application bootstrap ─────────────────────────
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

// VIVA CONCEPT 8: RBAC Authorization - Restrict this page strictly to students
require_role(['student']);

// Page metadata for header.php
$pageTitle = 'Student Dashboard';

// ── Fetch current student profile details ────────────────────────────────────
// current_user() uses PDO prepared statements to fetch class and section details
$student = current_user();
$studentId = $_SESSION['user_id'];
$classId   = $student['class_id'] ?? null;
$sectionId = $student['section_id'] ?? null;

$pdo = db();

// ── VIVA CONCEPT 2: Database Queries using PDO Prepared Statements ───────────
// 1. Grievance Statistics for Logged-in Student
// Total complaints
$stmtTotal = $pdo->prepare("SELECT COUNT(*) FROM grievances WHERE user_id = ?");
$stmtTotal->execute([$studentId]);
$totalComplaints = (int) $stmtTotal->fetchColumn();

// Pending complaints (Submitted, Under Review, In Progress)
$stmtPending = $pdo->prepare(
    "SELECT COUNT(*) FROM grievances 
     WHERE user_id = ? AND status IN ('Submitted', 'Under Review', 'In Progress')"
);
$stmtPending->execute([$studentId]);
$pendingComplaints = (int) $stmtPending->fetchColumn();

// Resolved / Closed complaints
$stmtResolved = $pdo->prepare(
    "SELECT COUNT(*) FROM grievances 
     WHERE user_id = ? AND status IN ('Resolved', 'Closed')"
);
$stmtResolved->execute([$studentId]);
$resolvedComplaints = (int) $stmtResolved->fetchColumn();

// 2. Fetch Recent Homework (Last 5 assignments/notes for student's class & section)
$recentHomework = [];
if ($classId) {
    $stmtHw = $pdo->prepare(
        "SELECT h.*, u.name AS teacher_name,
                (SELECT COUNT(*) FROM attachments a WHERE a.homework_id = h.id) AS has_attachment
         FROM homework h
         JOIN users u ON u.id = h.teacher_id
         WHERE h.class_id = ? 
           AND (h.section_id IS NULL OR h.section_id = ?)
           AND h.is_active = 1
         ORDER BY h.created_at DESC
         LIMIT 5"
    );
    $stmtHw->execute([$classId, $sectionId]);
    $recentHomework = $stmtHw->fetchAll();
}

// 3. Fetch Recent Notifications (Last 3)
$stmtNotif = $pdo->prepare(
    "SELECT * FROM notifications 
     WHERE user_id = ? 
     ORDER BY created_at DESC 
     LIMIT 3"
);
$stmtNotif->execute([$studentId]);
$recentNotifications = $stmtNotif->fetchAll();

// Include global header (VIVA CONCEPT 1: Modular includes)
include __DIR__ . '/../includes/header.php';
?>

<!-- ═══ WELCOME BANNER (Child-friendly design for Class 5-12) ═══════════════ -->
<div class="row mb-4">
    <div class="col-12">
        <div class="card bg-gradient border-0 shadow-sm text-white" 
             style="background: linear-gradient(135deg, #0d6efd 0%, #0dcaf0 100%); border-radius: 1.25rem;">
            <div class="card-body p-4 p-md-5">
                <div class="d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-3">
                    <div class="d-flex align-items-center gap-3">
                        <div class="bg-white text-primary rounded-circle d-flex align-items-center justify-content-center shadow-sm"
                             style="width: 70px; height: 70px; min-width: 70px; font-size: 2rem;">
                            <i class="bi bi-person-fill"></i>
                        </div>
                        <div>
                            <span class="badge bg-warning text-dark fw-bold mb-1 px-3 py-1">
                                <i class="bi bi-mortarboard-fill me-1"></i> Student Portal
                            </span>
                            <h2 class="fw-bold mb-1">
                                Namaste, <?= h($student['name'] ?? $_SESSION['name']) ?>! 👋
                            </h2>
                            <p class="mb-0 opacity-90 fs-5">
                                <strong>Class:</strong> <?= h($student['class_name'] ?? 'Not Assigned') ?> 
                                <?php if (!empty($student['section_name'])): ?>
                                    &bull; <strong>Division:</strong> <?= h($student['section_name']) ?>
                                <?php endif; ?>
                                <?php if (!empty($student['roll_number'])): ?>
                                    &bull; <strong>Roll No:</strong> <?= h($student['roll_number']) ?>
                                <?php endif; ?>
                            </p>
                        </div>
                    </div>
                    <div class="text-md-end">
                        <span class="badge bg-light text-dark fs-6 px-3 py-2 shadow-sm">
                            <i class="bi bi-calendar-event me-1 text-primary"></i> <?= date('l, d M Y') ?>
                        </span>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- ═══ QUICK ACTION BUTTONS (Large, colorful buttons for young students) ═══ -->
<div class="row g-3 mb-4">
    <div class="col-12 col-md-4">
        <a href="<?= BASE_URL ?>/student/submit_grievance.php" class="text-decoration-none">
            <div class="card h-100 border-0 shadow-sm bg-danger text-white hover-shadow" 
                 style="border-radius: 1rem; transition: transform 0.2s;">
                <div class="card-body p-4 d-flex align-items-center justify-content-between">
                    <div>
                        <span class="text-uppercase small fw-bold opacity-75">Need Help / Have an Issue?</span>
                        <h4 class="fw-bold mb-0 mt-1">Submit Complaint</h4>
                    </div>
                    <div class="bg-white bg-opacity-25 rounded-circle p-3 d-flex align-items-center justify-content-center"
                         style="width: 58px; height: 58px;">
                        <i class="bi bi-megaphone-fill fs-3 text-white"></i>
                    </div>
                </div>
            </div>
        </a>
    </div>

    <div class="col-12 col-md-4">
        <a href="<?= BASE_URL ?>/student/my_grievances.php" class="text-decoration-none">
            <div class="card h-100 border-0 shadow-sm bg-primary text-white hover-shadow" 
                 style="border-radius: 1rem; transition: transform 0.2s;">
                <div class="card-body p-4 d-flex align-items-center justify-content-between">
                    <div>
                        <span class="text-uppercase small fw-bold opacity-75">Check Complaint Status</span>
                        <h4 class="fw-bold mb-0 mt-1">My Complaints</h4>
                    </div>
                    <div class="bg-white bg-opacity-25 rounded-circle p-3 d-flex align-items-center justify-content-center"
                         style="width: 58px; height: 58px;">
                        <i class="bi bi-list-check fs-3 text-white"></i>
                    </div>
                </div>
            </div>
        </a>
    </div>

    <div class="col-12 col-md-4">
        <a href="<?= BASE_URL ?>/student/homework.php" class="text-decoration-none">
            <div class="card h-100 border-0 shadow-sm bg-success text-white hover-shadow" 
                 style="border-radius: 1rem; transition: transform 0.2s;">
                <div class="card-body p-4 d-flex align-items-center justify-content-between">
                    <div>
                        <span class="text-uppercase small fw-bold opacity-75">Daily Studies &amp; Notes</span>
                        <h4 class="fw-bold mb-0 mt-1">View Homework</h4>
                    </div>
                    <div class="bg-white bg-opacity-25 rounded-circle p-3 d-flex align-items-center justify-content-center"
                         style="width: 58px; height: 58px;">
                        <i class="bi bi-book-half fs-3 text-white"></i>
                    </div>
                </div>
            </div>
        </a>
    </div>
</div>

<!-- ═══ COMPLAINT STATS CARDS ════════════════════════════════════════════════ -->
<div class="row g-3 mb-4">
    <!-- Total Complaints -->
    <div class="col-12 col-md-4">
        <div class="card h-100 border-0 shadow-sm stat-card">
            <div class="card-body p-4 d-flex align-items-center justify-content-between">
                <div>
                    <h6 class="text-muted fw-bold text-uppercase mb-1">Total Complaints</h6>
                    <div class="stat-number text-primary"><?= $totalComplaints ?></div>
                    <small class="text-muted">Total issues raised by you</small>
                </div>
                <div class="stat-icon text-primary">
                    <i class="bi bi-folder2-open"></i>
                </div>
            </div>
        </div>
    </div>

    <!-- In Progress / Pending -->
    <div class="col-12 col-md-4">
        <div class="card h-100 border-0 shadow-sm stat-card yellow">
            <div class="card-body p-4 d-flex align-items-center justify-content-between">
                <div>
                    <h6 class="text-muted fw-bold text-uppercase mb-1">Pending Review</h6>
                    <div class="stat-number text-warning"><?= $pendingComplaints ?></div>
                    <small class="text-muted">Being checked by teachers/principal</small>
                </div>
                <div class="stat-icon text-warning">
                    <i class="bi bi-hourglass-split"></i>
                </div>
            </div>
        </div>
    </div>

    <!-- Resolved -->
    <div class="col-12 col-md-4">
        <div class="card h-100 border-0 shadow-sm stat-card green">
            <div class="card-body p-4 d-flex align-items-center justify-content-between">
                <div>
                    <h6 class="text-muted fw-bold text-uppercase mb-1">Resolved Issues</h6>
                    <div class="stat-number text-success"><?= $resolvedComplaints ?></div>
                    <small class="text-muted">Successfully solved</small>
                </div>
                <div class="stat-icon text-success">
                    <i class="bi bi-check-circle-fill"></i>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- ═══ RECENT HOMEWORK & NOTIFICATIONS SECTION ═══════════════════════════════ -->
<div class="row g-4 mb-4">
    <!-- Left Column: Recent Homework (Last 5) -->
    <div class="col-12 col-lg-7">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white border-0 py-3 d-flex align-items-center justify-content-between">
                <h5 class="fw-bold mb-0 text-dark">
                    <i class="bi bi-journal-text text-primary me-2"></i> Recent Homework &amp; Notes
                </h5>
                <a href="<?= BASE_URL ?>/student/homework.php" class="btn btn-sm btn-outline-primary fw-bold">
                    View All <i class="bi bi-arrow-right"></i>
                </a>
            </div>
            <div class="card-body p-3">
                <?php if (empty($recentHomework)): ?>
                    <div class="text-center py-5 text-muted">
                        <i class="bi bi-cup-hot fs-1 d-block mb-2 text-secondary opacity-50"></i>
                        <p class="mb-0 fw-semibold">No homework or study notes posted yet!</p>
                        <small>Enjoy your study time or check back later.</small>
                    </div>
                <?php else: ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($recentHomework as $hw): ?>
                            <?php 
                                $isOverdue = (!empty($hw['due_date']) && strtotime($hw['due_date']) < strtotime(date('Y-m-d')) && $hw['type'] === 'Homework');
                                $typeBadgeColor = match($hw['type']) {
                                    'Homework' => 'primary',
                                    'Notes'    => 'success',
                                    'Announcement' => 'info',
                                    default    => 'secondary'
                                };
                            ?>
                            <div class="list-group-item px-3 py-3 border-bottom d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-2">
                                <div class="me-sm-2">
                                    <div class="d-flex align-items-center gap-2 mb-1">
                                        <span class="badge bg-<?= $typeBadgeColor ?>"><?= h($hw['type']) ?></span>
                                        <span class="badge bg-light text-dark border"><?= h($hw['subject']) ?></span>
                                        <?php if ($hw['has_attachment'] > 0): ?>
                                            <span class="badge bg-secondary-subtle text-secondary border">
                                                <i class="bi bi-paperclip"></i> Attachment
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                    <h6 class="fw-bold mb-1 text-dark"><?= h($hw['title']) ?></h6>
                                    <small class="text-muted">
                                        <i class="bi bi-person me-1"></i> Teacher: <?= h($hw['teacher_name']) ?>
                                    </small>
                                </div>
                                <div class="text-sm-end text-nowrap">
                                    <?php if (!empty($hw['due_date'])): ?>
                                        <div class="small <?= $isOverdue ? 'text-danger fw-bold' : 'text-muted' ?>">
                                            <i class="bi bi-alarm me-1"></i> Due: <?= date('d M Y', strtotime($hw['due_date'])) ?>
                                            <?php if ($isOverdue): ?>
                                                <span class="badge bg-danger ms-1">Overdue</span>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                                    <a href="<?= BASE_URL ?>/student/homework.php?type=<?= urlencode($hw['type']) ?>" 
                                       class="btn btn-sm btn-light border mt-2">
                                        Read More
                                    </a>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Right Column: Recent Notifications (Last 3) -->
    <div class="col-12 col-lg-5">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white border-0 py-3 d-flex align-items-center justify-content-between">
                <h5 class="fw-bold mb-0 text-dark">
                    <i class="bi bi-bell-fill text-warning me-2"></i> Recent Notifications
                </h5>
                <a href="<?= BASE_URL ?>/notifications.php" class="btn btn-sm btn-outline-secondary">
                    All Notices
                </a>
            </div>
            <div class="card-body p-3">
                <?php if (empty($recentNotifications)): ?>
                    <div class="text-center py-5 text-muted">
                        <i class="bi bi-bell-slash fs-1 d-block mb-2 text-secondary opacity-50"></i>
                        <p class="mb-0 fw-semibold">No recent notifications</p>
                        <small>You're all caught up!</small>
                    </div>
                <?php else: ?>
                    <div class="d-flex flex-column gap-3">
                        <?php foreach ($recentNotifications as $notif): ?>
                            <div class="p-3 rounded border <?= $notif['is_read'] ? 'bg-light' : 'bg-white border-primary shadow-sm' ?>">
                                <div class="d-flex justify-content-between align-items-start mb-1">
                                    <h6 class="fw-bold mb-0 <?= $notif['is_read'] ? 'text-secondary' : 'text-primary' ?>">
                                        <?= h($notif['title']) ?>
                                    </h6>
                                    <span class="badge bg-light text-muted border" style="font-size: 0.75rem;">
                                        <?= time_ago($notif['created_at']) ?>
                                    </span>
                                </div>
                                <p class="text-muted small mb-2"><?= h($notif['message']) ?></p>
                                <?php if (!empty($notif['link'])): ?>
                                    <a href="<?= h($notif['link']) ?>" class="btn btn-xs btn-outline-primary py-0 px-2 small">
                                        View Details &raquo;
                                    </a>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php
// Include global footer (VIVA CONCEPT 1: Modular includes)
include __DIR__ . '/../includes/footer.php';
?>
