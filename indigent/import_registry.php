<?php
/**
 * Indigent Applications > Import (registry format) — upload a CSV or Excel file in
 * the 57-column registry layout. Clean rows are imported immediately; rows with
 * missing or invalid data go to the exception report (exceptions.php) to be
 * accepted as they are or moved to the cleansing queue.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/indigent_registry.php';
require_role(['admin', 'manager']);

$fields = indigent_registry_fields();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    set_time_limit(0);

    $mode = ($_POST['mode'] ?? '') === 'update' ? 'update' : 'reject_duplicates';
    $checked = array_values(array_intersect(array_keys($fields), (array)($_POST['checked'] ?? [])));

    $file = $_FILES['import_file'] ?? [];
    $readError = null;
    $allRows = read_import_rows($file, $readError, true);
    if ($allRows === null) {
        flash('error', $readError);
        redirect('/indigent/import_registry.php');
    }
    $unknown = [];
    $absent = [];
    $rows = indigent_registry_map_rows($allRows, $readError, $unknown, $absent);
    if ($rows === null) {
        flash('error', $readError);
        redirect('/indigent/import_registry.php');
    }
    if (!$rows) {
        flash('error', 'The file has a header row but no data rows.');
        redirect('/indigent/import_registry.php');
    }

    $userId = (int)current_user()['id'];
    $pdo->beginTransaction();
    $pdo->prepare('INSERT INTO indigent_import_batches (file_name, mode, checked_fields, imported_by) VALUES (?, ?, ?, ?)')
        ->execute([mb_substr((string)$file['name'], 0, 255), $mode, json_encode($checked), $userId]);
    $batchId = (int)$pdo->lastInsertId();

    $stage = $pdo->prepare(
        'INSERT INTO indigent_import_rows (batch_id, source_row_no, data, issues, status, resolution, outcome_note, application_id, resolved_by, resolved_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $created = 0; $updated = 0; $rejected = 0; $exceptions = 0;
    $logDetails = [];
    foreach ($rows as $rowNo => $data) {
        $issues = indigent_registry_issues($data, $checked);
        $json = json_encode($data, JSON_UNESCAPED_UNICODE);
        if ($issues) {
            $exceptions++;
            $stage->execute([$batchId, $rowNo, $json, json_encode($issues), 'exception', null, null, null, null, null]);
            $logDetails[] = ['row' => "Row $rowNo", 'outcome' => 'exception', 'reason' => indigent_registry_issue_summary($issues)];
            continue;
        }
        $r = indigent_registry_import_row($pdo, $data, [], $mode, $userId, $batchId);
        if ($r['status'] === 'imported') {
            str_starts_with($r['note'], 'Updated') ? $updated++ : $created++;
        } else {
            $rejected++;
        }
        $stage->execute([$batchId, $rowNo, $json, '[]', $r['status'], 'clean', mb_substr($r['note'], 0, 500), $r['application_id'], $userId, date('Y-m-d H:i:s')]);
        $logDetails[] = ['row' => "Row $rowNo", 'outcome' => $r['status'] === 'imported' ? (str_starts_with($r['note'], 'Updated') ? 'updated' : 'created') : 'duplicate_rejected', 'reason' => $r['note']];
    }
    $pdo->prepare('UPDATE indigent_import_batches SET total_rows = ?, clean_rows = ?, exception_rows = ? WHERE id = ?')
        ->execute([count($rows), count($rows) - $exceptions, $exceptions, $batchId]);
    log_import_run($pdo, 'indigent_registry', $mode, (string)$file['name'], null, null, count($rows),
        $created, $updated, $rejected, $exceptions, array_slice($logDetails, 0, 2000), $userId);
    $pdo->commit();

    $msg = count($rows) . " row(s) read: $created created, $updated updated, $rejected rejected as duplicates, $exceptions with missing/invalid data held on the exception report.";
    if ($unknown) {
        $msg .= ' Ignored unrecognised column(s): ' . implode(', ', array_slice($unknown, 0, 10)) . (count($unknown) > 10 ? '…' : '') . '.';
    }
    if ($absent && count($absent) < count($fields)) {
        $msg .= ' Not in the file (left blank): ' . implode(', ', array_slice($absent, 0, 10)) . (count($absent) > 10 ? '…' : '') . '.';
    }
    flash($exceptions ? 'warning' : 'success', $msg);
    redirect($exceptions ? "/indigent/exceptions.php?batch=$batchId" : '/indigent/list.php');
}

$defaults = indigent_registry_default_checked();
$pageTitle = 'Import applications (registry format)';
include __DIR__ . '/../includes/header.php';
?>
<div class="page-header">
    <div>
        <h1>Import applications &mdash; registry format</h1>
        <p class="subtitle">Bulk-load indigent applications from a CSV or Excel (.xlsx) file in the SACitizen &hellip; Area layout, with an exception report for missing data</p>
    </div>
    <div class="actions-row" style="margin:0;">
        <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/indigent/exceptions.php">Exception report</a>
        <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/indigent/cleansing.php">Cleansing queue</a>
    </div>
</div>

<form method="post" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <div class="card">
        <h2>1. Choose the file</h2>
        <div class="form-grid">
            <div class="field full">
                <label for="import_file">CSV or Excel (.xlsx) file</label>
                <input type="file" id="import_file" name="import_file" accept=".csv,.xlsx" required>
            </div>
            <div class="field">
                <label for="mode">If a row matches an existing application (same ReferenceNumber or IDNumber)</label>
                <select id="mode" name="mode">
                    <option value="reject_duplicates">Reject it as a duplicate (default)</option>
                    <option value="update">Update the existing application</option>
                </select>
            </div>
        </div>
        <p class="hint">The first row must hold the column names. Columns are matched by name (any order, any case), so extra columns are ignored and missing ones are left blank. Expected columns:</p>
        <p class="hint" style="font-family:Consolas,monospace; font-size:12px; line-height:1.6;"><?= e(implode('  ', array_keys($fields))) ?></p>
        <p class="hint">Leading zeros that Excel strips from ID numbers and cell numbers are restored, and province abbreviations (LP, KZN, GP&hellip;) are expanded. Every original value is kept on the imported record.</p>
    </div>

    <div class="card">
        <h2>2. Which fields must be filled in?</h2>
        <p class="hint" style="margin-top:0;">A row with a blank value in any ticked column goes to the <strong>exception report</strong> instead of being imported, where you decide to accept it as it is or move it for cleansing. Invalid values (ID checksum, unknown province, non-numeric income, unreadable dates, bad email) are always reported.</p>
        <div class="actions-row">
            <button type="button" class="btn btn-sm btn-secondary" data-check="defaults">Recommended</button>
            <button type="button" class="btn btn-sm btn-secondary" data-check="all">All columns</button>
            <button type="button" class="btn btn-sm btn-secondary" data-check="none">None</button>
        </div>
        <div class="check-columns">
            <?php foreach ($fields as $name => [$label]): ?>
                <label title="<?= e($label) ?>"><input type="checkbox" name="checked[]" value="<?= e($name) ?>" <?= in_array($name, $defaults, true) ? 'checked' : '' ?>> <?= e($name) ?></label>
            <?php endforeach; ?>
        </div>
    </div>

    <button type="submit" class="btn">Import &amp; build exception report</button>
    <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/indigent/list.php">Cancel</a>
</form>

<style>
    .check-columns { display: grid; grid-template-columns: repeat(auto-fill, minmax(230px, 1fr)); gap: 4px 16px; margin-top: 12px; font-size: 13px; }
    .check-columns label { display: flex; align-items: center; gap: 6px; font-weight: normal; margin: 0; }
</style>
<script>
(function () {
    var defaults = <?= json_encode($defaults) ?>;
    document.querySelectorAll('[data-check]').forEach(function (b) {
        b.addEventListener('click', function () {
            var mode = b.getAttribute('data-check');
            document.querySelectorAll('input[name="checked[]"]').forEach(function (cb) {
                cb.checked = mode === 'all' || (mode === 'defaults' && defaults.indexOf(cb.value) !== -1);
            });
        });
    });
})();
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
