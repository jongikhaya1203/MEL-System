<?php
/**
 * Cleansing-queue recommendations for registry-import rows.
 *
 * Two kinds of suggestion, each of which a user can apply or reject:
 *  1. Value fixes for a row's flagged fields, derived from other values in the same
 *     row or from the SA municipal reference data (e.g. district from local
 *     municipality, SA citizenship from the ID number). Only fields that are
 *     actually flagged (missing / invalid) get a suggestion.
 *  2. Requirement changes: a required column that is blank in nearly every queued
 *     row of a batch is a column the source system doesn't capture, so the
 *     suggestion is to stop requiring it for that batch.
 *
 * Every decision is written to indigent_import_rec_decisions with the old and new
 * value; a rejected value suggestion is not offered again for that row.
 */

require_once __DIR__ . '/indigent_registry.php';

/** Value-fix rules: key => [title, confidence]. */
function indigent_rec_rules(): array
{
    return [
        'citizen_from_id'      => ['SA citizen from the ID number (11th digit)', 'High'],
        'title_from_id'        => ['Title from the ID number gender digits (Mr / Ms)', 'Medium'],
        'initials_from_name'   => ['Initials from the first name', 'High'],
        'cell_from_alt'        => ['Cell phone from the alternative number', 'Medium'],
        'towncity_from_town'   => ['Town or city from the Town column', 'High'],
        'town_from_towncity'   => ['Town from the Town or city column', 'High'],
        'area_from_town'       => ['Area / village from the town', 'Medium'],
        'suburb_from_district' => ['Suburb / district from the district municipality', 'Medium'],
        'street_from_local'    => ['Street name / local municipality from the local municipality', 'Medium'],
        'district_from_local'  => ['District municipality from the local municipality (reference list)', 'High'],
        'local_from_address'   => ['Local municipality from the address column (reference list)', 'Medium'],
        'district_from_address'=> ['District municipality from the address column (reference list)', 'Medium'],
        'province_from_location' => ['Province from the district / local municipality (reference list)', 'High'],
        'province_from_address'  => ['Province from the address province', 'Medium'],
        'addr_province_from_location' => ['Address province from the location province', 'Medium'],
        'clear_invalid'        => ['Clear a value that is not valid (email / date / number)', 'Low'],
        'truncate_long'        => ['Shorten a value that is longer than the column allows', 'Low'],
    ];
}

/** Lower-cased municipality name without "local / district / metropolitan municipality" and punctuation. */
function indigent_rec_norm_muni(string $s): string
{
    $s = strtolower(trim($s));
    $s = preg_replace('/\b(local|district|metropolitan|metro)\s+municipality\b|\bmunicipality\b/', '', $s);
    return preg_replace('/[^a-z0-9]/', '', $s);
}

/** Lookup of the municipal reference data by normalised name. */
function indigent_rec_muni_index(): array
{
    static $idx = null;
    if ($idx !== null) {
        return $idx;
    }
    $idx = ['local' => [], 'district' => []];
    foreach (sa_municipal_structure() as $province => $districts) {
        foreach ($districts as $d) {
            $idx['district'][indigent_rec_norm_muni($d['district'])] = ['province' => $province, 'district' => $d['district']];
            foreach ($d['locals'] as $l) {
                $idx['local'][indigent_rec_norm_muni($l)] = ['province' => $province, 'district' => $d['district'], 'local' => $l];
            }
        }
    }
    return $idx;
}

/**
 * Suggested value fixes for one row's flagged fields.
 * Returns [['rule','field','from','to','reason','confidence'], ...] — at most one per field.
 */
function indigent_recommendations_for_row(array $d, array $issues, array $rejectedRules = []): array
{
    $flag = [];
    foreach ($issues as $i) {
        $flag[$i['field']] = $i['problem'];
    }
    if (!$flag) {
        return [];
    }
    $fields = indigent_registry_fields();
    $rules = indigent_rec_rules();
    $idx = indigent_rec_muni_index();
    $v = fn($k) => trim((string)($d[$k] ?? ''));
    $out = [];
    $add = function (string $rule, string $field, string $to, string $reason) use (&$out, $flag, $d, $rules, $rejectedRules) {
        if (!isset($flag[$field]) || isset($out[$field]) || in_array($rule, $rejectedRules, true) || $to === (string)($d[$field] ?? '')) {
            return;
        }
        $out[$field] = ['rule' => $rule, 'field' => $field, 'from' => (string)($d[$field] ?? ''), 'to' => $to, 'reason' => $reason, 'confidence' => $rules[$rule][1]];
    };

    $id = preg_replace('/\D/', '', $v('IDNumber'));
    $idOk = strlen($id) === 13 && validate_sa_id_number($id)['valid'];
    if ($idOk) {
        $add('citizen_from_id', 'SACitizen', $id[10] === '0' ? 'Yes' : 'No', "ID number $id marks the person as " . ($id[10] === '0' ? 'an SA citizen' : 'a permanent resident'));
        $add('title_from_id', 'Title', (int)substr($id, 6, 4) < 5000 ? 'Ms' : 'Mr', 'ID number gender digits ' . substr($id, 6, 4) . ((int)substr($id, 6, 4) < 5000 ? ' (female)' : ' (male)'));
    }
    if ($v('FirstName') !== '') {
        $initials = implode('', array_map(fn($p) => mb_strtoupper(mb_substr($p, 0, 1)), preg_split('/[\s-]+/', $v('FirstName'), -1, PREG_SPLIT_NO_EMPTY)));
        $add('initials_from_name', 'Initials', $initials, 'First name "' . $v('FirstName') . '"');
    }
    $alt = preg_replace('/\D/', '', $v('AlternativeNumber'));
    if (strlen($alt) >= 9) {
        $add('cell_from_alt', 'CellPhoneNumber', $v('AlternativeNumber'), 'Alternative number on the same record');
    }
    if ($v('Town') !== '') {
        $add('towncity_from_town', 'TownOrCity', $v('Town'), 'Town column "' . $v('Town') . '"');
        $add('area_from_town', 'Area', $v('Town'), 'Town column (no village captured)');
    }
    if ($v('TownOrCity') !== '') {
        $add('town_from_towncity', 'Town', $v('TownOrCity'), 'Town or city column "' . $v('TownOrCity') . '"');
        $add('area_from_town', 'Area', $v('TownOrCity'), 'Town or city column (no village captured)');
    }
    if ($v('District_Municipality') !== '') {
        $add('suburb_from_district', 'SuburbOrDistrictmunicipality', $v('District_Municipality'), 'District municipality on the same record');
    }
    if ($v('Local_Municipality') !== '') {
        $add('street_from_local', 'StreetnameOrLocalmunicipality', $v('Local_Municipality'), 'Local municipality on the same record');
    }

    // Location from the municipal reference list.
    $localRef = $idx['local'][indigent_rec_norm_muni($v('Local_Municipality'))] ?? null;
    $districtRef = $idx['district'][indigent_rec_norm_muni($v('District_Municipality'))] ?? null;
    if ($localRef) {
        $add('district_from_local', 'District_Municipality', $localRef['district'], $localRef['local'] . ' is in ' . $localRef['district']);
    }
    if ($v('Local_Municipality') === '') {
        $m = $idx['local'][indigent_rec_norm_muni($v('StreetnameOrLocalmunicipality'))] ?? null;
        if ($m) {
            $add('local_from_address', 'Local_Municipality', $m['local'], 'Address column "' . $v('StreetnameOrLocalmunicipality') . '" is a local municipality');
            $localRef = $localRef ?? $m;
        }
    }
    if ($v('District_Municipality') === '') {
        $m = $idx['district'][indigent_rec_norm_muni($v('SuburbOrDistrictmunicipality'))] ?? null;
        if ($m) {
            $add('district_from_address', 'District_Municipality', $m['district'], 'Address column "' . $v('SuburbOrDistrictmunicipality') . '" is a district municipality');
        }
    }
    $prov = $localRef['province'] ?? $districtRef['province'] ?? null;
    if ($prov) {
        $add('province_from_location', 'Province2', $prov, ($localRef['local'] ?? $districtRef['district']) . ' is in ' . $prov);
    }
    if (in_array($v('Province'), sa_provinces(), true)) {
        $add('province_from_address', 'Province2', $v('Province'), 'Address province on the same record');
    }
    if (in_array($v('Province2'), sa_provinces(), true)) {
        $add('addr_province_from_location', 'Province', $v('Province2'), 'Location province on the same record');
    }

    // Invalid values that can only be cleared or shortened.
    foreach ($issues as $i) {
        if ($i['problem'] !== 'invalid' || isset($out[$i['field']])) {
            continue;
        }
        [, , $type, $max] = $fields[$i['field']];
        if ($max > 0 && mb_strlen($v($i['field'])) > $max && in_array($type, ['text', 'phone'], true)) {
            $add('truncate_long', $i['field'], mb_substr($v($i['field']), 0, $max), "Longer than the $max characters the column allows");
        } elseif (in_array($type, ['email', 'date', 'money'], true)) {
            $add('clear_invalid', $i['field'], '', $i['detail'] . ' — clearing it lets the record be imported with the field blank');
        }
    }
    return array_values($out);
}

/** Rules already rejected for each of the given staged rows: [row_id => [rule, ...]]. */
function indigent_rec_rejected(PDO $pdo, array $rowIds): array
{
    $rowIds = array_values(array_filter(array_map('intval', $rowIds)));
    if (!$rowIds) {
        return [];
    }
    $out = [];
    foreach (array_chunk($rowIds, 1000) as $chunk) {
        $s = $pdo->prepare("SELECT row_id, rule FROM indigent_import_rec_decisions WHERE decision = 'rejected' AND row_id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')');
        $s->execute($chunk);
        foreach ($s as $r) {
            $out[(int)$r['row_id']][] = $r['rule'];
        }
    }
    return $out;
}

/** Applies a set of suggestions to a staged row: updates its data and issues, logs each change. Returns the new issues. */
function indigent_rec_apply(PDO $pdo, array $row, array $recs, int $userId): array
{
    $data = json_decode($row['data'], true) ?: [];
    $log = $pdo->prepare('INSERT INTO indigent_import_rec_decisions (row_id, batch_id, rule, field, old_value, new_value, decision, decided_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    foreach ($recs as $r) {
        $data[$r['field']] = $r['to'];
        $log->execute([$row['id'], $row['batch_id'], $r['rule'], $r['field'], mb_substr($r['from'], 0, 500), mb_substr($r['to'], 0, 500), 'applied', $userId]);
    }
    $data = indigent_registry_normalise($data);
    $issues = indigent_registry_row_issues($pdo, (int)$row['batch_id'], $data, indigent_rec_batch_checked($pdo, (int)$row['batch_id']));
    $pdo->prepare('UPDATE indigent_import_rows SET data = ?, issues = ? WHERE id = ?')
        ->execute([json_encode($data, JSON_UNESCAPED_UNICODE), json_encode($issues), $row['id']]);
    return $issues;
}

/** Records rejected suggestions for a row so they are not offered again. */
function indigent_rec_reject(PDO $pdo, array $row, array $recs, int $userId): void
{
    $log = $pdo->prepare('INSERT INTO indigent_import_rec_decisions (row_id, batch_id, rule, field, old_value, new_value, decision, decided_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    foreach ($recs as $r) {
        $log->execute([$row['id'], $row['batch_id'], $r['rule'], $r['field'], mb_substr($r['from'], 0, 500), mb_substr($r['to'], 0, 500), 'rejected', $userId]);
    }
}

function indigent_rec_batch_checked(PDO $pdo, int $batchId): array
{
    $s = $pdo->prepare('SELECT checked_fields FROM indigent_import_batches WHERE id = ?');
    $s->execute([$batchId]);
    return json_decode((string)$s->fetchColumn(), true) ?: [];
}

/**
 * Summary of the cleansing queue for the recommendations panel (scans up to $limit rows):
 *  - value: [rule => ['rows' => n, 'field' => f, 'example' => rec]]
 *  - requirements: [['batch' => id, 'field' => f, 'blank' => n, 'rows' => n, 'pct' => float]] for
 *    required fields blank in >= 90% of a batch's queued rows
 *  - ready: rows with no issues left; scanned / total
 */
function indigent_rec_summary(PDO $pdo, int $batchId = 0, int $limit = 20000): array
{
    $where = "status = 'cleansing'" . ($batchId > 0 ? ' AND batch_id = ' . $batchId : '');
    $total = (int)$pdo->query("SELECT COUNT(*) FROM indigent_import_rows WHERE $where")->fetchColumn();
    $rows = $pdo->query("SELECT id, batch_id, data, issues FROM indigent_import_rows WHERE $where ORDER BY id LIMIT " . (int)$limit)->fetchAll();
    $rejected = indigent_rec_rejected($pdo, array_column($rows, 'id'));
    $value = [];
    $blank = [];
    $perBatch = [];
    $ready = 0;
    foreach ($rows as $r) {
        $issues = json_decode($r['issues'] ?? '[]', true) ?: [];
        $b = (int)$r['batch_id'];
        $perBatch[$b] = ($perBatch[$b] ?? 0) + 1;
        if (!$issues) {
            $ready++;
            continue;
        }
        $fixable = [];
        foreach (indigent_recommendations_for_row(json_decode($r['data'], true) ?: [], $issues, $rejected[(int)$r['id']] ?? []) as $rec) {
            if (!isset($value[$rec['rule']])) {
                $value[$rec['rule']] = ['rows' => 0, 'field' => $rec['field'], 'example' => $rec];
            }
            $value[$rec['rule']]['rows']++;
            $fixable[$rec['field']] = true;
        }
        // Only blanks no value suggestion can fill count towards "the source doesn't hold this field".
        foreach ($issues as $i) {
            if ($i['problem'] === 'missing' && !isset($fixable[$i['field']])) {
                $blank[$b][$i['field']] = ($blank[$b][$i['field']] ?? 0) + 1;
            }
        }
    }
    uasort($value, fn($a, $b) => $b['rows'] <=> $a['rows']);
    $requirements = [];
    foreach ($blank as $b => $fields) {
        $checked = indigent_rec_batch_checked($pdo, $b);
        foreach ($fields as $f => $n) {
            $pct = $n / $perBatch[$b] * 100;
            if ($pct >= 90 && $perBatch[$b] >= 20 && in_array($f, $checked, true)) {
                $requirements[] = ['batch' => $b, 'field' => $f, 'blank' => $n, 'rows' => $perBatch[$b], 'pct' => round($pct, 1)];
            }
        }
    }
    usort($requirements, fn($a, $b) => $b['pct'] <=> $a['pct']);
    // Requirement suggestions already rejected for that batch are not shown again.
    $rej = $pdo->query("SELECT batch_id, rule FROM indigent_import_rec_decisions WHERE row_id IS NULL AND decision = 'rejected'")->fetchAll();
    $rejSet = array_flip(array_map(fn($x) => $x['batch_id'] . '|' . $x['rule'], $rej));
    $requirements = array_values(array_filter($requirements, fn($q) => !isset($rejSet[$q['batch'] . '|require:' . $q['field']])));
    return ['value' => $value, 'requirements' => $requirements, 'ready' => $ready, 'scanned' => count($rows), 'total' => $total];
}

/**
 * One time-boxed step of a queue-wide recommendation action over cleansing rows (id > $cursor):
 *   apply_rule / reject_rule — apply or reject value suggestion $rule on every row that has it
 *   apply_all              — apply every value suggestion on every row
 *   drop_requirement       — (batch required) after the batch's required fields were updated,
 *                            re-evaluate its queued rows
 *   import_ready           — import every queued row that has no issues left
 */
function indigent_rec_bulk_step(PDO $pdo, string $op, string $rule, int $batchId, int $cursor, int $userId, float $budget = 20.0): array
{
    $started = microtime(true);
    $out = ['processed' => 0, 'changed' => 0, 'imported' => 0, 'rejected' => 0, 'done' => false];
    $sql = "SELECT * FROM indigent_import_rows WHERE status = 'cleansing' AND id > ?" . ($batchId > 0 ? ' AND batch_id = ' . $batchId : '') . ' ORDER BY id LIMIT 200';
    $sel = $pdo->prepare($sql);
    while (microtime(true) - $started < $budget) {
        $sel->execute([$cursor]);
        $rows = $sel->fetchAll();
        if (!$rows) {
            $out['done'] = true;
            break;
        }
        $rejected = in_array($op, ['apply_rule', 'reject_rule', 'apply_all'], true) ? indigent_rec_rejected($pdo, array_column($rows, 'id')) : [];
        $pdo->beginTransaction();
        foreach ($rows as $row) {
            $cursor = (int)$row['id'];
            $out['processed']++;
            $issues = json_decode($row['issues'] ?? '[]', true) ?: [];
            if ($op === 'import_ready') {
                if (!$issues) {
                    $r = indigent_registry_resolve_row($pdo, $row, 'cleansed', $userId);
                    $r['status'] === 'imported' ? $out['imported']++ : $out['rejected']++;
                    if ($r['status'] !== 'imported') {
                        // A duplicate stays in the queue so it can be corrected or discarded.
                        $pdo->prepare("UPDATE indigent_import_rows SET status = 'cleansing' WHERE id = ?")->execute([$row['id']]);
                    }
                }
                continue;
            }
            if ($op === 'drop_requirement') {
                $new = indigent_registry_row_issues($pdo, (int)$row['batch_id'], json_decode($row['data'], true) ?: [], indigent_rec_batch_checked($pdo, (int)$row['batch_id']));
                if ($new !== $issues) {
                    $pdo->prepare('UPDATE indigent_import_rows SET issues = ? WHERE id = ?')->execute([json_encode($new), $row['id']]);
                    $out['changed']++;
                }
                continue;
            }
            $recs = indigent_recommendations_for_row(json_decode($row['data'], true) ?: [], $issues, $rejected[(int)$row['id']] ?? []);
            if ($op !== 'apply_all') {
                $recs = array_values(array_filter($recs, fn($r) => $r['rule'] === $rule));
            }
            if (!$recs) {
                continue;
            }
            if ($op === 'reject_rule') {
                indigent_rec_reject($pdo, $row, $recs, $userId);
            } else {
                indigent_rec_apply($pdo, $row, $recs, $userId);
            }
            $out['changed']++;
        }
        $pdo->commit();
    }
    $out['cursor'] = $cursor;
    return $out;
}

/** Stops requiring $field for $batchId (logged). Rows are re-evaluated afterwards with drop_requirement steps. */
function indigent_rec_drop_requirement(PDO $pdo, int $batchId, string $field, int $userId): void
{
    $checked = array_values(array_diff(indigent_rec_batch_checked($pdo, $batchId), [$field]));
    $pdo->prepare('UPDATE indigent_import_batches SET checked_fields = ? WHERE id = ?')->execute([json_encode($checked), $batchId]);
    $pdo->prepare("INSERT INTO indigent_import_rec_decisions (row_id, batch_id, rule, field, old_value, new_value, decision, decided_by) VALUES (NULL, ?, ?, ?, 'required', 'not required', 'applied', ?)")
        ->execute([$batchId, 'require:' . $field, $field, $userId]);
}

function indigent_rec_keep_requirement(PDO $pdo, int $batchId, string $field, int $userId): void
{
    $pdo->prepare("INSERT INTO indigent_import_rec_decisions (row_id, batch_id, rule, field, old_value, new_value, decision, decided_by) VALUES (NULL, ?, ?, ?, 'required', 'not required', 'rejected', ?)")
        ->execute([$batchId, 'require:' . $field, $field, $userId]);
}
