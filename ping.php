<?php
/**
 * ping.php
 * Session Keep-Alive Endpoint
 * Shrinath Vidyalay, Tarangphal
 *
 * VIVA CONCEPTS IMPLEMENTED:
 *  1 – PHP Includes : auth.php
 *  3 – Session      : updates $_SESSION['last_active'] to prevent inactivity timeout
 *
 * Called asynchronously via fetch() by JavaScript before the 20-minute timeout occurs.
 */

require_once __DIR__ . '/includes/auth.php';

// Set JSON content header
header('Content-Type: application/json; charset=utf-8');

if (is_logged_in()) {
    // Touch session activity timestamp
    $_SESSION['last_active'] = time();

    echo json_encode([
        'status'      => 'ok',
        'authenticated' => true,
        'user_id'     => $_SESSION['user_id'],
        'time'        => time()
    ]);
} else {
    echo json_encode([
        'status'        => 'ok',
        'authenticated' => false,
        'message'       => 'No active session'
    ]);
}
exit;
