<?php
/**
 * logout.php
 * Session termination and logout script
 * Shrinath Vidyalay, Tarangphal
 *
 * VIVA CONCEPTS IMPLEMENTED:
 *  1 – PHP Includes : auth.php
 *  3 – Session      : logout_user() calls session_unset() & session_destroy()
 *  4 – Cookie       : removes the Remember Me cookie from user's browser
 * 10 – Logging      : logs LOGOUT event in activity_logs table
 */

require_once __DIR__ . '/includes/auth.php';

// ─── VIVA CONCEPT 3 & 4 (Session Destroy & Cookie Deletion) ─────────────────
// logout_user() logs the event, removes the DB remember token, expires the cookie,
// unsets $_SESSION variables, and completely terminates the session.
logout_user();

// Start a clean, fresh session just to hold the goodbye flash notification
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
flash('info', 'You have been successfully logged out.');

// Redirect back to login page
redirect(BASE_URL . '/login.php');
