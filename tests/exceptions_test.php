<?php
/** Exception-report recommended plan (includes/indigent_exception_advice.php) and its bulk steps. */
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/indigent_registry.php';
require_once dirname(__DIR__) . '/includes/indigent_exception_advice.php';

/** A registry batch checking $checked, and a function adding a staged row (complete unless overridden). */
function exc_fixture(PDO $pdo, array $checked): array
{
    $u = make_user($pdo);
    act_as($pdo, $u);
    $batch = insert_row($pdo, 'indigent_import_batches', ['file_name' => 'reg.xlsx', 'status' => 'done', 'mode' => 'reject_duplicates', 'imported_by' => $u,
        'checked_fields' => json_encode($checked), 'total_rows' => 0]);
    $seq = 0;
    $add = function (array $over) use ($pdo, $batch, $checked, &$seq): int {
        $seq++;
        $d = $over + ['IDNumber' => make_sa_id('800101', sprintf('%04d', 5000 + $seq)), 'FirstName' => "Name$seq", 'LastName' => "Surname$seq", 'ReferenceNumber' => "REF-$seq",
            'Province2' => 'Limpopo', 'District_Municipality' => 'Vhembe District Municipality', 'Local_Municipality' => 'Thulamela', 'Area' => 'Tshilidzini',
            'StreetnameOrLocalmunicipality' => 'Main Road', 'CellPhoneNumber' => '0820000' . sprintf('%03d', $seq), 'PostalCode' => '0950', 'Affidavit' => 'yes'];
        $d = array_filter($d, fn($v) => $v !== null);
        $issues = indigent_registry_row_issues($pdo, $batch, $d, $checked);
        $id = insert_row($pdo, 'indigent_import_rows', ['batch_id' => $batch, 'source_row_no' => $seq + 1, 'status' => $issues ? 'exception' : 'imported',
            'data' => json_encode($d, JSON_UNESCAPED_UNICODE), 'issues' => json_encode($issues)]);
        $pdo->exec("UPDATE indigent_import_batches SET total_rows = total_rows + 1 WHERE id = $batch");
        return $id;
    };
    return [$batch, $add, $u];
}

/** Runs a bulk step to completion; returns the summed counters. */
function exc_run(PDO $pdo, string $op, int $batch, int $user, ?array $checked = null, ?array $fields = null): array
{
    $sum = [];
    $cursor = 0;
    do {
        $r = indigent_registry_bulk_step($pdo, $op, $batch, '', $cursor, $user, $checked, 5.0, $fields);
        foreach ($r as $k => $v) {
            if (is_int($v) && $k !== 'cursor') {
                $sum[$k] = ($sum[$k] ?? 0) + $v;
            }
        }
        $cursor = $r['cursor'];
    } while (!$r['done']);
    return $sum;
}

$status = fn(PDO $pdo, int $id) => $pdo->query("SELECT status FROM indigent_import_rows WHERE id = $id")->fetchColumn();
$CHECK = ['IDNumber', 'LastName', 'ReferenceNumber', 'Province2', 'District_Municipality', 'Local_Municipality', 'Area', 'StreetnameOrLocalmunicipality', 'CellPhoneNumber', 'PostalCode', 'Affidavit'];

db_test('the plan: never guess identity, stop requiring what the source lacks, fill what the record holds, accept minor gaps', function (PDO $pdo) use ($CHECK) {
    [$batch, $add] = exc_fixture($pdo, $CHECK);
    for ($i = 0; $i < 30; $i++) {
        $add(['Affidavit' => '', 'StreetnameOrLocalmunicipality' => $i % 2 ? '' : 'Main Road', 'CellPhoneNumber' => $i % 5 ? '0821111111' : '']);
    }
    $add(['Affidavit' => '', 'IDNumber' => '8001015009081']);   // checksum fails
    $add(['Affidavit' => '', 'LastName' => '']);
    // The page builds the batch's running per-field counts before planning; do the same.
    do {
        $c = indigent_registry_counts_rebuild_step($pdo, $batch, 5.0);
    } while (empty($c['built']));
    $p = indigent_exception_plan($pdo, $batch);
    $actions = array_map(fn($f) => $f['action'], $p['fields']);
    assert_same('drop', $actions['Affidavit'] ?? null, 'blank in every row: the source does not capture it');
    assert_same('fix', $actions['StreetnameOrLocalmunicipality'] ?? null, 'the local municipality on the same record fills it');
    assert_same('accept', $actions['CellPhoneNumber'] ?? null, 'contact detail is a minor gap');
    assert_same('hold', $actions['IDNumber'] ?? null, 'an invalid ID number is never guessed');
    assert_same('hold', $actions['LastName'] ?? null, 'identity is never guessed');
    assert_same([1, 2], $p['hold_range'], 'rows needing correction counted exactly');
    assert_same(['Affidavit'], $p['drop_fields']);
});

db_test('step 2 fills fields from the same record, logs each change, and imports rows that are then complete', function (PDO $pdo) use ($status, $CHECK) {
    [$batch, $add, $u] = exc_fixture($pdo, $CHECK);
    $fixable = $add(['StreetnameOrLocalmunicipality' => '']);                       // filled from Local_Municipality -> complete
    $partly = $add(['StreetnameOrLocalmunicipality' => '', 'LastName' => '']);      // filled, but still missing a surname
    $none = $add(['CellPhoneNumber' => '']);                                         // nothing to fill from
    $r = exc_run($pdo, 'autofix', $batch, $u);
    assert_same(['imported', 'exception', 'exception'], [$status($pdo, $fixable), $status($pdo, $partly), $status($pdo, $none)]);
    assert_same([1, 2], [$r['imported'] ?? 0, $r['fixed'] ?? 0]);
    $app = $pdo->query("SELECT a.addr_street_name FROM indigent_import_rows r JOIN indigent_applications a ON a.id = r.application_id WHERE r.id = $fixable")->fetchColumn();
    assert_same('Thulamela', $app, 'the derived value reached the application');
    $issues = json_decode($pdo->query("SELECT issues FROM indigent_import_rows WHERE id = $partly")->fetchColumn(), true);
    assert_same(['LastName'], array_column($issues, 'field'), 'only the gap that could not be filled remains');
    assert_same(2, (int)$pdo->query("SELECT COUNT(*) FROM indigent_import_rec_decisions WHERE rule = 'street_from_local' AND decision = 'applied'")->fetchColumn(), 'each change logged');
});

db_test('step 3 imports only rows whose gaps are all minor; step 4 moves only rows with a real problem', function (PDO $pdo) use ($status, $CHECK) {
    [$batch, $add, $u] = exc_fixture($pdo, $CHECK);
    $minor = $add(['CellPhoneNumber' => '', 'PostalCode' => '']);
    $identity = $add(['LastName' => '', 'PostalCode' => '']);
    $location = $add(['Local_Municipality' => '']);
    $minorFields = indigent_advice_noncritical_fields();

    $r = exc_run($pdo, 'cleanse_critical', $batch, $u, null, $minorFields);
    assert_same(['exception', 'cleansing', 'cleansing'], [$status($pdo, $minor), $status($pdo, $identity), $status($pdo, $location)], 'step 4 leaves minor-gap rows alone');
    assert_same(2, $r['moved'] ?? 0);

    $r = exc_run($pdo, 'accept_noncritical', $batch, $u, null, $minorFields);
    assert_same('imported', $status($pdo, $minor));
    $gaps = $pdo->query("SELECT a.data_issues FROM indigent_import_rows r JOIN indigent_applications a ON a.id = r.application_id WHERE r.id = $minor")->fetchColumn();
    assert_contains('Cell phone', $gaps, 'the accepted gap is recorded on the application');
    assert_same(false, in_array('LastName', $minorFields, true) || in_array('IDNumber', $minorFields, true) || in_array('Local_Municipality', $minorFields, true),
        'identity and location are never treated as minor');
});

db_test('step 1 re-checks without the dropped fields and imports rows whose only problem they were', function (PDO $pdo) use ($status, $CHECK) {
    [$batch, $add, $u] = exc_fixture($pdo, $CHECK);
    $onlyAffidavit = $add(['Affidavit' => '']);
    $alsoSurname = $add(['Affidavit' => '', 'LastName' => '']);
    $keep = array_values(array_diff($CHECK, ['Affidavit']));
    exc_run($pdo, 'recheck', $batch, $u, $keep);
    assert_same(['imported', 'exception'], [$status($pdo, $onlyAffidavit), $status($pdo, $alsoSurname)]);
    assert_same($keep, json_decode($pdo->query("SELECT checked_fields FROM indigent_import_batches WHERE id = $batch")->fetchColumn(), true), 'the batch no longer requires it');
});
