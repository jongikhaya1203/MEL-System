<?php
/**
 * Indigent Applications > Cleanse one registry-import row. Shows every source field
 * (problem fields highlighted); "Save & re-check" stores the corrections, "Save &
 * import" writes the application (any remaining gaps are recorded on it).
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/indigent_registry.php';
require_role(['admin', 'manager']);

$fields = indigent_registry_fields();
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$stmt = $pdo->prepare('SELECT r.*, b.file_name, b.checked_fields, b.mode FROM indigent_import_rows r JOIN indigent_import_batches b ON b.id = r.batch_id WHERE r.id = ?');
$stmt->execute([$id]);
$row = $stmt->fetch();
if (!$row || !in_array($row['status'], ['cleansing', 'exception'], true)) {
    flash('error', 'That row is not awaiting cleansing (it may already have been imported or discarded).');
    redirect('/indigent/cleansing.php');
}
$checked = json_decode($row['checked_fields'] ?? '[]', true) ?: [];
$data = json_decode($row['data'], true) ?: [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $userId = (int)current_user()['id'];
    $action = $_POST['action'] ?? 'save';
    if ($action === 'discard') {
        $pdo->prepare("UPDATE indigent_import_rows SET status = 'discarded', resolution = 'discarded', outcome_note = 'Discarded during cleansing.', resolved_by = ?, resolved_at = NOW() WHERE id = ?")
            ->execute([$userId, $id]);
        flash('success', "Row {$row['source_row_no']} discarded.");
        redirect('/indigent/cleansing.php');
    }

    $posted = (array)($_POST['f'] ?? []);
    foreach (array_keys($fields) as $name) {
        $data[$name] = trim((string)($posted[$name] ?? ''));
    }
    $data = indigent_registry_normalise($data);
    $issues = indigent_registry_issues($data, $checked);
    $pdo->prepare('UPDATE indigent_import_rows SET data = ?, issues = ? WHERE id = ?')
        ->execute([json_encode($data, JSON_UNESCAPED_UNICODE), json_encode($issues), $id]);

    if ($action === 'import') {
        $row['data'] = json_encode($data, JSON_UNESCAPED_UNICODE);
        $pdo->beginTransaction();
        $result = indigent_registry_resolve_row($pdo, $row, $issues ? 'cleansed_with_gaps' : 'cleansed', $userId);
        $pdo->commit();
        if ($result['status'] === 'imported') {
            flash('success', "Row {$row['source_row_no']}: {$result['note']}" . ($issues ? ' Remaining gaps were recorded on the application.' : ''));
            $next = $pdo->query("SELECT id FROM indigent_import_rows WHERE status = 'cleansing' ORDER BY batch_id DESC, source_row_no LIMIT 1")->fetchColumn();
            redirect($next ? "/indigent/cleanse.php?id=$next" : '/indigent/cleansing.php');
        }
        // Rejected (duplicate/clash): the row is now 'rejected'; put it back in the queue so it can be fixed.
        $pdo->prepare("UPDATE indigent_import_rows SET status = 'cleansing', resolution = 'moved_to_cleansing' WHERE id = ?")->execute([$id]);
        flash('error', $result['note'] . ' Correct the reference / ID number, or discard the row.');
    } else {
        flash($issues ? 'warning' : 'success', $issues ? count($issues) . ' issue(s) remain: ' . indigent_registry_issue_summary($issues) : 'All checks pass — ready to import.');
    }
    redirect("/indigent/cleanse.php?id=$id");
}

$issues = indigent_registry_issues($data, $checked);
$issueByField = [];
foreach ($issues as $i) {
    $issueByField[$i['field']] = $i;
}

$pageTitle = 'Cleanse import row';
include __DIR__ . '/../includes/header.php';
?>
<div class="page-header">
    <div>
        <h1>Cleanse row <?= (int)$row['source_row_no'] ?></h1>
        <p class="subtitle">Batch #<?= (int)$row['batch_id'] ?> &mdash; <?= e($row['file_name']) ?> &middot; duplicates are <?= $row['mode'] === 'update' ? 'updated' : 'rejected' ?> in this batch</p>
    </div>
    <div class="actions-row" style="margin:0;">
        <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/indigent/cleansing.php">&larr; Cleansing queue</a>
    </div>
</div>

<?php if ($issues): ?>
    <div class="alert alert-warning"><strong><?= count($issues) ?> issue(s):</strong> <?= e(indigent_registry_issue_summary($issues)) ?></div>
<?php else: ?>
    <div class="alert alert-success">No missing or invalid data &mdash; this row is ready to import.</div>
<?php endif; ?>

<form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="id" value="<?= $id ?>">
    <?php foreach (indigent_registry_groups() as $group => $names): ?>
        <div class="card">
            <h2><?= e($group) ?></h2>
            <div class="form-grid">
                <?php foreach ($names as $name):
                    [$label, , $type] = $fields[$name];
                    $issue = $issueByField[$name] ?? null; ?>
                    <div class="field<?= $issue ? ' has-issue' : '' ?>">
                        <label for="f_<?= e($name) ?>"><?= e($label) ?> <span class="hint">(<?= e($name) ?><?= in_array($name, $checked, true) ? ', required' : '' ?>)</span></label>
                        <?php if ($type === 'province'): ?>
                            <select id="f_<?= e($name) ?>" name="f[<?= e($name) ?>]">
                                <option value="">—</option>
                                <?php $cur = $data[$name] ?? ''; $known = in_array($cur, sa_provinces(), true); ?>
                                <?php if ($cur !== '' && !$known): ?><option value="<?= e($cur) ?>" selected><?= e($cur) ?> (unrecognised)</option><?php endif; ?>
                                <?php foreach (sa_provinces() as $p): ?>
                                    <option value="<?= e($p) ?>" <?= $cur === $p ? 'selected' : '' ?>><?= e($p) ?></option>
                                <?php endforeach; ?>
                            </select>
                        <?php else: ?>
                            <input type="text" id="f_<?= e($name) ?>" name="f[<?= e($name) ?>]" value="<?= e($data[$name] ?? '') ?>"
                                   <?= $type === 'date' ? 'placeholder="YYYY-MM-DD"' : '' ?>>
                        <?php endif; ?>
                        <?php if ($issue): ?><span class="issue-note"><?= e($issue['problem'] === 'missing' ? 'Missing' : $issue['detail']) ?></span><?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endforeach; ?>

    <div class="actions-row">
        <button type="submit" name="action" value="save" class="btn btn-secondary">Save &amp; re-check</button>
        <button type="submit" name="action" value="import" class="btn" id="btnImport">Save &amp; import</button>
        <button type="submit" name="action" value="discard" class="btn btn-danger" onclick="return confirm('Discard this row? It will not be imported.');">Discard row</button>
    </div>
</form>

<style>
    .field.has-issue input, .field.has-issue select { border-color: #d93025; background: #fff6f5; }
    .issue-note { display: block; color: #c5221f; font-size: 12px; margin-top: 3px; }
</style>
<script>
document.getElementById('btnImport').addEventListener('click', function (e) {
    var open = document.querySelectorAll('.field.has-issue').length;
    if (open && !confirm(open + ' field(s) were flagged when this page loaded. Import anyway? Any gaps that remain will be recorded on the application.')) {
        e.preventDefault();
    }
});
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
