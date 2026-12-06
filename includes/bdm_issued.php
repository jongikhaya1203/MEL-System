<?php
/**
 * BDM Issued Stock — set-top boxes and dishes issued per phase (bdm/issued.php).
 *
 * A file of issued stock is imported for the Baseline (stock issued before the
 * phases, stored as phase 0) or Phase 1, 2, 3 or 4. Every row is
 * staged in bdm_issued_rows and checked:
 *   - exceptions: a mandatory field is blank, the issue date is unreadable or
 *     in the future, the ID number fails, or a serial is unusable;
 *   - duplicates: the same STB serial, antenna/dish serial or ID number on
 *     another row of the file (dup_file) or already in the issued-stock
 *     baseline, bdm_issued, in any phase (dup_base).
 * "Check only" changes nothing else; "Update the baseline" adds the clean rows
 * to bdm_issued straight away. Flagged rows wait for a manager to approve them
 * into the baseline or reject them (bdm/issued_batch.php).
 */
require_once __DIR__ . '/bdm_progress.php';

/**
 * Install status of an issued-stock file: key => [label, button label].
 * A row of an "installed" file whose STB is in the baseline as "not installed"
 * moves that record to installed (promotes_id) instead of counting as a
 * duplicate — the box has simply been installed since it was issued.
 */
const BDM_ISS_STATUSES = [
    'not_installed' => ['Not installed', 'Issued stock — not installed'],
    'installed' => ['Installed', 'Issued stock — installed'],
];

/** Where issued stock comes from — chosen when importing. */
const BDM_ISS_SOURCES = ['SAPO', 'Sentech'];

/**
 * "Baseline" — stock issued before the phases — is chosen next to Phase 1-4 on the import.
 * Stored as phase 0, as in the approvals import and bdm_installations.
 */
const BDM_ISS_BASELINE = 0;

/** The phases issued stock can be imported for: 0 => 'Baseline', 1..4 => 'Phase 1'..'Phase 4'. */
function bdm_iss_phases(): array
{
    return [BDM_ISS_BASELINE => 'Baseline'] + BDM_PHASES;
}

/** "Baseline" or "Phase n". */
function bdm_iss_phase_label(int $phase): string
{
    return bdm_iss_phases()[$phase] ?? "Phase $phase";
}

/** The phase as written in a URL (?phase=baseline / 1..4), or null for "all phases". */
function bdm_iss_phase_param(?int $phase): string|int|null
{
    return $phase === null ? null : ($phase === BDM_ISS_BASELINE ? 'baseline' : $phase);
}

/** The phase from a URL or form value: 'baseline' or 0 → 0, 1..4, anything else → null. */
function bdm_iss_phase_from(mixed $v): ?int
{
    $v = trim((string)$v);
    if ($v === 'baseline' || $v === '0') {
        return BDM_ISS_BASELINE;
    }
    return ctype_digit($v) && isset(BDM_PHASES[(int)$v]) ? (int)$v : null;
}

/** Duplicate checks: key => [bit, label, row value column]. Row and baseline key column is "{key}_key". */
const BDM_ISS_CHECKS = [
    'stb' => [1, 'STB serial number', 'stb_serial'],
    'dish' => [2, 'Antenna/dish serial number', 'dish_serial'],
    'id' => [4, 'ID number', 'id_number'],
];

/** The mandatory columns: field => [header as in the template, accepted aliases (lowercase letters/digits)]. */
function bdm_iss_columns(): array
{
    return [
        'distribution_number' => ['distribution_number', ['distributionnumber', 'distributionno', 'distributionnote', 'distributionnotenumber', 'dnnumber']],
        // Source systems export the issue date as "last_transaction_date".
        'issue_raw' => ['issue_date', ['issuedate', 'dateissued', 'issueddate', 'issuedon', 'lasttransactiondate', 'transactiondate']],
        'id_number' => ['id_number', ['idnumber', 'idno', 'saidnumber', 'beneficiaryid', 'beneficiaryidnumber']],
        'installer_name' => ['installer_name', ['installername', 'installer', 'technician', 'technicianname']],
        'stb_serial' => ['stb_serial_number', ['stbserialnumber', 'stbserial', 'stbserialno', 'decoderserial', 'serialnumber']],
        'dish_serial' => ['antenna_dish_serial_number', ['antennadishserialnumber', 'antennadishserial', 'dishserialnumber', 'dishserial', 'antennaserialnumber', 'antennaserial']],
        'box_type' => ['box_type', ['boxtype', 'stbtype', 'devicetype']],
        'source_file' => ['source_file', ['sourcefile', 'sourcefilename', 'filename']],
        'stb_supplier' => ['stb_supplier', ['stbsupplier', 'stbsuppier', 'boxsupplier', 'decodersupplier']],
        // The column name is accepted as spelled in the source files ("anternna_suppier") and correctly spelled.
        'antenna_supplier' => ['anternna_suppier', ['anternnasuppier', 'anternnasupplier', 'antennasuppier', 'antennasupplier', 'dishsupplier', 'antennadishsupplier']],
    ];
}

/**
 * Maps the header row: [field => column index, missing template headers, order problem].
 * The mandatory columns must appear in the order of bdm_iss_columns() (other
 * columns may sit anywhere); the order problem is '' or a message.
 */
function bdm_iss_map_header(array $header): array
{
    [$map, $missing] = bdm_iss_map_header_names($header);
    $order = '';
    if (!$missing) {
        $positions = array_values($map); // in bdm_iss_columns() order
        $sorted = $positions;
        sort($sorted);
        if ($positions !== $sorted) {
            asort($map);
            $labels = array_map(fn($f) => bdm_iss_columns()[$f][0], array_keys($map));
            $order = 'The columns are not in the required order. Expected: ' . implode(', ', array_column(bdm_iss_columns(), 0))
                . '. Found: ' . implode(', ', $labels) . '. Put the columns in the expected order and import again; nothing was imported.';
        }
    }
    return [$map, $missing, $order];
}

/** Maps the header row by column name: [field => column index, missing template headers]. */
function bdm_iss_map_header_names(array $header): array
{
    $keys = array_map(fn($h) => bdm_header_key((string)$h), $header);
    $map = $missing = [];
    foreach (bdm_iss_columns() as $field => [$label, $aliases]) {
        foreach ($aliases as $alias) {
            $i = array_search($alias, $keys, true);
            if ($i !== false && !in_array($i, $map, true)) {
                $map[$field] = $i;
                continue 2;
            }
        }
        $missing[] = $label;
    }
    return [$map, $missing];
}

/** Turns one file row into a bdm_issued_rows record, with its exceptions. */
function bdm_iss_row(array $row, array $map): array
{
    $get = fn(string $f) => trim(preg_replace('/\s+/u', ' ', (string)($row[$map[$f]] ?? '')));
    $cut = fn(string $v, int $n) => $v === '' ? null : mb_substr($v, 0, $n);
    $ex = [];
    $missing = [];
    foreach (bdm_iss_columns() as $f => [$label]) {
        if ($get($f) === '') {
            $missing[] = $label;
        }
    }
    if ($missing) {
        $ex[] = 'Missing: ' . implode(', ', $missing);
    }

    $issueRaw = $get('issue_raw');
    $issue = null;
    if ($issueRaw !== '') {
        $clean = trim(preg_replace('/(?<=\d)[ T]\d{1,2}:\d{2}(:\d{2})?(\.\d+)?\s*([AP]M)?\s*(Z|[+-]\d{2}:?\d{2})?$/i', '', $issueRaw));
        $issue = $clean === '' ? null : parse_import_date_or_serial($clean);
        if (!$issue) {
            $ex[] = "issue_date \"$issueRaw\" is not a recognisable date";
        } elseif ($issue > date('Y-m-d')) {
            $ex[] = 'issue_date ' . format_date($issue) . ' is in the future';
        }
    }

    $idRaw = $get('id_number');
    $id = preg_replace('/\D/', '', $idRaw);
    if ($idRaw !== '' && !validate_sa_id_number($idRaw)['valid']) {
        $ex[] = "id_number \"$idRaw\" " . (strlen($id) === 13 ? 'fails the ID checksum' : 'is not 13 digits');
    }
    foreach (['stb_serial' => 'stb_serial_number', 'dish_serial' => 'antenna_dish_serial_number'] as $f => $label) {
        if ($get($f) !== '' && bdm_key_serial($get($f)) === null) {
            $ex[] = "$label \"{$get($f)}\" is not a usable serial";
        }
    }

    return [
        'distribution_number' => $cut($get('distribution_number'), 80),
        'issue_raw' => $cut($issueRaw, 40), 'issue_date' => $issue,
        'id_number' => $cut($id !== '' ? $id : $idRaw, 20), 'installer_name' => $cut($get('installer_name'), 150),
        'stb_serial' => $cut($get('stb_serial'), 80), 'dish_serial' => $cut($get('dish_serial'), 80), 'box_type' => $cut($get('box_type'), 80),
        'source_file' => $cut($get('source_file'), 255), 'stb_supplier' => $cut($get('stb_supplier'), 150), 'antenna_supplier' => $cut($get('antenna_supplier'), 150),
        'stb_key' => bdm_key_serial($get('stb_serial')), 'dish_key' => bdm_key_serial($get('dish_serial')),
        'id_key' => strlen($id) >= 6 ? substr($id, 0, 20) : null,
        'exceptions' => $ex ? json_encode($ex, JSON_UNESCAPED_UNICODE) : null, 'exception_count' => min(127, count($ex)),
    ];
}

/**
 * Only one issued-stock import runs at a time: a second one (e.g. from a
 * repeated click) is refused instead of queuing behind the first. The lock is
 * held by this request's database connection and released when it ends.
 */
function bdm_iss_import_lock(PDO $pdo): bool
{
    return (int)$pdo->query("SELECT GET_LOCK('bdm_issued_import', 1)")->fetchColumn() === 1;
}

/** The latest import of this exact file (same content) for the same phase, stock type and source, or null. */
function bdm_iss_same_file(PDO $pdo, ?string $hash, int $phase, string $status, string $source): ?array
{
    if (!$hash) {
        return null;
    }
    $s = $pdo->prepare('SELECT id, imported_at, total_rows FROM bdm_issued_batches
                        WHERE file_hash = ? AND phase = ? AND install_status = ? AND source_org = ? ORDER BY id DESC LIMIT 1');
    $s->execute([$hash, $phase, $status, $source]);
    return $s->fetch() ?: null;
}

/** Flags duplicates within the file (optional) and (re)flags undecided rows already in the baseline. */
function bdm_iss_flag(PDO $pdo, int $batchId, bool $withinFile = true): void
{
    if ($withinFile) {
        foreach (BDM_ISS_CHECKS as $c => [$bit]) {
            $k = $c . '_key';
            $pdo->exec("UPDATE bdm_issued_rows r
                        JOIN (SELECT $k k FROM bdm_issued_rows WHERE batch_id = $batchId AND $k IS NOT NULL GROUP BY $k HAVING COUNT(*) > 1) d ON r.$k = d.k
                        SET r.dup_file = r.dup_file | $bit WHERE r.batch_id = $batchId");
        }
    }
    $installed = $pdo->query("SELECT install_status FROM bdm_issued_batches WHERE id = $batchId")->fetchColumn() === 'installed';
    $pdo->exec("UPDATE bdm_issued_rows SET dup_base = 0, promotes_id = NULL WHERE batch_id = $batchId AND decision = 'pending'");
    if ($installed) {
        // The baseline record this row moves from "not installed" to "installed" (same STB serial).
        $pdo->exec("UPDATE bdm_issued_rows r
                    SET r.promotes_id = (SELECT MIN(i.id) FROM bdm_issued i WHERE i.stb_key = r.stb_key AND i.install_status = 'not_installed')
                    WHERE r.batch_id = $batchId AND r.decision = 'pending' AND r.stb_key IS NOT NULL");
    }
    foreach (BDM_ISS_CHECKS as $c => [$bit]) {
        $k = $c . '_key';
        // For an installed file, the record being moved to installed is not a duplicate of the row.
        $notSelf = $installed ? ' AND (r.promotes_id IS NULL OR i.id <> r.promotes_id)' : '';
        $pdo->exec("UPDATE bdm_issued_rows r SET r.dup_base = r.dup_base | $bit
                    WHERE r.batch_id = $batchId AND r.decision = 'pending' AND r.$k IS NOT NULL
                      AND EXISTS (SELECT 1 FROM bdm_issued i WHERE i.$k = r.$k$notSelf)");
    }
}

/**
 * The page's summary figures for one filter (phase, status, source), cached in
 * bdm_report_cache: each one reads every baseline row, which is slow on a large
 * baseline. The cache is cleared whenever the baseline changes
 * (bdm_iss_cache_clear) and is also checked against a signature of indexed
 * maxima that every add or promotion moves.
 */
function bdm_iss_cached(PDO $pdo, string $scope, callable $build): array
{
    $key = 'iss_sum_' . md5($scope);
    $sig = implode(':', $pdo->query('SELECT MAX(id), MAX(issued_row_id), MAX(installed_log_id) FROM bdm_issued')->fetch(PDO::FETCH_NUM));
    $s = $pdo->prepare('SELECT payload FROM bdm_report_cache WHERE cache_key = ?');
    $s->execute([$key]);
    $hit = json_decode((string)$s->fetchColumn(), true);
    if (is_array($hit) && ($hit['sig'] ?? null) === $sig) {
        return $hit['data'];
    }
    $data = $build();
    $pdo->prepare('REPLACE INTO bdm_report_cache (cache_key, payload, created_at) VALUES (?, ?, NOW())')
        ->execute([$key, json_encode(['sig' => $sig, 'data' => $data])]);
    return $data;
}

/** Forgets the cached summary figures; call after any change to bdm_issued. */
function bdm_iss_cache_clear(PDO $pdo): void
{
    $pdo->exec("DELETE FROM bdm_report_cache WHERE cache_key LIKE 'iss\\_sum\\_%'");
}

/** SQL for "no exception and no duplicate". */
const BDM_ISS_CLEAN = '(r.exception_count = 0 AND r.dup_file = 0 AND r.dup_base = 0)';

/**
 * Adds the batch's undecided rows matching $where (SQL on r) to the baseline
 * and marks them $decision ('added' for clean rows, 'approved' after review).
 * Returns how many were added.
 */
function bdm_iss_add_to_baseline(PDO $pdo, int $batchId, string $where, string $decision, int $userId, ?string $note = null): int
{
    // Rows of an installed file that match a "not installed" record move it to installed.
    $promoted = $pdo->prepare("UPDATE bdm_issued i
        JOIN bdm_issued_rows r ON r.promotes_id = i.id JOIN bdm_issued_batches b ON b.id = r.batch_id
        SET i.install_status = 'installed', i.installed_log_id = b.import_log_id, i.installed_at = NOW(), i.issued_row_id = r.id
        WHERE r.batch_id = ? AND r.decision = 'pending' AND i.install_status = 'not_installed' AND ($where)");
    $promoted->execute([$batchId]);
    $cols = 'distribution_number, issue_date, id_number, installer_name, stb_serial, dish_serial, box_type, source_file, stb_supplier, antenna_supplier, stb_key, dish_key, id_key';
    $s = $pdo->prepare("INSERT INTO bdm_issued (phase, source_org, $cols, install_status, installed_log_id, installed_at, import_log_id, issued_row_id, imported_by)
        SELECT b.phase, b.source_org, " . implode(', ', array_map(fn($c) => 'r.' . trim($c), explode(',', $cols))) . ",
               b.install_status, IF(b.install_status = 'installed', b.import_log_id, NULL), IF(b.install_status = 'installed', NOW(), NULL), b.import_log_id, r.id, ?
        FROM bdm_issued_rows r JOIN bdm_issued_batches b ON b.id = r.batch_id
        WHERE r.batch_id = ? AND r.decision = 'pending' AND r.promotes_id IS NULL AND ($where)");
    $s->execute([$userId, $batchId]);
    $n = $s->rowCount() + $promoted->rowCount();
    if (!$n) {
        return 0;
    }
    bdm_iss_cache_clear($pdo);
    $pdo->prepare("UPDATE bdm_issued_rows r JOIN bdm_issued i ON i.issued_row_id = r.id
                   SET r.decision = ?, r.decision_note = ?, r.decided_by = ?, r.decided_at = NOW()
                   WHERE r.batch_id = ? AND r.decision = 'pending'")->execute([$decision, $note, $userId, $batchId]);
    $logId = (int)$pdo->query("SELECT import_log_id FROM bdm_issued_batches WHERE id = $batchId")->fetchColumn();
    if ($logId) {
        $pdo->exec("UPDATE import_log SET created_count = (SELECT COUNT(*) FROM bdm_issued WHERE import_log_id = $logId) WHERE id = $logId");
    }
    return $n;
}

/** Rejects the batch's undecided rows with the given ids. Returns how many. */
function bdm_iss_reject(PDO $pdo, int $batchId, array $ids, int $userId, ?string $note): int
{
    if (!$ids) {
        return 0;
    }
    $s = $pdo->prepare("UPDATE bdm_issued_rows SET decision = 'rejected', decision_note = ?, decided_by = ?, decided_at = NOW()
                        WHERE batch_id = ? AND decision = 'pending' AND id IN (" . implode(',', array_map('intval', $ids)) . ')');
    $s->execute([$note, $userId, $batchId]);
    return $s->rowCount();
}

/** Counts for one batch: rows by state and decision, and duplicates per check. */
function bdm_iss_stats(PDO $pdo, int $batchId): array
{
    $sel = "COUNT(*) total,
            COALESCE(SUM(r.exception_count > 0), 0) exceptions,
            COALESCE(SUM((r.dup_file | r.dup_base) > 0), 0) duplicates,
            COALESCE(SUM(" . BDM_ISS_CLEAN . "), 0) clean,
            COALESCE(SUM(r.decision = 'added'), 0) added, COALESCE(SUM(r.decision = 'approved'), 0) approved, COALESCE(SUM(r.decision = 'rejected'), 0) rejected,
            COALESCE(SUM(r.decision = 'pending' AND NOT " . BDM_ISS_CLEAN . "), 0) awaiting,
            COALESCE(SUM(r.decision = 'pending' AND " . BDM_ISS_CLEAN . "), 0) clean_pending,
            COALESCE(SUM(r.promotes_id IS NOT NULL), 0) promotable,
            COALESCE(SUM(r.promotes_id IS NOT NULL AND r.decision IN ('added', 'approved')), 0) promoted";
    foreach (BDM_ISS_CHECKS as $c => [$bit]) {
        $sel .= ", COALESCE(SUM((r.dup_file & $bit) > 0), 0) f_$c, COALESCE(SUM((r.dup_base & $bit) > 0), 0) b_$c";
    }
    return array_map('intval', $pdo->query("SELECT $sel FROM bdm_issued_rows r WHERE r.batch_id = $batchId")->fetch());
}

/** Recounts a file's totals and stores them on the batch (bdm_issued_batches.summary). Returns them. */
function bdm_iss_refresh_summary(PDO $pdo, int $batchId): array
{
    $st = bdm_iss_stats($pdo, $batchId);
    $pdo->prepare('UPDATE bdm_issued_batches SET summary = ? WHERE id = ?')->execute([json_encode($st), $batchId]);
    return $st;
}

/** A file's stored totals, recounted (and stored) if they were never saved. */
function bdm_iss_summary(PDO $pdo, array $batch): array
{
    $st = $batch['summary'] ? json_decode($batch['summary'], true) : null;
    return is_array($st) ? $st : bdm_iss_refresh_summary($pdo, (int)$batch['id']);
}

/** 'exception', 'duplicate' or 'clean'. */
function bdm_iss_row_state(array $r): string
{
    return $r['exception_count'] > 0 ? 'exception' : (($r['dup_file'] || $r['dup_base']) ? 'duplicate' : 'clean');
}

/** Human-readable issues for a row: exceptions, then duplicate findings. */
function bdm_iss_issues(array $r): array
{
    $out = $r['exceptions'] ? (json_decode($r['exceptions'], true) ?: []) : [];
    foreach (['dup_file' => 'Duplicate in this file', 'dup_base' => 'Already in the issued-stock baseline'] as $col => $what) {
        $labels = [];
        foreach (BDM_ISS_CHECKS as [$bit, $label]) {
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

/** Where a flagged row's duplicates are: [['check', 'value', 'file' => [rows], 'base' => [records]]]. */
function bdm_iss_matches(PDO $pdo, array $r): array
{
    $out = [];
    foreach (BDM_ISS_CHECKS as $c => [$bit, $label, $col]) {
        $k = $r[$c . '_key'];
        if (!$k || !(((int)$r['dup_file'] | (int)$r['dup_base']) & $bit)) {
            continue;
        }
        $m = ['check' => $label, 'value' => $r[$col], 'file' => [], 'base' => []];
        if ((int)$r['dup_file'] & $bit) {
            $s = $pdo->prepare("SELECT source_row FROM bdm_issued_rows WHERE batch_id = ? AND {$c}_key = ? AND id <> ? ORDER BY source_row LIMIT 20");
            $s->execute([$r['batch_id'], $k, $r['id']]);
            $m['file'] = $s->fetchAll(PDO::FETCH_COLUMN);
        }
        $s = $pdo->prepare("SELECT phase, distribution_number, issue_date, installer_name, source_file, install_status FROM bdm_issued
                            WHERE {$c}_key = ? AND (issued_row_id IS NULL OR issued_row_id <> ?) AND id <> ? ORDER BY imported_at LIMIT 10");
        $s->execute([$k, $r['id'], (int)($r['promotes_id'] ?? 0)]);
        $m['base'] = $s->fetchAll();
        $out[] = $m;
    }
    return $out;
}
