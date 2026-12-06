<?php
/** Sign-in throttling and the least-privilege database account (includes/security.php, includes/db_privileges.php). */
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/db_privileges.php';

db_test('a network address is refused after 20 failed sign-ins; successes and other addresses don\'t count', function (PDO $pdo) {
    $_SERVER['REMOTE_ADDR'] = '10.9.9.9';
    for ($i = 0; $i < 19; $i++) {
        login_attempt_record($pdo, "user$i", false, 'bad_password');
    }
    login_attempt_record($pdo, 'someone', true, 'success');
    assert_same(null, login_throttle_message($pdo), '19 failures are allowed');
    login_attempt_record($pdo, 'user19', false, 'bad_password');
    assert_contains('Too many failed sign-ins', login_throttle_message($pdo));
    $_SERVER['REMOTE_ADDR'] = '10.9.9.10';
    assert_same(null, login_throttle_message($pdo), 'another address is not affected');
});

db_test('the application account gets row rights only, and append-only rights on the logs', function (PDO $pdo) {
    $stmts = db_app_grant_statements($pdo, DB_NAME, "'mel_app'@'localhost'");
    $all = implode("\n", $stmts);
    foreach (['ALTER', 'DROP', 'TRIGGER', 'CREATE VIEW', 'GRANT OPTION', 'FILE', 'SUPER', 'ALL PRIVILEGES'] as $p) {
        assert_same(false, (bool)preg_match('/GRANT [^\n]*\b' . $p . '\b[^\n]* ON/', $all), "no $p grant");
    }
    $for = fn(string $t) => array_values(array_filter($stmts, fn($s) => str_contains($s, "`$t` TO")));
    assert_same(['GRANT SELECT, INSERT ON `' . DB_NAME . "`.`data_audit_log` TO 'mel_app'@'localhost'",
        'GRANT UPDATE (`changes`) ON `' . DB_NAME . "`.`data_audit_log` TO 'mel_app'@'localhost'"], $for('data_audit_log'));
    assert_same(['GRANT SELECT, INSERT ON `' . DB_NAME . "`.`pii_access_log` TO 'mel_app'@'localhost'"], $for('pii_access_log'));
    assert_same(['GRANT SELECT ON `' . DB_NAME . "`.`backup_log` TO 'mel_app'@'localhost'"], $for('backup_log'));
    assert_same(['GRANT SELECT, INSERT, UPDATE, DELETE ON `' . DB_NAME . "`.`cms_pages` TO 'mel_app'@'localhost'"], $for('cms_pages'));
    assert_contains('GRANT CREATE TEMPORARY TABLES ON `' . DB_NAME . '`.*', $all, 'temporary tables for reconciliation');
    $tables = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'")->fetchColumn();
    assert_same($tables, count(array_filter($stmts, fn($s) => preg_match('/^GRANT (SELECT|SELECT, INSERT|SELECT, INSERT, UPDATE, DELETE) ON/', $s))), 'every table has a grant');
});
