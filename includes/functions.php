<?php
/**
 * functions.php
 * Shared helper functions used across the entire application.
 *
 * VIVA CONCEPTS IMPLEMENTED HERE:
 *  6  – Encryption  : encrypt_field() / decrypt_field()
 *  7  – Validation  : validate_form(), sanitize_output(), csrf_token(), verify_csrf()
 *  9  – File Upload : handle_upload()
 *  10 – Logging     : log_activity()
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/config.php';

// ═══════════════════════════════════════════════════════════════════════════
// SECTION 1 – OUTPUT SANITISATION (XSS Prevention)
// VIVA CONCEPT 7 – Validation / Sanitize output
// ═══════════════════════════════════════════════════════════════════════════

/**
 * h() – Shorthand for htmlspecialchars()
 * Always use h() when printing user-supplied data to prevent XSS.
 * @param  string $str  Raw string (from DB or user input)
 * @return string       HTML-safe string
 */
function h(string $str): string
{
    return htmlspecialchars($str, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

// ═══════════════════════════════════════════════════════════════════════════
// SECTION 2 – CSRF TOKEN
// VIVA CONCEPT 7 – Validation / CSRF
// ═══════════════════════════════════════════════════════════════════════════

/**
 * csrf_token() – Return a hidden CSRF token HTML input field.
 * A fresh token is generated per session and stored in $_SESSION['csrf_token'].
 * Include this in EVERY POST form.
 */
function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32)); // 64-char hex string
    }
    // Output a hidden field so we can verify on POST
    return '<input type="hidden" name="csrf_token" value="' . $_SESSION['csrf_token'] . '">';
}

/**
 * verify_csrf() – Verify the CSRF token submitted with a form.
 * Terminates the script with a 403 if the token is missing or invalid.
 */
function verify_csrf(): void
{
    if (
        empty($_POST['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'])
    ) {
        http_response_code(403);
        die('<h2>403 – Invalid CSRF token. Please go back and try again.</h2>');
    }
}

// ═══════════════════════════════════════════════════════════════════════════
// SECTION 3 – AES-256-CBC ENCRYPTION / DECRYPTION
// VIVA CONCEPT 6 – Encryption
// ═══════════════════════════════════════════════════════════════════════════

/**
 * encrypt_field() – Encrypt a string with AES-256-CBC.
 * A random 16-byte IV is generated each time and prepended to the cipher text
 * (separated by "::") so we can extract it during decryption.
 *
 * @param  string $plaintext  The text to encrypt (e.g., complaint description)
 * @return string             base64-encoded "IV::ciphertext"
 */
function encrypt_field(string $plaintext): string
{
    $ivLen = openssl_cipher_iv_length(ENCRYPT_CIPHER); // AES-256-CBC IV = 16 bytes
    $iv    = openssl_random_pseudo_bytes($ivLen);       // Random IV every time

    $ciphertext = openssl_encrypt($plaintext, ENCRYPT_CIPHER, ENCRYPT_KEY, 0, $iv);

    // Store as base64(iv) :: base64(ciphertext) so it is safe to put in the DB
    return base64_encode($iv) . '::' . $ciphertext;
}

/**
 * decrypt_field() – Decrypt a value encrypted by encrypt_field().
 *
 * @param  string $data   The stored "base64(iv)::ciphertext" string
 * @return string         The original plaintext, or "[Decryption Error]"
 */
function decrypt_field(string $data): string
{
    if (!str_contains($data, '::')) {
        return $data; // Not encrypted, return as-is (backward compat)
    }
    [$ivB64, $ciphertext] = explode('::', $data, 2);
    $iv = base64_decode($ivB64);

    $plaintext = openssl_decrypt($ciphertext, ENCRYPT_CIPHER, ENCRYPT_KEY, 0, $iv);

    return ($plaintext !== false) ? $plaintext : '[Decryption Error]';
}

// ═══════════════════════════════════════════════════════════════════════════
// SECTION 4 – TICKET ID GENERATION
// ═══════════════════════════════════════════════════════════════════════════

/**
 * generate_ticket_id() – Create a ticket ID like GRV-2026-0001.
 * Counts existing grievances for the year to build the sequence number.
 */
function generate_ticket_id(): string
{
    $year = date('Y');
    $pdo  = db();

    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM grievances WHERE YEAR(created_at) = ?"
    );
    $stmt->execute([$year]);
    $count = (int) $stmt->fetchColumn();

    return TICKET_PREFIX . '-' . $year . '-' . str_pad($count + 1, 4, '0', STR_PAD_LEFT);
}

// ═══════════════════════════════════════════════════════════════════════════
// SECTION 5 – FILE UPLOAD HANDLER
// VIVA CONCEPT 9 – File/Image Upload
// ═══════════════════════════════════════════════════════════════════════════

/**
 * handle_upload() – Validate and store an uploaded file securely.
 *
 * Checks:
 *  - File was uploaded without PHP error
 *  - MIME type is in the whitelist
 *  - Extension is in the whitelist
 *  - File size ≤ MAX_FILE_SIZE (2 MB)
 *
 * On success, moves the file to UPLOAD_DIR with a random name and returns
 * ['success' => true, 'filename' => 'abc123.pdf', 'original' => 'hw.pdf']
 * On failure, returns ['success' => false, 'error' => 'reason']
 *
 * @param  array  $file    Element from $_FILES (e.g., $_FILES['attachment'])
 * @param  string $subdir  Sub-folder inside UPLOAD_DIR (e.g., 'homework')
 * @return array
 */
function handle_upload(array $file, string $subdir = ''): array
{
    // 1. PHP upload error check
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return ['success' => false, 'error' => 'Upload error code: ' . $file['error']];
    }

    // 2. MIME type check using finfo (not trusting $_FILES['type'])
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime  = $finfo->file($file['tmp_name']);
    if (!in_array($mime, ALLOWED_MIMES, true)) {
        return ['success' => false, 'error' => 'File type not allowed: ' . $mime];
    }

    // 3. Extension check
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ALLOWED_TYPES, true)) {
        return ['success' => false, 'error' => 'Extension not allowed: .' . $ext];
    }

    // 4. File size check
    if ($file['size'] > MAX_FILE_SIZE) {
        return ['success' => false, 'error' => 'File too large (max 2 MB)'];
    }

    // 5. Build destination directory
    $destDir = UPLOAD_DIR . ($subdir ? trim($subdir, '/') . '/' : '');
    if (!is_dir($destDir)) {
        mkdir($destDir, 0755, true); // Create sub-directory if it doesn't exist
    }

    // 6. Generate a random filename to prevent overwriting and path traversal
    $newName = bin2hex(random_bytes(16)) . '.' . $ext; // e.g., 3f9a...c2.pdf
    $destPath = $destDir . $newName;

    // 7. Move from temp location to uploads folder
    if (!move_uploaded_file($file['tmp_name'], $destPath)) {
        return ['success' => false, 'error' => 'Failed to move uploaded file'];
    }

    return [
        'success'   => true,
        'filename'  => $newName,                     // Stored name (random)
        'original'  => basename($file['name']),      // Original user filename
        'subdir'    => $subdir,
        'mime'      => $mime,
    ];
}

// ═══════════════════════════════════════════════════════════════════════════
// SECTION 6 – ACTIVITY LOGGER
// VIVA CONCEPT 10 – Log
// ═══════════════════════════════════════════════════════════════════════════

/**
 * log_activity() – Insert a row into activity_logs table.
 * Call this after every significant action: login, logout, add, update, delete,
 * upload, download, etc.
 *
 * @param  string   $action      Short description, e.g. "LOGIN", "SUBMIT_GRIEVANCE"
 * @param  string   $details     Longer human-readable detail
 * @param  int|null $userId      Who did it (null for guest/failed login)
 */
function log_activity(string $action, string $details = '', ?int $userId = null): void
{
    // Use the logged-in user from session if not explicitly passed
    if ($userId === null && isset($_SESSION['user_id'])) {
        $userId = $_SESSION['user_id'];
    }

    // Get visitor IP (handles proxies)
    $ip = $_SERVER['HTTP_X_FORWARDED_FOR']
        ?? $_SERVER['REMOTE_ADDR']
        ?? 'unknown';
    $ip = filter_var(explode(',', $ip)[0], FILTER_VALIDATE_IP) ?: 'unknown';

    try {
        $pdo  = db();
        $stmt = $pdo->prepare(
            "INSERT INTO activity_logs (user_id, action, details, ip_address, created_at)
             VALUES (?, ?, ?, ?, NOW())"
        );
        $stmt->execute([$userId, $action, $details, $ip]);
    } catch (PDOException $e) {
        error_log('log_activity failed: ' . $e->getMessage()); // Silent fail, don't crash page
    }
}

// ═══════════════════════════════════════════════════════════════════════════
// SECTION 7 – IN-APP NOTIFICATION SENDER
// ═══════════════════════════════════════════════════════════════════════════

/**
 * send_notification() – Save an in-app notification to the notifications table.
 * For classes 5-10, the parent is also notified.
 *
 * @param  int    $userId   Recipient user_id
 * @param  string $title    Short title
 * @param  string $message  Full notification message
 * @param  string $link     Optional URL the notification links to
 */
function send_notification(int $userId, string $title, string $message, string $link = ''): void
{
    try {
        $pdo  = db();
        $stmt = $pdo->prepare(
            "INSERT INTO notifications (user_id, title, message, link, is_read, created_at)
             VALUES (?, ?, ?, ?, 0, NOW())"
        );
        $stmt->execute([$userId, $title, $message, $link]);
    } catch (PDOException $e) {
        error_log('send_notification failed: ' . $e->getMessage());
    }
}

/**
 * get_unread_notifications() – Count unread notifications for the current user.
 */
function get_unread_count(): int
{
    if (empty($_SESSION['user_id'])) return 0;

    $pdo  = db();
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0"
    );
    $stmt->execute([$_SESSION['user_id']]);
    return (int) $stmt->fetchColumn();
}

// ═══════════════════════════════════════════════════════════════════════════
// SECTION 8 – ESCALATION CHECK (run via cron or on admin dashboard load)
// ═══════════════════════════════════════════════════════════════════════════

/**
 * check_escalations() – Escalate grievances older than ESCALATION_DAYS days
 * that are still 'Submitted' or 'Under Review'.
 * In production this would run as a scheduled cron job.
 * Here we run it when the admin dashboard loads.
 */
function check_escalations(): void
{
    $pdo = db();
    // Find grievances to escalate
    $stmt = $pdo->prepare(
        "SELECT id, ticket_id, user_id FROM grievances
         WHERE status IN ('Submitted','Under Review','In Progress')
           AND escalated = 0
           AND DATEDIFF(NOW(), created_at) >= ?"
    );
    $stmt->execute([ESCALATION_DAYS]);
    $rows = $stmt->fetchAll();

    foreach ($rows as $row) {
        // Mark as escalated
        $upd = $pdo->prepare(
            "UPDATE grievances SET escalated = 1, status = 'Under Review',
                    assigned_to = (SELECT id FROM users WHERE role = 'principal' LIMIT 1),
                    updated_at = NOW()
             WHERE id = ?"
        );
        $upd->execute([$row['id']]);

        // Log an update in grievance_updates
        $ins = $pdo->prepare(
            "INSERT INTO grievance_updates (grievance_id, updated_by, status, remarks, created_at)
             VALUES (?, NULL, 'Under Review', 'Auto-escalated to Principal after 7 days.', NOW())"
        );
        $ins->execute([$row['id']]);

        // Notify the complainant
        send_notification(
            $row['user_id'],
            'Grievance Escalated',
            'Your grievance ' . $row['ticket_id'] . ' has been escalated to the Principal.',
            BASE_URL . '/student/track.php?id=' . $row['id']
        );

        log_activity('ESCALATE', 'Auto-escalated grievance ' . $row['ticket_id']);
    }
}

// ═══════════════════════════════════════════════════════════════════════════
// SECTION 9 – MISC HELPERS
// ═══════════════════════════════════════════════════════════════════════════

/**
 * time_ago() – Human-readable time difference (e.g., "2 hours ago")
 */
function time_ago(string $datetime): string
{
    $now  = new DateTime();
    $past = new DateTime($datetime);
    $diff = $now->diff($past);

    if ($diff->days >= 1)  return $diff->days . ' day(s) ago';
    if ($diff->h >= 1)     return $diff->h . ' hour(s) ago';
    if ($diff->i >= 1)     return $diff->i . ' min(s) ago';
    return 'Just now';
}

/**
 * redirect() – Simple redirect helper.
 */
function redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}

/**
 * flash() – Store a one-time flash message in session.
 * Call flash('success', 'Saved!') then flash() to retrieve and clear it.
 */
function flash(?string $type = null, ?string $message = null): ?array
{
    if ($type && $message) {
        $_SESSION['flash'] = ['type' => $type, 'message' => $message];
        return null;
    }
    if (isset($_SESSION['flash'])) {
        $f = $_SESSION['flash'];
        unset($_SESSION['flash']);
        return $f;
    }
    return null;
}

/**
 * show_flash() – Render bootstrap alert from flash() data.
 */
function show_flash(): string
{
    $f = flash();
    if (!$f) return '';
    $type = in_array($f['type'], ['success','danger','warning','info']) ? $f['type'] : 'info';
    return '<div class="alert alert-' . $type . ' alert-dismissible fade show" role="alert">'
         . h($f['message'])
         . '<button type="button" class="btn-close" data-bs-dismiss="alert"></button>'
         . '</div>';
}

/**
 * status_badge() – Return a Bootstrap badge HTML for a grievance status.
 */
function status_badge(string $status): string
{
    $map = [
        'Submitted'    => 'secondary',
        'Under Review' => 'info',
        'In Progress'  => 'warning',
        'Resolved'     => 'success',
        'Closed'       => 'dark',
        'Rejected'     => 'danger',
    ];
    $color = $map[$status] ?? 'light';
    return '<span class="badge bg-' . $color . '">' . h($status) . '</span>';
}

/**
 * priority_badge() – Return a Bootstrap badge for grievance priority.
 */
function priority_badge(string $priority): string
{
    $map = ['Low' => 'success', 'Medium' => 'warning', 'High' => 'danger', 'Critical' => 'dark'];
    $color = $map[$priority] ?? 'secondary';
    return '<span class="badge bg-' . $color . '">' . h($priority) . '</span>';
}
