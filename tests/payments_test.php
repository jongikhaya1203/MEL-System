<?php
/** USAASA payment controls (includes/bdm_payments.php): holds, segregation of duties, history. */
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/bdm_payments.php';

$status = fn(PDO $pdo, int $id) => $pdo->query("SELECT payment_status FROM bdm_installations WHERE id = $id")->fetchColumn();

db_test('approve moves a clean installation and skips held ones (duplicate serial, duplicate ID, not procured, no serial)', function (PDO $pdo) use ($status) {
    $me = make_user($pdo);
    act_as($pdo, $me);
    $clean = make_installation($pdo, 'CLEAN0001', ['id_number' => make_sa_id('800101', '5001')]);
    make_procured($pdo, 'CLEAN0001');
    $dupA = make_installation($pdo, 'DUPSERIAL1');
    $dupB = make_installation($pdo, 'DUPSERIAL1', ['agency' => 'Sentech']); // same box, other agency, still a duplicate
    make_procured($pdo, 'DUPSERIAL1');
    $sameId = make_sa_id('800101', '5002');
    $dupId = make_installation($pdo, 'IDDUP0001', ['id_number' => $sameId]);
    make_installation($pdo, 'IDDUP0002', ['id_number' => $sameId, 'agency' => 'Sentech']);
    make_procured($pdo, 'IDDUP0001');
    $notProcured = make_installation($pdo, 'NOTPROC01');
    $noSerial = make_installation($pdo, '', ['serial_key' => null, 'serial_number' => null]);

    $pv = bdm_pay_preview($pdo, 'approve', "i.agency = 'USAASA'", [], $me);
    assert_same(['at_step' => 5, 'eligible' => 1, 'held' => 4], array_intersect_key($pv, array_flip(['at_step', 'eligible', 'held'])));
    $r = bdm_pay_run($pdo, 'approve', "i.agency = 'USAASA'", [], $me, null, 'test');
    assert_same(1, $r['n']);
    assert_same('approved', $status($pdo, $clean));
    foreach ([$dupA, $dupId, $notProcured, $noSerial] as $held) {
        assert_same('pending', $status($pdo, $held), "held installation $held");
    }
    $reasons = $pdo->query('SELECT i.id, ' . bdm_pay_hold_reasons_sql() . " h FROM bdm_installations i WHERE i.id IN ($dupA, $dupId, $notProcured, $noSerial)")->fetchAll(PDO::FETCH_KEY_PAIR);
    assert_same(['dup_serial', 'dup_id', 'not_procured', 'no_serial'], [$reasons[$dupA], $reasons[$dupId], $reasons[$notProcured], $reasons[$noSerial]]);
    assert_same('pending', $status($pdo, $dupB), 'Sentech installations are never touched');
});

db_test('the approver cannot mark their own approval as paid; another user can', function (PDO $pdo) use ($status) {
    [$a, $b] = [make_user($pdo), make_user($pdo)];
    $id = make_installation($pdo, 'SOD00001');
    make_procured($pdo, 'SOD00001');
    act_as($pdo, $a);
    bdm_pay_run($pdo, 'approve', "i.id = $id", [], $a, null, 't');
    $pv = bdm_pay_preview($pdo, 'paid', "i.id = $id", [], $a);
    assert_same([1, 0, 1], [$pv['at_step'], $pv['eligible'], $pv['own']]);
    assert_same(0, bdm_pay_run($pdo, 'paid', "i.id = $id", [], $a, 'EFT-1', 't')['n']);
    assert_same('approved', $status($pdo, $id));
    act_as($pdo, $b);
    assert_same(1, bdm_pay_run($pdo, 'paid', "i.id = $id", [], $b, 'EFT-1', 't')['n']);
    assert_same('paid', $status($pdo, $id));
});

db_test('undo keeps the full history: every step is its own run and event', function (PDO $pdo) use ($status) {
    [$a, $b] = [make_user($pdo), make_user($pdo)];
    $id = make_installation($pdo, 'HIST0001', ['invoice_amount' => 450.50]);
    make_procured($pdo, 'HIST0001');
    bdm_pay_run($pdo, 'approve', "i.id = $id", [], $a, null, 't');
    bdm_pay_run($pdo, 'paid', "i.id = $id", [], $b, 'EFT-7', 't');
    bdm_pay_run($pdo, 'undo_paid', "i.id = $id", [], $b, 'wrong batch', 't');
    bdm_pay_run($pdo, 'undo_approve', "i.id = $id", [], $a, 'recheck', 't');
    assert_same('pending', $status($pdo, $id));
    $steps = $pdo->query("SELECT CONCAT(e.from_status, '>', e.to_status) FROM bdm_payment_events e WHERE e.installation_id = $id ORDER BY e.id")->fetchAll(PDO::FETCH_COLUMN);
    assert_same(['pending>approved', 'approved>paid', 'paid>approved', 'approved>pending'], $steps);
    $runs = $pdo->query('SELECT action, installations, invoice_total, note, actor_id FROM bdm_payment_runs ORDER BY id')->fetchAll(PDO::FETCH_NUM);
    [$action, $n, $total, $note, $actor] = $runs[1];
    assert_same(['paid', 1, '450.50', 'EFT-7', $b], [$action, (int)$n, (string)$total, $note, (int)$actor], 'the paid run, as recorded');
    assert_same(4, count($runs));
});

db_test('override approves only held installations and records which holds were overridden', function (PDO $pdo) use ($status) {
    $me = make_user($pdo, 'admin');
    $held = make_installation($pdo, 'OVR00001');   // not procured
    $clean = make_installation($pdo, 'OVR00002');
    make_procured($pdo, 'OVR00002');
    $r = bdm_pay_run($pdo, 'approve_override', "i.id IN ($held, $clean)", [], $me, 'checked with supplier', 't');
    assert_same(1, $r['n']);
    assert_same(['approved', 'pending'], [$status($pdo, $held), $status($pdo, $clean)]);
    assert_same('not_procured', $pdo->query("SELECT hold_reasons FROM bdm_payment_events WHERE installation_id = $held")->fetchColumn());
});

db_test('an action that changes nothing leaves no run behind', function (PDO $pdo) {
    $me = make_user($pdo);
    $id = make_installation($pdo, 'NOOP0001'); // held: not procured
    assert_same(['n' => 0, 'amount' => 0.0, 'run_id' => null], bdm_pay_run($pdo, 'approve', "i.id = $id", [], $me, null, 't'));
    assert_same(0, (int)$pdo->query('SELECT COUNT(*) FROM bdm_payment_runs')->fetchColumn());
});
