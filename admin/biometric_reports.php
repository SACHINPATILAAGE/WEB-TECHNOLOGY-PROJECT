<?php
/**
 * admin/biometric_reports.php
 * Biometric Attendance Reports & Excel/CSV Exports:
 *  - Daily Attendance Report
 *  - Weekly Attendance Report
 *  - Monthly Attendance Report
 *  - Individual Student Attendance History
 *  - Date-wise Attendance Search
 *  - Class-wise Attendance Report
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/BiometricService.php';
require_once __DIR__ . '/../includes/BiometricSpreadsheet.php';

require_role(['admin', 'principal', 'teacher']);

$pdo = db();
BiometricService::ensureTables($pdo);

$reportType = trim($_GET['type'] ?? 'daily');
$validTypes = ['daily', 'weekly', 'monthly', 'student', 'search', 'class'];
if (!in_array($reportType, $validTypes, true)) {
    $reportType = 'daily';
}

$today = date('Y-m-d');
$dateParam  = trim($_GET['date'] ?? $today);
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateParam)) $dateParam = $today;

$weekStart = trim($_GET['week_start'] ?? date('Y-m-d', strtotime('monday this week')));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $weekStart)) $weekStart = date('Y-m-d', strtotime('monday this week'));
$weekEnd   = date('Y-m-d', strtotime($weekStart . ' +6 days'));

$monthParam = trim($_GET['month'] ?? date('Y-m'));
if (!preg_match('/^\d{4}-\d{2}$/', $monthParam)) $monthParam = date('Y-m');
$monthStart = $monthParam . '-01';
$monthEnd   = date('Y-m-t', strtotime($monthStart));

$dateFrom = trim($_GET['date_from'] ?? date('Y-m-01'));
$dateTo   = trim($_GET['date_to'] ?? $today);
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) $dateFrom = date('Y-m-01');
$dateTo = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo) ? $dateTo : $today;
if ($dateFrom > $dateTo) {
    [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
}

$classId   = filter_input(INPUT_GET, 'class_id', FILTER_VALIDATE_INT) ?: null;
$sectionId = filter_input(INPUT_GET, 'section_id', FILTER_VALIDATE_INT) ?: null;
$statusFilter = trim($_GET['status'] ?? '');
$keyword      = trim($_GET['q'] ?? '');
$studentId    = filter_input(INPUT_GET, 'student_id', FILTER_VALIDATE_INT) ?: null;
$exportFormat = strtolower(trim($_GET['export'] ?? ''));

$classes  = $pdo->query("SELECT id, name FROM classes ORDER BY id ASC")->fetchAll();
$sections = $pdo->query("SELECT id, name FROM sections ORDER BY id ASC")->fetchAll();
$studentsList = $pdo->query("
    SELECT u.id, u.name, u.roll_number, c.name AS class_name, s.name AS section_name
    FROM users u
    LEFT JOIN classes c ON c.id = u.class_id
    LEFT JOIN sections s ON s.id = u.section_id
    WHERE u.role = 'student' AND u.is_active = 1
    ORDER BY u.name ASC
")->fetchAll();

if ($reportType === 'student' && !$studentId && !empty($studentsList)) {
    $studentId = (int)$studentsList[0]['id'];
}

$reportTitle = '';
$headers = [];
$tableRows = [];
$exportRows = [];
$summaryMeta = [];

// ═══════════════════════════════════════════════════════════════════════════
// REPORT 1: DAILY ATTENDANCE REPORT
// ═══════════════════════════════════════════════════════════════════════════
if ($reportType === 'daily') {
    $reportTitle = 'Daily Attendance Report - ' . date('d-m-Y', strtotime($dateParam));

    $stCov = $pdo->prepare("SELECT is_complete FROM biometric_date_coverage WHERE attendance_date = ?");
    $stCov->execute([$dateParam]);
    $covRow = $stCov->fetch();
    $isComplete = ($covRow !== false && (int)$covRow['is_complete'] === 1);
    $summaryMeta['is_complete'] = $isComplete;
    $summaryMeta['has_upload']  = ($covRow !== false);

    $sql = "
        SELECT u.id AS uid, u.name AS student_name, u.roll_number,
               c.name AS class_name, s.name AS section_name,
               m.biometric_code,
               r.external_student_id, r.in_time, r.out_time, r.total_minutes, r.scan_count, r.status, r.remarks
        FROM users u
        LEFT JOIN classes c ON c.id = u.class_id
        LEFT JOIN sections s ON s.id = u.section_id
        LEFT JOIN biometric_student_map m ON m.user_id = u.id
        LEFT JOIN biometric_attendance_records r ON r.student_id = u.id AND r.attendance_date = ?
        WHERE u.role = 'student' AND u.is_active = 1
    ";
    $params = [$dateParam];
    if ($classId) {
        $sql .= " AND u.class_id = ?";
        $params[] = $classId;
    }
    if ($sectionId) {
        $sql .= " AND u.section_id = ?";
        $params[] = $sectionId;
    }
    if ($keyword !== '') {
        $sql .= " AND (u.name LIKE ? OR u.roll_number LIKE ? OR m.biometric_code LIKE ?)";
        $kw = '%' . $keyword . '%';
        array_push($params, $kw, $kw, $kw);
    }
    $sql .= " ORDER BY c.id ASC, s.id ASC, u.name ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $raw = $stmt->fetchAll();

    $headers = ['Student ID', 'Student Name', 'Class', 'Section', 'Date', 'IN Time', 'OUT Time', 'Total Hours', 'Scans', 'Status', 'Remarks'];
    foreach ($raw as $row) {
        $computedStatus = $row['status'] ?? ($isComplete ? 'Absent' : 'Not Recorded');
        if ($statusFilter !== '' && strcasecmp($computedStatus, $statusFilter) !== 0) {
            continue;
        }
        $sid = $row['roll_number'] ?: ($row['biometric_code'] ?: (string)$row['uid']);
        $inStr = BiometricService::formatTime12($row['in_time']);
        $outStr = BiometricService::formatTime12($row['out_time']);
        $durStr = BiometricService::formatDuration($row['total_minutes'] !== null ? (int)$row['total_minutes'] : null);
        $scans = $row['scan_count'] !== null ? (int)$row['scan_count'] : 0;
        $rem = $row['remarks'] ?? ($computedStatus === 'Not Recorded' ? 'No full upload for date' : '');

        $tableRows[] = [
            'sid'      => $sid,
            'name'     => $row['student_name'],
            'class'    => $row['class_name'] ?? '—',
            'section'  => $row['section_name'] ?? '—',
            'date'     => date('d-m-Y', strtotime($dateParam)),
            'in'       => $inStr,
            'out'      => $outStr,
            'hours'    => $durStr,
            'scans'    => $scans,
            'status'   => $computedStatus,
            'remarks'  => $rem,
        ];
        $exportRows[] = [
            $sid, $row['student_name'], $row['class_name'] ?? '', $row['section_name'] ?? '',
            date('d-m-Y', strtotime($dateParam)), $inStr, $outStr, $durStr, $scans, $computedStatus, $rem
        ];
    }
}

// ═══════════════════════════════════════════════════════════════════════════
// REPORT 2 & 3: WEEKLY OR MONTHLY SUMMARY REPORT
// ═══════════════════════════════════════════════════════════════════════════
elseif ($reportType === 'weekly' || $reportType === 'monthly') {
    $rangeStart = $reportType === 'weekly' ? $weekStart : $monthStart;
    $rangeEnd   = $reportType === 'weekly' ? $weekEnd : $monthEnd;
    $reportTitle = $reportType === 'weekly'
        ? 'Weekly Attendance Report (' . date('d-m-Y', strtotime($rangeStart)) . ' to ' . date('d-m-Y', strtotime($rangeEnd)) . ')'
        : 'Monthly Attendance Report - ' . date('F Y', strtotime($rangeStart));

    $stComp = $pdo->prepare("
        SELECT attendance_date FROM biometric_date_coverage
        WHERE attendance_date BETWEEN ? AND ? AND is_complete = 1
    ");
    $stComp->execute([$rangeStart, $rangeEnd]);
    $completeDates = $stComp->fetchAll(PDO::FETCH_COLUMN);
    $completeDaysCount = count($completeDates);
    $summaryMeta['complete_days'] = $completeDaysCount;

    $sql = "
        SELECT u.id AS uid, u.name AS student_name, u.roll_number,
               c.name AS class_name, s.name AS section_name,
               m.biometric_code,
               COUNT(r.id) AS recorded_days,
               SUM(CASE WHEN r.status = 'Present' THEN 1 ELSE 0 END) AS on_time_days,
               SUM(CASE WHEN r.is_late = 1 THEN 1 ELSE 0 END) AS late_days,
               SUM(CASE WHEN r.status = 'Incomplete' THEN 1 ELSE 0 END) AS incomplete_days,
               SUM(CASE WHEN cov.is_complete = 1 AND r.status IN ('Present','Late','Incomplete','Half Day') THEN 1 ELSE 0 END) AS present_on_complete_days,
               ROUND(AVG(r.total_minutes)) AS avg_minutes
        FROM users u
        LEFT JOIN classes c ON c.id = u.class_id
        LEFT JOIN sections s ON s.id = u.section_id
        LEFT JOIN biometric_student_map m ON m.user_id = u.id
        LEFT JOIN biometric_attendance_records r
            ON r.student_id = u.id AND r.attendance_date BETWEEN ? AND ?
        LEFT JOIN biometric_date_coverage cov ON cov.attendance_date = r.attendance_date
        WHERE u.role = 'student' AND u.is_active = 1
    ";
    $params = [$rangeStart, $rangeEnd];
    if ($classId) {
        $sql .= " AND u.class_id = ?";
        $params[] = $classId;
    }
    if ($sectionId) {
        $sql .= " AND u.section_id = ?";
        $params[] = $sectionId;
    }
    $sql .= " GROUP BY u.id, u.name, u.roll_number, c.name, s.name, m.biometric_code ORDER BY c.id ASC, s.id ASC, u.name ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $raw = $stmt->fetchAll();

    $headers = ['Student ID', 'Student Name', 'Class', 'Section', 'Present Days', 'Late Days', 'Incomplete Scans', 'Verified Absent', 'Complete School Days', 'Attendance %', 'Avg Daily Hours'];
    foreach ($raw as $row) {
        $sid = $row['roll_number'] ?: ($row['biometric_code'] ?: (string)$row['uid']);
        $present = (int)$row['recorded_days'];
        $late    = (int)$row['late_days'];
        $incomp  = (int)$row['incomplete_days'];
        $absent  = $completeDaysCount > 0 ? max(0, $completeDaysCount - (int)$row['present_on_complete_days']) : null;
        $pct     = $completeDaysCount > 0
            ? round(((int)$row['present_on_complete_days'] / $completeDaysCount) * 100, 1) . '%'
            : ($present > 0 ? 'Partial Upload' : '0.0%');
        $avgHrs  = $row['avg_minutes'] !== null ? BiometricService::formatDuration((int)$row['avg_minutes']) : '—';

        $tableRows[] = [
            'sid'           => $sid,
            'name'          => $row['student_name'],
            'class'         => $row['class_name'] ?? '—',
            'section'       => $row['section_name'] ?? '—',
            'present'       => $present,
            'late'          => $late,
            'incomplete'    => $incomp,
            'absent'        => $absent !== null ? $absent : 'N/A',
            'complete_days' => $completeDaysCount,
            'pct'           => $pct,
            'avg_hours'     => $avgHrs,
        ];
        $exportRows[] = [
            $sid, $row['student_name'], $row['class_name'] ?? '', $row['section_name'] ?? '',
            $present, $late, $incomp, $absent !== null ? $absent : 'N/A', $completeDaysCount, $pct, $avgHrs
        ];
    }
}

// ═══════════════════════════════════════════════════════════════════════════
// REPORT 4: INDIVIDUAL STUDENT ATTENDANCE HISTORY
// ═══════════════════════════════════════════════════════════════════════════
elseif ($reportType === 'student') {
    $selectedStudent = null;
    foreach ($studentsList as $st) {
        if ((int)$st['id'] === (int)$studentId) {
            $selectedStudent = $st;
            break;
        }
    }
    $reportTitle = 'Student Attendance History - ' . ($selectedStudent ? $selectedStudent['name'] : 'Unknown');

    if ($selectedStudent) {
        // Fetch recorded rows
        $stRec = $pdo->prepare("
            SELECT * FROM biometric_attendance_records
            WHERE student_id = ? AND attendance_date BETWEEN ? AND ?
            ORDER BY attendance_date DESC
        ");
        $stRec->execute([$studentId, $dateFrom, $dateTo]);
        $byDate = [];
        foreach ($stRec->fetchAll() as $r) {
            $byDate[$r['attendance_date']] = $r;
        }

        // Also include verified complete school dates where student was absent
        $stCov = $pdo->prepare("
            SELECT attendance_date FROM biometric_date_coverage
            WHERE attendance_date BETWEEN ? AND ? AND is_complete = 1
        ");
        $stCov->execute([$dateFrom, $dateTo]);
        foreach ($stCov->fetchAll(PDO::FETCH_COLUMN) as $cd) {
            if (!isset($byDate[$cd])) {
                $byDate[$cd] = [
                    'attendance_date' => $cd,
                    'in_time'         => null,
                    'out_time'        => null,
                    'total_minutes'   => null,
                    'scan_count'      => 0,
                    'status'          => 'Absent',
                    'remarks'         => 'Verified complete school export (no punch)',
                ];
            }
        }
        krsort($byDate);

        $headers = ['Date', 'Day', 'IN Time', 'OUT Time', 'Total Hours', 'Scans', 'Status', 'Remarks'];
        $cntPresent = 0; $cntLate = 0; $cntAbsent = 0; $cntIncomp = 0;
        foreach ($byDate as $d => $r) {
            $st = $r['status'];
            if ($st === 'Absent') $cntAbsent++;
            else {
                $cntPresent++;
                if (!empty($r['is_late']) || $st === 'Late') $cntLate++;
                if ($st === 'Incomplete') $cntIncomp++;
            }

            $inStr  = BiometricService::formatTime12($r['in_time']);
            $outStr = BiometricService::formatTime12($r['out_time']);
            $durStr = BiometricService::formatDuration($r['total_minutes'] !== null ? (int)$r['total_minutes'] : null);

            $tableRows[] = [
                'date'    => date('d-m-Y', strtotime($d)),
                'day'     => date('l', strtotime($d)),
                'in'      => $inStr,
                'out'     => $outStr,
                'hours'   => $durStr,
                'scans'   => (int)$r['scan_count'],
                'status'  => $st,
                'remarks' => $r['remarks'] ?? '',
            ];
            $exportRows[] = [
                date('d-m-Y', strtotime($d)), date('l', strtotime($d)), $inStr, $outStr, $durStr,
                (int)$r['scan_count'], $st, $r['remarks'] ?? ''
            ];
        }
        $summaryMeta = [
            'student'  => $selectedStudent,
            'present'  => $cntPresent,
            'late'     => $cntLate,
            'incomp'   => $cntIncomp,
            'absent'   => $cntAbsent,
        ];
    }
}

// ═══════════════════════════════════════════════════════════════════════════
// REPORT 5: DATE-WISE ATTENDANCE SEARCH
// ═══════════════════════════════════════════════════════════════════════════
elseif ($reportType === 'search') {
    $reportTitle = 'Date-wise Attendance Search (' . date('d-m-Y', strtotime($dateFrom)) . ' to ' . date('d-m-Y', strtotime($dateTo)) . ')';

    $sql = "
        SELECT r.*, u.name AS student_name, u.roll_number,
               c.name AS class_name, s.name AS section_name
        FROM biometric_attendance_records r
        JOIN users u ON u.id = r.student_id
        LEFT JOIN classes c ON c.id = u.class_id
        LEFT JOIN sections s ON s.id = u.section_id
        WHERE r.attendance_date BETWEEN ? AND ?
    ";
    $params = [$dateFrom, $dateTo];
    if ($classId) {
        $sql .= " AND u.class_id = ?";
        $params[] = $classId;
    }
    if ($sectionId) {
        $sql .= " AND u.section_id = ?";
        $params[] = $sectionId;
    }
    if ($statusFilter !== '') {
        $sql .= " AND r.status = ?";
        $params[] = $statusFilter;
    }
    if ($keyword !== '') {
        $sql .= " AND (u.name LIKE ? OR u.roll_number LIKE ? OR r.external_student_id LIKE ?)";
        $kw = '%' . $keyword . '%';
        array_push($params, $kw, $kw, $kw);
    }
    $sql .= " ORDER BY r.attendance_date DESC, r.in_time ASC, u.name ASC LIMIT 1000";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $raw = $stmt->fetchAll();

    $headers = ['Date', 'Student ID', 'Student Name', 'Class', 'Section', 'IN Time', 'OUT Time', 'Total Hours', 'Scans', 'Status', 'Remarks'];
    foreach ($raw as $r) {
        $sid = $r['roll_number'] ?: $r['external_student_id'];
        $inStr  = BiometricService::formatTime12($r['in_time']);
        $outStr = BiometricService::formatTime12($r['out_time']);
        $durStr = BiometricService::formatDuration($r['total_minutes'] !== null ? (int)$r['total_minutes'] : null);
        $dStr   = date('d-m-Y', strtotime($r['attendance_date']));

        $tableRows[] = [
            'date'    => $dStr,
            'sid'     => $sid,
            'name'    => $r['student_name'],
            'class'   => $r['class_name'] ?? '—',
            'section' => $r['section_name'] ?? '—',
            'in'      => $inStr,
            'out'     => $outStr,
            'hours'   => $durStr,
            'scans'   => (int)$r['scan_count'],
            'status'  => $r['status'],
            'remarks' => $r['remarks'] ?? '',
        ];
        $exportRows[] = [
            $dStr, $sid, $r['student_name'], $r['class_name'] ?? '', $r['section_name'] ?? '',
            $inStr, $outStr, $durStr, (int)$r['scan_count'], $r['status'], $r['remarks'] ?? ''
        ];
    }
}

// ═══════════════════════════════════════════════════════════════════════════
// REPORT 6: CLASS-WISE ATTENDANCE REPORT
// ═══════════════════════════════════════════════════════════════════════════
elseif ($reportType === 'class') {
    $reportTitle = 'Class-wise Attendance Report (' . date('d-m-Y', strtotime($dateFrom)) . ' to ' . date('d-m-Y', strtotime($dateTo)) . ')';

    $stComp = $pdo->prepare("SELECT COUNT(*) FROM biometric_date_coverage WHERE attendance_date BETWEEN ? AND ? AND is_complete = 1");
    $stComp->execute([$dateFrom, $dateTo]);
    $completeDays = (int)$stComp->fetchColumn();
    $summaryMeta['complete_days'] = $completeDays;

    $stmt = $pdo->prepare("
        SELECT c.id AS class_id, c.name AS class_name,
               s.id AS section_id, COALESCE(s.name, 'All') AS section_name,
               COUNT(DISTINCT u.id) AS total_students,
               COUNT(r.id) AS total_present_entries,
               SUM(CASE WHEN r.status = 'Present' THEN 1 ELSE 0 END) AS on_time_entries,
               SUM(CASE WHEN r.is_late = 1 THEN 1 ELSE 0 END) AS late_entries,
               SUM(CASE WHEN r.status = 'Incomplete' THEN 1 ELSE 0 END) AS incomplete_entries,
               SUM(CASE WHEN cov.is_complete = 1 AND r.id IS NOT NULL THEN 1 ELSE 0 END) AS present_on_complete
        FROM classes c
        LEFT JOIN users u ON u.class_id = c.id AND u.role = 'student' AND u.is_active = 1
        LEFT JOIN sections s ON s.id = u.section_id
        LEFT JOIN biometric_attendance_records r
            ON r.student_id = u.id AND r.attendance_date BETWEEN ? AND ?
        LEFT JOIN biometric_date_coverage cov ON cov.attendance_date = r.attendance_date
        GROUP BY c.id, c.name, s.id, s.name
        HAVING total_students > 0
        ORDER BY c.id ASC, s.id ASC
    ");
    $stmt->execute([$dateFrom, $dateTo]);
    $raw = $stmt->fetchAll();

    $headers = ['Class', 'Section', 'Active Students', 'Present Entries', 'On Time', 'Late', 'Incomplete', 'Complete Days', 'Verified Absences', 'Attendance %'];
    foreach ($raw as $r) {
        $stuCount = (int)$r['total_students'];
        $expectedManDays = $stuCount * $completeDays;
        $presComplete = (int)$r['present_on_complete'];
        $verifiedAbs = $completeDays > 0 ? max(0, $expectedManDays - $presComplete) : null;
        $pct = $expectedManDays > 0 ? round(($presComplete / $expectedManDays) * 100, 1) . '%' : 'N/A';

        $tableRows[] = [
            'class'      => $r['class_name'],
            'section'    => $r['section_name'],
            'students'   => $stuCount,
            'present'    => (int)$r['total_present_entries'],
            'on_time'    => (int)$r['on_time_entries'],
            'late'       => (int)$r['late_entries'],
            'incomplete' => (int)$r['incomplete_entries'],
            'comp_days'  => $completeDays,
            'absent'     => $verifiedAbs !== null ? $verifiedAbs : 'N/A',
            'pct'        => $pct,
        ];
        $exportRows[] = [
            $r['class_name'], $r['section_name'], $stuCount, (int)$r['total_present_entries'],
            (int)$r['on_time_entries'], (int)$r['late_entries'], (int)$r['incomplete_entries'],
            $completeDays, $verifiedAbs !== null ? $verifiedAbs : 'N/A', $pct
        ];
    }
}

// ═══════════════════════════════════════════════════════════════════════════
// HANDLE EXPORT TO EXCEL (.xlsx) OR CSV (.csv)
// ═══════════════════════════════════════════════════════════════════════════
if ($exportFormat === 'xlsx' || $exportFormat === 'csv') {
    $safeSlug = preg_replace('/[^a-zA-Z0-9_-]+/', '_', strtolower($reportType)) . '_' . date('Ymd_His');
    log_activity('BIOMETRIC_REPORT_EXPORT', "Exported {$reportType} attendance report as {$exportFormat}");
    if ($exportFormat === 'xlsx') {
        BiometricSpreadsheet::streamXlsx("attendance_{$safeSlug}.xlsx", $headers, $exportRows, ucfirst($reportType) . ' Report', $reportTitle);
    } else {
        BiometricSpreadsheet::streamCsv("attendance_{$safeSlug}.csv", $headers, $exportRows);
    }
}

$pageTitle = 'Biometric Attendance Reports';
$bioActive = 'reports';
require_once __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/biometric_nav.php';

$exportQueryBase = $_GET;
unset($exportQueryBase['export']);
$exportXlsxUrl = BASE_URL . '/admin/biometric_reports.php?' . http_build_query(array_merge($exportQueryBase, ['export' => 'xlsx']));
$exportCsvUrl  = BASE_URL . '/admin/biometric_reports.php?' . http_build_query(array_merge($exportQueryBase, ['export' => 'csv']));
?>

<!-- Report Type Selector Pills -->
<div class="card shadow-sm mb-4">
    <div class="card-body">
        <div class="d-flex flex-wrap gap-2 mb-3">
            <?php
            $tabs = [
                'daily'   => ['bi-calendar-day', 'Daily Report'],
                'weekly'  => ['bi-calendar-week', 'Weekly Report'],
                'monthly' => ['bi-calendar-month', 'Monthly Report'],
                'student' => ['bi-person-lines-fill', 'Student History'],
                'search'  => ['bi-search', 'Date-wise Search'],
                'class'   => ['bi-buildings', 'Class-wise Report'],
            ];
            foreach ($tabs as $tKey => [$tIcon, $tLabel]):
            ?>
                <a href="<?= BASE_URL ?>/admin/biometric_reports.php?type=<?= h($tKey) ?>"
                   class="btn <?= $reportType === $tKey ? 'btn-primary' : 'btn-outline-secondary' ?>">
                    <i class="bi <?= $tIcon ?> me-1"></i> <?= h($tLabel) ?>
                </a>
            <?php endforeach; ?>
        </div>

        <!-- Filter Form -->
        <form method="GET" class="row g-3 align-items-end">
            <input type="hidden" name="type" value="<?= h($reportType) ?>">

            <?php if ($reportType === 'daily'): ?>
                <div class="col-md-2 col-sm-6">
                    <label class="form-label small fw-semibold">Date</label>
                    <input type="date" name="date" class="form-control" value="<?= h($dateParam) ?>">
                </div>
            <?php elseif ($reportType === 'weekly'): ?>
                <div class="col-md-3 col-sm-6">
                    <label class="form-label small fw-semibold">Week Starting (Monday)</label>
                    <input type="date" name="week_start" class="form-control" value="<?= h($weekStart) ?>">
                </div>
            <?php elseif ($reportType === 'monthly'): ?>
                <div class="col-md-2 col-sm-6">
                    <label class="form-label small fw-semibold">Month</label>
                    <input type="month" name="month" class="form-control" value="<?= h($monthParam) ?>">
                </div>
            <?php else: ?>
                <div class="col-md-2 col-sm-6">
                    <label class="form-label small fw-semibold">From Date</label>
                    <input type="date" name="date_from" class="form-control" value="<?= h($dateFrom) ?>">
                </div>
                <div class="col-md-2 col-sm-6">
                    <label class="form-label small fw-semibold">To Date</label>
                    <input type="date" name="date_to" class="form-control" value="<?= h($dateTo) ?>">
                </div>
            <?php endif; ?>

            <?php if ($reportType === 'student'): ?>
                <div class="col-md-4">
                    <label class="form-label small fw-semibold">Select Student</label>
                    <select name="student_id" class="form-select">
                        <?php foreach ($studentsList as $st): ?>
                            <option value="<?= (int)$st['id'] ?>" <?= (int)$st['id'] === (int)$studentId ? 'selected' : '' ?>>
                                <?= h($st['name']) ?> (<?= h($st['roll_number'] ?: 'ID:' . $st['id']) ?> &bull; <?= h($st['class_name'] ?? '') ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php elseif ($reportType !== 'class'): ?>
                <div class="col-md-2 col-sm-6">
                    <label class="form-label small fw-semibold">Class</label>
                    <select name="class_id" class="form-select">
                        <option value="">All Classes</option>
                        <?php foreach ($classes as $c): ?>
                            <option value="<?= (int)$c['id'] ?>" <?= $classId == $c['id'] ? 'selected' : '' ?>><?= h($c['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2 col-sm-6">
                    <label class="form-label small fw-semibold">Section</label>
                    <select name="section_id" class="form-select">
                        <option value="">All Sections</option>
                        <?php foreach ($sections as $s): ?>
                            <option value="<?= (int)$s['id'] ?>" <?= $sectionId == $s['id'] ? 'selected' : '' ?>><?= h($s['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>

            <?php if (in_array($reportType, ['daily', 'search'], true)): ?>
                <div class="col-md-2 col-sm-6">
                    <label class="form-label small fw-semibold">Status</label>
                    <select name="status" class="form-select">
                        <option value="">All Statuses</option>
                        <?php foreach (['Present', 'Late', 'Incomplete', 'Half Day', 'Absent', 'Not Recorded'] as $stOpt): ?>
                            <?php if ($reportType === 'search' && $stOpt === 'Not Recorded') continue; ?>
                            <option value="<?= h($stOpt) ?>" <?= $statusFilter === $stOpt ? 'selected' : '' ?>><?= h($stOpt) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2 col-sm-6">
                    <label class="form-label small fw-semibold">Search Student / ID</label>
                    <input type="text" name="q" class="form-control" value="<?= h($keyword) ?>" placeholder="Name or ID">
                </div>
            <?php endif; ?>

            <div class="col-md-auto ms-auto d-flex flex-wrap gap-2">
                <button type="submit" class="btn btn-primary">
                    <i class="bi bi-funnel me-1"></i> Generate
                </button>
                <a href="<?= h($exportXlsxUrl) ?>" class="btn btn-success">
                    <i class="bi bi-file-earmark-excel me-1"></i> Export Excel
                </a>
                <a href="<?= h($exportCsvUrl) ?>" class="btn btn-outline-dark">
                    <i class="bi bi-filetype-csv me-1"></i> Export CSV
                </a>
            </div>
        </form>
    </div>
</div>

<!-- Completeness / Student Summary Info -->
<?php if ($reportType === 'daily' && empty($summaryMeta['is_complete'])): ?>
    <div class="alert alert-info d-flex align-items-center mb-4">
        <i class="bi bi-info-circle-fill fs-4 me-3"></i>
        <div>
            <strong>Import Completeness Note:</strong>
            <?= !empty($summaryMeta['has_upload'])
                ? 'The upload for ' . h(date('d-m-Y', strtotime($dateParam))) . ' is marked as a <strong>Partial Upload</strong>.'
                : 'No complete biometric export has been confirmed for ' . h(date('d-m-Y', strtotime($dateParam))) . '.' ?>
            Students without a scan are shown as <strong>Not Recorded</strong> instead of Absent.
        </div>
    </div>
<?php elseif ($reportType === 'student' && !empty($summaryMeta['student'])): ?>
    <div class="row g-3 mb-4">
        <div class="col-md-3 col-6">
            <div class="card p-3 border-start border-4 border-success">
                <small class="text-muted fw-semibold">PRESENT DAYS</small>
                <div class="fs-4 fw-bold text-success"><?= (int)$summaryMeta['present'] ?></div>
            </div>
        </div>
        <div class="col-md-3 col-6">
            <div class="card p-3 border-start border-4 border-warning">
                <small class="text-muted fw-semibold">LATE ARRIVALS</small>
                <div class="fs-4 fw-bold text-warning"><?= (int)$summaryMeta['late'] ?></div>
            </div>
        </div>
        <div class="col-md-3 col-6">
            <div class="card p-3 border-start border-4 border-info">
                <small class="text-muted fw-semibold">INCOMPLETE SCANS</small>
                <div class="fs-4 fw-bold text-info"><?= (int)$summaryMeta['incomp'] ?></div>
            </div>
        </div>
        <div class="col-md-3 col-6">
            <div class="card p-3 border-start border-4 border-danger">
                <small class="text-muted fw-semibold">VERIFIED ABSENCES</small>
                <div class="fs-4 fw-bold text-danger"><?= (int)$summaryMeta['absent'] ?></div>
            </div>
        </div>
    </div>
<?php endif; ?>

<!-- Report Results Table -->
<div class="card shadow-sm mb-4">
    <div class="card-header bg-transparent py-3 d-flex justify-content-between align-items-center">
        <h5 class="fw-bold mb-0"><?= h($reportTitle) ?></h5>
        <span class="badge bg-secondary"><?= count($tableRows) ?> Row(s)</span>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <?php foreach ($headers as $hdr): ?>
                            <th><?= h($hdr) ?></th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($tableRows)): ?>
                        <tr>
                            <td colspan="<?= count($headers) ?>" class="text-center text-muted py-4">
                                No matching attendance records found for the selected criteria.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($tableRows as $r): ?>
                            <tr>
                                <?php if ($reportType === 'daily'): ?>
                                    <td><code><?= h($r['sid']) ?></code></td>
                                    <td class="fw-semibold"><?= h($r['name']) ?></td>
                                    <td><?= h($r['class']) ?></td>
                                    <td><?= h($r['section']) ?></td>
                                    <td><?= h($r['date']) ?></td>
                                    <td><?= h($r['in']) ?></td>
                                    <td><?= h($r['out']) ?></td>
                                    <td><?= h($r['hours']) ?></td>
                                    <td><?= (int)$r['scans'] ?></td>
                                    <td><?= BiometricService::statusBadge($r['status']) ?></td>
                                    <td class="small text-muted"><?= h($r['remarks']) ?></td>
                                <?php elseif ($reportType === 'weekly' || $reportType === 'monthly'): ?>
                                    <td><code><?= h($r['sid']) ?></code></td>
                                    <td class="fw-semibold"><?= h($r['name']) ?></td>
                                    <td><?= h($r['class']) ?></td>
                                    <td><?= h($r['section']) ?></td>
                                    <td><span class="badge bg-success"><?= (int)$r['present'] ?></span></td>
                                    <td><span class="badge bg-warning text-dark"><?= (int)$r['late'] ?></span></td>
                                    <td><span class="badge bg-info text-dark"><?= (int)$r['incomplete'] ?></span></td>
                                    <td><?= $r['absent'] === 'N/A' ? '<span class="text-muted">N/A</span>' : '<span class="badge bg-danger">' . (int)$r['absent'] . '</span>' ?></td>
                                    <td><?= (int)$r['complete_days'] ?></td>
                                    <td class="fw-semibold"><?= h($r['pct']) ?></td>
                                    <td><?= h($r['avg_hours']) ?></td>
                                <?php elseif ($reportType === 'student'): ?>
                                    <td><?= h($r['date']) ?></td>
                                    <td><?= h($r['day']) ?></td>
                                    <td><?= h($r['in']) ?></td>
                                    <td><?= h($r['out']) ?></td>
                                    <td><?= h($r['hours']) ?></td>
                                    <td><?= (int)$r['scans'] ?></td>
                                    <td><?= BiometricService::statusBadge($r['status']) ?></td>
                                    <td class="small text-muted"><?= h($r['remarks']) ?></td>
                                <?php elseif ($reportType === 'search'): ?>
                                    <td><?= h($r['date']) ?></td>
                                    <td><code><?= h($r['sid']) ?></code></td>
                                    <td class="fw-semibold"><?= h($r['name']) ?></td>
                                    <td><?= h($r['class']) ?></td>
                                    <td><?= h($r['section']) ?></td>
                                    <td><?= h($r['in']) ?></td>
                                    <td><?= h($r['out']) ?></td>
                                    <td><?= h($r['hours']) ?></td>
                                    <td><?= (int)$r['scans'] ?></td>
                                    <td><?= BiometricService::statusBadge($r['status']) ?></td>
                                    <td class="small text-muted"><?= h($r['remarks']) ?></td>
                                <?php elseif ($reportType === 'class'): ?>
                                    <td class="fw-semibold"><?= h($r['class']) ?></td>
                                    <td><?= h($r['section']) ?></td>
                                    <td><?= (int)$r['students'] ?></td>
                                    <td><span class="badge bg-primary"><?= (int)$r['present'] ?></span></td>
                                    <td><span class="badge bg-success"><?= (int)$r['on_time'] ?></span></td>
                                    <td><span class="badge bg-warning text-dark"><?= (int)$r['late'] ?></span></td>
                                    <td><span class="badge bg-info text-dark"><?= (int)$r['incomplete'] ?></span></td>
                                    <td><?= (int)$r['comp_days'] ?></td>
                                    <td><?= $r['absent'] === 'N/A' ? '<span class="text-muted">N/A</span>' : '<span class="badge bg-danger">' . (int)$r['absent'] . '</span>' ?></td>
                                    <td class="fw-bold"><?= h($r['pct']) ?></td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
