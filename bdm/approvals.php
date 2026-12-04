<?php
/**
 * BDM > Approvals — imports a USAASA or Sentech installation file (CSV or
 * Excel) for a province, flags exceptions and duplicates, and either only
 * reports them ("check only") or also adds the clean rows to the baseline.
 * Flagged rows are approved or rejected on bdm/approval_batch.php.
 * See includes/bdm_approvals.php.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/bdm_approvals.php';
require_role(['admin', 'manager']);

$user = current_user();

if (isset($_GET['template'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="bdm_approvals_template.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, array_column(bdm_appr_columns(), 0));
    fputcsv($out, ['Phase 2', 'S. Nkosi', 'Closed', 'DTH Installation', 'Installation', '8001015009087', 'T', 'Thandi Mokoena', '0821234567',
        '12 Main Road, Ga-Mphahlele, Lebowakgomo, 0737', 'SC1234567890', 'LNB0098765', 'STB123456789', 'DSH987654',
        date('Y-m-d', strtotime('-3 days')), date('Y-m-d H:i', strtotime('-1 day'))]);
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    // Large-file safeguards and the progress bar (includes/import_progress.php).
    $beginError = import_begin($pdo, 'bdm_approvals', $_FILES['import_file'] ?? null);
    $province = trim((string)($_POST['province'] ?? ''));
    $agency = (string)($_POST['agency'] ?? '');
    $phase = (int)($_POST['phase'] ?? 0);
    $mode = ($_POST['mode'] ?? '') === 'baseline' ? 'baseline' : 'check';
    $file = $_FILES['import_file'] ?? [];
    $readError = null;
    $estimate = $beginError ? null : import_row_estimate($file);

    if ($beginError) {
        $error = $beginError;
    } elseif (!isset(BDM_PHASES[$phase])) {
        $error = 'Choose the phase this file is for: Phase 1, 2, 3 or 4.';
    } elseif (!in_array($province, sa_provinces(), true)) {
        $error = 'Choose the province this file covers.';
    } elseif (!in_array($agency, BDM_AGENCIES, true)) {
        $error = 'Choose whether this is a USAASA or a Sentech file.';
    } elseif (($rows = bdm_progress_read_rows($file, $readError)) === null) {
        $error = $readError;
    } else {
        $pdo->beginTransaction();
        try {
            $fileName = mb_substr((string)($file['name'] ?? 'upload'), 0, 255);
            $logId = log_import_run($pdo, 'bdm_approvals', $mode === 'baseline' ? 'add' : 'check', $fileName, null, null, 0, 0, 0, 0, 0, [], (int)$user['id']);
            $pdo->prepare('UPDATE import_log SET area_province = ? WHERE id = ?')->execute([$province, $logId]);
            $pdo->prepare('INSERT INTO bdm_approval_batches (import_log_id, file_name, province, agency, phase, mode, imported_by) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$logId, $fileName, $province, $agency, $phase, $mode, (int)$user['id']]);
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
                $pdo->prepare('INSERT INTO bdm_approval_rows (`' . implode('`,`', $cols) . '`) VALUES ' . implode(',', array_fill(0, count($buffer), $one)))
                    ->execute(array_merge(...$buffer));
                $buffer = [];
            };
            foreach ($rows as $r) {
                $rowNo++;
                if ($map === null) {
                    [$map, $missing] = bdm_appr_map_header($r);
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
                $rec = bdm_appr_row($r, $map, $phase) + ['batch_id' => $batchId, 'source_row' => $rowNo];
                $cols = $cols ?? array_keys($rec);
                $buffer[] = array_values($rec);
                $count++;
                if (count($buffer) >= 500) {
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
            $pdo->exec("UPDATE bdm_approval_batches SET total_rows = $count WHERE id = $batchId");
            import_progress(import_progress_token(), 'Checking for duplicates within the file and against the baseline', $count, $count, true);
            bdm_appr_flag_file($pdo, $batchId);
            bdm_appr_flag_base($pdo, $batchId);
            $added = $mode === 'baseline' ? bdm_appr_add_to_baseline($pdo, $batchId, BDM_APPR_CLEAN, 'added', (int)$user['id']) : 0;
            $st = bdm_appr_stats($pdo, $batchId);
            $pdo->prepare('UPDATE import_log SET total_rows = ?, created_count = ?, duplicate_count = ?, invalid_count = ? WHERE id = ?')
                ->execute([$st['total'], $added, $st['duplicates'], $st['exceptions'], $logId]);
            $pdo->commit();

            if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }

            flash('success', BDM_PHASES[$phase] . ', ' . $agency . ', ' . $province . ': ' . number_format($st['total']) . ' row(s) checked: ' . number_format($st['clean']) . ' clean, '
                . number_format($st['exceptions']) . ' with exceptions, ' . number_format($st['duplicates']) . ' flagged as duplicates.'
                . ($mode === 'baseline' ? ' ' . number_format($added) . ' clean row(s) added to the baseline.' : ' Nothing was added to the baseline (check only).')
                . ($st['awaiting'] ? ' ' . number_format($st['awaiting']) . ' flagged row(s) are waiting for approval.' : ''));
            redirect('/bdm/approval_batch.php?id=' . $batchId);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $e instanceof RuntimeException ? $e->getMessage() : 'The import failed and nothing was saved: ' . $e->getMessage();
        }
    }
}

// --- Imported files (filtered by the preselected province / agency) ----------
$fProvince = in_array($_GET['province'] ?? '', sa_provinces(), true) ? $_GET['province'] : '';
$fAgency = in_array($_GET['agency'] ?? '', BDM_AGENCIES, true) ? $_GET['agency'] : '';
$fPhase = isset(BDM_PHASES[(int)($_GET['phase'] ?? 0)]) ? (int)$_GET['phase'] : 0;
$where = ['1 = 1'];
$params = [];
if ($fPhase) {
    $where[] = 'b.phase = ?';
    $params[] = $fPhase;
}
if ($fProvince) {
    $where[] = 'b.province = ?';
    $params[] = $fProvince;
}
if ($fAgency) {
    $where[] = 'b.agency = ?';
    $params[] = $fAgency;
}
$s = $pdo->prepare("SELECT b.*, u.full_name,
                           (SELECT COUNT(*) FROM bdm_approval_rows r WHERE r.batch_id = b.id AND " . BDM_APPR_CLEAN . ") clean,
                           (SELECT COUNT(*) FROM bdm_approval_rows r WHERE r.batch_id = b.id AND r.exception_count > 0) exceptions,
                           (SELECT COUNT(*) FROM bdm_approval_rows r WHERE r.batch_id = b.id AND (r.dup_file | r.dup_base) > 0) duplicates,
                           (SELECT COUNT(*) FROM bdm_approval_rows r WHERE r.batch_id = b.id AND r.decision IN ('added', 'approved')) in_baseline,
                           (SELECT COUNT(*) FROM bdm_approval_rows r WHERE r.batch_id = b.id AND r.decision = 'pending' AND NOT " . BDM_APPR_CLEAN . ") awaiting
                    FROM bdm_approval_batches b LEFT JOIN users u ON u.id = b.imported_by
                    WHERE " . implode(' AND ', $where) . ' ORDER BY b.imported_at DESC, b.id DESC LIMIT 100');
$s->execute($params);
$batches = $s->fetchAll();
$selProvince = (string)($_POST['province'] ?? $fProvince);
$selAgency = (string)($_POST['agency'] ?? $fAgency);
$selPhase = (int)($_POST['phase'] ?? $fPhase);
// Files per phase, for the counts on the phase filter.
$phaseFiles = $pdo->query('SELECT COALESCE(phase, 0), COUNT(*) FROM bdm_approval_batches GROUP BY phase')->fetchAll(PDO::FETCH_KEY_PAIR);
$selMode = (string)($_POST['mode'] ?? 'check');

$pageTitle = 'BDM Approvals';
include __DIR__ . '/../includes/header.php';
?>
<style>
.appr-cols { display: flex; flex-wrap: wrap; gap: 6px; margin: 6px 0 14px; padding: 0; list-style: none; }
.appr-cols li { font-size: 12.5px; padding: 3px 9px; border: 1px solid var(--border); border-radius: 999px; background: var(--gray-bg); }
.appr-modes { display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 10px; }
.appr-mode { display: flex; gap: 10px; align-items: flex-start; border: 1px solid var(--border); border-radius: 6px; padding: 10px 12px; cursor: pointer; background: #fff; }
.appr-mode:has(input:checked) { border-color: var(--brand); box-shadow: 0 0 0 1px var(--brand); }
.appr-mode input { width: auto; margin-top: 3px; }
.appr-mode strong { display: block; margin-bottom: 2px; }
.appr-filter { display: flex; flex-wrap: wrap; gap: 10px; align-items: flex-end; margin-bottom: 12px; }
.appr-filter .field { margin: 0; min-width: 180px; }
.phase-pick { display: flex; flex-wrap: wrap; gap: 8px; }
.phase-pick label { display: flex; gap: 6px; align-items: center; margin: 0; padding: 8px 14px; border: 1px solid var(--border); border-radius: 6px; cursor: pointer; font-weight: 600; background: #fff; }
.phase-pick label:has(input:checked) { border-color: var(--brand); box-shadow: 0 0 0 1px var(--brand); }
.phase-pick input { width: auto; margin: 0; }
.num { text-align: right; font-variant-numeric: tabular-nums; }
</style>

<div class="page-header">
    <div>
        <h1>BDM Approvals</h1>
        <p class="subtitle">Import USAASA and Sentech installation files, flag duplicates and exceptions, and approve rows into the baseline</p>
    </div>
    <div class="actions-row" style="margin:0;">
        <a class="btn btn-secondary" href="?template=1">Download template</a>
        <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/bdm/progress.php">Progress Report (baseline)</a>
    </div>
</div>

<?php if ($error): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>

<div class="card">
    <h2>Import an installation file</h2>
    <p class="hint" style="margin-top:0;">CSV or Excel (.xlsx), up to <?= number_format(upload_limit_bytes() / 1048576) ?> MB. The first row must hold the column names, and these columns are <strong>mandatory and must be filled on every row</strong>
        (a blank value is flagged as an exception):</p>
    <ul class="appr-cols">
        <?php foreach (bdm_appr_columns() as [$label]): ?><li><?= e($label) ?></li><?php endforeach; ?>
    </ul>
    <form method="post" enctype="multipart/form-data"<?= import_form_attrs() ?>>
        <?= csrf_field() ?>
        <?= import_form_extras('bdm_approvals') ?>
        <div class="form-grid">
            <div class="field full">
                <label>Approval for phase</label>
                <div class="phase-pick" role="radiogroup" aria-label="Approval for phase">
                    <?php foreach (BDM_PHASES as $n => $label): ?>
                        <label><input type="radio" name="phase" value="<?= $n ?>" required <?= $selPhase === $n ? 'checked' : '' ?>> <?= e($label) ?></label>
                    <?php endforeach; ?>
                </div>
                <p class="hint" style="margin:4px 0 0;">Each row's <em>BDM Phase</em> must match this phase; a row for another phase is flagged as an exception.</p>
            </div>
            <div class="field">
                <label for="province">Province</label>
                <select id="province" name="province" required>
                    <option value="">Choose a province&hellip;</option>
                    <?php foreach (sa_provinces() as $p): ?>
                        <option value="<?= e($p) ?>" <?= $selProvince === $p ? 'selected' : '' ?>><?= e($p) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="agency">USAASA or Sentech</label>
                <select id="agency" name="agency" required>
                    <option value="">Choose&hellip;</option>
                    <?php foreach (BDM_AGENCIES as $a): ?>
                        <option value="<?= e($a) ?>" <?= $selAgency === $a ? 'selected' : '' ?>><?= e($a) ?></option>
                    <?php endforeach; ?>
                </select>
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
                            <span class="hint">Checks the file against itself and the baseline. Nothing is added to the baseline; you can add the clean rows later.</span></span>
                    </label>
                    <label class="appr-mode">
                        <input type="radio" name="mode" value="baseline" <?= $selMode === 'baseline' ? 'checked' : '' ?>>
                        <span><strong>Update the baseline and flag duplicates and exceptions</strong>
                            <span class="hint">Clean rows are added to the baseline now. Rows with a duplicate or an exception wait for approval.</span></span>
                    </label>
                </div>
            </div>
        </div>
        <button type="submit" class="btn">Import and check</button>
    </form>
    <p class="hint" style="margin-bottom:0;"><strong>Duplicates</strong> are rows sharing an STB serial number, smart card number, LNB serial, antenna/dish serial or ID number with another row of
        the file or with an installation already in the baseline. <strong>Exceptions</strong> are blank mandatory fields, a BDM Phase other than 1–4, an ID number that is not
        13 digits or fails the checksum, a contact number that isn't a South African number, an unusable serial, and dates that can't be read, lie in the future or close before completion.</p>
</div>

<div class="card">
    <h2>Imported files</h2>
    <form method="get" class="appr-filter">
        <div class="field">
            <label for="f_phase">Phase</label>
            <select id="f_phase" name="phase" onchange="this.form.submit()">
                <option value="">All phases (<?= number_format(array_sum($phaseFiles)) ?>)</option>
                <?php foreach (BDM_PHASES as $n => $label): ?><option value="<?= $n ?>" <?= $fPhase === $n ? 'selected' : '' ?>><?= e($label) ?> (<?= number_format($phaseFiles[$n] ?? 0) ?>)</option><?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="f_province">Province</label>
            <select id="f_province" name="province" onchange="this.form.submit()">
                <option value="">All provinces</option>
                <?php foreach (sa_provinces() as $p): ?><option value="<?= e($p) ?>" <?= $fProvince === $p ? 'selected' : '' ?>><?= e($p) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="f_agency">USAASA or Sentech</label>
            <select id="f_agency" name="agency" onchange="this.form.submit()">
                <option value="">Both</option>
                <?php foreach (BDM_AGENCIES as $a): ?><option value="<?= e($a) ?>" <?= $fAgency === $a ? 'selected' : '' ?>><?= e($a) ?></option><?php endforeach; ?>
            </select>
        </div>
        <noscript><button class="btn btn-sm" type="submit">Filter</button></noscript>
    </form>
    <?php if (!$batches): ?>
        <p class="hint">No files imported<?= $fPhase || $fProvince || $fAgency ? ' for this selection' : '' ?> yet.</p>
    <?php else: ?>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Imported</th><th>File</th><th>Phase</th><th>Agency</th><th>Province</th><th>Import</th><th class="num">Rows</th><th class="num">Clean</th>
            <th class="num">Exceptions</th><th class="num">Duplicates</th><th class="num">In baseline</th><th>Awaiting approval</th><th>By</th></tr></thead>
        <tbody>
        <?php foreach ($batches as $b): ?>
            <tr>
                <td><?= e(format_datetime($b['imported_at'])) ?></td>
                <td><a href="<?= APP_BASE_URL ?>/bdm/approval_batch.php?id=<?= (int)$b['id'] ?>"><?= e($b['file_name']) ?></a></td>
                <td><?= $b['phase'] ? e(BDM_PHASES[(int)$b['phase']] ?? '') : '<span class="hint">—</span>' ?></td>
                <td><?= e($b['agency']) ?></td>
                <td><?= e($b['province']) ?></td>
                <td><?= $b['mode'] === 'baseline' ? 'Updated baseline' : 'Check only' ?></td>
                <td class="num"><?= number_format($b['total_rows']) ?></td>
                <td class="num"><?= number_format($b['clean']) ?></td>
                <td class="num"><?= $b['exceptions'] ? '<span class="badge badge-overdue">&#9888; ' . number_format($b['exceptions']) . '</span>' : '0' ?></td>
                <td class="num"><?= $b['duplicates'] ? '<span class="badge badge-overdue">&#9888; ' . number_format($b['duplicates']) . '</span>' : '0' ?></td>
                <td class="num"><?= number_format($b['in_baseline']) ?></td>
                <td><?= $b['awaiting'] ? '<a class="badge badge-progress" href="' . APP_BASE_URL . '/bdm/approval_batch.php?id=' . (int)$b['id'] . '&amp;show=awaiting">' . number_format($b['awaiting']) . ' to review</a>' : '<span class="badge badge-closed">&#10003; None</span>' ?></td>
                <td><?= e($b['full_name'] ?? '') ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
