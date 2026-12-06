<?php
/**
 * BDM Approvals — USAASA / Sentech installation files (bdm/approvals.php).
 *
 * A file is imported for one province and one agency. Every row is staged in
 * bdm_approval_rows and checked:
 *   - exceptions: a mandatory field is blank, the BDM phase isn't 1-4, the ID
 *     number fails, the contact number isn't a South African number, a serial
 *     is unusable, or a date is unreadable, in the future or out of order;
 *   - duplicates: the same STB serial, smart card, LNB serial, antenna/dish
 *     serial or ID number on another row of the file (dup_file) or already in
 *     the baseline, bdm_installations (dup_base).
 * "Check only" changes nothing else. "Update the baseline" adds the clean rows
 * to bdm_installations straight away. Flagged rows wait for a manager to
 * approve them into the baseline or reject them (bdm/approval_batch.php).
 */
require_once __DIR__ . '/bdm_progress.php';

const BDM_AGENCIES = ['USAASA', 'Sentech'];

/** Duplicate checks: key => [bit, label, row value column, baseline key column]. Row key column is "{key}_key". */
const BDM_APPR_CHECKS = [
    'stb' => [1, 'STB serial number', 'stb_serial', 'serial_key'],
    'smartcard' => [2, 'Smart card number', 'smart_card_number', 'smartcard_key'],
    'lnb' => [4, 'LNB serial', 'lnb_serial', 'lnb_key'],
    'dish' => [8, 'Antenna/dish serial', 'dish_serial', 'dish_key'],
    'id' => [16, 'ID number', 'id_number', 'id_number'],
];

/**
 * "Baseline" — the installations from before the phases — is chosen next to Phase 1-4 on the
 * approvals import. It is stored as phase 0 (here and in bdm_installations).
 */
const BDM_APPR_BASELINE = 0;

/**
 * Provinces whose installation files have no BDM Phase column: the 15 other columns are
 * mandatory and every row takes the phase chosen on the import (as for a Baseline file).
 */
const BDM_APPR_NO_PHASE_PROVINCES = ['Free State'];

/**
 * "All phases": one file with rows for several phases — each row's BDM Phase (1-4 or Baseline)
 * decides its phase, so BDM Phase is mandatory (in every province). Stored on the batch as -1.
 */
const BDM_APPR_ALL_PHASES = -1;

/** True when a file needs no BDM Phase column: a Baseline file, or a single-phase file for one of BDM_APPR_NO_PHASE_PROVINCES. */
function bdm_appr_no_phase_column(?int $filePhase, string $province): bool
{
    if ($filePhase === BDM_APPR_ALL_PHASES) {
        return false;
    }
    return $filePhase === BDM_APPR_BASELINE || in_array($province, BDM_APPR_NO_PHASE_PROVINCES, true);
}

/**
 * Marks the stored Sentech-against-USAASA comparison as out of date (approval data changed);
 * bdm/approvals_compare.php rebuilds it on its next view.
 */
function bdm_appr_compare_invalidate(PDO $pdo): void
{
    $pdo->exec('DELETE FROM bdm_approval_compare_meta');
}

/**
 * Makes sure the stored comparison for a phase filter ($phase null = any phase) is current,
 * rebuilding it from the approvals files' rows when needed or when $force. Returns when it was built.
 */
function bdm_appr_compare_ensure(PDO $pdo, ?int $phase, bool $force = false): string
{
    $key = $phase === null ? 'any' : (string)$phase;
    $built = $force ? false : $pdo->query('SELECT built_at FROM bdm_approval_compare_meta WHERE phase_key = ' . $pdo->quote($key))->fetchColumn();
    if ($built) {
        return $built;
    }
    $lock = $pdo->quote('bdm_appr_compare_' . $key);
    $pdo->query("SELECT GET_LOCK($lock, 120)");
    try {
        // Another request may have built it while this one waited.
        $built = $force ? false : $pdo->query('SELECT built_at FROM bdm_approval_compare_meta WHERE phase_key = ' . $pdo->quote($key))->fetchColumn();
        if ($built) {
            return $built;
        }
        $pdo->prepare('DELETE FROM bdm_approval_compare WHERE phase_key = ?')->execute([$key]);
        // One row per STB serial: how often each agency approved it, and the province / phase each recorded.
        $ins = $pdo->prepare("INSERT INTO bdm_approval_compare (phase_key, k, u, s, u_prov, s_prov, u_phase, s_phase, prov)
            SELECT ?, r.stb_key, SUM(b.agency = 'USAASA'), SUM(b.agency = 'Sentech'),
                   MIN(IF(b.agency = 'USAASA', b.province, NULL)), MIN(IF(b.agency = 'Sentech', b.province, NULL)),
                   MIN(IF(b.agency = 'USAASA', r.phase, NULL)), MIN(IF(b.agency = 'Sentech', r.phase, NULL)),
                   COALESCE(MIN(IF(b.agency = 'USAASA', b.province, NULL)), MIN(IF(b.agency = 'Sentech', b.province, NULL)))
            FROM bdm_approval_rows r FORCE INDEX (idx_bdm_appr_row_compare) STRAIGHT_JOIN bdm_approval_batches b ON b.id = r.batch_id
            WHERE b.agency IN ('USAASA', 'Sentech') AND r.stb_key IS NOT NULL AND r.decision <> 'rejected'" . ($phase !== null ? ' AND r.phase = ?' : '') . '
            GROUP BY r.stb_key');
        $ins->execute($phase !== null ? [$key, $phase] : [$key]);
        $pdo->prepare('REPLACE INTO bdm_approval_compare_meta (phase_key, built_at) VALUES (?, NOW())')->execute([$key]);
        return (string)$pdo->query('SELECT built_at FROM bdm_approval_compare_meta WHERE phase_key = ' . $pdo->quote($key))->fetchColumn();
    } finally {
        $pdo->query("SELECT RELEASE_LOCK($lock)");
    }
}

/** "Phase 1".."Phase 4", "Baseline" for phase 0, "All phases" for a mixed file (-1). */
function bdm_appr_phase_label(?int $phase): string
{
    return match (true) {
        $phase === BDM_APPR_BASELINE => 'Baseline',
        $phase === BDM_APPR_ALL_PHASES => 'All phases',
        default => BDM_PHASES[$phase] ?? '',
    };
}

/**
 * The mandatory columns: field => [header as in the template, accepted header aliases (lowercase letters/digits)].
 * $noPhaseColumn (a Baseline or Free State file): every column except BDM Phase.
 */
function bdm_appr_columns(bool $noPhaseColumn = false): array
{
    $cols = bdm_appr_all_columns();
    if ($noPhaseColumn) {
        unset($cols['phase_raw']);
    }
    return $cols;
}

/** Every column an approvals file may have. */
function bdm_appr_all_columns(): array
{
    return [
        'phase_raw' => ['BDM Phase', ['bdmphase', 'phase', 'projectphase']],
        'installer_name' => ['Installer Name', ['installername', 'installer', 'technician', 'technicianname']],
        'state' => ['State', ['state', 'status', 'taskstate', 'taskstatus']],
        'task_name' => ['Task Name', ['taskname', 'task']],
        'task_type' => ['Task Type', ['tasktype']],
        'id_number' => ['ID Number', ['idnumber', 'idno', 'saidnumber', 'identitynumber', 'beneficiaryid', 'beneficiaryidnumber']],
        'initials' => ['Beneficiary Initial', ['beneficiaryinitial', 'beneficiaryinitials', 'initial', 'initials']],
        'beneficiary_name' => ['Beneficiary Name', ['beneficiaryname', 'beneficiary', 'fullname', 'name']],
        'contact_number' => ['Beneficiary Contact Number', ['beneficiarycontactnumber', 'beneficiarycontact', 'contactnumber', 'cellphonenumber', 'cellphone', 'phonenumber', 'mobile']],
        'address' => ['Full Address', ['fulladdress', 'address', 'physicaladdress', 'installationaddress']],
        'smart_card_number' => ['Smart Card Number', ['smartcardnumber', 'smartcard', 'smartcardno', 'smartcardserial']],
        'lnb_serial' => ['LNB Serial', ['lnbserial', 'lnbserialnumber', 'lnb']],
        'stb_serial' => ['STB Serial Number', ['stbserialnumber', 'stbserial', 'stbnumber', 'decoderserial', 'decoderserialnumber', 'serialnumber']],
        'dish_serial' => ['Antenna/Dish Serial Number', ['antennadishserialnumber', 'antennadishserial', 'dishserialnumber', 'dishserial', 'antennaserialnumber', 'antennaserial']],
        'completed_raw' => ['Completion Date', ['completiondate', 'completeddate', 'datecompleted', 'completedat', 'completedon']],
        'closed_raw' => ['Closed At Date', ['closedatdate', 'closedat', 'closeddate', 'dateclosed', 'closedon']],
    ];
}

/** Maps the header row: [field => column index, missing mandatory headers]. */
function bdm_appr_map_header(array $header, bool $noPhaseColumn = false): array
{
    $keys = array_map(fn($h) => bdm_header_key((string)$h), $header);
    $map = $missing = [];
    $mandatory = bdm_appr_columns($noPhaseColumn);
    foreach (bdm_appr_all_columns() as $field => [$label, $aliases]) {
        foreach ($aliases as $alias) {
            $i = array_search($alias, $keys, true);
            if ($i !== false && !in_array($i, $map, true)) {
                $map[$field] = $i;
                continue 2;
            }
        }
        if (isset($mandatory[$field])) {
            $missing[] = $label;
        }
    }
    return [$map, $missing];
}

/** A date or date-time ("2026-03-04 14:22", "04/03/2026 2:22 PM", an Excel serial) as Y-m-d, or null. */
function bdm_appr_date(string $raw): ?string
{
    $raw = trim(preg_replace('/(?<=\d)[ T]\d{1,2}:\d{2}(:\d{2})?(\.\d+)?\s*([AP]M)?\s*(Z|[+-]\d{2}:?\d{2})?$/i', '', trim($raw)));
    return $raw === '' ? null : parse_import_date_or_serial($raw);
}

/**
 * Turns one file row into a bdm_approval_rows record, with its exceptions.
 * $filePhase is the phase chosen for the file; a row whose BDM Phase differs is an exception.
 * For a Baseline file (phase 0) there is no BDM Phase column: every row is a baseline row.
 * With $noPhaseColumn (a Free State file) BDM Phase isn't mandatory: a row without one takes
 * the chosen phase; one that has it is still checked against the chosen phase.
 */
function bdm_appr_row(array $row, array $map, ?int $filePhase = null, bool $noPhaseColumn = false): array
{
    $get = fn(string $f) => isset($map[$f]) ? trim(preg_replace('/\s+/u', ' ', (string)($row[$map[$f]] ?? ''))) : '';
    $cut = fn(string $v, int $n) => $v === '' ? null : mb_substr($v, 0, $n);
    $baseline = $filePhase === BDM_APPR_BASELINE;
    $cols = bdm_appr_columns($baseline || $noPhaseColumn);
    $ex = [];

    $missing = [];
    foreach ($cols as $f => [$label]) {
        if ($get($f) === '') {
            $missing[] = $label;
        }
    }
    if ($missing) {
        $ex[] = 'Missing: ' . implode(', ', $missing);
    }

    $phaseRaw = $baseline ? '' : $get('phase_raw');
    // Baseline rows, and rows of a no-phase-column file that have no BDM Phase, take the chosen phase.
    $phase = $baseline || ($noPhaseColumn && $phaseRaw === '') ? $filePhase : null;
    $allPhases = $filePhase === BDM_APPR_ALL_PHASES;
    if ($phaseRaw !== '') {
        if (preg_match('/^(?:bdm\s*)?(?:phase|ph|p)?\s*-?\s*([1-4])$/i', $phaseRaw, $m)) {
            $phase = (int)$m[1];
        } elseif (preg_match('/^(?:bdm\s*)?(?:phase\s*)?(baseline|base\s*line|base|0)$/i', $phaseRaw)) {
            $phase = BDM_APPR_BASELINE;
        } else {
            $ex[] = "BDM Phase \"$phaseRaw\" is not Phase 1, 2, 3, 4 or Baseline";
        }
    }
    // An "All phases" file takes each row's own phase; any other file's rows must match the phase chosen.
    if ($phase !== null && $filePhase !== null && !$allPhases && $phase !== $filePhase) {
        $ex[] = 'BDM Phase ' . bdm_appr_phase_label($phase) . ' does not match the phase chosen for this file (' . bdm_appr_phase_label($filePhase) . ')';
    }

    $idRaw = $get('id_number');
    $id = preg_replace('/\D/', '', $idRaw);
    if ($idRaw !== '' && !validate_sa_id_number($idRaw)['valid']) {
        $ex[] = "ID number \"$idRaw\" " . (strlen($id) === 13 ? 'fails the ID checksum' : 'is not 13 digits');
    }

    $phoneRaw = $get('contact_number');
    $phone = preg_replace('/\D/', '', $phoneRaw);
    if (strlen($phone) === 11 && str_starts_with($phone, '27')) {
        $phone = '0' . substr($phone, 2);
    } elseif (strlen($phone) === 9 && $phone[0] !== '0') {
        $phone = '0' . $phone;
    }
    $phoneOk = (bool)preg_match('/^0\d{9}$/', $phone);
    if ($phoneRaw !== '' && !$phoneOk) {
        $ex[] = "Contact number \"$phoneRaw\" is not a valid South African number";
    }

    foreach (BDM_APPR_CHECKS as $c => [, $label, $col]) {
        if ($c !== 'id' && $get($col) !== '' && bdm_key_serial($get($col)) === null) {
            $ex[] = "$label \"{$get($col)}\" is not a usable serial";
        }
    }

    $dates = [];
    foreach (['completed_raw' => 'Completion Date', 'closed_raw' => 'Closed At Date'] as $f => $label) {
        $dates[$f] = null;
        if ($get($f) === '') {
            continue;
        }
        $d = bdm_appr_date($get($f));
        if (!$d) {
            $ex[] = "$label \"{$get($f)}\" is not a recognisable date";
        } elseif ($d > date('Y-m-d')) {
            $ex[] = "$label " . format_date($d) . ' is in the future';
        }
        $dates[$f] = $d;
    }
    if ($dates['completed_raw'] && $dates['closed_raw'] && $dates['closed_raw'] < $dates['completed_raw']) {
        $ex[] = 'Closed At Date is before the Completion Date';
    }

    $name = $get('beneficiary_name');
    $initials = $get('initials');
    $address = $get('address');
    return [
        'phase' => $phase, 'phase_raw' => $cut($phaseRaw, 40),
        'installer_name' => $cut($get('installer_name'), 150), 'state' => $cut($get('state'), 50),
        'task_name' => $cut($get('task_name'), 150), 'task_type' => $cut($get('task_type'), 80),
        'id_number' => $cut($id !== '' ? $id : $idRaw, 20), 'initials' => $cut($initials, 20),
        'beneficiary_name' => $cut($name, 200), 'contact_number' => $cut($phoneOk ? $phone : $phoneRaw, 30),
        'address' => $cut($address, 400),
        'smart_card_number' => $cut($get('smart_card_number'), 80), 'lnb_serial' => $cut($get('lnb_serial'), 80),
        'stb_serial' => $cut($get('stb_serial'), 80), 'dish_serial' => $cut($get('dish_serial'), 80),
        'completed_raw' => $cut($get('completed_raw'), 40), 'completed_on' => $dates['completed_raw'],
        'closed_raw' => $cut($get('closed_raw'), 40), 'closed_on' => $dates['closed_raw'],
        'stb_key' => bdm_key_serial($get('stb_serial')), 'smartcard_key' => bdm_key_serial($get('smart_card_number')),
        'lnb_key' => bdm_key_serial($get('lnb_serial')), 'dish_key' => bdm_key_serial($get('dish_serial')),
        'id_key' => strlen($id) >= 6 ? substr($id, 0, 20) : null,
        'name_key' => bdm_key_name($name) ?? bdm_key_name(trim("$initials $name")),
        'address_key' => bdm_key_address($address),
        'exceptions' => $ex ? json_encode($ex, JSON_UNESCAPED_UNICODE) : null, 'exception_count' => min(127, count($ex)),
    ];
}

/** Flags rows whose STB / smart card / LNB / dish serial or ID number appears on another row of the same file. */
function bdm_appr_flag_file(PDO $pdo, int $batchId): void
{
    foreach (BDM_APPR_CHECKS as $c => [$bit]) {
        $k = $c . '_key';
        $pdo->exec("UPDATE bdm_approval_rows r
                    JOIN (SELECT $k k FROM bdm_approval_rows WHERE batch_id = $batchId AND $k IS NOT NULL GROUP BY $k HAVING COUNT(*) > 1) d ON r.$k = d.k
                    SET r.dup_file = r.dup_file | $bit WHERE r.batch_id = $batchId");
    }
}

/** (Re)flags the batch's undecided rows whose serials or ID number are already in the baseline. */
function bdm_appr_flag_base(PDO $pdo, int $batchId): void
{
    $pdo->exec("UPDATE bdm_approval_rows SET dup_base = 0 WHERE batch_id = $batchId AND decision = 'pending'");
    foreach (BDM_APPR_CHECKS as $c => [$bit, , , $baseCol]) {
        $k = $c . '_key';
        $pdo->exec("UPDATE bdm_approval_rows r SET r.dup_base = r.dup_base | $bit
                    WHERE r.batch_id = $batchId AND r.decision = 'pending' AND r.$k IS NOT NULL
                      AND EXISTS (SELECT 1 FROM bdm_installations i WHERE i.$baseCol = r.$k)");
    }
}

/** SQL for a row's state. */
const BDM_APPR_CLEAN = '(r.exception_count = 0 AND r.dup_file = 0 AND r.dup_base = 0)';

/**
 * Adds the batch's undecided rows matching $where (SQL on r) to the baseline
 * and marks them $decision ('added' for clean rows, 'approved' after review).
 * Rows without a valid phase can't be added. Returns how many were added.
 */
function bdm_appr_add_to_baseline(PDO $pdo, int $batchId, string $where, string $decision, int $userId, ?string $note = null): int
{
    $s = $pdo->prepare("INSERT INTO bdm_installations
            (phase, full_name, initials, id_number, contact_number, address, province, serial_number, dish_serial, smart_card_number, lnb_serial,
             installer_name, task_name, task_type, status, installed_on, closed_on, agency,
             serial_key, smartcard_key, lnb_key, dish_key, name_key, address_key, source_row, import_log_id, imported_by, approval_row_id)
        SELECT r.phase, COALESCE(r.beneficiary_name, ''), r.initials, r.id_number, r.contact_number, r.address, b.province, r.stb_serial, r.dish_serial,
               r.smart_card_number, r.lnb_serial, r.installer_name, r.task_name, r.task_type, r.state, r.completed_on, r.closed_on, b.agency,
               r.stb_key, r.smartcard_key, r.lnb_key, r.dish_key, r.name_key, r.address_key, r.source_row, b.import_log_id, ?, r.id
        FROM bdm_approval_rows r JOIN bdm_approval_batches b ON b.id = r.batch_id
        WHERE r.batch_id = ? AND r.decision = 'pending' AND r.phase IS NOT NULL AND ($where)");
    $s->execute([$userId, $batchId]);
    $n = $s->rowCount();
    if (!$n) {
        return 0;
    }
    $pdo->prepare("UPDATE bdm_approval_rows r JOIN bdm_installations i ON i.approval_row_id = r.id
                   SET r.decision = ?, r.decision_note = ?, r.decided_by = ?, r.decided_at = NOW()
                   WHERE r.batch_id = ? AND r.decision = 'pending'")->execute([$decision, $note, $userId, $batchId]);
    $logId = (int)$pdo->query("SELECT import_log_id FROM bdm_approval_batches WHERE id = $batchId")->fetchColumn();
    if ($logId) {
        // Link each new installation to its beneficiary application, and keep the import log's count current.
        $pdo->exec("UPDATE bdm_installations i JOIN indigent_applications a ON a.id_number = i.id_number
                    SET i.application_id = a.id WHERE i.import_log_id = $logId AND i.application_id IS NULL AND i.id_number IS NOT NULL");
        $pdo->exec("UPDATE import_log SET created_count = (SELECT COUNT(*) FROM bdm_installations WHERE import_log_id = $logId) WHERE id = $logId");
    }
    $pdo->exec('DELETE FROM bdm_report_cache');
    return $n;
}

/** Rejects the batch's undecided rows with the given ids. Returns how many. */
function bdm_appr_reject(PDO $pdo, int $batchId, array $ids, int $userId, ?string $note): int
{
    if (!$ids) {
        return 0;
    }
    $s = $pdo->prepare("UPDATE bdm_approval_rows SET decision = 'rejected', decision_note = ?, decided_by = ?, decided_at = NOW()
                        WHERE batch_id = ? AND decision = 'pending' AND id IN (" . implode(',', array_map('intval', $ids)) . ')');
    $s->execute([$note, $userId, $batchId]);
    return $s->rowCount();
}

/** Counts for one batch: rows by state and decision, and duplicates per check. */
function bdm_appr_stats(PDO $pdo, int $batchId): array
{
    $sel = "COUNT(*) total,
            SUM(r.exception_count > 0) exceptions,
            SUM((r.dup_file | r.dup_base) > 0) duplicates,
            SUM(r.dup_file > 0) dup_in_file, SUM(r.dup_base > 0) dup_in_base,
            SUM(" . BDM_APPR_CLEAN . ") clean,
            SUM(r.decision = 'added') added, SUM(r.decision = 'approved') approved, SUM(r.decision = 'rejected') rejected,
            SUM(r.decision = 'pending' AND NOT " . BDM_APPR_CLEAN . ") awaiting,
            SUM(r.decision = 'pending' AND " . BDM_APPR_CLEAN . ") clean_pending";
    foreach (BDM_APPR_CHECKS as $c => [$bit]) {
        $sel .= ", SUM((r.dup_file & $bit) > 0) f_$c, SUM((r.dup_base & $bit) > 0) b_$c";
    }
    return array_map('intval', $pdo->query("SELECT $sel FROM bdm_approval_rows r WHERE r.batch_id = $batchId")->fetch());
}

/** 'exception', 'duplicate' or 'clean'. */
function bdm_appr_row_state(array $r): string
{
    return $r['exception_count'] > 0 ? 'exception' : (($r['dup_file'] || $r['dup_base']) ? 'duplicate' : 'clean');
}

/** Human-readable issues for a row: exceptions, then duplicate findings. */
function bdm_appr_issues(array $r): array
{
    $out = $r['exceptions'] ? (json_decode($r['exceptions'], true) ?: []) : [];
    foreach (['dup_file' => 'Duplicate in this file', 'dup_base' => 'Already in the baseline'] as $col => $what) {
        $labels = [];
        foreach (BDM_APPR_CHECKS as [$bit, $label]) {
            if ((int)$r[$col] & $bit) {
                $labels[] = $label;
            }
        }
        if ($labels) {
            $out[] = "$what: " . implode(', ', $labels);
        }
    }
    return $out;
}

/**
 * Where a flagged row's duplicates are: other rows of the file and baseline
 * installations sharing a value. [['check', 'value', 'file' => [rows], 'base' => [installations]]].
 */
function bdm_appr_matches(PDO $pdo, array $r): array
{
    $out = [];
    foreach (BDM_APPR_CHECKS as $c => [$bit, $label, $col, $baseCol]) {
        $k = $r[$c . '_key'];
        if (!$k || !(((int)$r['dup_file'] | (int)$r['dup_base']) & $bit)) {
            continue;
        }
        $m = ['check' => $label, 'value' => $r[$col], 'file' => [], 'base' => []];
        if ((int)$r['dup_file'] & $bit) {
            $s = $pdo->prepare("SELECT source_row FROM bdm_approval_rows WHERE batch_id = ? AND {$c}_key = ? AND id <> ? ORDER BY source_row LIMIT 20");
            $s->execute([$r['batch_id'], $k, $r['id']]);
            $m['file'] = $s->fetchAll(PDO::FETCH_COLUMN);
        }
        $s = $pdo->prepare("SELECT i.id, i.phase, i.full_name, i.agency, i.province, i.installed_on, i.imported_at, i.approval_row_id
                            FROM bdm_installations i WHERE i.$baseCol = ? AND (i.approval_row_id IS NULL OR i.approval_row_id <> ?) ORDER BY i.imported_at LIMIT 10");
        $s->execute([$k, $r['id']]);
        $m['base'] = $s->fetchAll();
        $out[] = $m;
    }
    return $out;
}
