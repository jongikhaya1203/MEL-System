<?php
/**
 * MEL System test runner.
 *
 *   php tests/run.php                 all tests (builds a fresh test database first)
 *   php tests/run.php --unit          only the tests that need no database
 *   php tests/run.php --filter=pay    only tests whose file or name contains "pay"
 *
 * Database tests run against their own database — usaasa_mel_test (MEL_TEST_DB_NAME), never the
 * live one: it is dropped and rebuilt from database/schema.sql (with the audit triggers) on every
 * run, and emptied before each test. It is created with the administrator account
 * (MEL_DB_ADMIN_USER / db-admin.ini / config). In CI, MEL_TEST_DB_HOST/PORT/USER/PASS set the server.
 * Exit code 0 = all passed.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
error_reporting(E_ALL);
ini_set('display_errors', '1');
// Warnings and notices fail a test, like any other error.
set_error_handler(function (int $no, string $msg, string $file, int $line) {
    if (!(error_reporting() & $no)) {
        return false;
    }
    throw new ErrorException($msg, 0, $no, $file, $line);
});

$opt = getopt('', ['unit', 'filter::']);
$unitOnly = isset($opt['unit']);
$filter = (string)($opt['filter'] ?? '');

// --- Point the application at the test database, before config.php defines anything ----------------
define('DB_NAME', getenv('MEL_TEST_DB_NAME') ?: 'usaasa_mel_test');
foreach (['HOST', 'PORT', 'USER', 'PASS'] as $k) {
    if (getenv("MEL_TEST_DB_$k") !== false) {
        define("DB_$k", (string)getenv("MEL_TEST_DB_$k"));
    }
}
if (!str_ends_with(DB_NAME, '_test')) {
    fwrite(STDERR, "Refusing to run: the test database name must end in _test (got " . DB_NAME . ").\n");
    exit(1);
}
$root = dirname(__DIR__);
require_once $root . '/config/config.php';
require_once $root . '/includes/db_privileges.php';
require_once __DIR__ . '/lib.php';

foreach (glob(__DIR__ . '/*_test.php') as $file) {
    $GLOBALS['__test_file'] = $file;
    require $file;
}
$tests = array_values(array_filter($GLOBALS['__tests'], fn($t) => (!$unitOnly || !$t['db'])
    && ($filter === '' || stripos($t['file'] . ' ' . $t['name'], $filter) !== false)));
if (!$tests) {
    echo "No tests match.\n";
    exit(1);
}

$t0 = microtime(true);
$pdo = null;
if (array_filter($tests, fn($t) => $t['db'])) {
    // Fresh test database: schema.sql exactly as deployed, then the generated audit triggers.
    [$au, $ap] = db_admin_credentials();
    mysqli_report(MYSQLI_REPORT_OFF);
    $db = @new mysqli(DB_HOST, $au, $ap, '', (int)DB_PORT);
    if ($db->connect_errno) {
        fwrite(STDERR, "Cannot connect to MySQL/MariaDB for the test database: {$db->connect_error}\n");
        exit(1);
    }
    $db->query('DROP DATABASE IF EXISTS `' . DB_NAME . '`');
    $db->query('CREATE DATABASE `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $db->select_db(DB_NAME);
    $sql = preg_replace('/^\s*(CREATE DATABASE|USE)\b[^;]*;/mi', '', file_get_contents($root . '/database/schema.sql'));
    if ($db->multi_query($sql)) {
        do {
            if ($r = $db->store_result()) {
                $r->free();
            }
        } while ($db->more_results() && $db->next_result());
    }
    if ($db->errno) {
        fwrite(STDERR, "schema.sql failed on the test database: {$db->error}\n");
        exit(1);
    }
    $db->close();
    $pdo = new PDO('mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4', $au, $ap,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
    $pdo->exec("SET @audit_ip = 'test', @audit_request = 'tests'");
    $GLOBALS['pdo'] = $pdo;
    require_once $root . '/includes/audit_trail.php';
    audit_install_triggers($pdo);
    printf("Test database %s built (%.1fs).\n", DB_NAME, microtime(true) - $t0);
}

$pass = $fail = 0;
$failures = [];
$currentFile = '';
foreach ($tests as $t) {
    if ($t['file'] !== $currentFile) {
        $currentFile = $t['file'];
        echo "\n$currentFile\n";
    }
    try {
        if ($t['db']) {
            reset_test_db($pdo);
        }
        $t['db'] ? ($t['fn'])($pdo) : ($t['fn'])();
        $pass++;
        echo "  ok    {$t['name']}\n";
    } catch (Throwable $e) {
        $fail++;
        $where = $e instanceof AssertionFailed ? '' : ' [' . get_class($e) . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . ']';
        echo "  FAIL  {$t['name']}\n        {$e->getMessage()}$where\n";
        $failures[] = "{$t['file']}: {$t['name']}";
    }
}
printf("\n%d passed, %d failed (%.1fs)\n", $pass, $fail, microtime(true) - $t0);
if ($failures) {
    echo "Failed:\n  " . implode("\n  ", $failures) . "\n";
}
exit($fail ? 1 : 0);
