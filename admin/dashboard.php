<?php
/**
 * admin/dashboard.php
 * Administrative Dashboard for Shrinath Vidyalay Grievance & Communication System.
 * Accessible by: admin, principal
 *
 * VIVA CONCEPTS IMPLEMENTED:
 *  1  – Modular Includes (auth.php, header.php, footer.php)
 *  2  – PDO Prepared Statements & Aggregations
 *  3  – Session Management & Role Verification
 *  7  – Output Sanitization via h()
 *  8  – Role-Based Access Control (RBAC) via require_role()
 *  10 – Activity Logging & Automated Escalation Execution
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

// VIVA CONCEPT 8: RBAC Authorization - Only Admins and Principals allowed
require_role(['admin', 'principal']);

$pageTitle = 'Admin Dashboard';
$pdo = db();

// Run automatic escalation engine on dashboard load (checks stale grievances > ESCALATION_DAYS)
check_escalations();

// ── 1. Fetch Grievance Metric Summaries ───────────────────────────────────────
// VIVA CONCEPT 2: PDO Prepared Statements with aggregate queries
$stmtGrievanceStats = $pdo->prepare("
    SELECT 
        COUNT(*) AS total_count,
        SUM(CASE WHEN status IN ('Submitted', 'Under Review') THEN 1 ELSE 0 END) AS pending_count,
        SUM(CASE WHEN status = 'In Progress' THEN 1 ELSE 0 END) AS in_progress_count,
        SUM(CASE WHEN status = 'Resolved' THEN 1 ELSE 0 END) AS resolved_count,
        SUM(CASE WHEN status = 'Rejected' THEN 1 ELSE 0 END) AS rejected_count,
        SUM(CASE WHEN status = 'Closed' THEN 1 ELSE 0 END) AS closed_count,
        SUM(CASE WHEN escalated = 1 THEN 1 ELSE 0 END) AS escalated_count
    FROM grievances
");
$stmtGrievanceStats->execute();
$stats = $stmtGrievanceStats->fetch() ?: [];

$totalGrievances  = (int)($stats['total_count'] ?? 0);
$pendingCount     = (int)($stats['pending_count'] ?? 0);
$inProgressCount  = (int)($stats['in_progress_count'] ?? 0);
$resolvedCount    = (int)($stats['resolved_count'] ?? 0);
$rejectedCount    = (int)($stats['rejected_count'] ?? 0);
$closedCount      = (int)($stats['closed_count'] ?? 0);
$escalatedCount   = (int)($stats['escalated_count'] ?? 0);

// Average Resolution Time for Resolved complaints (in days)
$stmtAvgTime = $pdo->prepare("
    SELECT AVG(DATEDIFF(updated_at, created_at)) AS avg_days
    FROM grievances
    WHERE status IN ('Resolved', 'Closed')
");
$stmtAvgTime->execute();
$avgDays = $stmtAvgTime->fetchColumn();
$avgResolutionTime = ($avgDays !== null && $avgDays !== false) ? round((float)$avgDays, 1) : 0;

// ── 2. User Distribution by Role ─────────────────────────────────────────────
$stmtUsersByRole = $pdo->prepare("
    SELECT role, COUNT(*) AS cnt 
    FROM users 
    GROUP BY role
");
$stmtUsersByRole->execute();
$userCountsByRole = [
    'student'   => 0,
    'parent'    => 0,
    'teacher'   => 0,
    'principal' => 0,
    'admin'     => 0
];
while ($row = $stmtUsersByRole->fetch()) {
    $userCountsByRole[$row['role']] = (int)$row['cnt'];
}
$totalUsers = array_sum($userCountsByRole);

// ── 3. Grievances by Category ────────────────────────────────────────────────
$stmtCatStats = $pdo->prepare("
    SELECT c.name, COUNT(g.id) AS total_grievances,
           SUM(CASE WHEN g.status IN ('Resolved', 'Closed') THEN 1 ELSE 0 END) AS resolved_count
    FROM categories c
    LEFT JOIN grievances g ON g.category_id = c.id
    GROUP BY c.id, c.name
    ORDER BY total_grievances DESC
");
$stmtCatStats->execute();
$categoryStats = $stmtCatStats->fetchAll();

// ── 4. Recent Unresolved Grievances ──────────────────────────────────────────
$stmtRecent = $pdo->prepare("
    SELECT g.id, g.ticket_id, g.title, g.priority, g.status, g.created_at, g.is_anonymous, g.escalated,
           u.name AS student_name,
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
    WHERE g.status NOT IN ('Resolved', 'Closed', 'Rejected')
    ORDER BY 
        CASE g.priority 
            WHEN 'Critical' THEN 1 
            WHEN 'High' THEN 2 
            WHEN 'Medium' THEN 3 
            WHEN 'Low' THEN 4 
            ELSE 5 
        END ASC,
        g.created_at DESC
    LIMIT 10
");
$stmtRecent->execute();
$recentGrievances = $stmtRecent->fetchAll();

// VIVA CONCEPT 1: Include header.php
require_once __DIR__ . '/../includes/header.php';
?>

<div class="row align-items-center mb-4">
    <div class="col-md-8">
        <h2 class="fw-bold mb-1">
            <i class="bi bi-speedometer2 text-primary me-2"></i>Administration Dashboard
        </h2>
        <p class="text-muted mb-0">
            Welcome back, <strong><?= h($_SESSION['name']) ?></strong> (<?= h(ucfirst($_SESSION['role'])) ?>) &mdash; 
            Shrinath Vidyalay Grievance Monitoring & Control Center.
        </p>
    </div>
    <div class="col-md-4 text-md-end mt-3 mt-md-0">
        <a href="<?= BASE_URL ?>/admin/grievances.php" class="btn btn-primary me-2">
            <i class="bi bi-inbox-fill me-1"></i> View All Complaints
        </a>
        <a href="<?= BASE_URL ?>/admin/reports.php" class="btn btn-outline-secondary">
            <i class="bi bi-bar-chart-line me-1"></i> Reports
        </a>
    </div>
</div>

<?php if ($escalatedCount > 0): ?>
    <div class="alert alert-warning border-warning shadow-sm d-flex align-items-center" role="alert">
        <i class="bi bi-exclamation-triangle-fill fs-3 text-warning me-3"></i>
        <div>
            <strong>Attention:</strong> There are <strong><?= h($escalatedCount) ?></strong> grievance(s) currently marked as 
            <span class="badge bg-danger">Escalated</span> requiring high-priority principal/administrative intervention!
            <a href="<?= BASE_URL ?>/admin/grievances.php?status=Under+Review" class="alert-link ms-2">Review Escalated Items &rarr;</a>
        </div>
    </div>
<?php endif; ?>

<!-- ═══ STATS CARDS ROW ════════════════════════════════════════════════════ -->
<div class="row g-3 mb-4">
    <div class="col-xl-2 col-md-4 col-sm-6">
        <div class="card stat-card h-100 p-3">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <span class="text-muted small fw-semibold text-uppercase">Total Grievances</span>
                    <div class="stat-number text-primary"><?= h($totalGrievances) ?></div>
                </div>
                <div class="stat-icon text-primary"><i class="bi bi-journal-text"></i></div>
            </div>
            <small class="text-muted mt-2 d-block">All recorded tickets</small>
        </div>
    </div>

    <div class="col-xl-2 col-md-4 col-sm-6">
        <div class="card stat-card red h-100 p-3">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <span class="text-muted small fw-semibold text-uppercase">Pending / Review</span>
                    <div class="stat-number text-danger"><?= h($pendingCount) ?></div>
                </div>
                <div class="stat-icon text-danger"><i class="bi bi-hourglass-split"></i></div>
            </div>
            <small class="text-muted mt-2 d-block">Awaiting resolution</small>
        </div>
    </div>

    <div class="col-xl-2 col-md-4 col-sm-6">
        <div class="card stat-card yellow h-100 p-3">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <span class="text-muted small fw-semibold text-uppercase">In Progress</span>
                    <div class="stat-number text-warning"><?= h($inProgressCount) ?></div>
                </div>
                <div class="stat-icon text-warning"><i class="bi bi-gear-wide-connected"></i></div>
            </div>
            <small class="text-muted mt-2 d-block">Under active investigation</small>
        </div>
    </div>

    <div class="col-xl-2 col-md-4 col-sm-6">
        <div class="card stat-card green h-100 p-3">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <span class="text-muted small fw-semibold text-uppercase">Resolved</span>
                    <div class="stat-number text-success"><?= h($resolvedCount) ?></div>
                </div>
                <div class="stat-icon text-success"><i class="bi bi-check2-circle"></i></div>
            </div>
            <small class="text-muted mt-2 d-block"><?= $totalGrievances > 0 ? round(($resolvedCount / $totalGrievances) * 100, 1) : 0 ?>% resolution rate</small>
        </div>
    </div>

    <div class="col-xl-2 col-md-4 col-sm-6">
        <div class="card stat-card red h-100 p-3">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <span class="text-muted small fw-semibold text-uppercase">Rejected</span>
                    <div class="stat-number text-secondary"><?= h($rejectedCount) ?></div>
                </div>
                <div class="stat-icon text-secondary"><i class="bi bi-x-circle"></i></div>
            </div>
            <small class="text-muted mt-2 d-block">Invalid or out-of-scope</small>
        </div>
    </div>

    <div class="col-xl-2 col-md-4 col-sm-6">
        <div class="card stat-card h-100 p-3">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <span class="text-muted small fw-semibold text-uppercase">Avg Resolution</span>
                    <div class="stat-number text-info"><?= h($avgResolutionTime) ?> <span class="fs-6 fw-normal">days</span></div>
                </div>
                <div class="stat-icon text-info"><i class="bi bi-stopwatch"></i></div>
            </div>
            <small class="text-muted mt-2 d-block">DATEDIFF resolution metric</small>
        </div>
    </div>
</div>

<!-- ═══ USER BREAKDOWN & QUICK LINKS ═══════════════════════════════════════ -->
<div class="row g-3 mb-4">
    <!-- User Demographics -->
    <div class="col-lg-7">
        <div class="card h-100 shadow-sm">
            <div class="card-header bg-white py-3 border-0 d-flex justify-content-between align-items-center">
                <h5 class="fw-bold mb-0 text-dark">
                    <i class="bi bi-people-fill text-primary me-2"></i>User Base Demographics
                </h5>
                <span class="badge bg-primary fs-6"><?= h($totalUsers) ?> Active Users</span>
            </div>
            <div class="card-body">
                <div class="row g-2 text-center">
                    <div class="col-sm col-6">
                        <div class="p-3 bg-light rounded-3">
                            <i class="bi bi-mortarboard fs-3 text-primary d-block mb-1"></i>
                            <span class="d-block text-muted small fw-bold">Students</span>
                            <span class="fs-4 fw-bold text-dark"><?= h($userCountsByRole['student']) ?></span>
                        </div>
                    </div>
                    <div class="col-sm col-6">
                        <div class="p-3 bg-light rounded-3">
                            <i class="bi bi-person-heart fs-3 text-success d-block mb-1"></i>
                            <span class="d-block text-muted small fw-bold">Parents</span>
                            <span class="fs-4 fw-bold text-dark"><?= h($userCountsByRole['parent']) ?></span>
                        </div>
                    </div>
                    <div class="col-sm col-6">
                        <div class="p-3 bg-light rounded-3">
                            <i class="bi bi-briefcase fs-3 text-warning d-block mb-1"></i>
                            <span class="d-block text-muted small fw-bold">Teachers</span>
                            <span class="fs-4 fw-bold text-dark"><?= h($userCountsByRole['teacher']) ?></span>
                        </div>
                    </div>
                    <div class="col-sm col-6">
                        <div class="p-3 bg-light rounded-3">
                            <i class="bi bi-person-badge fs-3 text-info d-block mb-1"></i>
                            <span class="d-block text-muted small fw-bold">Principals</span>
                            <span class="fs-4 fw-bold text-dark"><?= h($userCountsByRole['principal']) ?></span>
                        </div>
                    </div>
                    <div class="col-sm col-12">
                        <div class="p-3 bg-light rounded-3">
                            <i class="bi bi-shield-lock fs-3 text-danger d-block mb-1"></i>
                            <span class="d-block text-muted small fw-bold">Admins</span>
                            <span class="fs-4 fw-bold text-dark"><?= h($userCountsByRole['admin']) ?></span>
                        </div>
                    </div>
                </div>

                <div class="mt-4">
                    <small class="text-muted fw-bold d-block mb-2">User Distribution Share</small>
                    <div class="progress" style="height: 14px;">
                        <?php 
                        $stuPct = $totalUsers > 0 ? round(($userCountsByRole['student'] / $totalUsers) * 100, 1) : 0;
                        $parPct = $totalUsers > 0 ? round(($userCountsByRole['parent'] / $totalUsers) * 100, 1) : 0;
                        $teaPct = $totalUsers > 0 ? round(($userCountsByRole['teacher'] / $totalUsers) * 100, 1) : 0;
                        $priPct = $totalUsers > 0 ? round(($userCountsByRole['principal'] / $totalUsers) * 100, 1) : 0;
                        $admPct = $totalUsers > 0 ? round(($userCountsByRole['admin'] / $totalUsers) * 100, 1) : 0;
                        ?>
                        <div class="progress-bar bg-primary" role="progressbar" style="width: <?= $stuPct ?>%" title="Students: <?= $stuPct ?>%"></div>
                        <div class="progress-bar bg-success" role="progressbar" style="width: <?= $parPct ?>%" title="Parents: <?= $parPct ?>%"></div>
                        <div class="progress-bar bg-warning" role="progressbar" style="width: <?= $teaPct ?>%" title="Teachers: <?= $teaPct ?>%"></div>
                        <div class="progress-bar bg-info" role="progressbar" style="width: <?= $priPct ?>%" title="Principals: <?= $priPct ?>%"></div>
                        <div class="progress-bar bg-danger" role="progressbar" style="width: <?= $admPct ?>%" title="Admins: <?= $admPct ?>%"></div>
                    </div>
                    <div class="d-flex justify-content-between small text-muted mt-2">
                        <span><span class="badge bg-primary">&nbsp;</span> Student</span>
                        <span><span class="badge bg-success">&nbsp;</span> Parent</span>
                        <span><span class="badge bg-warning">&nbsp;</span> Teacher</span>
                        <span><span class="badge bg-info">&nbsp;</span> Principal</span>
                        <span><span class="badge bg-danger">&nbsp;</span> Admin</span>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Admin Quick Actions Panel -->
    <div class="col-lg-5">
        <div class="card h-100 shadow-sm">
            <div class="card-header bg-white py-3 border-0">
                <h5 class="fw-bold mb-0 text-dark">
                    <i class="bi bi-grid-fill text-primary me-2"></i>System Modules
                </h5>
            </div>
            <div class="card-body">
                <div class="row g-2">
                    <div class="col-6">
                        <a href="<?= BASE_URL ?>/admin/grievances.php" class="btn btn-outline-primary w-100 text-start py-2 d-flex align-items-center">
                            <i class="bi bi-clipboard2-check fs-4 me-2"></i>
                            <div>
                                <span class="d-block fw-bold">Grievances</span>
                                <small class="text-muted d-block" style="font-size:0.75rem">Manage tickets</small>
                            </div>
                        </a>
                    </div>
                    <?php if ($_SESSION['role'] === 'admin'): ?>
                    <div class="col-6">
                        <a href="<?= BASE_URL ?>/admin/users.php" class="btn btn-outline-success w-100 text-start py-2 d-flex align-items-center">
                            <i class="bi bi-people-fill fs-4 me-2"></i>
                            <div>
                                <span class="d-block fw-bold">Users</span>
                                <small class="text-muted d-block" style="font-size:0.75rem">CRUD all roles</small>
                            </div>
                        </a>
                    </div>
                    <div class="col-6">
                        <a href="<?= BASE_URL ?>/admin/classes.php" class="btn btn-outline-secondary w-100 text-start py-2 d-flex align-items-center">
                            <i class="bi bi-buildings fs-4 me-2"></i>
                            <div>
                                <span class="d-block fw-bold">Classes</span>
                                <small class="text-muted d-block" style="font-size:0.75rem">Classes & Divs</small>
                            </div>
                        </a>
                    </div>
                    <div class="col-6">
                        <a href="<?= BASE_URL ?>/admin/categories.php" class="btn btn-outline-warning w-100 text-start py-2 d-flex align-items-center">
                            <i class="bi bi-tags-fill fs-4 me-2"></i>
                            <div>
                                <span class="d-block fw-bold">Categories</span>
                                <small class="text-muted d-block" style="font-size:0.75rem">Routing & SLA</small>
                            </div>
                        </a>
                    </div>
                    <div class="col-6">
                        <a href="<?= BASE_URL ?>/admin/activity_log.php" class="btn btn-outline-dark w-100 text-start py-2 d-flex align-items-center">
                            <i class="bi bi-journal-code fs-4 me-2"></i>
                            <div>
                                <span class="d-block fw-bold">Logs</span>
                                <small class="text-muted d-block" style="font-size:0.75rem">Audit trail</small>
                            </div>
                        </a>
                    </div>
                    <?php endif; ?>
                    <div class="col-6">
                        <a href="<?= BASE_URL ?>/admin/notifications.php" class="btn btn-outline-info w-100 text-start py-2 d-flex align-items-center">
                            <i class="bi bi-send-fill fs-4 me-2"></i>
                            <div>
                                <span class="d-block fw-bold">Broadcast</span>
                                <small class="text-muted d-block" style="font-size:0.75rem">Push alerts</small>
                            </div>
                        </a>
                    </div>
                    <div class="col-6">
                        <a href="<?= BASE_URL ?>/admin/biometric_attendance.php" class="btn btn-outline-primary w-100 text-start py-2 d-flex align-items-center">
                            <i class="bi bi-fingerprint fs-4 me-2"></i>
                            <div>
                                <span class="d-block fw-bold">Biometric Attendance</span>
                                <small class="text-muted d-block" style="font-size:0.75rem">Import &amp; reports</small>
                            </div>
                        </a>
                    </div>
                    <div class="col-6">
                        <a href="<?= BASE_URL ?>/admin/reports.php" class="btn btn-outline-danger w-100 text-start py-2 d-flex align-items-center">
                            <i class="bi bi-pie-chart-fill fs-4 me-2"></i>
                            <div>
                                <span class="d-block fw-bold">Analytics &amp; Reports</span>
                                <small class="text-muted d-block" style="font-size:0.75rem">Monthly metrics, SLAs &amp; response rates</small>
                            </div>
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- ═══ CATEGORIES OVERVIEW & RECENT GRIEVANCES ═════════════════════════════ -->
<div class="row g-4 mb-4">
    <!-- Category Distribution Table -->
    <div class="col-lg-5">
        <div class="card h-100 shadow-sm">
            <div class="card-header bg-white py-3 border-0 d-flex justify-content-between align-items-center">
                <h5 class="fw-bold mb-0 text-dark">
                    <i class="bi bi-pie-chart-fill text-primary me-2"></i>Grievances by Category
                </h5>
                <?php if ($_SESSION['role'] === 'admin'): ?>
                <a href="<?= BASE_URL ?>/admin/categories.php" class="btn btn-sm btn-outline-primary">Manage</a>
                <?php endif; ?>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Category</th>
                                <th class="text-center">Total</th>
                                <th class="text-center">Resolved</th>
                                <th>Resolution %</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($categoryStats)): ?>
                                <tr>
                                    <td colspan="4" class="text-center text-muted py-3">No categories defined.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($categoryStats as $c): ?>
                                    <?php 
                                    $cTotal = (int)$c['total_grievances'];
                                    $cResolved = (int)$c['resolved_count'];
                                    $cPct = $cTotal > 0 ? round(($cResolved / $cTotal) * 100) : 0;
                                    ?>
                                    <tr>
                                        <td class="fw-semibold"><?= h($c['name']) ?></td>
                                        <td class="text-center"><span class="badge bg-secondary"><?= h($cTotal) ?></span></td>
                                        <td class="text-center"><span class="badge bg-success"><?= h($cResolved) ?></span></td>
                                        <td style="min-width: 120px;">
                                            <div class="d-flex align-items-center gap-2">
                                                <div class="progress flex-grow-1" style="height: 8px;">
                                                    <div class="progress-bar bg-success" style="width: <?= $cPct ?>%"></div>
                                                </div>
                                                <small class="text-muted"><?= $cPct ?>%</small>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- Recent Unresolved Grievances -->
    <div class="col-lg-7">
        <div class="card h-100 shadow-sm">
            <div class="card-header bg-white py-3 border-0 d-flex justify-content-between align-items-center">
                <h5 class="fw-bold mb-0 text-dark">
                    <i class="bi bi-clock-history text-danger me-2"></i>Recent Unresolved Grievances
                </h5>
                <a href="<?= BASE_URL ?>/admin/grievances.php" class="btn btn-sm btn-outline-primary">View All</a>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Ticket</th>
                                <th>Complainant</th>
                                <th>Category</th>
                                <th>Priority</th>
                                <th>Status</th>
                                <th class="text-end">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($recentGrievances)): ?>
                                <tr>
                                    <td colspan="6" class="text-center text-success py-4">
                                        <i class="bi bi-check-circle-fill fs-3 d-block mb-2"></i>
                                        Great job! No unresolved complaints at this moment.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($recentGrievances as $rg): ?>
                                    <tr>
                                        <td>
                                            <a href="<?= BASE_URL ?>/admin/grievances.php?view_id=<?= (int)$rg['id'] ?>" class="fw-bold text-decoration-none">
                                                <?= h($rg['ticket_id']) ?>
                                            </a>
                                            <?php if ((int)$rg['escalated'] === 1): ?>
                                                <span class="badge bg-danger ms-1" title="Escalated to Principal">ESC</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ((int)$rg['is_anonymous'] === 1): ?>
                                                <span class="badge bg-secondary"><i class="bi bi-incognito"></i> Anonymous</span>
                                            <?php else: ?>
                                                <span class="fw-semibold"><?= h($rg['student_name']) ?></span>
                                                <?php if (!empty($rg['class_name'])): ?>
                                                    <small class="text-muted d-block">
                                                        <?= h($rg['class_name']) ?> <?= h($rg['section_name'] ?? '') ?>
                                                    </small>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                        </td>
                                        <td><small class="text-muted"><?= h($rg['category_name']) ?></small></td>
                                        <td><?= priority_badge($rg['priority']) ?></td>
                                        <td><?= status_badge($rg['status']) ?></td>
                                        <td class="text-end">
                                            <a href="<?= BASE_URL ?>/admin/grievances.php?view_id=<?= (int)$rg['id'] ?>" class="btn btn-sm btn-primary">
                                                <i class="bi bi-eye"></i> Manage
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
    </div>
</div>

<?php
// VIVA CONCEPT 1: Include footer.php
require_once __DIR__ . '/../includes/footer.php';
