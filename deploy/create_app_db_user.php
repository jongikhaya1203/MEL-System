<?php
/**
 * Creates (or updates) the least-privilege database account the web application
 * should connect as, instead of root. See includes/db_privileges.php for what it
 * may and may not do.
 *
 *   php deploy/create_app_db_user.php [--user=mel_app] [--host=localhost] [--password=...] [--write-config]
 *   php deploy/create_app_db_user.php --drop [--user=mel_app] [--host=localhost]
 *
 * Runs with an administrator account: MEL_DB_ADMIN_USER / MEL_DB_ADMIN_PASS from
 * the environment, or the account currently in config (root on a fresh XAMPP).
 *
 * --write-config  puts DB_USER / DB_PASS for the new account into config/config.local.php
 *                 (a backup is kept as config.local.php.bak). From then on, run
 *                 deploy/apply_schema.php with MEL_DB_ADMIN_USER / MEL_DB_ADMIN_PASS set.
 * Without it, the password is printed once — put it in config.local.php yourself.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/db_privileges.php';

$opt = getopt('', ['user::', 'host::', 'password::', 'write-config', 'drop']);
$user = (string)($opt['user'] ?? 'mel_app');
$host = (string)($opt['host'] ?? 'localhost');
if (!preg_match('/^[A-Za-z0-9_]{1,32}$/', $user) || !preg_match('/^[A-Za-z0-9_.%:-]{1,60}$/', $host)) {
    fwrite(STDERR, "Invalid --user or --host.\n");
    exit(1);
}
try {
    $admin = db_admin_connect();
} catch (PDOException $e) {
    fwrite(STDERR, 'Could not connect with an administrator account: ' . $e->getMessage() . "\nSet MEL_DB_ADMIN_USER and MEL_DB_ADMIN_PASS.\n");
    exit(1);
}
$account = $admin->quote($user) . '@' . $admin->quote($host);

if (isset($opt['drop'])) {
    $admin->exec("DROP USER IF EXISTS $account");
    echo "Dropped $user@$host.\n";
    exit(0);
}
if ($user === db_admin_credentials()[0]) {
    fwrite(STDERR, "The application account must not be the administrator account ($user).\n");
    exit(1);
}

$password = (string)($opt['password'] ?? '') ?: rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
$exists = (bool)$admin->query('SELECT COUNT(*) FROM mysql.user WHERE User = ' . $admin->quote($user) . ' AND Host = ' . $admin->quote($host))->fetchColumn();
if ($exists) {
    $admin->exec("ALTER USER $account IDENTIFIED BY " . $admin->quote($password));
} else {
    $admin->exec("CREATE USER $account IDENTIFIED BY " . $admin->quote($password));
}
$n = db_app_apply_grants($admin, DB_NAME, $user, $host);
echo ($exists ? 'Updated' : 'Created') . " $user@$host with $n grants on " . DB_NAME . " (rows only; logs append-only; no schema or trigger rights).\n";

if (isset($opt['write-config'])) {
    // Scheduled tasks (GitHub pull -> apply_schema.php, nightly backup) run as SYSTEM and need the
    // administrator account once the web app no longer uses it: keep it outside the web root.
    [$au, $ap] = db_admin_credentials();
    echo 'Administrator account for scheduled tasks saved to ' . db_admin_save_credentials($au, $ap) . " (SYSTEM and Administrators only).\n";
    $file = __DIR__ . '/../config/config.local.php';
    $current = is_file($file) ? file_get_contents($file) : "<?php\n";
    if (is_file($file)) {
        copy($file, $file . '.bak');
    }
    $current = preg_replace("/^.*define\\('DB_(USER|PASS)'.*\\R?/m", '', $current);
    $current = rtrim($current) . "\n\n// Least-privilege application account (deploy/create_app_db_user.php, " . date('Y-m-d') . ").\n"
        . "// Schema changes: set MEL_DB_ADMIN_USER / MEL_DB_ADMIN_PASS and run deploy/apply_schema.php.\n"
        . "define('DB_USER', " . var_export($user, true) . ");\ndefine('DB_PASS', " . var_export($password, true) . ");\n";
    file_put_contents($file, $current, LOCK_EX);
    echo "config/config.local.php now uses $user (backup: config.local.php.bak).\n";
} else {
    echo "Password (shown once): $password\nAdd to config/config.local.php:\n  define('DB_USER', '$user');\n  define('DB_PASS', '$password');\n";
}
