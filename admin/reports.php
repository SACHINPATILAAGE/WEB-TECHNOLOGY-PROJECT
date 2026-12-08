<?php
/**
 * admin/reports.php
 * Institutional Analytics & Performance Reporting.
 * Accessible by: admin, principal
 *
 * VIVA CONCEPTS IMPLEMENTED:
 *  1  – Modular Architecture & Reusable Layouts (header.php, footer.php)
 *  2  – Advanced SQL Aggregations & Analytics (DATEDIFF, GROUP BY, Monthly Trends)
 *  3  – Session State Management
 *  7  – Output Sanitization & Protection via h()
 *  8  – Role-Based Access Control (require_role(['admin', 'principal']))
 *  10 – Administrative Accountability & Audit Metrics
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

// VIVA CONCEPT 8: RBAC Authorization
require_role(['admin', 'principal']);

$pdo = db();

// ═══════════════════════════════════════════════════════════════════════════
// 1. RESOLUTION TIME REPORT (BY PRIORITY & OVERALL)
// ═══════════════════════════════════════════════════════════════════════════
// VIVA CONCEPT 2: PDO Aggregations with DATEDIFF
$stmtResStats = $pdo->prepare("
    SELECT 
        priority,
        COUNT(*) AS resolved_count,
        ROUND(AVG(DATEDIFF(updated_at, created_at)), 1) AS avg_days,
        MIN(DATEDIFF(updated_at, created_at)) AS min_days,
        MAX(DATEDIFF(updated_at, created_at)) AS max_days
    FROM grievances
    WHERE status IN ('Resolved', 'Closed')
    GROUP BY priority
    ORDER BY 
        CASE priority 
            WHEN 'Critical' THEN 1 
            WHEN 'High' THEN 2 
            WHEN 'Medium' THEN 3 
            WHEN 'Low' THEN 4 
            ELSE 5 
        END ASC
");
$stmtResStats->execute();
$resolutionByPriority = $stmtResStats->fetchAll();

// Overall Resolution Averages
$stmtOverall = $pdo->prepare("
    SELECT 
        COUNT(*) AS total_resolved,
        ROUND(AVG(DATEDIFF(updated_at, created_at)), 1) AS avg_overall_days,
        MIN(DATEDIFF(updated_at, created_at)) AS min_overall,
        MAX(DATEDIFF(updated_at, created_at)) AS max_overall
    FROM grievances
    WHERE status IN ('Resolved', 'Closed')
");
$stmtOverall->execute();
$overallRes = $stmtOverall->fetch() ?: [];

// ═══════════════════════════════════════════════════════════════════════════
// 2. GRIEVANCES BY MONTH (LAST 12 MONTHS TREND)
// ═══════════════════════════════════════════════════════════════════════════
$stmtMonthly = $pdo->prepare("
    SELECT 
        DATE_FORMAT(created_at, '%Y-%m') AS month_key,
        DATE_FORMAT(created_at, '%M %Y') AS month_label,
        COUNT(*) AS total_filed,
        SUM(CASE WHEN status IN ('Resolved', 'Closed') THEN 1 ELSE 0 END) AS resolved_count,
        SUM(CASE WHEN status NOT IN ('Resolved', 'Closed', 'Rejected') THEN 1 ELSE 0 END) AS pending_count
    FROM grievances
    WHERE created_at >= DATE_SUB(NOW(), INTERVAL 12 MONTH)
    GROUP BY month_key, month_label
    ORDER BY month_key DESC
");
$stmtMonthly->execute();
$monthlyTrends = $stmtMonthly->fetchAll();

// Maximum monthly filed for calculating relative bar widths
$maxMonthlyFiled = 1;
foreach ($monthlyTrends as $m) {
    if ((int)$m['total_filed'] > $maxMonthlyFiled) {
        $maxMonthlyFiled = (int)$m['total_filed'];
    }
}

// ═══════════════════════════════════════════════════════════════════════════
// 3. MOST COMMON CATEGORIES (DISTRIBUTION & SLA SATISFACTION)
// ═══════════════════════════════════════════════════════════════════════════
$stmtCatRanking = $pdo->prepare("
    SELECT 
        c.name,
        COUNT(g.id) AS total_count,
        SUM(CASE WHEN g.status IN ('Resolved', 'Closed') THEN 1 ELSE 0 END) AS resolved_count,
        SUM(CASE WHEN g.escalated = 1 THEN 1 ELSE 0 END) AS escalated_count,
        ROUND(AVG(CASE WHEN g.status IN ('Resolved', 'Closed') THEN DATEDIFF(g.updated_at, g.created_at) ELSE NULL END), 1) AS avg_resolution_days
    FROM categories c
    LEFT JOIN grievances g ON g.category_id = c.id
    GROUP BY c.id, c.name
    ORDER BY total_count DESC
");
$stmtCatRanking->execute();
$categoryRankings = $stmtCatRanking->fetchAll();

$totalAllGrievances = array_sum(array_column($categoryRankings, 'total_count')) ?: 1;

// ═══════════════════════════════════════════════════════════════════════════
// 4. TEACHER / STAFF RESPONSE & RESOLUTION EFFICIENCY
// ═══════════════════════════════════════════════════════════════════════════
$stmtStaffPerf = $pdo->prepare("
    SELECT 
        u.id, u.name, u.role,
        COUNT(g.id) AS total_assigned,
        SUM(CASE WHEN g.status IN ('Resolved', 'Closed') THEN 1 ELSE 0 END) AS total_resolved,
        SUM(CASE WHEN g.status NOT IN ('Resolved', 'Closed', 'Rejected') THEN 1 ELSE 0 END) AS pending_count,
        ROUND(AVG(CASE WHEN g.status IN ('Resolved', 'Closed') THEN DATEDIFF(g.updated_at, g.created_at) ELSE NULL END), 1) AS avg_days_to_resolve
    FROM users u
    JOIN grievances g ON g.assigned_to = u.id
    WHERE u.role IN ('teacher', 'principal', 'admin')
    GROUP BY u.id, u.name, u.role
    ORDER BY total_resolved DESC, avg_days_to_resolve ASC
");
$stmtStaffPerf->execute();
$staffPerformance = $stmtStaffPerf->fetchAll();

$pageTitle = 'Grievance System Reports & Analytics';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="row align-items-center mb-4">
    <div class="col-md-8">
        <h3 class="fw-bold mb-0">
            <i class="bi bi-bar-chart-line-fill text-primary me-2"></i>Institutional Analytics & Reports
        </h3>
        <p class="text-muted small mb-0">
            Comprehensive resolution KPIs, monthly incidence velocity, category breakdowns, and faculty SLA benchmarks.
        </p>
    </div>
    <div class="col-md-4 text-md-end mt-2 mt-md-0">
        <button class="btn btn-outline-secondary" onclick="window.print();">
            <i class="bi bi-printer me-1"></i> Print / Save PDF
        </button>
    </div>
</div>

<!-- ═══ METRIC CARDS ROW ════════════════════════════════════════════════════ -->
<div class="row g-3 mb-4">
    <div class="col-md-3">
        <div class="card stat-card p-3 shadow-sm h-100">
            <span class="text-muted small fw-bold text-uppercase">Total Resolved</span>
            <div class="stat-number text-success"><?= h($overallRes['total_resolved'] ?? 0) ?></div>
            <small class="text-muted">Successfully addressed</small>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card stat-card p-3 shadow-sm h-100">
            <span class="text-muted small fw-bold text-uppercase">Avg Resolution Time</span>
            <div class="stat-number text-primary"><?= h($overallRes['avg_overall_days'] ?? 0) ?> <span class="fs-6 fw-normal">days</span></div>
            <small class="text-muted">From filing to resolution</small>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card stat-card p-3 shadow-sm h-100">
            <span class="text-muted small fw-bold text-uppercase">Fastest Turnaround</span>
            <div class="stat-number text-info"><?= h($overallRes['min_overall'] ?? 0) ?> <span class="fs-6 fw-normal">days</span></div>
            <small class="text-muted">Best resolution speed</small>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card stat-card p-3 shadow-sm h-100">
            <span class="text-muted small fw-bold text-uppercase">Longest Turnaround</span>
            <div class="stat-number text-danger"><?= h($overallRes['max_overall'] ?? 0) ?> <span class="fs-6 fw-normal">days</span></div>
            <small class="text-muted">Max time to complete</small>
        </div>
    </div>
</div>

<!-- ═══ RESOLUTION TIME REPORT BY PRIORITY ═════════════════════════════════ -->
<div class="row g-4 mb-4">
    <div class="col-lg-6">
        <div class="card shadow-sm border-0 h-100">
            <div class="card-header bg-white py-3">
                <h5 class="fw-bold mb-0 text-dark">
                    <i class="bi bi-stopwatch-fill text-primary me-2"></i>Resolution Turnaround by Priority
                </h5>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Priority Level</th>
                                <th class="text-center">Resolved Count</th>
                                <th class="text-center">Avg Days</th>
                                <th class="text-center">Min Days</th>
                                <th class="text-center">Max Days</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($resolutionByPriority)): ?>
                                <tr>
                                    <td colspan="5" class="text-center text-muted py-4">No resolved complaints recorded yet.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($resolutionByPriority as $rp): ?>
                                    <tr>
                                        <td><?= priority_badge($rp['priority']) ?></td>
                                        <td class="text-center fw-bold"><?= (int)$rp['resolved_count'] ?></td>
                                        <td class="text-center text-primary fw-bold"><?= h($rp['avg_days'] ?? 0) ?> d</td>
                                        <td class="text-center text-muted"><?= h($rp['min_days'] ?? 0) ?> d</td>
                                        <td class="text-center text-muted"><?= h($rp['max_days'] ?? 0) ?> d</td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- ═══ MONTHLY INCIDENCE TRENDS ═════════════════════════════════════ -->
    <div class="col-lg-6">
        <div class="card shadow-sm border-0 h-100">
            <div class="card-header bg-white py-3">
                <h5 class="fw-bold mb-0 text-dark">
                    <i class="bi bi-calendar-check-fill text-primary me-2"></i>Grievance Velocity by Month (Last 12 Months)
                </h5>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Month</th>
                                <th class="text-center">Total Filed</th>
                                <th class="text-center">Resolved</th>
                                <th>Relative Volume</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($monthlyTrends)): ?>
                                <tr>
                                    <td colspan="4" class="text-center text-muted py-4">No grievance history in recent months.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($monthlyTrends as $m): ?>
                                    <?php 
                                    $filed = (int)$m['total_filed'];
                                    $res   = (int)$m['resolved_count'];
                                    $width = round(($filed / $maxMonthlyFiled) * 100);
                                    ?>
                                    <tr>
                                        <td class="fw-semibold"><?= h($m['month_label']) ?></td>
                                        <td class="text-center"><span class="badge bg-secondary"><?= $filed ?></span></td>
                                        <td class="text-center"><span class="badge bg-success"><?= $res ?></span></td>
                                        <td style="min-width: 140px;">
                                            <div class="progress" style="height: 10px;">
                                                <div class="progress-bar bg-primary" role="progressbar" style="width: <?= $width ?>%"></div>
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
</div>

<!-- ═══ CATEGORY FREQUENCY & STAFF RESPONSE EFFICIENCY ════════════════════ -->
<div class="row g-4 mb-4">
    <!-- Common Categories Breakdown -->
    <div class="col-lg-6">
        <div class="card shadow-sm border-0 h-100">
            <div class="card-header bg-white py-3">
                <h5 class="fw-bold mb-0 text-dark">
                    <i class="bi bi-pie-chart-fill text-primary me-2"></i>Grievance Taxonomy Breakdown
                </h5>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Category</th>
                                <th class="text-center">Filed</th>
                                <th>Share %</th>
                                <th class="text-center">Escalated</th>
                                <th class="text-center">Avg Days</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($categoryRankings)): ?>
                                <tr>
                                    <td colspan="5" class="text-center text-muted py-4">No categories data.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($categoryRankings as $cr): ?>
                                    <?php 
                                    $cCount = (int)$cr['total_count'];
                                    $cShare = round(($cCount / $totalAllGrievances) * 100, 1);
                                    ?>
                                    <tr>
                                        <td class="fw-semibold"><?= h($cr['name']) ?></td>
                                        <td class="text-center"><span class="badge bg-secondary"><?= $cCount ?></span></td>
                                        <td style="min-width: 110px;">
                                            <div class="d-flex align-items-center gap-2">
                                                <div class="progress flex-grow-1" style="height: 6px;">
                                                    <div class="progress-bar bg-info" style="width: <?= $cShare ?>%"></div>
                                                </div>
                                                <small class="text-muted"><?= $cShare ?>%</small>
                                            </div>
                                        </td>
                                        <td class="text-center">
                                            <?php if ((int)$cr['escalated_count'] > 0): ?>
                                                <span class="badge bg-danger"><?= (int)$cr['escalated_count'] ?></span>
                                            <?php else: ?>
                                                <span class="text-muted">0</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-center text-muted"><?= $cr['avg_resolution_days'] !== null ? h($cr['avg_resolution_days']) . ' d' : '—' ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- Staff Response Performance -->
    <div class="col-lg-6">
        <div class="card shadow-sm border-0 h-100">
            <div class="card-header bg-white py-3">
                <h5 class="fw-bold mb-0 text-dark">
                    <i class="bi bi-person-check-fill text-primary me-2"></i>Faculty & Staff Resolution Performance
                </h5>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Staff Member</th>
                                <th>Role</th>
                                <th class="text-center">Handled</th>
                                <th class="text-center">Resolved</th>
                                <th class="text-center">Pending</th>
                                <th class="text-center">Avg SLA</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($staffPerformance)): ?>
                                <tr>
                                    <td colspan="6" class="text-center text-muted py-4">No staff resolution records available yet.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($staffPerformance as $sp): ?>
                                    <tr>
                                        <td class="fw-semibold"><?= h($sp['name']) ?></td>
                                        <td><span class="badge bg-light text-dark border"><?= h(ucfirst($sp['role'])) ?></span></td>
                                        <td class="text-center fw-bold"><?= (int)$sp['total_assigned'] ?></td>
                                        <td class="text-center"><span class="badge bg-success"><?= (int)$sp['total_resolved'] ?></span></td>
                                        <td class="text-center"><span class="badge bg-warning text-dark"><?= (int)$sp['pending_count'] ?></span></td>
                                        <td class="text-center text-primary fw-bold">
                                            <?= $sp['avg_days_to_resolve'] !== null ? h($sp['avg_days_to_resolve']) . ' d' : '—' ?>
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
require_once __DIR__ . '/../includes/footer.php';
