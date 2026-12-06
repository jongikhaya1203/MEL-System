<?php
/** POPIA (includes/privacy.php): erasure, its audit scrub, access logging. */
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/privacy.php';

db_test('anonymising erases the person, keeps the programme figures, and scrubs the audit trail', function (PDO $pdo) {
    $admin = make_user($pdo, 'admin');
    act_as($pdo, $admin, 'admin', true);
    $idNo = make_sa_id('750505', '5123');
    $sig = 'signature_test_' . bin2hex(random_bytes(6)) . '.png';
    file_put_contents(INDIGENT_STORAGE_DIR . $sig, 'png');
    $app = insert_row($pdo, 'indigent_applications', ['reference_code' => 'APP-1', 'first_name' => 'Thandi', 'surname' => 'Mokoena', 'id_number' => $idNo,
        'cell_phone' => '0821112222', 'physical_address' => '1 Main Rd', 'signature_filename' => $sig, 'province' => 'Gauteng', 'number_of_pupils' => 3,
        'monthly_income' => 1500, 'captured_by' => $admin]);
    $pdo->exec("UPDATE indigent_applications SET cell_phone = '0823334444' WHERE id = $app");

    try {
        assert_same(1, indigent_anonymise($pdo, [$app], 'Request REF-9', $admin));
        $a = $pdo->query("SELECT * FROM indigent_applications WHERE id = $app")->fetch();
        assert_same(['[erased]', '[erased]', null, null, null, null], [$a['first_name'], $a['surname'], $a['id_number'], $a['cell_phone'], $a['physical_address'], $a['signature_filename']]);
        assert_same(['APP-1', 'Gauteng', 3, '1500.00'], [$a['reference_code'], $a['province'], (int)$a['number_of_pupils'], $a['monthly_income']]);
        assert_same(true, $a['anonymised_at'] !== null && (int)$a['anonymised_by'] === $admin);
        clearstatcache();
        assert_same(false, is_file(INDIGENT_STORAGE_DIR . $sig), 'signature file deleted');

        $log = implode(' ', $pdo->query("SELECT changes FROM data_audit_log WHERE table_name = 'indigent_applications' AND record_id = '$app'")->fetchAll(PDO::FETCH_COLUMN));
        foreach (['Thandi', $idNo, '0821112222', '0823334444', '1 Main Rd'] as $v) {
            assert_same(false, str_contains($log, $v), "audit trail still holds $v");
        }
        assert_contains('Request REF-9', $log, 'the anonymisation itself is recorded, without values');
        assert_same(1, (int)$pdo->query("SELECT COUNT(*) FROM pii_access_log WHERE action = 'erase' AND record_id = $app")->fetchColumn());
        assert_same(0, indigent_anonymise($pdo, [$app], 'again', $admin), 'already anonymised');
    } finally {
        @unlink(INDIGENT_STORAGE_DIR . $sig);
    }
});

db_test('personal-information access is logged with who and what', function (PDO $pdo) {
    $u = make_user($pdo);
    act_as($pdo, $u);
    $_GET = ['province' => 'Gauteng'];
    pii_log($pdo, 'export', 'indigent_applications', null, 42);
    $r = $pdo->query('SELECT * FROM pii_access_log')->fetch();
    assert_same([$u, 'export', 'indigent_applications', 42, 'province=Gauteng'], [(int)$r['user_id'], $r['action'], $r['subject'], (int)$r['record_count'], $r['detail']]);
    $_GET = [];
});

db_test('only managers and admins can unmask lists, and unmasking is logged once per page', function (PDO $pdo) {
    $u = make_user($pdo, 'indigent_capturer');
    act_as($pdo, $u, 'indigent_capturer');
    $_GET = ['reveal' => '1'];
    assert_same(false, pii_revealed($pdo, 'x'), 'a capturer cannot unmask');
    assert_same(0, (int)$pdo->query('SELECT COUNT(*) FROM pii_access_log')->fetchColumn());
    act_as($pdo, make_user($pdo), 'manager');
    assert_same(true, pii_revealed($pdo, 'indigent_applications'));
    assert_same('8001015009082', pii_id('8001015009082'), 'unmasked for the manager');
    assert_same(1, (int)$pdo->query("SELECT COUNT(*) FROM pii_access_log WHERE action = 'reveal'")->fetchColumn());
    $_GET = [];
});
