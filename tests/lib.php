<?php
/**
 * Minimal test framework for the MEL System (no Composer / PHPUnit needed, like the rest of the
 * project). Tests are registered with test() / db_test() in tests/*_test.php and run by tests/run.php.
 * db_test()s run against a separate, freshly built test database that is emptied before each test.
 */

final class AssertionFailed extends Exception
{
}

$GLOBALS['__tests'] = [];

/** Registers a test that needs no database. */
function test(string $name, callable $fn): void
{
    $GLOBALS['__tests'][] = ['name' => $name, 'fn' => $fn, 'db' => false, 'file' => basename($GLOBALS['__test_file'] ?? '')];
}

/** Registers a test that uses the test database (emptied before it runs). */
function db_test(string $name, callable $fn): void
{
    $GLOBALS['__tests'][] = ['name' => $name, 'fn' => $fn, 'db' => true, 'file' => basename($GLOBALS['__test_file'] ?? '')];
}

function export_value($v): string
{
    return is_string($v) ? '"' . (mb_strlen($v) > 160 ? mb_substr($v, 0, 160) . '…' : $v) . '"' : str_replace("\n", ' ', var_export($v, true));
}

function assert_same($expected, $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        throw new AssertionFailed(($message !== '' ? "$message: " : '') . 'expected ' . export_value($expected) . ', got ' . export_value($actual));
    }
}

function assert_true($condition, string $message): void
{
    if ($condition !== true) {
        throw new AssertionFailed($message . ' (got ' . export_value($condition) . ')');
    }
}

function assert_contains(string $needle, ?string $haystack, string $message = ''): void
{
    if ($haystack === null || !str_contains($haystack, $needle)) {
        throw new AssertionFailed(($message !== '' ? "$message: " : '') . export_value($needle) . ' not found in ' . export_value($haystack));
    }
}

/** Asserts $fn throws; optionally that the message contains $contains. Returns the message. */
function assert_throws(callable $fn, ?string $contains = null, string $message = ''): string
{
    try {
        $fn();
    } catch (AssertionFailed $e) {
        throw $e;
    } catch (Throwable $e) {
        if ($contains !== null && !str_contains($e->getMessage(), $contains)) {
            throw new AssertionFailed(($message !== '' ? "$message: " : '') . 'threw "' . $e->getMessage() . '", expected it to mention ' . export_value($contains));
        }
        return $e->getMessage();
    }
    throw new AssertionFailed(($message !== '' ? "$message: " : '') . 'expected an exception, none was thrown');
}

// --- Database fixtures ----------------------------------------------------------------------------

/** Empties every table of the test database (TRUNCATE bypasses the append-only triggers). */
function reset_test_db(PDO $pdo): void
{
    static $tables = null;
    $tables ??= $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($tables as $t) {
        $pdo->exec("TRUNCATE TABLE `$t`");
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    $pdo->exec('SET @audit_user_id = NULL, @audit_bulk = NULL, @audit_erase = NULL');
    $_SESSION = [];
    $_SERVER['REMOTE_ADDR'] = '10.0.0.1';
}

/**
 * Inserts a row, filling every NOT NULL column without a default that the test didn't set with a
 * plain value of its type — so tests only state what matters to them. Returns the new id.
 */
function insert_row(PDO $pdo, string $table, array $data): int
{
    static $required = [];
    if (!isset($required[$table])) {
        $s = $pdo->prepare("SELECT COLUMN_NAME, DATA_TYPE, COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
                            AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL AND EXTRA NOT LIKE '%auto_increment%'");
        $s->execute([$table]);
        $required[$table] = $s->fetchAll();
    }
    foreach ($required[$table] as $c) {
        if (array_key_exists($c['COLUMN_NAME'], $data)) {
            continue;
        }
        $data[$c['COLUMN_NAME']] = match (true) {
            in_array($c['DATA_TYPE'], ['int', 'bigint', 'tinyint', 'smallint', 'mediumint', 'decimal', 'float', 'double'], true) => 0,
            $c['DATA_TYPE'] === 'date' => date('Y-m-d'),
            in_array($c['DATA_TYPE'], ['datetime', 'timestamp'], true) => date('Y-m-d H:i:s'),
            $c['DATA_TYPE'] === 'enum' => preg_match("/^enum\('([^']*)'/", $c['COLUMN_TYPE'], $m) ? $m[1] : '',
            default => 'x',
        };
    }
    $cols = array_keys($data);
    $pdo->prepare("INSERT INTO `$table` (`" . implode('`, `', $cols) . '`) VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')')
        ->execute(array_values($data));
    return (int)$pdo->lastInsertId();
}

/** A user of the given role; returns its id. */
function make_user(PDO $pdo, string $role = 'manager', array $over = []): int
{
    static $n = 0;
    $n++;
    return insert_row($pdo, 'users', $over + ['username' => "test_user_{$n}_" . bin2hex(random_bytes(3)), 'password_hash' => password_hash('x', PASSWORD_DEFAULT),
        'full_name' => "Test User $n", 'role' => $role, 'is_active' => 1]);
}

/** Signs a user in for the code under test (current_user(), and @audit_user_id like require_login()). */
function act_as(PDO $pdo, int $userId, string $role = 'manager', bool $super = false): void
{
    $_SESSION['user'] = ['id' => $userId, 'username' => "u$userId", 'full_name' => "User $userId", 'role' => $role, 'portal_role' => null,
        'is_super_admin' => $super, 'auth_source' => 'local', 'must_change_password' => false];
    $pdo->exec('SET @audit_user_id = ' . $userId);
}

/** A BDM installation (USAASA, Phase 1, awaiting payment approval unless overridden); returns its id. */
function make_installation(PDO $pdo, string $serial, array $over = []): int
{
    $id = $over['id_number'] ?? null;
    return insert_row($pdo, 'bdm_installations', $over + ['phase' => 1, 'full_name' => 'Test Beneficiary', 'serial_number' => $serial, 'serial_key' => bdm_key_serial($serial),
        'id_number' => $id, 'agency' => 'USAASA', 'payment_status' => 'pending']);
}

function make_procured(PDO $pdo, string $serial, int $phase = 1): int
{
    return insert_row($pdo, 'bdm_procurement', ['phase' => $phase, 'stb_serial' => $serial, 'stb_key' => bdm_key_serial($serial)]);
}

function make_issued(PDO $pdo, string $serial, int $phase = 1, ?string $idNumber = null): int
{
    return insert_row($pdo, 'bdm_issued', ['phase' => $phase, 'stb_serial' => $serial, 'stb_key' => bdm_key_serial($serial), 'id_number' => $idNumber, 'id_key' => $idNumber]);
}

/** A valid fictional South African ID number for the given birth date (YYMMDD) and sequence. */
function make_sa_id(string $yymmdd = '800101', string $seq = '5009', string $citizen = '0', string $race = '8'): string
{
    $base = $yymmdd . $seq . $citizen . $race;
    for ($d = 0; $d <= 9; $d++) {
        if (validate_sa_id_number($base . $d)['valid']) {
            return $base . $d;
        }
    }
    throw new RuntimeException('no check digit');
}
