<?php
/**
 * download.php
 * Secure File Download & Streaming Controller
 * Shrinath Vidyalay, Tarangphal
 *
 * VIVA CONCEPTS IMPLEMENTED:
 *  1 – PHP Includes     : auth.php
 *  2 – Database (PDO)   : Lookup attachment metadata from `attachments` table
 *  3 – Session          : $_SESSION['user_id'] and role
 *  7 – Input Validation : Whitelist sanitization on filename, path traversal protection
 *  8 – Authorization    : Multi-tier permission verification before serving files
 *  9 – File Download    : Obfuscated disk paths, correct Content-Type & disposition headers
 * 10 – Audit Logging    : log_activity() records every download event
 */

require_once __DIR__ . '/includes/auth.php';

// ─── VIVA CONCEPT 8 (Authorization Check) ───────────────────────────────────
require_login();

$userId = (int) $_SESSION['user_id'];
$userRole = $_SESSION['role'] ?? '';

// ─── VIVA CONCEPT 7 (Input Validation & Sanitization) ───────────────────────
$filename = trim($_GET['file'] ?? '');
$type     = trim($_GET['type'] ?? 'attachment'); // 'attachment' or 'homework'

if ($filename === '') {
    http_response_code(400);
    die('<h3>400 Bad Request: Missing file parameter.</h3>');
}

// Security: Prevent Directory Traversal attack (e.g., ../../../etc/passwd)
if (basename($filename) !== $filename || str_contains($filename, '..') || str_contains($filename, '/') || str_contains($filename, '\\')) {
    log_activity('SECURITY_ALERT', 'Directory traversal attempt in download: ' . $filename);
    http_response_code(400);
    die('<h3>400 Bad Request: Invalid file parameter format.</h3>');
}

$pdo = db();

// ─── VIVA CONCEPT 2 (PDO Prepared Query for File Metadata) ──────────────────
// Find the attachment record in DB to discover its category and associated entity
$stmt = $pdo->prepare(
    "SELECT a.*, 
            g.user_id AS grievance_owner, g.assigned_to, g.is_anonymous,
            h.teacher_id, h.class_id AS hw_class_id, h.section_id AS hw_section_id
     FROM attachments a
     LEFT JOIN grievances g ON g.id = a.grievance_id
     LEFT JOIN homework h ON h.id = a.homework_id
     WHERE a.filename_stored = ?
     LIMIT 1"
);
$stmt->execute([$filename]);
$fileRecord = $stmt->fetch();

if (!$fileRecord) {
    http_response_code(404);
    die('<h3>404 Not Found: File not found or unregistered.</h3>');
}

// ─── VIVA CONCEPT 8 (Role-based Authorization Logic) ────────────────────────
$isAuthorized = false;

// 1. Administrators and Principal have full access to school documents
if (in_array($userRole, ['admin', 'principal'], true)) {
    $isAuthorized = true;
}
// 2. Grievance attachments authorization
elseif (!empty($fileRecord['grievance_id'])) {
    // Complainant can download their own attachments
    if ($fileRecord['grievance_owner'] == $userId) {
        $isAuthorized = true;
    }
    // Teacher assigned to this grievance
    elseif ($fileRecord['assigned_to'] == $userId) {
        $isAuthorized = true;
    }
    // Parent linked to the complainant student
    elseif ($userRole === 'parent') {
        $psCheck = $pdo->prepare(
            "SELECT id FROM parent_student WHERE parent_id = ? AND student_id = ?"
        );
        $psCheck->execute([$userId, $fileRecord['grievance_owner']]);
        if ($psCheck->fetch()) {
            $isAuthorized = true;
        }
    }
}
// 3. Homework / Notes attachments authorization
elseif (!empty($fileRecord['homework_id'])) {
    // Teacher who uploaded the homework
    if ($fileRecord['teacher_id'] == $userId) {
        $isAuthorized = true;
    }
    // Students enrolled in that class
    elseif ($userRole === 'student') {
        $stdCheck = $pdo->prepare(
            "SELECT class_id, section_id FROM users WHERE id = ?"
        );
        $stdCheck->execute([$userId]);
        $student = $stdCheck->fetch();

        if ($student && $student['class_id'] == $fileRecord['hw_class_id']) {
            if (empty($fileRecord['hw_section_id']) || $student['section_id'] == $fileRecord['hw_section_id']) {
                $isAuthorized = true;
            }
        }
    }
    // Parents of enrolled students
    elseif ($userRole === 'parent') {
        $pCheck = $pdo->prepare(
            "SELECT u.id FROM parent_student ps 
             JOIN users u ON u.id = ps.student_id 
             WHERE ps.parent_id = ? AND u.class_id = ?
               AND (? IS NULL OR u.section_id = ?)"
        );
        $pCheck->execute([
            $userId,
            $fileRecord['hw_class_id'],
            $fileRecord['hw_section_id'],
            $fileRecord['hw_section_id']
        ]);
        if ($pCheck->fetch()) {
            $isAuthorized = true;
        }
    }
}

// If user uploaded the file themselves, they can always access it
if ($fileRecord['uploaded_by'] == $userId) {
    $isAuthorized = true;
}

if (!$isAuthorized) {
    log_activity('DOWNLOAD_DENIED', 'Unauthorized download attempt on: ' . $filename);
    http_response_code(403);
    die('<h3>403 Forbidden: You do not have permission to download this file.</h3>');
}

// ─── Locate file on the physical filesystem ────────────────────────────────
$subdir   = trim($fileRecord['subdir'] ?? '', '/\\');
$filePath = UPLOAD_DIR . ($subdir !== '' ? $subdir . '/' : '') . $fileRecord['filename_stored'];

if (!file_exists($filePath) || !is_readable($filePath)) {
    http_response_code(404);
    die('<h3>404 Not Found: Physical file is missing from storage.</h3>');
}

// ─── VIVA CONCEPT 10 (Audit Log) ───────────────────────────────────────────
log_activity(
    'FILE_DOWNLOAD',
    'Downloaded file: ' . $fileRecord['filename_original'] . ' (ID: ' . $fileRecord['id'] . ')'
);

// ─── VIVA CONCEPT 9 (File Streaming Headers) ───────────────────────────────
// Clean output buffer to prevent corrupted binary transfers
if (ob_get_level()) {
    ob_end_clean();
}

$mimeType     = $fileRecord['mime_type'] ?: 'application/octet-stream';
$originalName = str_replace(['"', "'", ';'], '', $fileRecord['filename_original']);
$fileSize     = filesize($filePath);

header('Content-Description: File Transfer');
header('Content-Type: ' . $mimeType);
header('Content-Disposition: attachment; filename="' . $originalName . '"');
header('Expires: 0');
header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
header('Pragma: public');
header('Content-Length: ' . $fileSize);

// Stream file in 8KB chunks to prevent high memory usage
$handle = fopen($filePath, 'rb');
if ($handle !== false) {
    while (!feof($handle)) {
        echo fread($handle, 8192);
        flush();
    }
    fclose($handle);
} else {
    readfile($filePath);
}
exit;
