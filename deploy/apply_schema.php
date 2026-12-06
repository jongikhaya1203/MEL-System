<?php
/**
 * Applies database/schema.sql to the database configured for this server
 * (config/config.local.php or config/config.php). schema.sql is idempotent
 * (CREATE TABLE IF NOT EXISTS, ADD COLUMN IF NOT EXISTS, ON DUPLICATE KEY),
 * so re-running it only adds what is missing — it never drops data or
 * resets passwords. Called by deploy/pull.ps1 when schema.sql changes.
 *
 * CLI only: php deploy/apply_schema.php
 *
 * Needs an administrator database account (schema changes, triggers, grants).
 * Once the application connects with its least-privilege account
 * (deploy/create_app_db_user.php), run it as:
 *   PowerShell:  $env:MEL_DB_ADMIN_USER='root'; $env:MEL_DB_ADMIN_PASS='...'; php deploy/apply_schema.php
 * It then also re-applies the application account's per-table grants, so new
 * tables are covered.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/db_privileges.php';
// Environment, then C:\ProgramData\MEL-Sync\db-admin.ini (scheduled tasks), then the configured account.
[$adminUser, $adminPass] = db_admin_credentials();

$sql = file_get_contents(__DIR__ . '/../database/schema.sql');
if ($sql === false) {
    fwrite(STDERR, "Cannot read database/schema.sql\n");
    exit(1);
}
// The file targets `usaasa_mel`; this server may use another database name.
$sql = preg_replace('/^\s*(CREATE DATABASE|USE)\b[^;]*;/mi', '', $sql);

mysqli_report(MYSQLI_REPORT_OFF);
$db = @new mysqli(DB_HOST, $adminUser, $adminPass, '', (int)DB_PORT);
if ($db->connect_errno) {
    fwrite(STDERR, "Database connection failed: {$db->connect_error}\n");
    exit(1);
}
$db->set_charset('utf8mb4');
$name = $db->real_escape_string(DB_NAME);
$db->query("CREATE DATABASE IF NOT EXISTS `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$db->select_db(DB_NAME);

$n = 0;
if ($db->multi_query($sql)) {
    do {
        $n++;
        if ($r = $db->store_result()) {
            $r->free();
        }
    } while ($db->more_results() && $db->next_result());
}
if ($db->errno) {
    fwrite(STDERR, "Schema failed after statement $n: {$db->error}\n"
        . ($adminUser === DB_USER && DB_USER !== 'root' ? "If the application now uses its least-privilege account, set MEL_DB_ADMIN_USER / MEL_DB_ADMIN_PASS.\n" : ''));
    exit(1);
}
echo "Schema applied to " . DB_NAME . " ($n statements).\n";

// Audit triggers are generated from the tables' current columns, so rebuild them after every schema change.
require_once __DIR__ . '/../includes/audit_trail.php';
$admin = db_admin_connect();
echo 'Audit triggers installed: ' . audit_install_triggers($admin) . ".\n";

// The application's least-privilege account (if it uses one) gets grants for any new tables.
if (DB_USER !== $adminUser) {
    $hosts = $admin->query('SELECT Host FROM mysql.user WHERE User = ' . $admin->quote(DB_USER))->fetchAll(PDO::FETCH_COLUMN);
    foreach ($hosts as $h) {
        echo 'Grants re-applied for ' . DB_USER . "@$h: " . db_app_apply_grants($admin, DB_NAME, DB_USER, $h) . ".\n";
    }
}
