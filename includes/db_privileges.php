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
        // Written only by deploy/backup.php (administrator account); the web app just shows it.
        'backup_log' => ['SELECT', []],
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

/**
 * Where scheduled tasks (running as SYSTEM: the GitHub pull, the nightly backup) find the
 * administrator database account once the web application uses its least-privilege account:
 * an ini file outside the web root, readable only by SYSTEM and Administrators
 * (written by create_app_db_user.php --write-config).
 */
function db_admin_ini_path(): string
{
    return rtrim((string)(getenv('ProgramData') ?: 'C:\\ProgramData'), '\\/') . '\\MEL-Sync\\db-admin.ini';
}

/** [user, password] of the administrator account: environment, then db-admin.ini, then the configured account. */
function db_admin_credentials(): array
{
    if (getenv('MEL_DB_ADMIN_USER')) {
        return [(string)getenv('MEL_DB_ADMIN_USER'), (string)getenv('MEL_DB_ADMIN_PASS')];
    }
    $ini = db_admin_ini_path();
    if (is_file($ini) && is_readable($ini)) {
        $c = parse_ini_file($ini, true, INI_SCANNER_RAW) ?: [];
        if (!empty($c['client']['user'])) {
            return [(string)$c['client']['user'], (string)($c['client']['password'] ?? '')];
        }
    }
    return [DB_USER, DB_PASS];
}

/** Writes db-admin.ini and restricts it to SYSTEM and Administrators. */
function db_admin_save_credentials(string $user, string $pass): string
{
    $ini = db_admin_ini_path();
    if (!is_dir(dirname($ini))) {
        mkdir(dirname($ini), 0700, true);
    }
    file_put_contents($ini, "; MEL System administrator database account, for scheduled tasks (schema updates, backups).\n"
        . "; Readable only by SYSTEM and Administrators. Written by deploy/create_app_db_user.php.\n[client]\nuser=$user\npassword=\"" . addcslashes($pass, '"\\') . "\"\n", LOCK_EX);
    if (PHP_OS_FAMILY === 'Windows') {
        // Remove inherited access; grant only SYSTEM and the Administrators group (well-known SIDs, so any language works).
        exec('icacls ' . escapeshellarg($ini) . ' /inheritance:r /grant:r *S-1-5-18:F *S-1-5-32-544:F 2>&1', $o, $rc);
        if ($rc !== 0) {
            fwrite(STDERR, "Warning: could not restrict access to $ini: " . implode(' ', $o) . "\n");
        }
    } else {
        chmod($ini, 0600);
    }
    return $ini;
}

/** Connects with the administrator account (see db_admin_credentials()). */
function db_admin_connect(): PDO
{
    [$user, $pass] = db_admin_credentials();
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
