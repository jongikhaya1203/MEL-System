<?php
/** Data-change audit trail (includes/audit_trail.php): triggers, redaction, append-only, bulk imports. */
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/audit_trail.php';

$last = fn(PDO $pdo) => $pdo->query('SELECT * FROM data_audit_log ORDER BY id DESC LIMIT 1')->fetch() ?: null;
$count = fn(PDO $pdo) => (int)$pdo->query('SELECT COUNT(*) FROM data_audit_log')->fetchColumn();

db_test('the test database has every audit trigger installed and current', function (PDO $pdo) {
    $s = audit_trigger_status($pdo);
    assert_same(true, $s['ok'], 'missing: ' . implode(', ', $s['missing']) . ' stale: ' . implode(', ', $s['stale']));
});

db_test('create, change and delete are recorded with who, and only the changed fields', function (PDO $pdo) use ($last, $count) {
    $u = make_user($pdo);
    act_as($pdo, $u);
    $id = insert_row($pdo, 'cms_pages', ['slug' => 'p1', 'title' => 'First', 'body' => 'Body', 'created_by' => $u]);
    $r = $last($pdo);
    assert_same(['insert', (string)$id, $u], [$r['action'], $r['record_id'], (int)$r['user_id']]);
    assert_same('First', audit_changes($r['changes'])['title']);

    $pdo->exec("UPDATE cms_pages SET title = 'Second' WHERE id = $id");
    assert_same(['title' => ['First', 'Second']], audit_changes($last($pdo)['changes']));

    $n = $count($pdo);
    $pdo->exec("UPDATE cms_pages SET title = title WHERE id = $id");
    assert_same($n, $count($pdo), 'saving without a change logs nothing');

    $pdo->exec("DELETE FROM cms_pages WHERE id = $id");
    $r = $last($pdo);
    assert_same(['delete', 'Second'], [$r['action'], audit_changes($r['changes'])['title']]);
});

db_test('passwords and two-step secrets are logged only as [redacted]; sign-in noise not at all', function (PDO $pdo) use ($last, $count) {
    $u = make_user($pdo);
    $pdo->exec("UPDATE users SET password_hash = 'new-hash', mfa_secret = 'enc:v1:secret', mfa_recovery_codes = '[\"h\"]' WHERE id = $u");
    $c = audit_changes($last($pdo)['changes']);
    assert_same(['[redacted]', '[redacted]'], $c['password_hash']);
    assert_same([null, '[redacted]'], $c['mfa_secret']);
    assert_same([null, '[redacted]'], $c['mfa_recovery_codes']);
    $n = $count($pdo);
    $pdo->exec("UPDATE users SET last_login_at = NOW(), failed_login_attempts = 3, mfa_last_step = 123 WHERE id = $u");
    assert_same($n, $count($pdo), 'last login, attempt counter and code step are not logged');
});

db_test('the audit log is append-only; only a POPIA erasure may rewrite an entry\'s changes', function (PDO $pdo) use ($last) {
    $u = make_user($pdo);
    $pdo->exec("UPDATE users SET full_name = 'Renamed' WHERE id = $u");
    $id = (int)$last($pdo)['id'];
    assert_throws(fn() => $pdo->exec("UPDATE data_audit_log SET user_id = 99 WHERE id = $id"), 'append-only');
    assert_throws(fn() => $pdo->exec("DELETE FROM data_audit_log WHERE id = $id"), 'append-only');
    assert_throws(fn() => $pdo->exec("UPDATE data_audit_log SET changes = '{}' WHERE id = $id"), 'append-only', 'not without @audit_erase');
    $pdo->exec('SET @audit_erase = 1');
    assert_throws(fn() => $pdo->exec("UPDATE data_audit_log SET changes = '{}', user_id = 99 WHERE id = $id"), 'append-only', 'erasure may only touch changes');
    $pdo->exec("UPDATE data_audit_log SET changes = '{\"_erased\":1}' WHERE id = $id");
    $pdo->exec('SET @audit_erase = NULL');
    assert_same('{"_erased":1}', $pdo->query("SELECT changes FROM data_audit_log WHERE id = $id")->fetchColumn());
    $pdo->exec("INSERT INTO pii_access_log (action, subject) VALUES ('view', 'x')"); // a guard only fires on a row that exists
    assert_throws(fn() => $pdo->exec('DELETE FROM pii_access_log'), 'append-only', 'the personal-information access log too');
    assert_throws(fn() => $pdo->exec("UPDATE pii_access_log SET detail = 'x'"), 'append-only');
});

db_test('bulk imports skip row-by-row logging only for high-volume tables', function (PDO $pdo) use ($count) {
    $u = make_user($pdo);
    $app = insert_row($pdo, 'indigent_applications', ['reference_code' => 'B1', 'first_name' => 'A', 'surname' => 'B', 'captured_by' => $u]);
    $page = insert_row($pdo, 'cms_pages', ['slug' => 'b', 'title' => 'T', 'body' => 'B', 'created_by' => $u]);
    $n = $count($pdo);
    $pdo->exec("SET @audit_bulk = 'import:test'");
    $pdo->exec("UPDATE indigent_applications SET first_name = 'C' WHERE id = $app");
    assert_same($n, $count($pdo), 'indigent applications not logged during a bulk import');
    $pdo->exec("UPDATE cms_pages SET title = 'U' WHERE id = $page");
    assert_same($n + 1, $count($pdo), 'other tables still logged');
    $pdo->exec('SET @audit_bulk = NULL');
    $pdo->exec("UPDATE indigent_applications SET first_name = 'D' WHERE id = $app");
    assert_same($n + 2, $count($pdo), 'logged again after the import');
});

db_test('BDM file rows: approve/reject decisions are logged, adding clean rows is not', function (PDO $pdo) use ($count, $last) {
    $batch = insert_row($pdo, 'bdm_approval_batches', ['file_name' => 'f.xlsx', 'province' => 'Gauteng', 'agency' => 'USAASA', 'mode' => 'check']);
    $row = insert_row($pdo, 'bdm_approval_rows', ['batch_id' => $batch, 'source_row' => 2]);
    $n = $count($pdo);
    $pdo->exec("UPDATE bdm_approval_rows SET decision = 'added' WHERE id = $row");
    assert_same($n, $count($pdo));
    $pdo->exec("UPDATE bdm_approval_rows SET decision = 'rejected', decision_note = 'dup' WHERE id = $row");
    assert_same(['decision' => ['added', 'rejected'], 'decision_note' => [null, 'dup']], audit_changes($last($pdo)['changes']));
});
