<?php
/**
 * BDM Procurement — set-top boxes procured per phase (bdm/procurement.php).
 *
 * A file of STB serials (stb_serial_number, source_file, source_path,
 * supplier) is imported for Phase 1, 2, 3 or 4. Every row is staged in
 * bdm_procurement_rows and checked:
 *   - exceptions: a mandatory field is blank, or the STB serial is unusable;
 *   - duplicates: the same STB serial on another row of the file (dup_file)
 *     or already in the procurement baseline, bdm_procurement, in any phase
 *     (dup_base).
 * "Check only" changes nothing else; "Update the baseline" adds the clean rows
 * to bdm_procurement straight away. Flagged rows wait for a manager to approve
 * them into the baseline or reject them (bdm/procurement_batch.php).
 */
require_once __DIR__ . '/bdm_progress.php';

/** Who procured the stock — chosen when importing. */
const BDM_PROC_SOURCES = ['USAASA', 'SAPO', 'Sentech'];

/** The mandatory columns: field => [header as in the template, accepted aliases (lowercase letters/digits)]. */
function bdm_proc_columns(): array
{
    return [
        'stb_serial' => ['stb_serial_number', ['stbserialnumber', 'stbserial', 'stbserialno', 'stbnumber', 'serialnumber', 'serial', 'decoderserial', 'decoderserialnumber']],
        'source_file' => ['source_file', ['sourcefile', 'sourcefilename', 'filename', 'file']],
        'source_path' => ['source_path', ['sourcepath', 'filepath', 'path', 'sourcefolder', 'folder']],
        'supplier' => ['supplier', ['supplier', 'suppliername', 'vendor', 'vendorname', 'manufacturer']],
    ];
}

/** Maps the header row: [field => column index, missing template headers]. */
function bdm_proc_map_header(array $header): array
{
    $keys = array_map(fn($h) => bdm_header_key((string)$h), $header);
    $map = $missing = [];
    foreach (bdm_proc_columns() as $field => [$label, $aliases]) {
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

/** Turns one file row into a bdm_procurement_rows record, with its exceptions. */
function bdm_proc_row(array $row, array $map): array
{
    $get = fn(string $f) => trim(preg_replace('/\s+/u', ' ', (string)($row[$map[$f]] ?? '')));
    $cut = fn(string $v, int $n) => $v === '' ? null : mb_substr($v, 0, $n);
    $ex = [];
    $missing = [];
    foreach (bdm_proc_columns() as $f => [$label]) {
        if ($get($f) === '') {
            $missing[] = $label;
        }
    }
    if ($missing) {
        $ex[] = 'Missing: ' . implode(', ', $missing);
    }
    $serial = $get('stb_serial');
    $key = bdm_key_serial($serial);
    if ($serial !== '' && $key === null) {
        $ex[] = "STB serial \"$serial\" is not a usable serial";
    }
    return [
        'stb_serial' => $cut($serial, 80), 'stb_key' => $key,
        'supplier' => $cut($get('supplier'), 150), 'source_file' => $cut($get('source_file'), 255), 'source_path' => $cut($get('source_path'), 500),
        'exceptions' => $ex ? json_encode($ex, JSON_UNESCAPED_UNICODE) : null, 'exception_count' => count($ex),
    ];
}

/** Flags duplicate STB serials within the file, and (re)flags undecided rows already in the baseline. */
function bdm_proc_flag(PDO $pdo, int $batchId, bool $withinFile = true): void
{
    if ($withinFile) {
        $pdo->exec("UPDATE bdm_procurement_rows r
                    JOIN (SELECT stb_key k FROM bdm_procurement_rows WHERE batch_id = $batchId AND stb_key IS NOT NULL GROUP BY stb_key HAVING COUNT(*) > 1) d ON r.stb_key = d.k
                    SET r.dup_file = 1 WHERE r.batch_id = $batchId");
    }
    $pdo->exec("UPDATE bdm_procurement_rows r
                SET r.dup_base = (r.stb_key IS NOT NULL AND EXISTS (SELECT 1 FROM bdm_procurement p WHERE p.stb_key = r.stb_key))
                WHERE r.batch_id = $batchId AND r.decision = 'pending'");
}

/** SQL for "no exception and no duplicate". */
const BDM_PROC_CLEAN = '(r.exception_count = 0 AND r.dup_file = 0 AND r.dup_base = 0)';

/**
 * Adds the batch's undecided rows matching $where (SQL on r) to the baseline
 * and marks them $decision ('added' for clean rows, 'approved' after review).
 * Rows without an STB serial can't be added. Returns how many were added.
 */
function bdm_proc_add_to_baseline(PDO $pdo, int $batchId, string $where, string $decision, int $userId, ?string $note = null): int
{
    $s = $pdo->prepare("INSERT INTO bdm_procurement (phase, source_org, stb_serial, stb_key, supplier, source_file, source_path, import_log_id, procurement_row_id, imported_by)
        SELECT b.phase, b.source_org, r.stb_serial, r.stb_key, r.supplier, r.source_file, r.source_path, b.import_log_id, r.id, ?
        FROM bdm_procurement_rows r JOIN bdm_procurement_batches b ON b.id = r.batch_id
        WHERE r.batch_id = ? AND r.decision = 'pending' AND r.stb_serial IS NOT NULL AND ($where)");
    $s->execute([$userId, $batchId]);
    $n = $s->rowCount();
    if (!$n) {
        return 0;
    }
    $pdo->prepare("UPDATE bdm_procurement_rows r JOIN bdm_procurement p ON p.procurement_row_id = r.id
                   SET r.decision = ?, r.decision_note = ?, r.decided_by = ?, r.decided_at = NOW()
                   WHERE r.batch_id = ? AND r.decision = 'pending'")->execute([$decision, $note, $userId, $batchId]);
    $logId = (int)$pdo->query("SELECT import_log_id FROM bdm_procurement_batches WHERE id = $batchId")->fetchColumn();
    if ($logId) {
        $pdo->exec("UPDATE import_log SET created_count = (SELECT COUNT(*) FROM bdm_procurement WHERE import_log_id = $logId) WHERE id = $logId");
    }
    return $n;
}

/** Rejects the batch's undecided rows with the given ids. Returns how many. */
function bdm_proc_reject(PDO $pdo, int $batchId, array $ids, int $userId, ?string $note): int
{
    if (!$ids) {
        return 0;
    }
    $s = $pdo->prepare("UPDATE bdm_procurement_rows SET decision = 'rejected', decision_note = ?, decided_by = ?, decided_at = NOW()
                        WHERE batch_id = ? AND decision = 'pending' AND id IN (" . implode(',', array_map('intval', $ids)) . ')');
    $s->execute([$note, $userId, $batchId]);
    return $s->rowCount();
}

/** Counts for one batch: rows by state and decision. */
function bdm_proc_stats(PDO $pdo, int $batchId): array
{
    return array_map('intval', $pdo->query("SELECT COUNT(*) total,
            COALESCE(SUM(r.exception_count > 0), 0) exceptions,
            COALESCE(SUM(r.dup_file > 0 OR r.dup_base > 0), 0) duplicates,
            COALESCE(SUM(r.dup_file > 0), 0) dup_in_file, COALESCE(SUM(r.dup_base > 0), 0) dup_in_base,
            COALESCE(SUM(" . BDM_PROC_CLEAN . "), 0) clean,
            COALESCE(SUM(r.decision = 'added'), 0) added, COALESCE(SUM(r.decision = 'approved'), 0) approved, COALESCE(SUM(r.decision = 'rejected'), 0) rejected,
            COALESCE(SUM(r.decision = 'pending' AND NOT " . BDM_PROC_CLEAN . "), 0) awaiting,
            COALESCE(SUM(r.decision = 'pending' AND " . BDM_PROC_CLEAN . "), 0) clean_pending
        FROM bdm_procurement_rows r WHERE r.batch_id = $batchId")->fetch());
}

/** 'exception', 'duplicate' or 'clean'. */
function bdm_proc_row_state(array $r): string
{
    return $r['exception_count'] > 0 ? 'exception' : (($r['dup_file'] || $r['dup_base']) ? 'duplicate' : 'clean');
}

/** Human-readable issues for a row. */
function bdm_proc_issues(array $r): array
{
    $out = $r['exceptions'] ? (json_decode($r['exceptions'], true) ?: []) : [];
    if ($r['dup_file']) {
        $out[] = 'Duplicate STB serial in this file';
    }
    if ($r['dup_base']) {
        $out[] = 'STB serial already in the procurement baseline';
    }
    return $out;
}

/** Where a flagged row's STB serial also appears: ['file' => [row numbers], 'base' => [baseline records]]. */
function bdm_proc_matches(PDO $pdo, array $r): array
{
    $m = ['file' => [], 'base' => []];
    if (!$r['stb_key']) {
        return $m;
    }
    if ($r['dup_file']) {
        $s = $pdo->prepare('SELECT source_row FROM bdm_procurement_rows WHERE batch_id = ? AND stb_key = ? AND id <> ? ORDER BY source_row LIMIT 20');
        $s->execute([$r['batch_id'], $r['stb_key'], $r['id']]);
        $m['file'] = $s->fetchAll(PDO::FETCH_COLUMN);
    }
    $s = $pdo->prepare('SELECT phase, source_org, supplier, source_file, imported_at FROM bdm_procurement
                        WHERE stb_key = ? AND (procurement_row_id IS NULL OR procurement_row_id <> ?) ORDER BY imported_at LIMIT 10');
    $s->execute([$r['stb_key'], $r['id']]);
    $m['base'] = $s->fetchAll();
    return $m;
}
