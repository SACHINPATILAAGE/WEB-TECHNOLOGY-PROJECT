<?php
/**
 * auth.php
 * Authentication and Authorization helper functions.
 *
 * VIVA CONCEPTS IMPLEMENTED:
 *  3 – Session   : session_start, session_regenerate_id, timeout check
 *  4 – Cookie    : Remember Me token cookie
 *  8 – Auth/Authz: require_role(), is_logged_in(), login_user()
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/functions.php';

// ─── Start / validate session ────────────────────────────────────────────────
// VIVA CONCEPT 3 – Session:
// session_start() resumes the existing session or starts a new one.
// We configure cookie security flags before calling it.
if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,          // Session cookie (expires when browser closes)
        'path'     => COOKIE_PATH,
        'secure'   => false,      // Set true in production (HTTPS)
        'httponly' => true,       // JS cannot access session cookie
        'samesite' => 'Strict',   // CSRF protection
    ]);
    session_start();
}

// ─── Session Timeout Check ───────────────────────────────────────────────────
// If the user has been inactive for SESSION_TIMEOUT seconds, destroy the session
if (isset($_SESSION['user_id']) && isset($_SESSION['last_active'])) {
    if ((time() - $_SESSION['last_active']) > SESSION_TIMEOUT) {
        session_unset();
        session_destroy();
        // Redirect to login with timeout message
        header('Location: ' . BASE_URL . '/login.php?reason=timeout');
        exit;
    }
}
// Update last active time on every page load
if (isset($_SESSION['user_id'])) {
    $_SESSION['last_active'] = time();
}

// ─── Remember Me Auto-Login ──────────────────────────────────────────────────
// VIVA CONCEPT 4 – Cookie:
// If there is no active session but a remember-me cookie exists, try auto-login
if (!isset($_SESSION['user_id']) && isset($_COOKIE[REMEMBER_COOKIE])) {
    $token = $_COOKIE[REMEMBER_COOKIE];
    $pdo   = db();

    // Look up the token in remember_tokens table
    $stmt = $pdo->prepare(
        "SELECT rt.user_id, u.name, u.role, u.class_id, u.section_id
         FROM remember_tokens rt
         JOIN users u ON u.id = rt.user_id
         WHERE rt.token = ? AND rt.expires_at > NOW() AND u.is_active = 1"
    );
    $stmt->execute([$token]);
    $row = $stmt->fetch();

    if ($row) {
        // Re-issue a fresh session for the remembered user
        session_regenerate_id(true); // Prevent session fixation
        $_SESSION['user_id']   = $row['user_id'];
        $_SESSION['name']      = $row['name'];
        $_SESSION['role']      = $row['role'];
        $_SESSION['class_id']  = $row['class_id'];
        $_SESSION['section_id'] = $row['section_id'];
        $_SESSION['last_active'] = time();

        log_activity('AUTO_LOGIN', 'Logged in via Remember Me cookie');
    } else {
        // Token invalid or expired – delete the cookie
        setcookie(REMEMBER_COOKIE, '', time() - 3600, COOKIE_PATH, '', false, true);
    }
}

// ═══════════════════════════════════════════════════════════════════════════
// AUTHENTICATION FUNCTIONS
// ═══════════════════════════════════════════════════════════════════════════

/**
 * is_logged_in() – Returns true if a user session exists.
 */
function is_logged_in(): bool
{
    return isset($_SESSION['user_id']);
}

/**
 * login_user() – Validate credentials, create session, handle Remember Me.
 *
 * VIVA CONCEPT 8 – Auth:
 * Students log in with roll number, parents with mobile/email, staff with email.
 *
 * @param  string $identifier  Roll number, email, or mobile
 * @param  string $password    Plain-text password to verify
 * @param  bool   $remember    Whether to set a Remember Me cookie
 * @return array  ['success' => bool, 'error' => 'message', 'role' => 'student', ...]
 */
function login_user(string $identifier, string $password, bool $remember = false): array
{
    $pdo = db();

    // Find the user by roll number OR email OR mobile (PDO prepared statement)
    $stmt = $pdo->prepare(
        "SELECT id, name, email, mobile, password_hash, role, class_id, section_id, is_active
         FROM users
         WHERE (roll_number = ? OR email = ? OR mobile = ?) AND is_active = 1
         LIMIT 1"
    );
    $stmt->execute([$identifier, $identifier, $identifier]);
    $user = $stmt->fetch();

    if (!$user) {
        return ['success' => false, 'error' => 'Invalid credentials. User not found.'];
    }

    // VIVA CONCEPT 6 – Encryption (password):
    // password_verify() compares the plain-text password with the bcrypt hash
    if (!password_verify($password, $user['password_hash'])) {
        log_activity('LOGIN_FAIL', 'Failed login for: ' . $identifier, $user['id']);
        return ['success' => false, 'error' => 'Incorrect password.'];
    }

    // ── Create session ─────────────────────────────────────────────────────
    // VIVA CONCEPT 3 – Session: session_regenerate_id prevents session fixation
    session_regenerate_id(true);
    $_SESSION['user_id']    = $user['id'];
    $_SESSION['name']       = $user['name'];
    $_SESSION['role']       = $user['role'];
    $_SESSION['class_id']   = $user['class_id'];
    $_SESSION['section_id'] = $user['section_id'];
    $_SESSION['last_active'] = time();

    // ── Remember Me Cookie ──────────────────────────────────────────────────
    // VIVA CONCEPT 4 – Cookie:
    if ($remember) {
        $token = bin2hex(random_bytes(32)); // 64-char secure random token
        $expiry = date('Y-m-d H:i:s', time() + REMEMBER_EXPIRY);

        // Delete old tokens for this user then insert new one
        $del = $pdo->prepare("DELETE FROM remember_tokens WHERE user_id = ?");
        $del->execute([$user['id']]);

        $ins = $pdo->prepare(
            "INSERT INTO remember_tokens (user_id, token, expires_at) VALUES (?, ?, ?)"
        );
        $ins->execute([$user['id'], $token, $expiry]);

        // Set the cookie: HttpOnly=true so JS can't read it, SameSite=Strict for CSRF protection
        setcookie(REMEMBER_COOKIE, $token, [
            'expires'  => time() + REMEMBER_EXPIRY,
            'path'     => COOKIE_PATH,
            'secure'   => false,   // true in production
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
    }

    log_activity('LOGIN', 'Successful login', $user['id']);

    return ['success' => true, 'role' => $user['role']];
}

/**
 * logout_user() – Destroy the session and remove Remember Me cookie.
 * VIVA CONCEPT 3 – Session: Properly destroy session on logout.
 */
function logout_user(): void
{
    log_activity('LOGOUT', 'User logged out');

    // Remove Remember Me cookie and DB token
    if (isset($_COOKIE[REMEMBER_COOKIE])) {
        $token = $_COOKIE[REMEMBER_COOKIE];
        try {
            $pdo = db();
            $stmt = $pdo->prepare("DELETE FROM remember_tokens WHERE token = ?");
            $stmt->execute([$token]);
        } catch (PDOException $e) { /* silent */ }

        // Expire the cookie immediately
        setcookie(REMEMBER_COOKIE, '', time() - 3600, COOKIE_PATH, '', false, true);
    }

    session_unset();   // Clear all session variables
    session_destroy(); // Destroy the session file
}

// ═══════════════════════════════════════════════════════════════════════════
// AUTHORIZATION FUNCTIONS
// VIVA CONCEPT 8 – Authorization
// ═══════════════════════════════════════════════════════════════════════════

/**
 * require_login() – Redirect to login page if user is not logged in.
 * Call at the top of every protected page.
 */
function require_login(): void
{
    if (!is_logged_in()) {
        redirect(BASE_URL . '/login.php?reason=login_required');
    }
}

/**
 * require_role() – Abort with 403 if the logged-in user does not have
 * one of the required roles.
 *
 * Usage:  require_role(['teacher', 'admin']);
 *
 * @param  array $roles  Allowed roles (e.g., ['teacher','admin','principal'])
 */
function require_role(array $roles): void
{
    require_login(); // Must be logged in first

    if (!in_array($_SESSION['role'], $roles, true)) {
        http_response_code(403);
        include __DIR__ . '/../includes/header.php';
        echo '<div class="container mt-5 text-center">
                <h1 class="display-1">403</h1>
                <h3>Access Denied</h3>
                <p>You do not have permission to view this page.</p>
                <a href="' . BASE_URL . '/index.php" class="btn btn-primary">Go Home</a>
              </div>';
        include __DIR__ . '/../includes/footer.php';
        exit;
    }
}

/**
 * current_user() – Fetch full user row from DB for the logged-in user.
 * Cached in a static variable to avoid repeated queries.
 */
function current_user(): ?array
{
    static $user = null;
    if ($user !== null) return $user;

    if (!is_logged_in()) return null;

    $pdo  = db();
    $stmt = $pdo->prepare(
        "SELECT u.*, c.name AS class_name, s.name AS section_name
         FROM users u
         LEFT JOIN classes c ON c.id = u.class_id
         LEFT JOIN sections s ON s.id = u.section_id
         WHERE u.id = ?"
    );
    $stmt->execute([$_SESSION['user_id']]);
    $user = $stmt->fetch() ?: null;
    return $user;
}
