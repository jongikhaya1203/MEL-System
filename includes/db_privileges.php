<?php
/**
 * Least-privilege database account for the web application.
 *
 * The application only reads and writes rows: it gets SELECT/INSERT/UPDATE/
 * DELETE per table, CREATE TEMPORARY TABLES (reconciliation, gap analysis), and
 * nothing else — no schema changes, no triggers, no access to other databases
 * or to MySQL's own tables. Schema changes and audit triggers are applied by
 * deploy/apply_schema.php with an administrator account.
 *
 * The logs get less: append-only tables get only SELECT and INSERT, so even
 * a bug or an attacker using the application's account can't rewrite history.
 * Two column-level exceptions are what the code needs: payment run totals
 * (filled in after the run) and the POPIA erasure marker on the audit trail.
 *
 * Grants are per table, so they are re-applied after every schema change
 * (deploy/apply_schema.php does this) to cover new tables.
 */

/** Table => [privileges, column-level UPDATE columns]. Tables not listed get the default. */
function db_app_restricted_tables(): array
{
    return [
        'data_audit_log' => ['SELECT, INSERT', ['changes']],
        'pii_access_log' => ['SELECT, INSERT', []],
        'access_audit_log' => ['SELECT, INSERT', []],
        'bdm_payment_events' => ['SELECT, INSERT', []],
        'bdm_payment_runs' => ['SELECT, INSERT', ['installations', 'invoice_total']],
        'deadline_revisions' => ['SELECT, INSERT', []],
        'risk_deadline_revisions' => ['SELECT, INSERT', []],
        'indicator_target_revisions' => ['SELECT, INSERT', []],
        'allocation_deadline_revisions' => ['SELECT, INSERT', []],
        'notification_log' => ['SELECT, INSERT', []],
    ];
}

const DB_APP_DEFAULT_PRIVILEGES = 'SELECT, INSERT, UPDATE, DELETE';

/** The GRANT statements for the application account ('user'@'host' already quoted). */
function db_app_grant_statements(PDO $admin, string $db, string $account): array
{
    $qdb = '`' . str_replace('`', '``', $db) . '`';
    $stmts = ["GRANT CREATE TEMPORARY TABLES ON $qdb.* TO $account"];
    $tables = $admin->prepare("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME");
    $tables->execute([$db]);
    $restricted = db_app_restricted_tables();
    foreach ($tables->fetchAll(PDO::FETCH_COLUMN) as $t) {
        $qt = "$qdb.`" . str_replace('`', '``', $t) . '`';
        [$privs, $updCols] = $restricted[$t] ?? [DB_APP_DEFAULT_PRIVILEGES, []];
        $stmts[] = "GRANT $privs ON $qt TO $account";
        if ($updCols) {
            $stmts[] = 'GRANT UPDATE (' . implode(', ', array_map(fn($c) => "`$c`", $updCols)) . ") ON $qt TO $account";
        }
    }
    return $stmts;
}

/** Revokes everything from the application account, then grants exactly db_app_grant_statements(). Returns the number of GRANTs. */
function db_app_apply_grants(PDO $admin, string $db, string $user, string $host): int
{
    $account = $admin->quote($user) . '@' . $admin->quote($host);
    $admin->exec("REVOKE ALL PRIVILEGES, GRANT OPTION FROM $account");
    $stmts = db_app_grant_statements($admin, $db, $account);
    foreach ($stmts as $sql) {
        $admin->exec($sql);
    }
    return count($stmts);
}

/** Connects with an administrator account: MEL_DB_ADMIN_USER / MEL_DB_ADMIN_PASS from the environment, else the configured account. */
function db_admin_connect(): PDO
{
    $user = getenv('MEL_DB_ADMIN_USER') ?: DB_USER;
    $pass = getenv('MEL_DB_ADMIN_USER') ? (string)getenv('MEL_DB_ADMIN_PASS') : DB_PASS;
    $pdo = new PDO('mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4', $user, $pass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec("SET @audit_ip = 'cli', @audit_request = 'cli: deploy'");
    return $pdo;
}

/** True when the connection can create triggers (and so see them in information_schema). */
function db_can_manage_triggers(PDO $pdo): bool
{
    try {
        foreach ($pdo->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN) as $g) {
            if (preg_match('/GRANT (ALL PRIVILEGES|.*\bTRIGGER\b).* ON (\*\.\*|`?' . preg_quote(DB_NAME, '/') . '`?\.\*)/i', $g)) {
                return true;
            }
        }
    } catch (Throwable $e) {
    }
    return false;
}
