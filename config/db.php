<?php
require_once __DIR__ . '/config.php';

try {
    $pdo = new PDO(
        'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4',
        DB_USER,
        DB_PASS,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
    // Where each change comes from, for the audit triggers (includes/audit_trail.php).
    // The signed-in user (@audit_user_id) is added by require_login().
    $pdo->exec('SET @audit_ip = ' . $pdo->quote(PHP_SAPI === 'cli' ? 'cli' : (string)($_SERVER['REMOTE_ADDR'] ?? ''))
        . ', @audit_request = ' . $pdo->quote(mb_substr(PHP_SAPI === 'cli' ? 'cli: ' . basename((string)($_SERVER['SCRIPT_NAME'] ?? ''))
            : ($_SERVER['REQUEST_METHOD'] ?? '') . ' ' . ($_SERVER['SCRIPT_NAME'] ?? ''), 0, 255)));
} catch (PDOException $e) {
    http_response_code(500);
    die('Database connection failed. Please check config/config.php and ensure MySQL is running. (' . htmlspecialchars($e->getMessage()) . ')');
}
