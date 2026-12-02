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
require_once __DIR__ . '/../includes/indigent_recommend.php';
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
    $oldIssues = json_decode($row['issues'] ?? '[]', true) ?: [];
    if ($action === 'rec_apply' || $action === 'rec_reject') {
        // Apply or reject the ticked suggestions for this row.
        $picked = (array)($_POST['rec'] ?? []);
        $recs = array_values(array_filter(
            indigent_recommendations_for_row($data, indigent_registry_row_issues($pdo, (int)$row['batch_id'], $data, $checked), indigent_rec_rejected($pdo, [$id])[$id] ?? []),
            fn($r) => in_array($r['rule'] . '|' . $r['field'], $picked, true)
        ));
        if (!$recs) {
            flash('error', 'Tick at least one suggestion first.');
            redirect("/indigent/cleanse.php?id=$id");
        }
        $pdo->beginTransaction();
        if ($action === 'rec_reject') {
            indigent_rec_reject($pdo, $row, $recs, $userId);
            $msg = count($recs) . ' suggestion(s) rejected — the values stay as they were.';
        } else {
            $newIssues = indigent_rec_apply($pdo, $row, $recs, $userId);
            if ($row['status'] === 'exception') {
                indigent_registry_counts_row($pdo, (int)$row['batch_id'], $id, $oldIssues, -1);
                indigent_registry_counts_row($pdo, (int)$row['batch_id'], $id, $newIssues, 1);
            }
            $msg = count($recs) . ' suggestion(s) applied: ' . implode('; ', array_map(fn($r) => $r['field'] . ' → ' . ($r['to'] === '' ? 'blank' : $r['to']), $recs))
                . '. ' . ($newIssues ? count($newIssues) . ' issue(s) remain.' : 'No issues remain — ready to import.');
        }
        $pdo->commit();
        flash('success', $msg);
        redirect("/indigent/cleanse.php?id=$id");
    }
    if ($action === 'discard') {
        $pdo->prepare("UPDATE indigent_import_rows SET status = 'discarded', resolution = 'discarded', outcome_note = 'Discarded during cleansing.', resolved_by = ?, resolved_at = NOW() WHERE id = ?")
            ->execute([$userId, $id]);
        if ($row['status'] === 'exception') {
            indigent_registry_counts_row($pdo, (int)$row['batch_id'], $id, $oldIssues, -1);
        }
        flash('success', "Row {$row['source_row_no']} discarded.");
        redirect('/indigent/cleansing.php');
    }

    $posted = (array)($_POST['f'] ?? []);
    foreach (array_keys($fields) as $name) {
        $data[$name] = trim((string)($posted[$name] ?? ''));
    }
    $data = indigent_registry_normalise($data);
    $issues = indigent_registry_row_issues($pdo, (int)$row['batch_id'], $data, $checked);
    $pdo->prepare('UPDATE indigent_import_rows SET data = ?, issues = ? WHERE id = ?')
        ->execute([json_encode($data, JSON_UNESCAPED_UNICODE), json_encode($issues), $id]);
    if ($row['status'] === 'exception') {
        // Opened straight from the exception report: keep its field summary in step with the edits.
        indigent_registry_counts_row($pdo, (int)$row['batch_id'], $id, $oldIssues, -1);
        indigent_registry_counts_row($pdo, (int)$row['batch_id'], $id, $issues, 1);
    }

    if ($action === 'import') {
        $row['data'] = json_encode($data, JSON_UNESCAPED_UNICODE);
        $row['issues'] = json_encode($issues); // resolve_row removes these (now current) issues from the summary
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

$issues = indigent_registry_row_issues($pdo, (int)$row['batch_id'], $data, $checked);
$issueByField = [];
foreach ($issues as $i) {
    $issueByField[$i['field']] = $i;
}
$recs = indigent_recommendations_for_row($data, $issues, indigent_rec_rejected($pdo, [$id])[$id] ?? []);
$recByField = array_column($recs, null, 'field');
$history = $pdo->prepare('SELECT d.field, d.old_value, d.new_value, d.decision, d.decided_at, u.full_name FROM indigent_import_rec_decisions d JOIN users u ON u.id = d.decided_by WHERE d.row_id = ? ORDER BY d.id DESC LIMIT 20');
$history->execute([$id]);
$history = $history->fetchAll();
$confClass = ['High' => 'badge-closed', 'Medium' => 'badge-open', 'Low' => 'badge-role'];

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

<?php if ($recs): ?>
<div class="card">
    <h2>Recommended changes</h2>
    <p class="hint" style="margin-top:0;">Worked out from this row's own data and the municipal reference list. Tick the ones to act on, then <strong>apply</strong> them (the values change and the row is re-checked) or <strong>reject</strong> them (the values stay; the suggestion won't be offered again).</p>
    <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= $id ?>">
        <div class="table-wrap">
        <table>
            <thead><tr><th><input type="checkbox" id="recAll" checked></th><th>Field</th><th>Current</th><th>Suggested</th><th>Why</th><th>Confidence</th></tr></thead>
            <tbody>
            <?php foreach ($recs as $r): ?>
                <tr>
                    <td><input type="checkbox" name="rec[]" value="<?= e($r['rule'] . '|' . $r['field']) ?>" class="reccb" checked></td>
                    <td><strong><?= e($r['field']) ?></strong> <span class="hint"><?= e($fields[$r['field']][0]) ?></span></td>
                    <td><?= $r['from'] === '' ? '<span class="hint">blank</span>' : e($r['from']) ?></td>
                    <td><strong><?= $r['to'] === '' ? '<span class="hint">blank</span>' : e($r['to']) ?></strong></td>
                    <td class="hint"><?= e($r['reason']) ?></td>
                    <td><span class="badge <?= $confClass[$r['confidence']] ?>"><?= e($r['confidence']) ?></span></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <div class="actions-row" style="margin-top:10px;">
            <button type="submit" name="action" value="rec_apply" class="btn">Apply selected changes</button>
            <button type="submit" name="action" value="rec_reject" class="btn btn-secondary">Reject selected changes</button>
        </div>
    </form>
</div>
<?php endif; ?>

<?php if ($history): ?>
<div class="card">
    <h2>Change history</h2>
    <div class="table-wrap">
    <table>
        <thead><tr><th>When</th><th>By</th><th>Field</th><th>Change</th><th>Decision</th></tr></thead>
        <tbody>
        <?php foreach ($history as $h): ?>
            <tr><td><?= format_datetime($h['decided_at']) ?></td><td><?= e($h['full_name']) ?></td><td><?= e($h['field']) ?></td>
                <td><?= $h['old_value'] === '' ? '<span class="hint">blank</span>' : e($h['old_value']) ?> &rarr; <?= $h['new_value'] === '' ? '<span class="hint">blank</span>' : e($h['new_value']) ?></td>
                <td><span class="badge <?= $h['decision'] === 'applied' ? 'badge-closed' : 'badge-role' ?>"><?= $h['decision'] === 'applied' ? 'Applied' : 'Rejected' ?></span></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>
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
                        <?php if (isset($recByField[$name])): $sg = $recByField[$name]['to']; ?>
                            <span class="hint">Suggested: <strong><?= $sg === '' ? 'blank' : e($sg) ?></strong>
                                <a href="#" class="use-sg" data-target="f_<?= e($name) ?>" data-value="<?= e($sg) ?>">use</a></span>
                        <?php endif; ?>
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
document.querySelectorAll('.use-sg').forEach(function (a) {
    a.addEventListener('click', function (e) {
        e.preventDefault();
        var el = document.getElementById(a.getAttribute('data-target'));
        el.value = a.getAttribute('data-value');
        el.style.background = '#eef8f0';
    });
});
if (document.getElementById('recAll')) {
    document.getElementById('recAll').addEventListener('change', function (e) {
        document.querySelectorAll('.reccb').forEach(function (cb) { cb.checked = e.target.checked; });
    });
}
document.getElementById('btnImport').addEventListener('click', function (e) {
    var open = document.querySelectorAll('.field.has-issue').length;
    if (open && !confirm(open + ' field(s) were flagged when this page loaded. Import anyway? Any gaps that remain will be recorded on the application.')) {
        e.preventDefault();
    }
});
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
