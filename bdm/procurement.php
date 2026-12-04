<?php
/**
 * BDM > Procurement — imports a file of procured set-top boxes (CSV or Excel)
 * for Phase 1, 2, 3 or 4, flags exceptions and duplicate STB serials, and
 * either only reports them ("check only") or also adds the clean rows to the
 * procurement baseline. Flagged rows are approved or rejected on
 * bdm/procurement_batch.php. See includes/bdm_procurement.php.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/bdm_procurement.php';
require_role(['admin', 'manager']);

$user = current_user();

if (isset($_GET['template'])) {
    // One template per "procured by": USAASA files carry STB, LNB and dish serials; SAPO / Sentech files the STB serial and its source.
    $tSource = in_array($_GET['src'] ?? '', BDM_PROC_SOURCES, true) ? $_GET['src'] : 'SAPO';
    $example = ['stb_serial' => 'STB123456789', 'lnb_serial' => 'LNB0098765', 'dish_serial' => 'DSH987654', 'source_file' => 'delivery_note_0042.xlsx',
                'source_path' => '\\\\fileserver\\BDM\\Procurement\\Phase 2\\', 'supplier' => 'Example Supplier (Pty) Ltd'];
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="bdm_procurement_template_' . strtolower($tSource) . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, array_column(bdm_proc_columns($tSource), 0), ',', '"', '');
    fputcsv($out, array_map(fn($f) => $example[$f], array_keys(bdm_proc_columns($tSource))), ',', '"', '');
    exit;
}

// --- Baseline export -------------------------------------------------------------
$fPhase = isset(BDM_PHASES[(int)($_GET['phase'] ?? 0)]) ? (int)$_GET['phase'] : 0;
// Who procured it: USAASA, SAPO or Sentech ('' = all).
$src = in_array($_GET['src'] ?? '', BDM_PROC_SOURCES, true) ? $_GET['src'] : '';
$link = fn(array $extra = []) => '?' . http_build_query(array_filter(array_merge(['src' => $src ?: null, 'phase' => $fPhase ?: null], $extra), fn($v) => $v !== null && $v !== '' && $v !== 0));
$srcSql = $src ? 'source_org = ' . $pdo->quote($src) : '';
$scopeWhere = array_filter([$fPhase ? "phase = $fPhase" : '', $srcSql]);
$scopeSql = $scopeWhere ? ' WHERE ' . implode(' AND ', $scopeWhere) : '';
if (($_GET['export'] ?? '') === 'baseline') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="bdm_procurement_baseline_' . ($src ? strtolower($src) . '_' : '') . ($fPhase ? "phase$fPhase" : 'all') . '_' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Phase', 'Procured by', 'stb_serial_number', 'lnb_serial_number', 'antenna_dish_serial_number', 'source_file', 'source_path', 'supplier', 'Imported']);
    $s = $pdo->query('SELECT phase, source_org, stb_serial, lnb_serial, dish_serial, source_file, source_path, supplier, imported_at FROM bdm_procurement' . $scopeSql . ' ORDER BY phase, id');
    while ($r = $s->fetch(PDO::FETCH_NUM)) {
        $r[0] = 'Phase ' . $r[0];
        fputcsv($out, $r);
    }
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    // Large-file safeguards and the progress bar (includes/import_progress.php).
    $beginError = import_begin($pdo, 'bdm_procurement', $_FILES['import_file'] ?? null);
    $phase = (int)($_POST['phase'] ?? 0);
    $postSource = (string)($_POST['source_org'] ?? '');
    $mode = ($_POST['mode'] ?? '') === 'baseline' ? 'baseline' : 'check';
    $file = $_FILES['import_file'] ?? [];
    $readError = null;
    $estimate = $beginError ? null : import_row_estimate($file);

    if ($beginError) {
        $error = $beginError;
    } elseif (!in_array($postSource, BDM_PROC_SOURCES, true)) {
        $error = 'Choose who procured this stock: USAASA, SAPO or Sentech.';
    } elseif (!isset(BDM_PHASES[$phase])) {
        $error = 'Choose the phase these set-top boxes were procured for.';
    } elseif (($rows = bdm_progress_read_rows($file, $readError)) === null) {
        $error = $readError;
    } else {
        $pdo->beginTransaction();
        try {
            $fileName = mb_substr((string)($file['name'] ?? 'upload'), 0, 255);
            $logId = log_import_run($pdo, 'bdm_procurement', $mode === 'baseline' ? 'add' : 'check', $fileName, null, null, 0, 0, 0, 0, 0, [], (int)$user['id']);
            $pdo->prepare('INSERT INTO bdm_procurement_batches (import_log_id, file_name, phase, mode, source_org, imported_by) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$logId, $fileName, $phase, $mode, $postSource, (int)$user['id']]);
            $batchId = (int)$pdo->lastInsertId();

            $map = null;
            $rowNo = $count = 0;
            $buffer = [];
            $cols = null;
            $flush = function () use (&$buffer, &$cols, $pdo) {
                if (!$buffer) {
                    return;
                }
                $one = '(' . implode(',', array_fill(0, count($cols), '?')) . ')';
                $pdo->prepare('INSERT INTO bdm_procurement_rows (`' . implode('`,`', $cols) . '`) VALUES ' . implode(',', array_fill(0, count($buffer), $one)))
                    ->execute(array_merge(...$buffer));
                $buffer = [];
            };
            foreach ($rows as $r) {
                $rowNo++;
                if ($map === null) {
                    [$map, $missing] = bdm_proc_map_header($r, $postSource);
                    if ($missing) {
                        $found = implode(', ', array_filter(array_map(fn($h) => trim((string)$h), $r), fn($h) => $h !== ''));
                        throw new RuntimeException('The file is missing ' . (count($missing) === 1 ? 'a mandatory column' : count($missing) . ' mandatory columns')
                            . ': ' . implode(', ', $missing) . '. Columns found in the first row: ' . ($found !== '' ? $found : 'none') . '. Nothing was imported.');
                    }
                    continue;
                }
                if (count(array_filter($r, fn($v) => trim((string)$v) !== '')) === 0) {
                    continue;
                }
                $rec = bdm_proc_row($r, $map, $postSource) + ['batch_id' => $batchId, 'source_row' => $rowNo];
                $cols = $cols ?? array_keys($rec);
                $buffer[] = array_values($rec);
                $count++;
                if (count($buffer) >= 1000) {
                    $flush();
                    import_tick($count, $estimate, 'Reading and checking rows');
                }
            }
            $flush();
            if ($map === null) {
                throw new RuntimeException('The file is empty.');
            }
            if (!$count) {
                throw new RuntimeException('The file has its column headings but no data rows. Nothing was imported.');
            }
            $pdo->exec("UPDATE bdm_procurement_batches SET total_rows = $count WHERE id = $batchId");
            import_progress(import_progress_token(), 'Checking for duplicates within the file and against the baseline', $count, $count, true);
            bdm_proc_flag($pdo, $batchId);
            $added = $mode === 'baseline' ? bdm_proc_add_to_baseline($pdo, $batchId, BDM_PROC_CLEAN, 'added', (int)$user['id']) : 0;
            $st = bdm_proc_stats($pdo, $batchId);
            $pdo->prepare('UPDATE import_log SET total_rows = ?, created_count = ?, duplicate_count = ?, invalid_count = ? WHERE id = ?')
                ->execute([$st['total'], $added, $st['duplicates'], $st['exceptions'], $logId]);
            $pdo->commit();

            if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }

            flash('success', 'Procured by ' . $postSource . ', ' . BDM_PHASES[$phase] . ': ' . number_format($st['total']) . ' row(s) checked — ' . number_format($st['clean']) . ' clean, '
                . number_format($st['exceptions']) . ' with exceptions, ' . number_format($st['duplicates']) . ' flagged as duplicates.'
                . ($mode === 'baseline' ? ' ' . number_format($added) . ' clean row(s) added to the procurement baseline.' : ' Nothing was added to the baseline (check only).')
                . ($st['awaiting'] ? ' ' . number_format($st['awaiting']) . ' flagged row(s) are waiting for approval.' : ''));
            redirect('/bdm/procurement_batch.php?id=' . $batchId);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $e instanceof RuntimeException ? $e->getMessage() : 'The import failed and nothing was saved: ' . $e->getMessage();
        }
    }
}

// --- Baseline summary and imported files -------------------------------------------
$byPhase = $pdo->query('SELECT phase, COUNT(*) n, COUNT(DISTINCT supplier) suppliers, MAX(imported_at) last_import FROM bdm_procurement'
    . ($srcSql ? " WHERE $srcSql" : '') . ' GROUP BY phase')->fetchAll(PDO::FETCH_UNIQUE);
$suppliers = $pdo->query('SELECT COALESCE(supplier, \'Not stated\') label, COUNT(*) n FROM bdm_procurement' . $scopeSql . ' GROUP BY label ORDER BY n DESC LIMIT 12')->fetchAll();
// Counts on the USAASA / SAPO / Sentech filter (within the chosen phase), and the split shown in the baseline summary.
$sourceCounts = $pdo->query('SELECT COALESCE(source_org, \'\'), COUNT(*) FROM bdm_procurement' . ($fPhase ? " WHERE phase = $fPhase" : '') . ' GROUP BY source_org')->fetchAll(PDO::FETCH_KEY_PAIR);
// Serials that appear more than once in the baseline (rows approved despite being duplicates), per kind of serial.
$baseDups = [];
foreach (BDM_PROC_CHECKS as $c => [, $label]) {
    $n = (int)$pdo->query("SELECT COUNT(*) FROM (SELECT {$c}_key FROM bdm_procurement WHERE {$c}_key IS NOT NULL GROUP BY {$c}_key HAVING COUNT(*) > 1"
        . ($fPhase ? " AND SUM(phase = $fPhase) > 0" : '') . ') d')->fetchColumn();
    if ($n) {
        $baseDups[$label] = $n;
    }
}
$s = $pdo->query("SELECT b.*, u.full_name,
                         (SELECT COUNT(*) FROM bdm_procurement_rows r WHERE r.batch_id = b.id AND " . BDM_PROC_CLEAN . ") clean,
                         (SELECT COUNT(*) FROM bdm_procurement_rows r WHERE r.batch_id = b.id AND r.exception_count > 0) exceptions,
                         (SELECT COUNT(*) FROM bdm_procurement_rows r WHERE r.batch_id = b.id AND (r.dup_file > 0 OR r.dup_base > 0)) duplicates,
                         (SELECT COUNT(*) FROM bdm_procurement_rows r WHERE r.batch_id = b.id AND r.decision IN ('added', 'approved')) in_baseline,
                         (SELECT COUNT(*) FROM bdm_procurement_rows r WHERE r.batch_id = b.id AND r.decision = 'pending' AND NOT " . BDM_PROC_CLEAN . ") awaiting
                  FROM bdm_procurement_batches b LEFT JOIN users u ON u.id = b.imported_by
                  WHERE " . ($fPhase ? "b.phase = $fPhase" : '1 = 1') . ($src ? ' AND b.source_org = ' . $pdo->quote($src) : '') . ' ORDER BY b.imported_at DESC, b.id DESC LIMIT 100');
$batches = $s->fetchAll();
$selPhase = (int)($_POST['phase'] ?? $fPhase);
$selSource = (string)($_POST['source_org'] ?? $src);
$selMode = (string)($_POST['mode'] ?? 'check');

$pageTitle = 'BDM Procurement';
include __DIR__ . '/../includes/header.php';
?>
<style>
.pr-tabs { display: flex; flex-wrap: wrap; gap: 6px; margin: 0 0 18px; }
.pr-tab { padding: 7px 14px; border: 1px solid var(--border); border-radius: 999px; background: #fff; color: var(--text); text-decoration: none; font-size: 13.5px; }
.pr-tab:hover { border-color: var(--orange); }
.pr-tab.is-active { background: var(--brand); border-color: var(--brand); color: #fff; }
.pr-tab small { opacity: .75; margin-left: 4px; }
.appr-cols { display: flex; flex-wrap: wrap; gap: 6px; margin: 6px 0 14px; padding: 0; list-style: none; }
.proc-cols { margin-bottom: 8px; }
.proc-cols .appr-cols { margin: 4px 0 2px; }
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
.num { text-align: right; font-variant-numeric: tabular-nums; }
</style>

<div class="page-header">
    <div>
        <h1>BDM Procurement</h1>
        <p class="subtitle">Import procured set-top boxes per phase, flag duplicate STB serials and exceptions, and approve rows into the procurement baseline</p>
    </div>
    <div class="actions-row" style="margin:0;">
        <a class="btn btn-secondary" href="?template=1&amp;src=<?= e($src ?: 'USAASA') ?>">Download <?= e($src ?: 'USAASA') ?> template</a>
        <a class="btn btn-secondary" href="<?= e($link(['export' => 'baseline'])) ?>">Export <?= $src ? e($src) . ' ' : '' ?>baseline<?= $fPhase ? ' (' . e(BDM_PHASES[$fPhase]) . ')' : '' ?> (CSV)</a>
    </div>
</div>

<?php if ($error): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>

<nav class="pr-tabs" aria-label="Phase">
    <a class="pr-tab<?= $fPhase === 0 ? ' is-active' : '' ?>" href="<?= e($link(['phase' => null])) ?>">All phases<small><?= number_format(array_sum(array_column($byPhase, 'n'))) ?></small></a>
    <?php foreach (BDM_PHASES as $n => $label): ?>
        <a class="pr-tab<?= $fPhase === $n ? ' is-active' : '' ?>" href="<?= e($link(['phase' => $n])) ?>"><?= e($label) ?><small><?= number_format($byPhase[$n]['n'] ?? 0) ?></small></a>
    <?php endforeach; ?>
</nav>
<nav class="pr-tabs" aria-label="Procured by">
    <a class="pr-tab<?= $src === '' ? ' is-active' : '' ?>" href="<?= e($link(['src' => null])) ?>">USAASA, SAPO and Sentech<small><?= number_format(array_sum($sourceCounts)) ?></small></a>
    <?php foreach (BDM_PROC_SOURCES as $s): ?>
        <a class="pr-tab<?= $src === $s ? ' is-active' : '' ?>" href="<?= e($link(['src' => $s])) ?>"><?= e($s) ?><small><?= number_format($sourceCounts[$s] ?? 0) ?></small></a>
    <?php endforeach; ?>
</nav>

<div class="card">
    <h2>Import a procurement file</h2>
    <p class="hint" style="margin-top:0;">CSV or Excel (.xlsx), up to <?= number_format(upload_limit_bytes() / 1048576) ?> MB. The first row must hold the column names. The <strong>mandatory columns depend on who procured the stock</strong>,
        and must be filled on every row (a blank value is flagged as an exception):</p>
    <?php foreach (['USAASA' => ['USAASA'], 'SAPO or Sentech' => ['SAPO', 'Sentech']] as $groupLabel => $members): ?>
        <div class="proc-cols" data-sources="<?= e(implode(' ', $members)) ?>">
            <strong><?= e($groupLabel) ?>:</strong>
            <ul class="appr-cols">
                <?php foreach (bdm_proc_columns($members[0]) as [$label]): ?><li><?= e($label) ?></li><?php endforeach; ?>
            </ul>
            <a class="hint" href="?template=1&amp;src=<?= e($members[0]) ?>">Download the <?= e($groupLabel) ?> template</a>
        </div>
    <?php endforeach; ?>
    <p class="hint">Other columns (<?= e(implode(', ', array_column(bdm_proc_all_columns(), 0))) ?>) are read too when the file has them.</p>
    <form method="post" enctype="multipart/form-data" action="<?= e($link()) ?>"<?= import_form_attrs() ?>>
        <?= csrf_field() ?>
        <?= import_form_extras('bdm_procurement') ?>
        <div class="form-grid">
            <div class="field full">
                <label>Procured by</label>
                <div class="phase-pick" role="radiogroup" aria-label="Procured by">
                    <?php foreach (BDM_PROC_SOURCES as $s): ?>
                        <label><input type="radio" name="source_org" value="<?= e($s) ?>" required <?= $selSource === $s ? 'checked' : '' ?>> <?= e($s) ?></label>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="field full">
                <label>Phase</label>
                <div class="phase-pick" role="radiogroup" aria-label="Phase">
                    <?php foreach (BDM_PHASES as $n => $label): ?>
                        <label><input type="radio" name="phase" value="<?= $n ?>" required <?= $selPhase === $n ? 'checked' : '' ?>> <?= e($label) ?></label>
                    <?php endforeach; ?>
                </div>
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
                            <span class="hint">Checks the file against itself and the procurement baseline. Nothing is added to the baseline; you can add the clean rows later.</span></span>
                    </label>
                    <label class="appr-mode">
                        <input type="radio" name="mode" value="baseline" <?= $selMode === 'baseline' ? 'checked' : '' ?>>
                        <span><strong>Update the baseline and flag duplicates and exceptions</strong>
                            <span class="hint">Clean rows are added to the procurement baseline now. Rows with a duplicate or an exception wait for approval.</span></span>
                    </label>
                </div>
            </div>
        </div>
        <button type="submit" class="btn">Import and check</button>
    </form>
    <p class="hint" style="margin-bottom:0;"><strong>Duplicates</strong> are rows whose STB, LNB or antenna/dish serial number appears on another row of the file, or is already in the procurement baseline in any phase
        (serials are compared without spaces, dashes or letter case). <strong>Exceptions</strong> are blank mandatory fields and serials that can't be used (shorter than 4 characters, all zeros, or no letters or digits).</p>
</div>
<script>
// Show only the mandatory columns for the chosen "procured by" (both lists until one is chosen).
(function () {
    var radios = document.querySelectorAll('input[name=source_org]'), lists = document.querySelectorAll('.proc-cols');
    function show() {
        var chosen = document.querySelector('input[name=source_org]:checked');
        lists.forEach(function (l) { l.hidden = chosen ? l.getAttribute('data-sources').split(' ').indexOf(chosen.value) < 0 : false; });
    }
    radios.forEach(function (r) { r.addEventListener('change', show); });
    show();
})();
</script>

<div class="card">
    <h2>Procurement baseline<?= $src ? ' — ' . e($src) : '' ?><?= $fPhase ? ' — ' . e(BDM_PHASES[$fPhase]) : '' ?></h2>
    <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap:16px;">
        <div class="table-wrap">
        <table>
            <thead><tr><th>Phase</th><th class="num">STBs procured</th><th class="num">Suppliers</th><th>Last import</th></tr></thead>
            <tbody>
            <?php foreach (BDM_PHASES as $n => $label): $p = $byPhase[$n] ?? null; ?>
                <tr<?= $fPhase === $n ? ' style="background:var(--gray-bg);"' : '' ?>>
                    <td><a href="<?= e($link(['phase' => $n])) ?>"><?= e($label) ?></a></td>
                    <td class="num"><?= number_format($p['n'] ?? 0) ?></td>
                    <td class="num"><?= number_format($p['suppliers'] ?? 0) ?></td>
                    <td><?= $p ? e(format_datetime($p['last_import'])) : '<span class="hint">Nothing yet</span>' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <div class="table-wrap">
        <table>
            <thead><tr><th>Procured by</th><th class="num">STBs</th></tr></thead>
            <tbody>
            <?php foreach (BDM_PROC_SOURCES as $s): ?>
                <tr<?= $src === $s ? ' style="background:var(--gray-bg);"' : '' ?>><td><a href="<?= e($link(['src' => $s])) ?>"><?= e($s) ?></a></td><td class="num"><?= number_format($sourceCounts[$s] ?? 0) ?></td></tr>
            <?php endforeach; ?>
            <?php if (!empty($sourceCounts[''])): ?><tr><td class="hint">Not recorded (imported before this was asked)</td><td class="num"><?= number_format($sourceCounts['']) ?></td></tr><?php endif; ?>
            </tbody>
        </table>
        </div>
        <div class="table-wrap">
        <table>
            <thead><tr><th>Supplier</th><th class="num">STBs</th></tr></thead>
            <tbody>
            <?php if (!$suppliers): ?><tr><td colspan="2" class="hint">No STBs in the baseline yet.</td></tr><?php endif; ?>
            <?php foreach ($suppliers as $sp): ?><tr><td><?= e($sp['label']) ?></td><td class="num"><?= number_format($sp['n']) ?></td></tr><?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </div>
    <p style="margin-bottom:0;"><?= $baseDups ? '<span class="badge badge-overdue">&#9888; Duplicates in the baseline</span> '
            . e(implode(', ', array_map(fn($l, $n) => number_format($n) . ' ' . strtolower($l) . '(s)', array_keys($baseDups), $baseDups))) . ' appear more than once (rows approved despite being duplicates).'
        : '<span class="badge badge-closed">&#10003; No duplicates</span> Every STB, LNB and antenna/dish serial in the baseline is unique.' ?></p>
</div>

<div class="card">
    <h2>Imported files<?= $src ? ' — ' . e($src) : '' ?><?= $fPhase ? ' — ' . e(BDM_PHASES[$fPhase]) : '' ?></h2>
    <?php if (!$batches): ?>
        <p class="hint">No files imported<?= $fPhase ? ' for ' . e(BDM_PHASES[$fPhase]) : '' ?> yet.</p>
    <?php else: ?>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Imported</th><th>File</th><th>Procured by</th><th>Phase</th><th>Import</th><th class="num">Rows</th><th class="num">Clean</th>
            <th class="num">Exceptions</th><th class="num">Duplicates</th><th class="num">In baseline</th><th>Awaiting approval</th><th>By</th></tr></thead>
        <tbody>
        <?php foreach ($batches as $b): $url = APP_BASE_URL . '/bdm/procurement_batch.php?id=' . (int)$b['id']; ?>
            <tr>
                <td><?= e(format_datetime($b['imported_at'])) ?></td>
                <td><a href="<?= $url ?>"><?= e($b['file_name']) ?></a></td>
                <td><?= e($b['source_org'] ?? '—') ?></td>
                <td><?= e(BDM_PHASES[(int)$b['phase']] ?? '') ?></td>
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
