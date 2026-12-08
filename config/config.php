<?php
/**
 * config.php
 * Central configuration file for School Grievance and Communication System
 * Shrinath Vidyalay, Tarangphal
 *
 * VIVA CONCEPT: This file holds all app-wide constants so you only change
 * one place when deploying. It is included with require_once everywhere.
 */

// ─── Application ────────────────────────────────────────────────────────────
define('APP_NAME',    'Shrinath Vidyalay Grievance System');
define('APP_VERSION', '1.0.0');

// Auto-detect the correct public base URL for the current server environment.
// This allows the app to work both under XAMPP (e.g. /school_grievance)
// and under PHP's built-in server (e.g. http://127.0.0.1:8000).
$httpHost = $_SERVER['HTTP_HOST'] ?? '127.0.0.1:8000';
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['SERVER_PORT'] ?? 80) == 443
    ? 'https'
    : 'http';
$projectRoot = realpath(__DIR__ . '/..');
$documentRoot = isset($_SERVER['DOCUMENT_ROOT']) ? realpath($_SERVER['DOCUMENT_ROOT']) : false;
$basePath = '';

if ($projectRoot && $documentRoot && strcasecmp($projectRoot, $documentRoot) !== 0) {
    $documentRootPrefix = rtrim($documentRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    if (stripos($projectRoot, $documentRootPrefix) === 0) {
        $relativePath = substr($projectRoot, strlen($documentRootPrefix));
        $basePath = '/' . str_replace(DIRECTORY_SEPARATOR, '/', $relativePath);
    }
} elseif (!$projectRoot || !$documentRoot) {
    $scriptDirectory = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/index.php'), '/\\');
    $basePath = preg_replace('#/(admin|student|parent|teacher)$#', '', $scriptDirectory);
    if ($basePath === '.' || $basePath === '/' || $basePath === '\\') {
        $basePath = '';
    }
}
define('BASE_URL', $scheme . '://' . $httpHost . $basePath);

// ─── Database Credentials ───────────────────────────────────────────────────
define('DB_HOST', 'localhost');
define('DB_NAME', 'school_grievance');
define('DB_USER', 'root');
define('DB_PASS', '');          // Default XAMPP password is empty
define('DB_CHARSET', 'utf8mb4');

// ─── AES-256-CBC Encryption Key & IV ────────────────────────────────────────
// VIVA CONCEPT 6 – Encryption:
// This 32-byte key is used by openssl_encrypt/openssl_decrypt (AES-256-CBC).
// In production store this in a .env file OUTSIDE the web root.
// The IV is generated fresh for every encryption and stored alongside the data.
define('ENCRYPT_KEY', 'ShrNat$V!d@2026#SecureKey32Bytes!'); // exactly 32 chars
define('ENCRYPT_CIPHER', 'AES-256-CBC');

// ─── Session Settings ────────────────────────────────────────────────────────
// VIVA CONCEPT 3 – Session:
define('SESSION_TIMEOUT', 1200); // 20 minutes of inactivity (seconds)

// ─── Cookie Settings ────────────────────────────────────────────────────────
// VIVA CONCEPT 4 – Cookie:
define('REMEMBER_COOKIE',   'sgcs_remember');   // "Remember me" token cookie
define('REMEMBER_EXPIRY',   30 * 24 * 3600);    // 30 days in seconds
define('THEME_COOKIE',      'sgcs_theme');       // Stores light/dark preference
// Limit application cookies to this installation's public path.
define('COOKIE_PATH', $basePath !== '' ? $basePath . '/' : '/');

// ─── File Upload Settings ────────────────────────────────────────────────────
// VIVA CONCEPT 9 – File Upload:
define('UPLOAD_DIR',      __DIR__ . '/../uploads/');  // One level above web root is ideal;
                                                       // here we keep it inside with .htaccess
define('MAX_FILE_SIZE',   2 * 1024 * 1024);           // 2 MB
define('ALLOWED_TYPES',   ['jpg', 'jpeg', 'png', 'pdf', 'docx', 'doc']);
define('ALLOWED_MIMES',   [
    'image/jpeg', 'image/png',
    'application/pdf',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'application/msword'
]);

// ─── Ticket Prefix ──────────────────────────────────────────────────────────
define('TICKET_PREFIX', 'GRV');

// ─── Escalation Days ────────────────────────────────────────────────────────
// Grievances not resolved in ESCALATION_DAYS are escalated to Principal
define('ESCALATION_DAYS', 7);

// ─── Error Reporting (turn OFF in production) ───────────────────────────────
ini_set('display_errors', 1);
error_reporting(E_ALL);
