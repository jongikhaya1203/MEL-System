<?php
/**
 * Indigent Applications > Cleansing queue — registry-import rows moved here from the
 * exception report. Each is corrected on cleanse.php, then imported; it can also be
 * sent back to the exception report or discarded.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/indigent_registry.php';
require_role(['admin', 'manager']);

$fields = indigent_registry_fields();
$batchId = (int)($_GET['batch'] ?? $_POST['batch'] ?? 0);
$search = trim((string)($_GET['q'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';
    $ids = array_values(array_filter(array_map('intval', (array)($_POST['ids'] ?? []))));
    if (!$ids || !in_array($action, ['discard', 'back'], true)) {
        flash('error', 'Tick at least one row first.');
    } else {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $userId = (int)current_user()['id'];
        if ($action === 'discard') {
            $pdo->prepare("UPDATE indigent_import_rows SET status = 'discarded', resolution = 'discarded', outcome_note = 'Discarded from the cleansing queue.', resolved_by = ?, resolved_at = NOW() WHERE status = 'cleansing' AND id IN ($in)")
                ->execute([$userId, ...$ids]);
            flash('success', count($ids) . ' row(s) discarded — they will not be imported.');
        } else {
            $pdo->prepare("UPDATE indigent_import_rows SET status = 'exception', resolution = NULL, resolved_by = ?, resolved_at = NOW() WHERE status = 'cleansing' AND id IN ($in)")
                ->execute([$userId, ...$ids]);
            flash('success', count($ids) . ' row(s) sent back to the exception report.');
        }
    }
    redirect('/indigent/cleansing.php' . ($batchId ? "?batch=$batchId" : ''));
}

$where = "r.status = 'cleansing'";
$params = [];
if ($batchId > 0) {
    $where .= ' AND r.batch_id = ?';
    $params[] = $batchId;
}
if ($search !== '') {
    $where .= ' AND r.data LIKE ?';
    $params[] = '%' . $search . '%';
}
$stmt = $pdo->prepare("SELECT r.*, b.file_name FROM indigent_import_rows r JOIN indigent_import_batches b ON b.id = r.batch_id WHERE $where ORDER BY r.batch_id DESC, r.source_row_no LIMIT 500");
$stmt->execute($params);
$rows = $stmt->fetchAll();
$pending = indigent_registry_pending_counts($pdo);

$pageTitle = 'Data cleansing queue';
include __DIR__ . '/../includes/header.php';
?>
<div class="page-header">
    <div>
        <h1>Data cleansing queue</h1>
        <p class="subtitle">Imported rows held back for correction before they become applications</p>
    </div>
    <div class="actions-row" style="margin:0;">
        <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/indigent/exceptions.php">Exception report (<?= $pending['exception'] ?>)</a>
        <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/indigent/list.php">Applications</a>
    </div>
</div>

<div class="card">
    <form method="get" class="form-grid" style="margin:0;">
        <?php if ($batchId): ?><input type="hidden" name="batch" value="<?= $batchId ?>"><?php endif; ?>
        <div class="field full">
            <label for="q">Search name / ID number / reference</label>
            <input type="text" id="q" name="q" value="<?= e($search) ?>">
        </div>
        <div class="field">
            <button type="submit" class="btn btn-secondary">Search</button>
            <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/indigent/cleansing.php">Reset</a>
        </div>
    </form>
</div>

<div class="card">
    <h2>Rows to cleanse (<?= number_format($pending['cleansing']) ?><?= count($rows) < $pending['cleansing'] ? ', showing ' . count($rows) : '' ?>)</h2>
    <?php if (!$rows): ?>
        <p>The cleansing queue is empty.</p>
    <?php else: ?>
    <form method="post" id="clnForm">
        <?= csrf_field() ?>
        <input type="hidden" name="batch" value="<?= $batchId ?>">
        <input type="hidden" name="action" id="action" value="">
        <div class="actions-row">
            <button type="button" class="btn btn-secondary" data-act="back">Send selected back to exception report</button>
            <button type="button" class="btn btn-danger" data-act="discard">Discard selected</button>
        </div>
        <div class="table-wrap">
        <table>
            <thead><tr><th><input type="checkbox" id="selAll"></th><th>Batch / row</th><th>Reference</th><th>Name</th><th>ID number</th><th>Issues to fix</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($rows as $r):
                $d = json_decode($r['data'], true) ?: [];
                $issues = json_decode($r['issues'] ?? '[]', true) ?: []; ?>
                <tr>
                    <td><input type="checkbox" name="ids[]" value="<?= (int)$r['id'] ?>" class="rowcb"></td>
                    <td>#<?= (int)$r['batch_id'] ?> / <?= (int)$r['source_row_no'] ?></td>
                    <td><?= e($d['ReferenceNumber'] ?? '') ?: '<span class="hint">—</span>' ?></td>
                    <td><?= e(trim(($d['FirstName'] ?? '') . ' ' . ($d['LastName'] ?? ''))) ?: '<span class="hint">—</span>' ?></td>
                    <td><?= e($d['IDNumber'] ?? '') ?: '<span class="hint">—</span>' ?></td>
                    <td>
                        <?php foreach ($issues as $i): ?>
                            <span class="badge <?= $i['problem'] === 'missing' ? 'badge-progress' : 'badge-overdue' ?>" title="<?= e($i['detail']) ?>" style="margin:1px 0;"><?= e($i['problem'] === 'missing' ? $i['field'] : $i['field'] . ' ✗') ?></span>
                        <?php endforeach; ?>
                    </td>
                    <td><a class="btn btn-sm" href="<?= APP_BASE_URL ?>/indigent/cleanse.php?id=<?= (int)$r['id'] ?>">Fix</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </form>
    <?php endif; ?>
</div>

<script>
(function () {
    var form = document.getElementById('clnForm');
    if (!form) { return; }
    document.getElementById('selAll').addEventListener('change', function (e) {
        form.querySelectorAll('.rowcb').forEach(function (cb) { cb.checked = e.target.checked; });
    });
    form.querySelectorAll('[data-act]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var n = form.querySelectorAll('.rowcb:checked').length;
            if (!n) { alert('Tick at least one row first.'); return; }
            var act = btn.getAttribute('data-act');
            if (!confirm(act === 'discard' ? 'Discard ' + n + ' row(s)? They will not be imported.' : 'Send ' + n + ' row(s) back to the exception report?')) { return; }
            document.getElementById('action').value = act;
            form.submit();
        });
    });
})();
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
