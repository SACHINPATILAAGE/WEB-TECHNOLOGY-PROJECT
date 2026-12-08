<?php
/**
 * admin/biometric_attendance.php
 * Biometric Attendance Dashboard (KPIs, Today's Attendance, Charts, Class Summary, Recent Imports).
 * Accessible by: admin, principal, teacher
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/BiometricService.php';

require_role(['admin', 'principal', 'teacher']);

$pdo = db();
BiometricService::ensureTables($pdo);

$todayDate = date('Y-m-d');
$selectedDate = trim($_GET['date'] ?? '');
if ($selectedDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $selectedDate)) {
    $selectedDate = $todayDate;
}

// Fetch Today's summary AND Selected Date summary
$todaySummary = BiometricService::getDashboardSummary($pdo, $todayDate);
$summary = ($selectedDate === $todayDate)
    ? $todaySummary
    : BiometricService::getDashboardSummary($pdo, $selectedDate);

// Latest imported date (helpful shortcut if today hasn't been uploaded yet)
$latestImportedDate = $pdo->query("SELECT MAX(attendance_date) FROM biometric_attendance_records")->fetchColumn() ?: null;

// 14-day attendance trend up to selectedDate
$trendStart = date('Y-m-d', strtotime($selectedDate . ' -13 days'));
$stmtTrend = $pdo->prepare("
    SELECT r.attendance_date,
           SUM(CASE WHEN r.status IN ('Present', 'Late', 'Incomplete', 'Half Day') THEN 1 ELSE 0 END) AS present_cnt,
           SUM(CASE WHEN r.is_late = 1 THEN 1 ELSE 0 END) AS late_cnt,
           SUM(CASE WHEN r.status = 'Incomplete' THEN 1 ELSE 0 END) AS incomplete_cnt,
           MAX(COALESCE(c.is_complete, 0)) AS is_complete
    FROM biometric_attendance_records r
    LEFT JOIN biometric_date_coverage c ON c.attendance_date = r.attendance_date
    WHERE r.attendance_date BETWEEN ? AND ?
    GROUP BY r.attendance_date
    ORDER BY r.attendance_date ASC
");
$stmtTrend->execute([$trendStart, $selectedDate]);
$trendMap = [];
foreach ($stmtTrend->fetchAll() as $tr) {
    $trendMap[$tr['attendance_date']] = $tr;
}

$trendLabels = [];
$trendPresent = [];
$trendLate = [];
$trendAbsent = [];
$totalActiveStudents = $summary['total_students'];

for ($i = 13; $i >= 0; $i--) {
    $d = date('Y-m-d', strtotime($selectedDate . " -{$i} days"));
    $trendLabels[] = date('d M', strtotime($d));
    $row = $trendMap[$d] ?? null;
    $p = $row ? (int)$row['present_cnt'] : 0;
    $l = $row ? (int)$row['late_cnt'] : 0;
    $isComp = $row ? ((int)$row['is_complete'] === 1) : false;
    $trendPresent[] = $p;
    $trendLate[]    = $l;
    $trendAbsent[]  = $isComp ? max(0, $totalActiveStudents - $p) : 0;
}

// Class-wise attendance breakdown for selectedDate
$stmtClass = $pdo->prepare("
    SELECT c.id, c.name AS class_name,
           COUNT(DISTINCT u.id) AS total_students,
           COUNT(DISTINCT CASE WHEN r.status IN ('Present', 'Late', 'Incomplete', 'Half Day') THEN u.id END) AS present_students,
           COUNT(DISTINCT CASE WHEN r.is_late = 1 THEN u.id END) AS late_students,
           COUNT(DISTINCT CASE WHEN r.status = 'Incomplete' THEN u.id END) AS incomplete_students
    FROM classes c
    LEFT JOIN users u ON u.class_id = c.id AND u.role = 'student' AND u.is_active = 1
    LEFT JOIN biometric_attendance_records r ON r.student_id = u.id AND r.attendance_date = ?
    GROUP BY c.id, c.name
    ORDER BY c.id ASC
");
$stmtClass->execute([$selectedDate]);
$classBreakdown = $stmtClass->fetchAll();

// Attendance records list for selectedDate
$stmtDayList = $pdo->prepare("
    SELECT r.*, u.name AS student_name, u.roll_number, c.name AS class_name, s.name AS section_name
    FROM biometric_attendance_records r
    JOIN users u ON u.id = r.student_id
    LEFT JOIN classes c ON c.id = u.class_id
    LEFT JOIN sections s ON s.id = u.section_id
    WHERE r.attendance_date = ?
    ORDER BY r.in_time ASC, u.name ASC
    LIMIT 25
");
$stmtDayList->execute([$selectedDate]);
$dayRecords = $stmtDayList->fetchAll();

// Recent import batches
$recentBatches = $pdo->query("
    SELECT b.*, u.name AS staff_name
    FROM biometric_import_batches b
    JOIN users u ON u.id = b.uploaded_by
    WHERE b.status = 'confirmed'
    ORDER BY b.upload_date DESC
    LIMIT 5
")->fetchAll();

$pageTitle = 'Biometric Attendance Dashboard';
$bioActive = 'dashboard';
require_once __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/biometric_nav.php';
?>

<!-- Date Filter & Completeness Banner -->
<div class="card shadow-sm mb-4">
    <div class="card-body py-3">
        <form method="GET" class="row g-2 align-items-center">
            <div class="col-md-4">
                <div class="d-flex align-items-center gap-2">
                    <label for="dateFilter" class="form-label fw-semibold mb-0 text-nowrap">
                        <i class="bi bi-calendar3 text-primary me-1"></i> View Date:
                    </label>
                    <input type="date" id="dateFilter" name="date" class="form-control" value="<?= h($selectedDate) ?>">
                    <button type="submit" class="btn btn-primary text-nowrap">Apply</button>
                </div>
            </div>
            <div class="col-md-8 text-md-end">
                <div class="d-flex flex-wrap justify-content-md-end align-items-center gap-2">
                    <?php if ($selectedDate !== $todayDate): ?>
                        <a href="<?= BASE_URL ?>/admin/biometric_attendance.php" class="btn btn-sm btn-outline-secondary">
                            Jump to Today (<?= h(date('d M Y')) ?>)
                        </a>
                    <?php endif; ?>
                    <?php if ($latestImportedDate && $latestImportedDate !== $selectedDate): ?>
                        <a href="<?= BASE_URL ?>/admin/biometric_attendance.php?date=<?= h($latestImportedDate) ?>" class="btn btn-sm btn-outline-info">
                            Latest Imported Date (<?= h(date('d M Y', strtotime($latestImportedDate))) ?>)
                        </a>
                    <?php endif; ?>

                    <?php if ($summary['is_complete']): ?>
                        <span class="badge bg-success-subtle text-success border border-success-subtle px-3 py-2">
                            <i class="bi bi-check-circle-fill me-1"></i> Complete School Export Verified
                        </span>
                    <?php elseif ($summary['has_upload']): ?>
                        <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle px-3 py-2">
                            <i class="bi bi-exclamation-triangle-fill me-1"></i> Partial Upload (Absences not auto-marked)
                        </span>
                    <?php else: ?>
                        <span class="badge bg-secondary-subtle text-secondary-emphasis border px-3 py-2">
                            <i class="bi bi-info-circle me-1"></i> No Biometric Upload for <?= h(date('d M Y', strtotime($selectedDate))) ?>
                        </span>
                    <?php endif; ?>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- KPI Summary Cards -->
<div class="row g-3 mb-4">
    <div class="col-xl-2 col-md-4 col-sm-6">
        <div class="card stat-card h-100 p-3">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <span class="text-muted small fw-semibold text-uppercase">Total Students</span>
                    <div class="stat-number text-primary"><?= (int)$summary['total_students'] ?></div>
                </div>
                <div class="stat-icon text-primary"><i class="bi bi-people-fill"></i></div>
            </div>
            <small class="text-muted mt-2 d-block">Active enrolled students</small>
        </div>
    </div>

    <div class="col-xl-2 col-md-4 col-sm-6">
        <div class="card stat-card green h-100 p-3">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <span class="text-muted small fw-semibold text-uppercase">Present</span>
                    <div class="stat-number text-success"><?= (int)$summary['present_count'] ?></div>
                </div>
                <div class="stat-icon text-success"><i class="bi bi-person-check-fill"></i></div>
            </div>
            <small class="text-muted mt-2 d-block">
                <?= (int)$summary['on_time_count'] ?> on time, <?= (int)$summary['incomplete_count'] ?> partial scan
            </small>
        </div>
    </div>

    <div class="col-xl-2 col-md-4 col-sm-6">
        <div class="card stat-card red h-100 p-3">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <span class="text-muted small fw-semibold text-uppercase">Absent</span>
                    <div class="stat-number text-danger">
                        <?= $summary['absent_count'] !== null ? (int)$summary['absent_count'] : 'N/A' ?>
                    </div>
                </div>
                <div class="stat-icon text-danger"><i class="bi bi-person-x-fill"></i></div>
            </div>
            <small class="text-muted mt-2 d-block">
                <?= $summary['is_complete'] ? 'Verified from full export' : 'Requires complete export' ?>
            </small>
        </div>
    </div>

    <div class="col-xl-2 col-md-4 col-sm-6">
        <div class="card stat-card yellow h-100 p-3">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <span class="text-muted small fw-semibold text-uppercase">Late Arrivals</span>
                    <div class="stat-number text-warning"><?= (int)$summary['late_count'] ?></div>
                </div>
                <div class="stat-icon text-warning"><i class="bi bi-alarm-fill"></i></div>
            </div>
            <small class="text-muted mt-2 d-block">Arrived after cutoff time</small>
        </div>
    </div>

    <div class="col-xl-2 col-md-4 col-sm-6">
        <div class="card stat-card green h-100 p-3">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <span class="text-muted small fw-semibold text-uppercase">Attendance %</span>
                    <div class="stat-number text-success"><?= number_format((float)$summary['attendance_pct'], 1) ?>%</div>
                </div>
                <div class="stat-icon text-success"><i class="bi bi-percent"></i></div>
            </div>
            <small class="text-muted mt-2 d-block">For <?= h(date('d M Y', strtotime($selectedDate))) ?></small>
        </div>
    </div>

    <div class="col-xl-2 col-md-4 col-sm-6">
        <div class="card stat-card h-100 p-3">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <span class="text-muted small fw-semibold text-uppercase">Today's Attendance</span>
                    <div class="stat-number text-info">
                        <?= (int)$todaySummary['present_count'] ?>/<?= (int)$todaySummary['total_students'] ?>
                    </div>
                </div>
                <div class="stat-icon text-info"><i class="bi bi-calendar-check"></i></div>
            </div>
            <small class="text-muted mt-2 d-block">
                <?= $todaySummary['has_upload'] ? number_format((float)$todaySummary['attendance_pct'], 1) . '% recorded today' : 'Awaiting today\'s upload' ?>
            </small>
        </div>
    </div>
</div>

<!-- Charts Row -->
<div class="row g-4 mb-4">
    <div class="col-lg-8">
        <div class="card shadow-sm h-100">
            <div class="card-header bg-transparent py-3 d-flex justify-content-between align-items-center">
                <h5 class="fw-bold mb-0">
                    <i class="bi bi-graph-up text-primary me-2"></i>14-Day Attendance Trend
                </h5>
                <small class="text-muted">Ending <?= h(date('d M Y', strtotime($selectedDate))) ?></small>
            </div>
            <div class="card-body">
                <div style="position: relative; height: 290px;">
                    <canvas id="attendanceTrendChart"></canvas>
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card shadow-sm h-100">
            <div class="card-header bg-transparent py-3">
                <h5 class="fw-bold mb-0">
                    <i class="bi bi-pie-chart-fill text-success me-2"></i>Status Breakdown
                </h5>
            </div>
            <div class="card-body d-flex flex-column justify-content-center">
                <?php if ($summary['recorded_total'] === 0): ?>
                    <div class="text-center text-muted py-5">
                        <i class="bi bi-inbox fs-1 d-block mb-2 opacity-50"></i>
                        No attendance scans recorded for <?= h(date('d M Y', strtotime($selectedDate))) ?>.
                        <div class="mt-3">
                            <a href="<?= BASE_URL ?>/admin/biometric_import.php" class="btn btn-sm btn-primary">Upload Biometric File</a>
                        </div>
                    </div>
                <?php else: ?>
                    <div style="position: relative; height: 230px;">
                        <canvas id="statusBreakdownChart"></canvas>
                    </div>
                    <div class="d-flex flex-wrap justify-content-center gap-2 mt-3 small">
                        <span class="badge bg-success">On Time: <?= (int)$summary['on_time_count'] ?></span>
                        <span class="badge bg-warning text-dark">Late: <?= (int)$summary['late_count'] ?></span>
                        <span class="badge bg-info text-dark">Incomplete: <?= (int)$summary['incomplete_count'] ?></span>
                        <?php if ($summary['absent_count'] !== null): ?>
                            <span class="badge bg-danger">Absent: <?= (int)$summary['absent_count'] ?></span>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- Class-wise Breakdown & Recent Imports -->
<div class="row g-4 mb-4">
    <div class="col-lg-6">
        <div class="card shadow-sm h-100">
            <div class="card-header bg-transparent py-3 d-flex justify-content-between align-items-center">
                <h5 class="fw-bold mb-0">
                    <i class="bi bi-buildings text-primary me-2"></i>Class-wise Attendance (<?= h(date('d M Y', strtotime($selectedDate))) ?>)
                </h5>
                <a href="<?= BASE_URL ?>/admin/biometric_reports.php?type=class&date_from=<?= h($selectedDate) ?>&date_to=<?= h($selectedDate) ?>" class="btn btn-sm btn-outline-primary">
                    Full Report
                </a>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Class</th>
                                <th class="text-center">Students</th>
                                <th class="text-center">Present</th>
                                <th class="text-center">Late</th>
                                <th>Attendance %</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($classBreakdown as $cb): ?>
                                <?php
                                $tot = (int)$cb['total_students'];
                                $pre = (int)$cb['present_students'];
                                $pct = $tot > 0 ? round(($pre / $tot) * 100, 1) : 0;
                                ?>
                                <tr>
                                    <td class="fw-semibold"><?= h($cb['class_name']) ?></td>
                                    <td class="text-center"><?= $tot ?></td>
                                    <td class="text-center"><span class="badge bg-success"><?= $pre ?></span></td>
                                    <td class="text-center"><span class="badge bg-warning text-dark"><?= (int)$cb['late_students'] ?></span></td>
                                    <td style="min-width: 130px;">
                                        <div class="d-flex align-items-center gap-2">
                                            <div class="progress flex-grow-1" style="height: 8px;">
                                                <div class="progress-bar bg-success" style="width: <?= $pct ?>%"></div>
                                            </div>
                                            <small class="text-muted"><?= $pct ?>%</small>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="card shadow-sm h-100">
            <div class="card-header bg-transparent py-3 d-flex justify-content-between align-items-center">
                <h5 class="fw-bold mb-0">
                    <i class="bi bi-clock-history text-primary me-2"></i>Recent Biometric Uploads
                </h5>
                <a href="<?= BASE_URL ?>/admin/biometric_import.php#history" class="btn btn-sm btn-outline-primary">All History</a>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>File Name</th>
                                <th>Uploaded By</th>
                                <th>Date Range</th>
                                <th class="text-center">Saved</th>
                                <th>Scope</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($recentBatches)): ?>
                                <tr>
                                    <td colspan="5" class="text-center text-muted py-4">No biometric files imported yet.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($recentBatches as $b): ?>
                                    <tr>
                                        <td>
                                            <div class="fw-semibold text-truncate" style="max-width: 170px;" title="<?= h($b['file_name']) ?>">
                                                <?= h($b['file_name']) ?>
                                            </div>
                                            <small class="text-muted"><?= h(date('d M Y, h:i A', strtotime($b['upload_date']))) ?></small>
                                        </td>
                                        <td><?= h($b['staff_name']) ?></td>
                                        <td class="small">
                                            <?php if ($b['date_range_start']): ?>
                                                <?= h(date('d-m-Y', strtotime($b['date_range_start']))) ?>
                                                <?php if ($b['date_range_end'] && $b['date_range_end'] !== $b['date_range_start']): ?>
                                                    <br>to <?= h(date('d-m-Y', strtotime($b['date_range_end']))) ?>
                                                <?php endif; ?>
                                            <?php else: ?>
                                                —
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-center">
                                            <span class="badge bg-primary"><?= (int)$b['inserted_records'] + (int)$b['updated_records'] ?></span>
                                        </td>
                                        <td>
                                            <?= (int)$b['is_complete_export'] === 1
                                                ? '<span class="badge bg-success">Complete</span>'
                                                : '<span class="badge bg-secondary">Partial</span>' ?>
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

<!-- Recorded Student Attendance for Selected Date -->
<div class="card shadow-sm mb-4">
    <div class="card-header bg-transparent py-3 d-flex justify-content-between align-items-center">
        <h5 class="fw-bold mb-0">
            <i class="bi bi-table text-primary me-2"></i>Attendance Records &mdash; <?= h(date('d M Y', strtotime($selectedDate))) ?>
        </h5>
        <a href="<?= BASE_URL ?>/admin/biometric_reports.php?type=daily&date=<?= h($selectedDate) ?>" class="btn btn-sm btn-outline-secondary">
            View &amp; Export Full List
        </a>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Student ID</th>
                        <th>Student Name</th>
                        <th>Class / Div</th>
                        <th>IN Time</th>
                        <th>OUT Time</th>
                        <th>Total Hours</th>
                        <th>Scans</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($dayRecords)): ?>
                        <tr>
                            <td colspan="8" class="text-center text-muted py-4">
                                No biometric attendance records for <?= h(date('d M Y', strtotime($selectedDate))) ?>.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($dayRecords as $rec): ?>
                            <tr>
                                <td><code><?= h($rec['roll_number'] ?: $rec['external_student_id']) ?></code></td>
                                <td class="fw-semibold"><?= h($rec['student_name']) ?></td>
                                <td><?= h(($rec['class_name'] ?? '—') . (!empty($rec['section_name']) ? ' - ' . $rec['section_name'] : '')) ?></td>
                                <td><?= h(BiometricService::formatTime12($rec['in_time'])) ?></td>
                                <td><?= h(BiometricService::formatTime12($rec['out_time'])) ?></td>
                                <td><?= h(BiometricService::formatDuration($rec['total_minutes'] !== null ? (int)$rec['total_minutes'] : null)) ?></td>
                                <td><span class="badge bg-light text-dark border"><?= (int)$rec['scan_count'] ?></span></td>
                                <td>
                                    <?= BiometricService::statusBadge($rec['status']) ?>
                                    <?php if (!empty($rec['remarks'])): ?>
                                        <small class="text-muted d-block"><?= h($rec['remarks']) ?></small>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    if (typeof Chart === 'undefined') return;

    const trendCtx = document.getElementById('attendanceTrendChart');
    if (trendCtx) {
        new Chart(trendCtx, {
            type: 'bar',
            data: {
                labels: <?= json_encode($trendLabels) ?>,
                datasets: [
                    {
                        label: 'Present (incl. Late/Partial)',
                        data: <?= json_encode($trendPresent) ?>,
                        backgroundColor: 'rgba(25, 135, 84, 0.78)',
                        borderRadius: 6
                    },
                    {
                        label: 'Late Arrivals',
                        data: <?= json_encode($trendLate) ?>,
                        backgroundColor: 'rgba(255, 193, 7, 0.85)',
                        borderRadius: 6
                    },
                    {
                        label: 'Absent (Verified Full Exports)',
                        data: <?= json_encode($trendAbsent) ?>,
                        backgroundColor: 'rgba(220, 53, 69, 0.75)',
                        borderRadius: 6
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                scales: {
                    y: { beginAtZero: true, ticks: { precision: 0 } }
                },
                plugins: {
                    legend: { position: 'bottom' }
                }
            }
        });
    }

    const pieCtx = document.getElementById('statusBreakdownChart');
    if (pieCtx) {
        new Chart(pieCtx, {
            type: 'doughnut',
            data: {
                labels: ['On Time', 'Late', 'Incomplete Scan', 'Half Day'<?= $summary['absent_count'] !== null ? ", 'Absent'" : '' ?>],
                datasets: [{
                    data: [
                        <?= (int)$summary['on_time_count'] ?>,
                        <?= (int)$summary['late_count'] ?>,
                        <?= (int)$summary['incomplete_count'] ?>,
                        <?= (int)$summary['half_day_count'] ?>
                        <?= $summary['absent_count'] !== null ? ', ' . (int)$summary['absent_count'] : '' ?>
                    ],
                    backgroundColor: ['#198754', '#ffc107', '#0dcaf0', '#0d6efd'<?= $summary['absent_count'] !== null ? ", '#dc3545'" : '' ?>],
                    borderWidth: 2
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { display: false } }
            }
        });
    }
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
