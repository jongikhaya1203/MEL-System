<?php
/** BDM reconciliation cache (includes/bdm_reconciliation.php). */
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/bdm_reconciliation.php';

db_test('every serial lands in the right category, with the cross-checks flagged', function (PDO $pdo) {
    $idA = make_sa_id('800101', '5010');
    $idB = make_sa_id('800101', '5011');
    // FULL: procured, issued, installed — reconciled.
    make_procured($pdo, 'FULL0001'); make_issued($pdo, 'FULL0001', 1, $idA); make_installation($pdo, 'FULL0001', ['id_number' => $idA]);
    // PROCONLY: procured only.
    make_procured($pdo, 'PROCONLY');
    // PAIDGAP: installed only, yet approved for payment — the new payment check.
    make_installation($pdo, 'PAIDGAP1', ['payment_status' => 'approved']);
    // PHASEMIX: issued in phase 2, installed in phase 1.
    make_procured($pdo, 'PHASEMIX', 1); make_issued($pdo, 'PHASEMIX', 2); make_installation($pdo, 'PHASEMIX');
    // WRONGBEN: issued to one ID, installed at another.
    make_procured($pdo, 'WRONGBEN'); make_issued($pdo, 'WRONGBEN', 1, $idA); make_installation($pdo, 'WRONGBEN', ['id_number' => $idB]);
    // TWICE: procured twice.
    make_procured($pdo, 'TWICE001'); make_procured($pdo, 'TWICE001');

    bdm_recon_rebuild($pdo, 'stb');
    $meta = bdm_recon_meta($pdo, 'stb');
    $R = bdm_recon_from('stb', (int)$meta['gen']);
    $codes = $pdo->query("SELECT r.k, r.code FROM $R")->fetchAll(PDO::FETCH_KEY_PAIR);
    assert_same(['FULL0001' => '111', 'PAIDGAP1' => '001', 'PHASEMIX' => '111', 'PROCONLY' => '100', 'TWICE001' => '100', 'WRONGBEN' => '111'], $codes);
    $flagged = [];
    foreach (bdm_recon_checks() as $key => [, $sql]) {
        $flagged[$key] = $pdo->query("SELECT r.k FROM $R AND $sql ORDER BY r.k")->fetchAll(PDO::FETCH_COLUMN);
    }
    assert_same(['payment' => ['PAIDGAP1'], 'phase' => ['PHASEMIX'], 'beneficiary' => ['WRONGBEN'], 'repeat' => ['TWICE001']], $flagged);
});

db_test('the build is marked out of date when the registers change, and a rebuild replaces it', function (PDO $pdo) {
    make_procured($pdo, 'SIG00001');
    bdm_recon_rebuild($pdo, 'stb');
    $meta = bdm_recon_meta($pdo, 'stb');
    assert_same($meta['signature'], bdm_recon_signature($pdo), 'up to date right after a build');
    $inst = make_installation($pdo, 'SIG00001');
    assert_same(true, $meta['signature'] !== bdm_recon_signature($pdo), 'a new installation makes it stale');
    bdm_recon_rebuild($pdo, 'stb');
    $pdo->exec("UPDATE bdm_installations SET payment_status = 'paid' WHERE id = $inst");
    assert_same(true, bdm_recon_meta($pdo, 'stb')['signature'] !== bdm_recon_signature($pdo), 'a payment makes it stale too');
    bdm_recon_rebuild($pdo, 'stb');
    $gens = $pdo->query("SELECT DISTINCT gen FROM bdm_recon WHERE type = 'stb'")->fetchAll(PDO::FETCH_COLUMN);
    assert_same([(string)bdm_recon_meta($pdo, 'stb')['gen']], array_map('strval', $gens), 'old generations are removed');
    $row = $pdo->query('SELECT r.code, r.paid FROM ' . bdm_recon_from('stb', (int)bdm_recon_meta($pdo, 'stb')['gen']) . " AND r.k = 'SIG00001'")->fetch();
    assert_same(['101', 1], [$row['code'], (int)$row['paid']], 'procured and installed (not issued), and its payment counted');
});
