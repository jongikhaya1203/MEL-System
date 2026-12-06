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
require_once __DIR__ . '/../includes/indigent_recommend.php';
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
            $sel = $pdo->prepare("SELECT id, batch_id, issues FROM indigent_import_rows WHERE status = 'cleansing' AND id IN ($in)");
            $sel->execute($ids);
            $back = $pdo->prepare("UPDATE indigent_import_rows SET status = 'exception', resolution = NULL, resolved_by = ?, resolved_at = NOW() WHERE status = 'cleansing' AND id = ?");
            $pdo->beginTransaction();
            foreach ($sel->fetchAll() as $r) {
                $back->execute([$userId, $r['id']]);
                indigent_registry_counts_row($pdo, (int)$r['batch_id'], (int)$r['id'], json_decode($r['issues'] ?? '[]', true) ?: [], 1);
            }
            $pdo->commit();
            flash('success', count($ids) . ' row(s) sent back to the exception report.');
        }
    }
    redirect('/indigent/cleansing.php' . ($batchId ? "?batch=$batchId" : ''));
}

// Download every row awaiting cleansing (streamed — works for any queue size).
if (($_GET['download'] ?? '') === 'csv') {
    set_time_limit(0);
    session_write_close();
    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    $sql = "SELECT r.batch_id, r.source_row_no, r.issues, r.data, r.resolved_at FROM indigent_import_rows r WHERE r.status = 'cleansing'"
        . ($batchId > 0 ? ' AND r.batch_id = ' . $batchId : '') . ' ORDER BY r.id';
    $stmt = $pdo->query($sql);
    require_once __DIR__ . '/../includes/privacy.php';
    pii_log($pdo, 'export', 'indigent_import_rows', null, null, 'awaiting cleansing · ' . http_build_query($_GET));
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="indigent_awaiting_cleansing_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, array_merge(['Batch', 'Row', 'Moved to cleansing', 'Issues to fix'], array_keys($fields)));
    while ($r = $stmt->fetch()) {
        $d = json_decode($r['data'], true) ?: [];
        $line = [$r['batch_id'], $r['source_row_no'], $r['resolved_at'], indigent_registry_issue_summary(json_decode($r['issues'] ?? '[]', true) ?: [])];
        foreach (array_keys($fields) as $f) {
            $line[] = $d[$f] ?? '';
        }
        fputcsv($out, $line);
    }
    fclose($out);
    exit;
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
$stmt = $pdo->prepare("SELECT r.*, b.file_name FROM indigent_import_rows r JOIN indigent_import_batches b ON b.id = r.batch_id WHERE $where ORDER BY r.id LIMIT 500");
$stmt->execute($params);
$rows = $stmt->fetchAll();
$pending = indigent_registry_pending_counts($pdo);
$summary = indigent_rec_summary($pdo, $batchId);
$rowRejected = indigent_rec_rejected($pdo, array_column($rows, 'id'));
$rules = indigent_rec_rules();
$confClass = ['High' => 'badge-closed', 'Medium' => 'badge-open', 'Low' => 'badge-role'];

$pageTitle = 'Data cleansing queue';
include __DIR__ . '/../includes/header.php';
?>
<div class="page-header">
    <div>
        <h1>Data cleansing queue</h1>
        <p class="subtitle">Imported rows held back for correction before they become applications</p>
    </div>
    <div class="actions-row" style="margin:0;">
        <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/indigent/exceptions.php">Exception report (<?= number_format($pending['exception']) ?>)</a>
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

<div class="card" id="recCard" style="display:none;">
    <h2 id="recTitle">Working&hellip;</h2>
    <div class="prog"><div id="recBar"></div></div>
    <p id="recStats" class="hint"></p>
</div>

<?php if ($summary['total'] > 0): ?>
<div class="card">
    <h2>Recommendations</h2>
    <p class="hint" style="margin-top:0;">Suggested changes worked out from each row's own data and the municipal reference list. Nothing changes until you <strong>apply</strong> a suggestion; <strong>reject</strong> it and it won't be offered again. Every decision is logged with the old and new value.
        <?= $summary['scanned'] < $summary['total'] ? 'Counts are from the first ' . number_format($summary['scanned']) . ' of ' . number_format($summary['total']) . ' queued rows; applying acts on every row.' : '' ?></p>

    <?php if ($summary['requirements']): ?>
    <h3>Required fields the source data doesn't hold</h3>
    <p class="hint">These columns are blank in nearly every queued row of the batch, so the source system doesn't capture them. Requiring them keeps the rows from ever passing. <strong>Stop requiring</strong> takes the column off the batch's required list and re-checks its queued rows (rows on the exception report keep their issues until you run <em>Re-check</em> there).</p>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Field</th><th>Batch</th><th>Blank in queued rows</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($summary['requirements'] as $q): ?>
            <tr>
                <td><strong><?= e($q['field']) ?></strong> <span class="hint"><?= e($fields[$q['field']][0]) ?></span></td>
                <td>#<?= (int)$q['batch'] ?></td>
                <td><?= number_format($q['blank']) ?> of <?= number_format($q['rows']) ?> (<?= $q['pct'] ?>%)</td>
                <td style="white-space:nowrap;">
                    <button type="button" class="btn btn-sm" data-rec="drop_requirement" data-batch="<?= (int)$q['batch'] ?>" data-field="<?= e($q['field']) ?>">Stop requiring</button>
                    <button type="button" class="btn btn-sm btn-secondary" data-rec="keep_requirement" data-batch="<?= (int)$q['batch'] ?>" data-field="<?= e($q['field']) ?>">Keep requiring</button>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>

    <h3 style="margin-top:18px;">Suggested value fixes</h3>
    <?php if (!$summary['value']): ?>
        <p class="hint">No value suggestions for the queued rows<?= $summary['requirements'] ? ' — the remaining gaps are fields the source data doesn\'t hold (above)' : '' ?>.</p>
    <?php else: ?>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Suggestion</th><th>Field</th><th>Confidence</th><th>Rows</th><th>Example</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($summary['value'] as $rule => $s): $ex = $s['example']; ?>
            <tr>
                <td><?= e($rules[$rule][0]) ?></td>
                <td><?= e($s['field']) ?></td>
                <td><span class="badge <?= $confClass[$rules[$rule][1]] ?>"><?= e($rules[$rule][1]) ?></span></td>
                <td><?= number_format($s['rows']) ?></td>
                <td class="hint"><?= $ex['from'] === '' ? '<em>blank</em>' : e(mb_strimwidth($ex['from'], 0, 30, '…')) ?> &rarr; <strong><?= $ex['to'] === '' ? '<em>blank</em>' : e(mb_strimwidth($ex['to'], 0, 40, '…')) ?></strong><br><?= e(mb_strimwidth($ex['reason'], 0, 90, '…')) ?></td>
                <td style="white-space:nowrap;">
                    <button type="button" class="btn btn-sm" data-rec="apply_rule" data-rule="<?= e($rule) ?>">Apply to all</button>
                    <button type="button" class="btn btn-sm btn-secondary" data-rec="reject_rule" data-rule="<?= e($rule) ?>">Reject</button>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <div class="actions-row" style="margin-top:10px;">
        <button type="button" class="btn" data-rec="apply_all">Apply every suggestion</button>
    </div>
    <?php endif; ?>

    <h3 style="margin-top:18px;">Ready to import</h3>
    <p><?= number_format($summary['ready']) ?> queued row(s) have no issues left<?= $summary['scanned'] < $summary['total'] ? ' (in the rows counted)' : '' ?>.
        <?php if ($summary['ready'] > 0): ?><button type="button" class="btn btn-sm" data-rec="import_ready">Import ready rows</button><?php endif; ?></p>
</div>
<?php endif; ?>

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
            <a class="btn btn-secondary" href="?<?= $batchId ? 'batch=' . $batchId . '&' : '' ?>download=csv">Download queue (CSV)</a>
            <button type="button" class="btn btn-secondary" data-act="back">Send selected back to exception report</button>
            <button type="button" class="btn btn-danger" data-act="discard">Discard selected</button>
        </div>
        <div class="table-wrap">
        <table>
            <thead><tr><th><input type="checkbox" id="selAll"></th><th>Batch / row</th><th>Reference</th><th>Name</th><th>ID number</th><th>Issues to fix</th><th>Suggestions</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($rows as $r):
                $d = json_decode($r['data'], true) ?: [];
                $issues = json_decode($r['issues'] ?? '[]', true) ?: [];
                $recs = indigent_recommendations_for_row($d, $issues, $rowRejected[(int)$r['id']] ?? []); ?>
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
                        <?php if (!$issues): ?><span class="badge badge-closed">Ready to import</span><?php endif; ?>
                    </td>
                    <td><?php if ($recs): ?><span title="<?= e(implode("\n", array_map(fn($x) => $x['field'] . ': ' . ($x['from'] === '' ? 'blank' : $x['from']) . ' → ' . ($x['to'] === '' ? 'blank' : $x['to']), $recs))) ?>"><?= count($recs) ?> suggestion<?= count($recs) === 1 ? '' : 's' ?></span><?php else: ?><span class="hint">—</span><?php endif; ?></td>
                    <td><a class="btn btn-sm" href="<?= APP_BASE_URL ?>/indigent/cleanse.php?id=<?= (int)$r['id'] ?>">Review</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </form>
    <?php endif; ?>
</div>

<style>
    .prog { height: 14px; background: #eef2f5; border-radius: 7px; overflow: hidden; margin: 4px 0 12px; }
    .prog > div { height: 100%; width: 0; background: var(--orange, #f29900); transition: width .3s ease; }
</style>
<script>
// Queue-wide recommendation actions, run in resumable steps through the import API.
(function () {
    var API = '<?= APP_BASE_URL ?>/indigent/import_registry_api.php';
    var CSRF = <?= json_encode(csrf_token()) ?>;
    var BATCH = <?= $batchId ?>, TOTAL = <?= (int)$summary['total'] ?>;
    var $ = function (id) { return document.getElementById(id); };
    function nf(n) { return Number(n || 0).toLocaleString(); }
    function sleep(ms) { return new Promise(function (r) { setTimeout(r, ms); }); }
    var TEXT = {
        apply_rule: ['Apply this suggestion to every queued row that has it?', 'Applying suggestion…'],
        reject_rule: ['Reject this suggestion for every queued row? It will not be offered again for those rows.', 'Rejecting suggestion…'],
        apply_all: ['Apply every suggestion to every queued row?', 'Applying all suggestions…'],
        import_ready: ['Import every queued row that has no issues left?', 'Importing ready rows…'],
        drop_requirement: ['Stop requiring FIELD for batch #BATCH and re-check its queued rows?', 'Updating requirement and re-checking rows…'],
        keep_requirement: ['Keep requiring FIELD for batch #BATCH? This suggestion will not be shown again.', 'Saving…']
    };
    document.querySelectorAll('[data-rec]').forEach(function (btn) {
        btn.addEventListener('click', async function () {
            var op = btn.getAttribute('data-rec'), batch = btn.getAttribute('data-batch') || BATCH;
            var field = btn.getAttribute('data-field') || '', rule = btn.getAttribute('data-rule') || '';
            if (!confirm(TEXT[op][0].replace('FIELD', field).replace('BATCH', batch))) { return; }
            $('recCard').style.display = '';
            $('recTitle').textContent = TEXT[op][1];
            window.scrollTo(0, $('recCard').offsetTop - 20);
            window.onbeforeunload = function () { return 'Still working.'; };
            var cursor = 0, sums = { processed: 0, changed: 0, imported: 0, rejected: 0 }, errors = 0;
            try {
                while (true) {
                    var fd = new FormData();
                    fd.append('op', op); fd.append('rule', rule); fd.append('field', field); fd.append('cursor', cursor);
                    var s;
                    try {
                        var res = await fetch(API + '?action=rec&batch=' + batch, { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-Token': CSRF }, body: fd });
                        var txt = await res.text();
                        try { s = JSON.parse(txt); } catch (e) { throw new Error('Server error (HTTP ' + res.status + ')'); }
                        if (s.error) { throw new Error(s.error); }
                        errors = 0;
                    } catch (e) {
                        if (++errors > 4) { throw e; }
                        await sleep(3000);
                        continue;
                    }
                    cursor = s.cursor || cursor;
                    Object.keys(sums).forEach(function (k) { sums[k] += s[k] || 0; });
                    if (TOTAL) { $('recBar').style.width = Math.min(100, Math.round(sums.processed / TOTAL * 100)) + '%'; }
                    $('recStats').textContent = nf(sums.processed) + ' queued rows checked: ' + nf(sums.changed) + ' changed'
                        + (op === 'import_ready' ? ', ' + nf(sums.imported) + ' imported, ' + nf(sums.rejected) + ' kept (duplicates)' : '') + '.';
                    if (s.done) { break; }
                }
                $('recBar').style.width = '100%';
                $('recTitle').textContent = 'Done';
                window.onbeforeunload = null;
                setTimeout(function () { location.reload(); }, 1200);
            } catch (e) {
                window.onbeforeunload = null;
                $('recTitle').textContent = 'Stopped: ' + e.message;
            }
        });
    });
})();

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
