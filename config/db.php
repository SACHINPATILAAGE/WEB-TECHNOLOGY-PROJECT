<?php
/**
 * db.php
 * Database connection using PDO (PHP Data Objects)
 *
 * VIVA CONCEPT 2 – Database / PDO:
 * PDO (PHP Data Objects) provides a consistent interface for database access.
 * We use prepared statements everywhere to prevent SQL Injection.
 * This function returns a singleton PDO connection so the DB is opened once
 * per request even if db() is called many times.
 */

require_once __DIR__ . '/config.php';

/**
 * db() – Returns a singleton PDO database connection.
 *
 * Usage:  $pdo = db();
 *         $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
 *         $stmt->execute([$id]);
 */
function db(): PDO
{
    static $pdo = null; // Static variable persists across function calls in one request

    if ($pdo === null) {
        // DSN = Data Source Name tells PDO which driver and database to use
        $dsn = 'mysql:host=' . DB_HOST
             . ';dbname=' . DB_NAME
             . ';charset=' . DB_CHARSET;

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION, // Throw exceptions on error
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,       // Return rows as associative arrays
            PDO::ATTR_EMULATE_PREPARES   => false,                   // Use real prepared statements
        ];

        try {
            $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
        } catch (PDOException $e) {
            // Do NOT expose DB details in production; log instead
            error_log('DB Connection failed: ' . $e->getMessage());
            die('<h2 style="color:red;text-align:center">Database connection failed. Please check config.php</h2>');
        }
    }

    return $pdo;
}
