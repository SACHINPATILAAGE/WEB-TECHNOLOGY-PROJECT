<?php
/**
 * admin/biometric_template.php
 * Downloads a sample Excel (.xlsx) or CSV (.csv) biometric attendance template
 * populated with existing student roll numbers / biometric codes for easy testing.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/BiometricService.php';
require_once __DIR__ . '/../includes/BiometricSpreadsheet.php';

require_role(['admin', 'principal', 'teacher']);

$pdo = db();
BiometricService::ensureTables($pdo);

$format  = strtolower(trim($_GET['format'] ?? 'xlsx'));
$variant = strtolower(trim($_GET['variant'] ?? 'standard')); // 'standard' | 'with_io'
$today   = date('d-m-Y');

// Fetch up to 3 active students from DB so the template matches real students when tested
$stmt = $pdo->query("
    SELECT u.id, u.name, u.roll_number, m.biometric_code
    FROM users u
    LEFT JOIN biometric_student_map m ON m.user_id = u.id
    WHERE u.role = 'student' AND u.is_active = 1
    ORDER BY u.id ASC
    LIMIT 3
");
$students = $stmt->fetchAll();

if (empty($students)) {
    $students = [
        ['id' => 101, 'name' => 'Rahul', 'roll_number' => '101', 'biometric_code' => '101'],
        ['id' => 102, 'name' => 'Priya', 'roll_number' => '102', 'biometric_code' => '102'],
    ];
}

if ($variant === 'with_io') {
    $headers = ['Student ID', 'Name', 'Date', 'Time', 'IN/OUT'];
    $rows = [];
    foreach ($students as $idx => $st) {
        $sid = $st['biometric_code'] ?: ($st['roll_number'] ?: (string)$st['id']);
        $rows[] = [$sid, $st['name'], $today, $idx === 0 ? '09:00 AM' : '09:20 AM', 'IN'];
        if ($idx === 0) {
            // Multiple scans in the day
            $rows[] = [$sid, $st['name'], $today, '01:10 PM', 'OUT'];
            $rows[] = [$sid, $st['name'], $today, '01:45 PM', 'IN'];
        }
        $rows[] = [$sid, $st['name'], $today, $idx === 0 ? '04:30 PM' : '03:45 PM', 'OUT'];
    }
} else {
    $headers = ['Student ID', 'Name', 'Date', 'Time'];
    $rows = [];
    foreach ($students as $idx => $st) {
        $sid = $st['biometric_code'] ?: ($st['roll_number'] ?: (string)$st['id']);
        $rows[] = [$sid, $st['name'], $today, $idx === 0 ? '09:00 AM' : '09:15 AM'];
        if ($idx === 0) {
            $rows[] = [$sid, $st['name'], $today, '01:15 PM'];
        }
        $rows[] = [$sid, $st['name'], $today, $idx === 0 ? '04:30 PM' : '03:45 PM'];
    }
}

log_activity('BIOMETRIC_TEMPLATE_DOWNLOAD', "Downloaded {$format} ({$variant}) attendance template");

if ($format === 'csv') {
    BiometricSpreadsheet::streamCsv('biometric_attendance_template.csv', $headers, $rows);
} else {
    BiometricSpreadsheet::streamXlsx('biometric_attendance_template.xlsx', $headers, $rows, 'Attendance_Log');
}
