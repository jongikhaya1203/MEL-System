<?php
/**
 * BDM > Issued Stock — imports a file of issued set-top boxes and dishes (CSV
 * or Excel) for the Baseline or Phase 1, 2, 3 or 4, flags exceptions and duplicates (STB
 * serial, antenna/dish serial, ID number), and either only reports them
 * ("check only") or also adds the clean rows to the issued-stock baseline.
 * Flagged rows are approved or rejected on bdm/issued_batch.php.
 * See includes/bdm_issued.php.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/bdm_issued.php';
require_once __DIR__ . '/../includes/import_progress.php';
require_role(['admin', 'manager']);

$user = current_user();

if (isset($_GET['template'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="bdm_issued_stock_template.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, array_column(bdm_iss_columns(), 0));
    fputcsv($out, ['DN-2026-00042', date('Y-m-d', strtotime('-2 days')), '8001015009087', 'S. Nkosi', 'STB123456789', 'DSH987654', 'DTH',
        'issue_register_week42.xlsx', 'Example STB Supplier', 'Example Antenna Supplier']);
    exit;
}

// --- Baseline export -------------------------------------------------------------
// Phase filter: null = all phases, 0 = Baseline (?phase=baseline), 1-4.
$fPhase = bdm_iss_phase_from($_GET['phase'] ?? '');
$fParam = bdm_iss_phase_param($fPhase);
$fLabel = $fPhase !== null ? bdm_iss_phase_label($fPhase) : '';
$fSql = $fPhase !== null ? "phase = $fPhase" : '';
// The two buttons: issued stock not installed / installed ('' = both, no import form).
$status = isset(BDM_ISS_STATUSES[$_GET['status'] ?? '']) ? $_GET['status'] : '';
// Where the stock comes from: SAPO or Sentech ('' = both).
$src = in_array($_GET['src'] ?? '', BDM_ISS_SOURCES, true) ? $_GET['src'] : '';
// Pass a phase as bdm_iss_phase_param($n) so the Baseline (0) survives as "baseline".
$link = fn(array $extra = []) => '?' . http_build_query(array_filter(array_merge(['status' => $status ?: null, 'src' => $src ?: null, 'phase' => $fParam], $extra), fn($v) => $v !== null && $v !== ''));
$srcSql = $src ? 'source_org = ' . $pdo->quote($src) : '';
$where = array_filter([$fSql, $status ? 'install_status = ' . $pdo->quote($status) : '', $srcSql]);
$scopeSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
if (($_GET['export'] ?? '') === 'baseline') {
    require_once __DIR__ . '/../includes/privacy.php';
    pii_log($pdo, 'export', 'bdm_issued');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="bdm_issued_stock_' . ($status ? $status . '_' : '') . ($fPhase === null ? 'all' : ($fPhase === BDM_ISS_BASELINE ? 'baseline' : "phase$fPhase")) . '_' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, array_merge(['Phase'], array_column(bdm_iss_columns(), 0), ['Status', 'Imported', 'Installed recorded', 'SAPO / Sentech']));
    $s = $pdo->query('SELECT phase, distribution_number, issue_date, id_number, installer_name, stb_serial, dish_serial, box_type, source_file, stb_supplier, antenna_supplier, install_status, imported_at, installed_at, source_org
                      FROM bdm_issued' . $scopeSql . ' ORDER BY phase, issue_date, id');
    while ($r = $s->fetch(PDO::FETCH_NUM)) {
        $r[0] = bdm_iss_phase_label((int)$r[0]);
        $r[11] = BDM_ISS_STATUSES[$r[11]][0] ?? $r[11];
        fputcsv($out, $r);
    }
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    set_time_limit(0);
    session_write_close(); // a long import mustn't block the user's other pages; reopened before flash()
    $phase = bdm_iss_phase_from($_POST['phase'] ?? ''); // null when none was chosen (0 is the Baseline)
    $postStatus = (string)($_POST['install_status'] ?? '');
    $postSource = (string)($_POST['source_org'] ?? '');
    $mode = ($_POST['mode'] ?? '') === 'baseline' ? 'baseline' : 'check';
    $file = $_FILES['import_file'] ?? [];
    $readError = null;
    $fileHash = !empty($file['tmp_name']) && is_uploaded_file($file['tmp_name']) ? sha1_file($file['tmp_name']) : null;
    $prevImport = null;

    if (!isset(BDM_ISS_STATUSES[$postStatus])) {
        $error = 'Choose whether this is issued stock that is installed or not installed.';
    } elseif (!in_array($postSource, BDM_ISS_SOURCES, true)) {
        $error = 'Choose whether this stock is from SAPO or Sentech.';
    } elseif ($phase === null) {
        $error = 'Choose the phase this stock was issued for (Baseline or Phase 1–4).';
    } elseif (!bdm_iss_import_lock($pdo)) {
        $error = 'Another issued-stock import is still being processed, so this one was not started. Wait for it to finish (a large file takes a few minutes), '
            . 'then check the imported files below before importing again.';
    } elseif (empty($_POST['confirm_reimport']) && ($prevImport = bdm_iss_same_file($pdo, $fileHash, $phase, $postStatus, $postSource))) {
        $error = 'This exact file was already imported for ' . bdm_iss_phase_label($phase) . ' (' . strtolower(BDM_ISS_STATUSES[$postStatus][0]) . ', ' . $postSource . ') on '
            . format_datetime($prevImport['imported_at']) . ' as import #' . $prevImport['id'] . ' (' . number_format($prevImport['total_rows']) . ' rows), so it was not imported again. '
            . 'Open that import from the list below, or tick "Import it again anyway" and choose the file again.';
    } elseif (($rows = bdm_progress_read_rows($file, $readError)) === null) {
        $error = $readError;
    } else {
        $pdo->beginTransaction();
        try {
            $fileName = mb_substr((string)($file['name'] ?? 'upload'), 0, 255);
            $logId = log_import_run($pdo, 'bdm_issued', $mode === 'baseline' ? 'add' : 'check', $fileName, null, null, 0, 0, 0, 0, 0, [], (int)$user['id']);
            $pdo->prepare('INSERT INTO bdm_issued_batches (import_log_id, file_name, file_hash, phase, mode, install_status, source_org, imported_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$logId, $fileName, $fileHash, $phase, $mode, $postStatus, $postSource, (int)$user['id']]);
            $batchId = (int)$pdo->lastInsertId();
            // Progress for the bar on the page: rows read of (roughly) how many, then each later stage.
            $progress = import_progress_token();
            $estimate = $progress ? import_row_estimate($file) : null;
            import_progress($progress, 'Reading and checking rows', 0, $estimate, true);

            $map = null;
            $rowNo = $count = 0;
            $buffer = [];
            $cols = null;
            $flush = function () use (&$buffer, &$cols, $pdo) {
                if (!$buffer) {
                    return;
                }
                $one = '(' . implode(',', array_fill(0, count($cols), '?')) . ')';
                $pdo->prepare('INSERT INTO bdm_issued_rows (`' . implode('`,`', $cols) . '`) VALUES ' . implode(',', array_fill(0, count($buffer), $one)))
                    ->execute(array_merge(...$buffer));
                $buffer = [];
            };
            foreach ($rows as $r) {
                $rowNo++;
                if ($map === null) {
                    [$map, $missing, $orderProblem] = bdm_iss_map_header($r);
                    if ($missing) {
                        $found = implode(', ', array_filter(array_map(fn($h) => trim((string)$h), $r), fn($h) => $h !== ''));
                        throw new RuntimeException('The file is missing ' . (count($missing) === 1 ? 'a mandatory column' : count($missing) . ' mandatory columns')
                            . ': ' . implode(', ', $missing) . '. Columns found in the first row: ' . ($found !== '' ? $found : 'none') . '. Nothing was imported.');
                    }
                    if ($orderProblem) {
                        throw new RuntimeException($orderProblem);
                    }
                    continue;
                }
                if (count(array_filter($r, fn($v) => trim((string)$v) !== '')) === 0) {
                    continue;
                }
                $rec = bdm_iss_row($r, $map) + ['batch_id' => $batchId, 'source_row' => $rowNo];
                $cols = $cols ?? array_keys($rec);
                $buffer[] = array_values($rec);
                $count++;
                if (count($buffer) >= 500) {
                    $flush();
                    import_progress($progress, 'Reading and checking rows', $count, $estimate);
                }
            }
            $flush();
            if ($map === null) {
                throw new RuntimeException('The file is empty.');
            }
            if (!$count) {
                throw new RuntimeException('The file has its column headings but no data rows. Nothing was imported.');
            }
            $pdo->exec("UPDATE bdm_issued_batches SET total_rows = $count WHERE id = $batchId");
            import_progress($progress, 'Checking for duplicates within the file and against the baseline', $count, $count, true);
            bdm_iss_flag($pdo, $batchId);
            if ($mode === 'baseline') {
                import_progress($progress, 'Adding the clean rows to the baseline', $count, $count, true);
            }
            $added = $mode === 'baseline' ? bdm_iss_add_to_baseline($pdo, $batchId, BDM_ISS_CLEAN, 'added', (int)$user['id']) : 0;
            import_progress($progress, 'Counting the results', $count, $count, true);
            $st = bdm_iss_refresh_summary($pdo, $batchId);
            $pdo->prepare('UPDATE import_log SET total_rows = ?, created_count = ?, duplicate_count = ?, invalid_count = ? WHERE id = ?')
                ->execute([$st['total'], $added, $st['duplicates'], $st['exceptions'], $logId]);
            $pdo->commit();
            import_progress($progress, 'Done — opening the results', $count, $count, true);

            if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }

            flash('success', BDM_ISS_STATUSES[$postStatus][1] . ' from ' . $postSource . ', ' . bdm_iss_phase_label($phase) . ': ' . number_format($st['total']) . ' row(s) checked — ' . number_format($st['clean']) . ' clean, '
                . number_format($st['exceptions']) . ' with exceptions, ' . number_format($st['duplicates']) . ' flagged as duplicates.'
                . ($mode === 'baseline' ? ' ' . number_format($added) . ' clean row(s) added to the issued-stock baseline.' : ' Nothing was added to the baseline (check only).')
                . ($st['promoted'] ? ' ' . number_format($st['promoted']) . ' of them moved stock already issued as not installed to installed.' : ($st['promotable'] && $mode !== 'baseline' ? ' ' . number_format($st['promotable']) . ' row(s) match stock issued as not installed and will move it to installed.' : ''))
                . ($st['awaiting'] ? ' ' . number_format($st['awaiting']) . ' flagged row(s) are waiting for approval.' : ''));
            import_progress_clear($progress);
            redirect('/bdm/issued_batch.php?id=' . $batchId);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $e instanceof RuntimeException ? $e->getMessage() : 'The import failed and nothing was saved: ' . $e->getMessage();
        }
        import_progress_clear(import_progress_token());
    }
}

// --- Baseline summary and imported files -------------------------------------------
$statusWhere = array_filter([$status ? 'install_status = ' . $pdo->quote($status) : '', $srcSql]);
$statusSql = $statusWhere ? ' WHERE ' . implode(' AND ', $statusWhere) : '';
$phaseSrc = array_filter([$fSql, $srcSql]);
$phaseSrcSql = $phaseSrc ? ' WHERE ' . implode(' AND ', $phaseSrc) : '';
$statusFiles = $pdo->query("SELECT install_status, COUNT(*) FROM bdm_issued_batches$phaseSrcSql GROUP BY install_status")->fetchAll(PDO::FETCH_KEY_PAIR);
// The figures below each read the whole baseline, so they are cached until it changes (bdm_iss_cached).
['byPhase' => $byPhase, 'statusCounts' => $statusCounts, 'sourceCounts' => $sourceCounts, 'breakdowns' => $breakdowns, 'baseDups' => $baseDups]
    = bdm_iss_cached($pdo, "$status|$src|" . ($fPhase ?? 'all'), function () use ($pdo, $statusSql, $phaseSrcSql, $fSql, $fPhase, $status, $scopeSql) {
    $byPhase = $pdo->query("SELECT phase, COUNT(*) n, SUM(install_status = 'installed') installed, SUM(install_status = 'not_installed') not_installed,
                                   COUNT(DISTINCT installer_name) installers, COUNT(DISTINCT distribution_number) distributions,
                                   MIN(issue_date) first_on, MAX(issue_date) last_on FROM bdm_issued$statusSql GROUP BY phase")->fetchAll(PDO::FETCH_UNIQUE);
    // Counts on the two buttons (within the chosen phase and SAPO / Sentech).
    $statusCounts = $pdo->query("SELECT install_status, COUNT(*) FROM bdm_issued$phaseSrcSql GROUP BY install_status")->fetchAll(PDO::FETCH_KEY_PAIR);
    // Counts on the SAPO / Sentech filter (within the chosen phase and button).
    $srcWhere = array_filter([$fSql, $status ? 'install_status = ' . $pdo->quote($status) : '']);
    $sourceCounts = $pdo->query('SELECT COALESCE(source_org, \'\'), COUNT(*) FROM bdm_issued' . ($srcWhere ? ' WHERE ' . implode(' AND ', $srcWhere) : '') . ' GROUP BY source_org')->fetchAll(PDO::FETCH_KEY_PAIR);
    $breakdowns = [
        'SAPO / Sentech' => $pdo->query("SELECT COALESCE(source_org, 'Not recorded') label, COUNT(*) n FROM bdm_issued$scopeSql GROUP BY label ORDER BY n DESC")->fetchAll(),
        'Box type' => $pdo->query("SELECT COALESCE(box_type, 'Not stated') label, COUNT(*) n FROM bdm_issued$scopeSql GROUP BY label ORDER BY n DESC LIMIT 10")->fetchAll(),
        'STB supplier' => $pdo->query("SELECT COALESCE(stb_supplier, 'Not stated') label, COUNT(*) n FROM bdm_issued$scopeSql GROUP BY label ORDER BY n DESC LIMIT 10")->fetchAll(),
        'Antenna supplier' => $pdo->query("SELECT COALESCE(antenna_supplier, 'Not stated') label, COUNT(*) n FROM bdm_issued$scopeSql GROUP BY label ORDER BY n DESC LIMIT 10")->fetchAll(),
    ];
    $baseDups = [];
    foreach (BDM_ISS_CHECKS as $c => [, $label]) {
        // Two steps: the duplicate keys come from the index alone (fast), then only those few are checked for the
        // chosen phase. In one query MariaDB pushes the phase test into the grouping and reads every row.
        $keys = $pdo->query("SELECT {$c}_key FROM bdm_issued WHERE {$c}_key IS NOT NULL GROUP BY {$c}_key HAVING COUNT(*) > 1")->fetchAll(PDO::FETCH_COLUMN);
        if ($fPhase !== null && $keys) {
            $inPhase = 0;
            foreach (array_chunk($keys, 1000) as $chunk) {
                $inPhase += (int)$pdo->query("SELECT COUNT(DISTINCT {$c}_key) FROM bdm_issued WHERE phase = $fPhase AND {$c}_key IN ("
                    . implode(',', array_map([$pdo, 'quote'], $chunk)) . ')')->fetchColumn();
            }
            $baseDups[$label] = $inPhase;
        } else {
            $baseDups[$label] = count($keys);
        }
    }
    return compact('byPhase', 'statusCounts', 'sourceCounts', 'breakdowns', 'baseDups');
});
// Each file's totals come from its stored summary (kept current on import and on every decision).
$batches = $pdo->query("SELECT b.*, u.full_name FROM bdm_issued_batches b LEFT JOIN users u ON u.id = b.imported_by
                  WHERE " . ($fPhase !== null ? "b.phase = $fPhase" : '1 = 1') . ($status ? ' AND b.install_status = ' . $pdo->quote($status) : '')
                  . ($src ? ' AND b.source_org = ' . $pdo->quote($src) : '') . ' ORDER BY b.imported_at DESC, b.id DESC LIMIT 100')->fetchAll();
foreach ($batches as &$b) {
    $sum = bdm_iss_summary($pdo, $b);
    $b += ['clean' => $sum['clean'], 'exceptions' => $sum['exceptions'], 'duplicates' => $sum['duplicates'],
           'in_baseline' => $sum['added'] + $sum['approved'], 'awaiting' => $sum['awaiting']];
}
unset($b);
$selPhase = isset($_POST['phase']) ? bdm_iss_phase_from($_POST['phase']) : $fPhase;
$selMode = (string)($_POST['mode'] ?? 'check');
$selSource = (string)($_POST['source_org'] ?? $src);

$pageTitle = 'BDM Issued Stock';
include __DIR__ . '/../includes/header.php';
?>
<style>
.pr-tabs { display: flex; flex-wrap: wrap; gap: 6px; margin: 0 0 18px; }
.pr-tab { padding: 7px 14px; border: 1px solid var(--border); border-radius: 999px; background: #fff; color: var(--text); text-decoration: none; font-size: 13.5px; }
.pr-tab:hover { border-color: var(--orange); }
.pr-tab.is-active { background: var(--brand); border-color: var(--brand); color: #fff; }
.pr-tab small { opacity: .75; margin-left: 4px; }
.appr-cols { display: flex; flex-wrap: wrap; gap: 6px; margin: 6px 0 14px; padding: 0; list-style: none; }
.appr-cols li { font-size: 12.5px; padding: 3px 9px; border: 1px solid var(--border); border-radius: 999px; background: var(--gray-bg); font-family: Consolas, monospace; }
.appr-modes { display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 10px; }
.appr-mode { display: flex; gap: 10px; align-items: flex-start; border: 1px solid var(--border); border-radius: 6px; padding: 10px 12px; cursor: pointer; background: #fff; }
.appr-mode:has(input:checked) { border-color: var(--brand); box-shadow: 0 0 0 1px var(--brand); }
.appr-mode input { width: auto; margin-top: 3px; }
.appr-mode strong { display: block; margin-bottom: 2px; }
.phase-pick { display: flex; flex-wrap: wrap; gap: 8px; }
.phase-pick label { display: flex; gap: 6px; align-items: center; margin: 0; padding: 8px 14px; border: 1px solid var(--border); border-radius: 6px; cursor: pointer; font-weight: 600; background: #fff; }
.phase-pick label:has(input:checked) { border-color: var(--brand); box-shadow: 0 0 0 1px var(--brand); }
.phase-pick input { width: auto; margin: 0; }
.iss-order { counter-reset: none; }
.iss-order li { display: inline-flex; gap: 6px; align-items: center; }
.iss-ord { display: inline-grid; place-items: center; min-width: 18px; height: 18px; border-radius: 999px; background: var(--brand); color: #fff; font-size: 11px; font-family: inherit; }
.iss-choose { display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 14px; margin-bottom: 16px; }
.iss-btn { display: flex; flex-direction: column; gap: 4px; padding: 16px 18px; border: 1px solid var(--border); border-top: 4px solid var(--orange); border-radius: 8px; background: #fff; color: var(--text); text-decoration: none; }
.iss-btn:hover { box-shadow: 0 2px 8px rgba(0,0,0,.08); }
.iss-btn.is-active { border-color: var(--brand); border-top-color: var(--brand); box-shadow: 0 0 0 2px var(--brand); }
.iss-btn-title { font-weight: 700; font-size: 16px; color: var(--brand); }
.iss-btn-n { font-size: 28px; font-weight: 700; font-variant-numeric: tabular-nums; }
.iss-btn-cta { margin-top: 6px; font-weight: 600; color: var(--orange-dark); font-size: 13px; }
.num { text-align: right; font-variant-numeric: tabular-nums; }
</style>

<div class="page-header">
    <div>
        <h1>BDM Issued Stock</h1>
        <p class="subtitle">Import issued set-top boxes and dishes per phase, flag duplicates and exceptions, and approve rows into the issued-stock baseline</p>
    </div>
    <div class="actions-row" style="margin:0;">
        <a class="btn btn-secondary" href="?template=1">Download template</a>
        <a class="btn btn-secondary" href="<?= e($link(['export' => 'baseline'])) ?>">Export <?= $status ? e(strtolower(BDM_ISS_STATUSES[$status][0])) . ' ' : '' ?>baseline<?= $fLabel !== '' ? ' (' . e($fPhase === BDM_ISS_BASELINE ? 'Baseline phase' : $fLabel) . ')' : '' ?> (CSV)</a>
    </div>
</div>

<?php if ($error): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>

<div class="iss-choose" role="navigation" aria-label="Issued stock">
    <?php foreach (BDM_ISS_STATUSES as $key => [$short, $long]): ?>
        <a class="iss-btn<?= $status === $key ? ' is-active' : '' ?>" href="<?= e($link(['status' => $key])) ?>">
            <span class="iss-btn-title"><?= $key === 'installed' ? '&#10003;' : '&#9203;' ?> <?= e($long) ?></span>
            <span class="iss-btn-n"><?= number_format($statusCounts[$key] ?? 0) ?></span>
            <span class="hint">item(s) in the baseline<?= $fLabel !== '' ? ' for ' . e($fLabel) : '' ?> · <?= number_format($statusFiles[$key] ?? 0) ?> file(s) imported</span>
            <span class="iss-btn-cta"><?= $status === $key ? 'Showing — import below' : 'Open and import' ?> &rarr;</span>
        </a>
    <?php endforeach; ?>
</div>
<?php if ($status): ?><p style="margin:-6px 0 14px;"><a href="<?= e($link(['status' => null])) ?>">&larr; Show all issued stock</a></p><?php endif; ?>

<nav class="pr-tabs" aria-label="Phase">
    <a class="pr-tab<?= $fPhase === null ? ' is-active' : '' ?>" href="<?= e($link(['phase' => null])) ?>">All phases<small><?= number_format(array_sum(array_column($byPhase, 'n'))) ?></small></a>
    <?php foreach (bdm_iss_phases() as $n => $label): ?>
        <a class="pr-tab<?= $fPhase === $n ? ' is-active' : '' ?>" href="<?= e($link(['phase' => bdm_iss_phase_param($n)])) ?>"><?= e($label) ?><small><?= number_format($byPhase[$n]['n'] ?? 0) ?></small></a>
    <?php endforeach; ?>
</nav>
<nav class="pr-tabs" aria-label="SAPO or Sentech">
    <a class="pr-tab<?= $src === '' ? ' is-active' : '' ?>" href="<?= e($link(['src' => null])) ?>">SAPO and Sentech<small><?= number_format(array_sum($sourceCounts)) ?></small></a>
    <?php foreach (BDM_ISS_SOURCES as $s): ?>
        <a class="pr-tab<?= $src === $s ? ' is-active' : '' ?>" href="<?= e($link(['src' => $s])) ?>"><?= e($s) ?><small><?= number_format($sourceCounts[$s] ?? 0) ?></small></a>
    <?php endforeach; ?>
</nav>

<?php if (!$status): ?>
<div class="card">
    <p style="margin:0;">Choose <strong>Issued stock — not installed</strong> or <strong>Issued stock — installed</strong> above to import a file of that stock.</p>
</div>
<?php else: ?>
<div class="card" id="import">
    <h2>Import <?= e(strtolower(BDM_ISS_STATUSES[$status][1])) ?></h2>
    <?php if ($status === 'installed'): ?><p class="hint" style="margin-top:0;">A box already issued as <em>not installed</em> that appears in this file is moved to <strong>installed</strong> — it isn't counted as a duplicate.</p><?php endif; ?>
    <p class="hint" style="margin-top:0;">CSV or Excel (.xlsx), up to <?= number_format(upload_limit_bytes() / 1048576) ?> MB. The first row must hold the column names. These columns are <strong>mandatory, must be filled on every row</strong>
        (a blank value is flagged as an exception) <strong>and must be in this order</strong> (other columns may sit anywhere):</p>
    <ol class="appr-cols iss-order">
        <?php foreach (array_values(bdm_iss_columns()) as $i => [$label]): ?><li><span class="iss-ord"><?= $i + 1 ?></span><?= e($label) ?></li><?php endforeach; ?>
    </ol>
    <p class="hint" style="margin-top:-6px;">Column names are matched leniently: <code>last_transaction_date</code> is accepted as <code>issue_date</code>, <code>anternna_suppier</code> and <code>antenna_supplier</code> are both accepted, as are spaces instead of underscores and any letter case.
        <a href="?template=1">Download the template</a> for a file with the columns in the right order.</p>
    <form method="post" enctype="multipart/form-data" action="<?= e($link()) ?>" data-max-bytes="<?= upload_limit_bytes() ?>" data-progress="<?= APP_BASE_URL ?>/import_progress.php" data-busy="Every row is read and checked against the file and the baseline. Large files take a few minutes.">
        <?= csrf_field() ?>
        <input type="hidden" name="install_status" value="<?= e($status) ?>">
        <div class="form-grid">
            <div class="field full">
                <label>Stock from</label>
                <div class="phase-pick" role="radiogroup" aria-label="SAPO or Sentech">
                    <?php foreach (BDM_ISS_SOURCES as $s): ?>
                        <label><input type="radio" name="source_org" value="<?= e($s) ?>" required <?= $selSource === $s ? 'checked' : '' ?>> <?= e($s) ?></label>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="field full">
                <label>Issued stock for phase</label>
                <div class="phase-pick" role="radiogroup" aria-label="Phase">
                    <?php foreach (bdm_iss_phases() as $n => $label): ?>
                        <label><input type="radio" name="phase" value="<?= e((string)bdm_iss_phase_param($n)) ?>" required <?= $selPhase === $n ? 'checked' : '' ?>> <?= e($label) ?></label>
                    <?php endforeach; ?>
                </div>
                <span class="hint">Baseline is stock issued before Phase 1 started.</span>
            </div>
            <div class="field">
                <label for="import_file">CSV or Excel (.xlsx) file</label>
                <input type="file" id="import_file" name="import_file" accept=".csv,.txt,.xlsx" required>
            </div>
            <div class="field full">
                <label>What should the import do?</label>
                <div class="appr-modes">
                    <label class="appr-mode">
                        <input type="radio" name="mode" value="check" <?= $selMode !== 'baseline' ? 'checked' : '' ?>>
                        <span><strong>Flag duplicates and exceptions only</strong>
                            <span class="hint">Checks the file against itself and the issued-stock baseline. Nothing is added to the baseline; you can add the clean rows later.</span></span>
                    </label>
                    <label class="appr-mode">
                        <input type="radio" name="mode" value="baseline" <?= $selMode === 'baseline' ? 'checked' : '' ?>>
                        <span><strong>Update the baseline and flag duplicates and exceptions</strong>
                            <span class="hint">Clean rows are added to the issued-stock baseline now. Rows with a duplicate or an exception wait for approval.</span></span>
                    </label>
                </div>
            </div>
            <?php if (!empty($prevImport)): ?>
            <div class="field full">
                <label style="display:flex; gap:6px; align-items:center; font-weight:600;">
                    <input type="checkbox" name="confirm_reimport" value="1" style="width:auto;">
                    Import it again anyway (the same file was already imported as <a href="<?= APP_BASE_URL ?>/bdm/issued_batch.php?id=<?= (int)$prevImport['id'] ?>">import #<?= (int)$prevImport['id'] ?></a>)
                </label>
            </div>
            <?php endif; ?>
        </div>
        <button type="submit" class="btn">Import <?= e(strtolower(BDM_ISS_STATUSES[$status][0])) ?> stock and check</button>
    </form>
    <p class="hint" style="margin-bottom:0;"><strong>Duplicates</strong> are rows sharing an STB serial number, an antenna/dish serial number or an ID number with another row of the file, or with stock already
        issued in any phase (serials are compared without spaces, dashes or letter case). <strong>Exceptions</strong> are blank mandatory fields, an issue date that can't be read or is in the future,
        an ID number that isn't 13 digits or fails the checksum, and serials that can't be used.</p>
</div>
<?php endif; ?>

<div class="card">
    <h2>Issued-stock baseline<?= $status ? ' — ' . e(strtolower(BDM_ISS_STATUSES[$status][0])) : '' ?><?= $src ? ' — ' . e($src) : '' ?><?= $fLabel !== '' ? ' — ' . e($fLabel) : '' ?></h2>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Phase</th><th class="num">Items issued</th><th class="num">Installed</th><th class="num">Not installed</th><th class="num">Distributions</th><th class="num">Installers</th><th>Issued between</th></tr></thead>
        <tbody>
        <?php foreach (bdm_iss_phases() as $n => $label): $p = $byPhase[$n] ?? null; ?>
            <tr<?= $fPhase === $n ? ' style="background:var(--gray-bg);"' : '' ?>>
                <td><a href="<?= e($link(['phase' => bdm_iss_phase_param($n)])) ?>"><?= e($label) ?></a></td>
                <td class="num"><?= number_format($p['n'] ?? 0) ?></td>
                <td class="num"><?= number_format($p['installed'] ?? 0) ?></td>
                <td class="num"><?= number_format($p['not_installed'] ?? 0) ?></td>
                <td class="num"><?= number_format($p['distributions'] ?? 0) ?></td>
                <td class="num"><?= number_format($p['installers'] ?? 0) ?></td>
                <td><?= $p && $p['first_on'] ? e(format_date($p['first_on']) . ' – ' . format_date($p['last_on'])) : '<span class="hint">Nothing yet</span>' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap:16px; margin-top:16px;">
        <?php foreach ($breakdowns as $title => $rows): ?>
        <div class="table-wrap">
        <table>
            <thead><tr><th><?= e($title) ?></th><th class="num">Items</th></tr></thead>
            <tbody>
            <?php if (!$rows): ?><tr><td colspan="2" class="hint">Nothing issued yet.</td></tr><?php endif; ?>
            <?php foreach ($rows as $b): ?><tr><td><?= e($b['label']) ?></td><td class="num"><?= number_format($b['n']) ?></td></tr><?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endforeach; ?>
    </div>
    <p style="margin-bottom:0;">
        <?php if (array_sum($baseDups)): ?>
            <span class="badge badge-overdue">&#9888; Duplicates in the baseline</span>
            <?= e(implode(', ', array_map(fn($l, $n) => "$l: $n", array_keys(array_filter($baseDups)), array_filter($baseDups)))) ?> (rows approved despite being duplicates).
        <?php else: ?>
            <span class="badge badge-closed">&#10003; No duplicates</span> Every STB serial, dish serial and ID number in the baseline is unique.
        <?php endif; ?>
    </p>
</div>

<div class="card">
    <h2>Imported files<?= $status ? ' — ' . e(strtolower(BDM_ISS_STATUSES[$status][0])) : '' ?><?= $src ? ' — ' . e($src) : '' ?><?= $fLabel !== '' ? ' — ' . e($fLabel) : '' ?></h2>
    <?php if (!$batches): ?>
        <p class="hint">No files imported<?= $fLabel !== '' ? ' for ' . e($fLabel) : '' ?> yet.</p>
    <?php else: ?>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Imported</th><th>File</th><th>Stock</th><th>From</th><th>Phase</th><th>Import</th><th class="num">Rows</th><th class="num">Clean</th>
            <th class="num">Exceptions</th><th class="num">Duplicates</th><th class="num">In baseline</th><th>Awaiting approval</th><th>By</th></tr></thead>
        <tbody>
        <?php foreach ($batches as $b): $url = APP_BASE_URL . '/bdm/issued_batch.php?id=' . (int)$b['id']; ?>
            <tr>
                <td><?= e(format_datetime($b['imported_at'])) ?></td>
                <td><a href="<?= $url ?>"><?= e($b['file_name']) ?></a></td>
                <td><?= $b['install_status'] === 'installed' ? '<span class="badge badge-closed">&#10003; Installed</span>' : '<span class="badge badge-progress">&#9203; Not installed</span>' ?></td>
                <td><?= e($b['source_org'] ?? '—') ?></td>
                <td><?= e(bdm_iss_phase_label((int)$b['phase'])) ?></td>
                <td><?= $b['mode'] === 'baseline' ? 'Updated baseline' : 'Check only' ?></td>
                <td class="num"><?= number_format($b['total_rows']) ?></td>
                <td class="num"><?= number_format($b['clean']) ?></td>
                <td class="num"><?= $b['exceptions'] ? '<span class="badge badge-overdue">&#9888; ' . number_format($b['exceptions']) . '</span>' : '0' ?></td>
                <td class="num"><?= $b['duplicates'] ? '<span class="badge badge-overdue">&#9888; ' . number_format($b['duplicates']) . '</span>' : '0' ?></td>
                <td class="num"><?= number_format($b['in_baseline']) ?></td>
                <td><?= $b['awaiting'] ? '<a class="badge badge-progress" href="' . $url . '&amp;show=awaiting">' . number_format($b['awaiting']) . ' to review</a>' : '<span class="badge badge-closed">&#10003; None</span>' ?></td>
                <td><?= e($b['full_name'] ?? '') ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
