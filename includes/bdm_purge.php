<?php
/**
 * Deletes data that was IMPORTED into the BDM module — super admin only
 * (bdm/imported_data.php). Hand-captured records are never touched.
 *
 * What counts as one import:
 *   - a beneficiary registry import batch (indigent_import_batches): its staged
 *     rows (exception report / cleansing queue), the applications it created
 *     (indigent_applications.import_batch_id), its uploaded file and its
 *     import_log entry;
 *   - an older beneficiary CSV import or an asset import (import_log, module
 *     'indigent_applications' / 'bdm_assets'): the applications or assets it
 *     created (import_log_id; deleting an asset also removes its audits).
 *
 * Older CSV / asset imports made before import_log_id existed can't be traced
 * to their records; they are listed but can't be deleted.
 *
 * A registry batch can hold millions of staged rows, so deletion runs as a
 * job in small time-boxed steps (bdm_purge_step), driven by the page.
 */
require_once __DIR__ . '/indigent_registry.php';

const BDM_PURGE_LOG_MODULES = ['indigent_applications' => 'Beneficiary CSV import', 'bdm_assets' => 'Asset import'];

/** Every BDM import that can be listed, newest first. Each: key, type, file, when, by, status, counts, deletable. */
function bdm_import_runs(PDO $pdo): array
{
    $runs = [];
    $batches = $pdo->query(
        'SELECT b.id, b.file_name, b.status, b.total_rows, b.imported_at, b.area_province, b.area_district, b.area_local, b.phase, u.full_name
         FROM indigent_import_batches b LEFT JOIN users u ON u.id = b.imported_by ORDER BY b.imported_at DESC'
    )->fetchAll();
    $appCount = $pdo->prepare('SELECT COUNT(*) FROM indigent_applications WHERE import_batch_id = ?');
    foreach ($batches as $b) {
        $appCount->execute([$b['id']]);
        $area = implode(' › ', array_filter([$b['area_province'], $b['area_district'], $b['area_local']]));
        $runs[] = [
            'key' => 'batch:' . $b['id'], 'type' => 'Beneficiary registry import', 'ref' => 'Batch #' . $b['id'],
            'file' => $b['file_name'], 'when' => $b['imported_at'], 'by' => $b['full_name'], 'status' => $b['status'],
            'note' => trim($area . ($b['phase'] ? ($area ? ' · ' : '') . 'Phase ' . $b['phase'] : '')),
            'staged' => (int)$b['total_rows'], 'applications' => (int)$appCount->fetchColumn(), 'assets' => 0, 'deletable' => true,
        ];
    }
    $in = implode(',', array_map([$pdo, 'quote'], array_keys(BDM_PURGE_LOG_MODULES)));
    $logs = $pdo->query(
        "SELECT l.id, l.module, l.file_name, l.imported_at, l.created_count, u.full_name,
                (SELECT COUNT(*) FROM indigent_applications a WHERE a.import_log_id = l.id) apps,
                (SELECT COUNT(*) FROM assets s WHERE s.import_log_id = l.id) assets
         FROM import_log l LEFT JOIN users u ON u.id = l.imported_by WHERE l.module IN ($in) ORDER BY l.imported_at DESC"
    )->fetchAll();
    foreach ($logs as $l) {
        $tagged = (int)$l['apps'] + (int)$l['assets'];
        $untraceable = $tagged === 0 && (int)$l['created_count'] > 0;
        $runs[] = [
            'key' => 'log:' . $l['id'], 'type' => BDM_PURGE_LOG_MODULES[$l['module']], 'ref' => 'Import #' . $l['id'],
            'file' => $l['file_name'], 'when' => $l['imported_at'], 'by' => $l['full_name'], 'status' => 'done',
            'note' => $untraceable ? "Imported before tracking began — its {$l['created_count']} record(s) can't be identified, so they can't be deleted here." : '',
            'staged' => 0, 'applications' => (int)$l['apps'], 'assets' => (int)$l['assets'], 'deletable' => !$untraceable,
        ];
    }
    usort($runs, fn($a, $b) => strcmp((string)$b['when'], (string)$a['when']));
    return $runs;
}

/**
 * Starts a deletion job for the chosen runs ('all' = every deletable run).
 * Stops any registry batch still uploading or processing first. Returns
 * [job, null] or [null, error message].
 */
function bdm_purge_start(PDO $pdo, $selection): array
{
    $runs = [];
    foreach (bdm_import_runs($pdo) as $r) {
        if ($r['deletable'] && ($selection === 'all' || in_array($r['key'], (array)$selection, true))) {
            $runs[$r['key']] = $r;
        }
    }
    if (!$runs) {
        return [null, 'Choose at least one import to delete.'];
    }
    $job = ['batches' => [], 'logs' => [], 'labels' => [], 'total' => 0, 'all' => $selection === 'all',
            'done' => ['rows' => 0, 'applications' => 0, 'assets' => 0, 'files' => 0, 'imports' => 0], 'started' => time()];
    foreach ($runs as $key => $r) {
        [$kind, $id] = explode(':', $key);
        $job[$kind === 'batch' ? 'batches' : 'logs'][] = (int)$id;
        $job['labels'][] = $r['ref'] . ' (' . $r['file'] . ')';
        $job['total'] += $r['staged'] + $r['applications'] + $r['assets'];
    }
    // A batch that is still importing is stopped first, so nothing new is added while it is deleted.
    foreach ($job['batches'] as $id) {
        $lock = $pdo->quote('indigent_import_' . $id);
        if ((int)$pdo->query("SELECT GET_LOCK($lock, 2)")->fetchColumn() !== 1) {
            return [null, "Batch #$id is importing right now. Pause it on the import page, then try again."];
        }
        $pdo->prepare("UPDATE indigent_import_batches SET status = 'cancelled', error = 'Being deleted by a super admin.' WHERE id = ? AND status IN ('uploading', 'processing', 'failed')")
            ->execute([$id]);
        $pdo->query("SELECT RELEASE_LOCK($lock)");
    }
    return [$job, null];
}

/** Deletes up to $limit applications matching $where, with their photo and signature files. */
function bdm_purge_applications(PDO $pdo, string $where, int $id, int $limit, array &$job): int
{
    $s = $pdo->prepare("SELECT id, household_photo_filename, signature_filename FROM indigent_applications WHERE $where = ? LIMIT $limit");
    $s->execute([$id]);
    $rows = $s->fetchAll();
    if (!$rows) {
        return 0;
    }
    foreach ($rows as $r) {
        foreach ([$r['household_photo_filename'], $r['signature_filename']] as $f) {
            if ($f && is_file(INDIGENT_STORAGE_DIR . basename($f)) && @unlink(INDIGENT_STORAGE_DIR . basename($f))) {
                $job['done']['files']++;
            }
        }
    }
    $ids = array_map('intval', array_column($rows, 'id'));
    $n = $pdo->exec('DELETE FROM indigent_applications WHERE id IN (' . implode(',', $ids) . ')');
    $job['done']['applications'] += $n;
    return $n;
}

/** Runs the job for about $budget seconds. Returns true when everything is deleted. */
function bdm_purge_step(PDO $pdo, array &$job, float $budget = 4.0): bool
{
    $until = microtime(true) + $budget;
    while (microtime(true) < $until) {
        if ($job['batches']) {
            $id = $job['batches'][0];
            $n = $pdo->exec('DELETE FROM indigent_import_rows WHERE batch_id = ' . $id . ' LIMIT 10000');
            if ($n > 0) {
                $job['done']['rows'] += $n;
                continue;
            }
            if (bdm_purge_applications($pdo, 'import_batch_id', $id, 2000, $job) > 0) {
                continue;
            }
            $b = $pdo->prepare('SELECT stored_file, csv_file FROM indigent_import_batches WHERE id = ?');
            $b->execute([$id]);
            $files = $b->fetch() ?: [];
            $pdo->prepare('DELETE FROM indigent_import_batches WHERE id = ?')->execute([$id]); // counts and decisions cascade
            foreach (array_unique(array_filter([$files['stored_file'] ?? null, $files['csv_file'] ?? null])) as $f) {
                if (is_file(INDIGENT_IMPORT_DIR . basename($f)) && @unlink(INDIGENT_IMPORT_DIR . basename($f))) {
                    $job['done']['files']++;
                }
            }
            $pdo->prepare("DELETE FROM import_log WHERE module = 'indigent_registry' AND details LIKE ?")->execute(['%batch #' . $id . '"%']);
            $job['done']['imports']++;
            array_shift($job['batches']);
            continue;
        }
        if ($job['logs']) {
            $id = $job['logs'][0];
            if (bdm_purge_applications($pdo, 'import_log_id', $id, 2000, $job) > 0) {
                continue;
            }
            $n = $pdo->exec('DELETE FROM assets WHERE import_log_id = ' . $id . ' LIMIT 2000'); // audits cascade
            if ($n > 0) {
                $job['done']['assets'] += $n;
                continue;
            }
            $pdo->prepare('DELETE FROM import_log WHERE id = ?')->execute([$id]);
            $job['done']['imports']++;
            array_shift($job['logs']);
            continue;
        }
        $pdo->exec('DELETE FROM bdm_report_cache'); // the BDM AI Report recalculates without the deleted data
        return true;
    }
    return false;
}

/** Progress as a whole percentage of the records the job set out to delete. */
function bdm_purge_percent(array $job): int
{
    $done = $job['done']['rows'] + $job['done']['applications'] + $job['done']['assets'];
    return $job['total'] > 0 ? min(99, (int)floor($done / $job['total'] * 100)) : 0;
}
