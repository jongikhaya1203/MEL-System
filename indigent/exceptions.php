<?php
/**
 * Indigent Applications > Exception report — registry-import rows with missing or
 * invalid data. Rows can be accepted as they are (imported, gaps recorded on the
 * application), moved to the cleansing queue, or re-checked against a different set
 * of required fields. Built for batches of millions of rows: the field summary comes
 * from running counts (indigent_import_issue_counts), "all rows" actions run in
 * resumable steps through import_registry_api.php, and the CSV download streams.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/indigent_registry.php';
require_once __DIR__ . '/../includes/indigent_exception_advice.php';
require_role(['admin', 'manager']);

$fields = indigent_registry_fields();
$batchId = (int)($_GET['batch'] ?? $_POST['batch'] ?? 0);
$field = (string)($_GET['field'] ?? $_POST['field'] ?? '');
if (!isset($fields[$field])) {
    $field = '';
}

$where = "r.status = 'exception'";
$params = [];
if ($batchId > 0) {
    $where .= ' AND r.batch_id = ?';
    $params[] = $batchId;
}
if ($field !== '') {
    $where .= ' AND r.issues LIKE ?';
    $params[] = '%"field":"' . $field . '"%';
}
$filterQs = http_build_query(array_filter(['batch' => $batchId ?: null, 'field' => $field ?: null]));

// --- Actions on ticked rows (one page at most; "all rows" actions go through the API) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';
    $ids = array_slice(array_values(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])))), 0, 500);
    if (!in_array($action, ['accept', 'cleanse'], true) || !$ids) {
        flash('error', 'Tick at least one row first.');
        redirect("/indigent/exceptions.php?$filterQs");
    }
    $stmt = $pdo->prepare("SELECT r.* FROM indigent_import_rows r WHERE r.status = 'exception' AND r.id IN (" . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY r.id');
    $stmt->execute($ids);
    $targets = $stmt->fetchAll();
    $userId = (int)current_user()['id'];

    $pdo->beginTransaction();
    if ($action === 'cleanse') {
        $move = $pdo->prepare("UPDATE indigent_import_rows SET status = 'cleansing', resolution = 'moved_to_cleansing', resolved_by = ?, resolved_at = NOW() WHERE id = ? AND status = 'exception'");
        foreach ($targets as $t) {
            $move->execute([$userId, $t['id']]);
            indigent_registry_counts_row($pdo, (int)$t['batch_id'], (int)$t['id'], json_decode($t['issues'] ?? '[]', true) ?: [], -1);
        }
        $pdo->commit();
        flash('success', count($targets) . ' row(s) moved to the cleansing queue.');
    } else {
        $ok = 0; $rej = 0; $notes = [];
        foreach ($targets as $t) {
            $r = indigent_registry_resolve_row($pdo, $t, 'accepted_as_is', $userId);
            if ($r['status'] === 'imported') {
                $ok++;
            } else {
                $rej++;
                if (count($notes) < 5) {
                    $notes[] = "Row {$t['source_row_no']}: {$r['note']}";
                }
            }
        }
        $pdo->commit();
        flash($rej ? 'warning' : 'success', "$ok row(s) accepted as they are and imported (gaps recorded on each application)."
            . ($rej ? " $rej could not be imported: " . implode(' ', $notes) . ($rej > 5 ? ' …' : '') : ''));
    }
    redirect("/indigent/exceptions.php?$filterQs");
}

// --- CSV download (streamed, unbuffered — works for millions of rows) ----------------
if (($_GET['download'] ?? '') === 'csv') {
    set_time_limit(0);
    session_write_close();
    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    $stmt = $pdo->prepare("SELECT r.batch_id, r.source_row_no, r.issues, r.data FROM indigent_import_rows r WHERE $where ORDER BY r.id");
    $stmt->execute($params);
    require_once __DIR__ . '/../includes/privacy.php';
    pii_log($pdo, 'export', 'indigent_import_rows', null, null, 'exception report · ' . http_build_query($_GET));
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="indigent_exception_report_' . ($batchId ? "batch{$batchId}_" : '') . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, array_merge(['Batch', 'Row', 'Issues'], array_keys($fields)));
    while ($r = $stmt->fetch()) {
        $d = json_decode($r['data'], true) ?: [];
        $line = [$r['batch_id'], $r['source_row_no'], indigent_registry_issue_summary(json_decode($r['issues'] ?? '[]', true) ?: [])];
        foreach (array_keys($fields) as $f) {
            $line[] = $d[$f] ?? '';
        }
        fputcsv($out, $line);
    }
    fclose($out);
    exit;
}

// --- Page data ----------------------------------------------------------------------
$batches = $pdo->query(
    "SELECT b.id, b.file_name, b.imported_at, b.total_rows, b.status, b.created_count, b.updated_count, b.checked_fields, u.full_name, b.area_province, b.area_district, b.area_local, b.phase,
            cs.built
     FROM indigent_import_batches b
     JOIN users u ON u.id = b.imported_by
     LEFT JOIN indigent_import_count_state cs ON cs.batch_id = b.id
     WHERE b.status <> 'cancelled' OR b.total_rows > 0
     ORDER BY b.id DESC LIMIT 15"
)->fetchAll();
$byStatus = [];
if ($batches) {
    $ids = implode(',', array_map(fn($b) => (int)$b['id'], $batches));
    foreach ($pdo->query("SELECT batch_id, status, COUNT(*) c FROM indigent_import_rows WHERE batch_id IN ($ids) GROUP BY batch_id, status") as $r) {
        $byStatus[$r['batch_id']][$r['status']] = (int)$r['c'];
    }
}
$selBatch = null;
foreach ($batches as $b) {
    if ((int)$b['id'] === $batchId) {
        $selBatch = $b;
    }
}

// Field summary from the running counts. Batches whose counts aren't built yet are built by the page (JS).
$needBuild = [];
foreach ($batches as $b) {
    if (($batchId === 0 || (int)$b['id'] === $batchId) && (int)$b['built'] !== 1 && ($byStatus[$b['id']]['exception'] ?? 0) > 0) {
        $needBuild[] = (int)$b['id'];
    }
}
$fieldCounts = [];
$countSql = 'SELECT field, problem, SUM(pending) n FROM indigent_import_issue_counts' . ($batchId ? ' WHERE batch_id = ' . $batchId : '') . ' GROUP BY field, problem HAVING n > 0';
foreach ($pdo->query($countSql) as $r) {
    $fieldCounts[$r['field']][$r['problem']] = (int)$r['n'];
}
uksort($fieldCounts, fn($a, $b) => array_sum($fieldCounts[$b]) <=> array_sum($fieldCounts[$a]));
// Recommended plan (includes/indigent_exception_advice.php): what to do with each field's gaps, with estimates.
$plan = (!$needBuild && $fieldCounts) ? indigent_exception_plan($pdo, $batchId) : null;
$actionBadge = ['fix' => ['Fill from record', 'badge-closed'], 'drop' => ['Stop requiring', 'badge-open'], 'accept' => ['Accept with gap', 'badge-progress'], 'hold' => ['Correct first', 'badge-overdue']];

// Total rows in view: index count without a field filter; from the counts with one.
if ($field === '') {
    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM indigent_import_rows r WHERE $where");
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();
} else {
    $total = $needBuild ? null : array_sum($fieldCounts[$field] ?? []);
}
$perPage = 100;
$page = max(1, (int)($_GET['page'] ?? 1));
$listStmt = $pdo->prepare("SELECT r.* FROM indigent_import_rows r WHERE $where ORDER BY r.id LIMIT " . ($perPage + 1) . ' OFFSET ' . (($page - 1) * $perPage));
$listStmt->execute($params);
$rows = $listStmt->fetchAll();
$hasNext = count($rows) > $perPage;
$rows = array_slice($rows, 0, $perPage);
$pending = indigent_registry_pending_counts($pdo);
$recheckDefault = $selBatch ? (json_decode($selBatch['checked_fields'] ?? '[]', true) ?: []) : [];

$pageTitle = 'Import exception report';
include __DIR__ . '/../includes/header.php';
?>
<div class="page-header">
    <div>
        <h1>Import exception report</h1>
        <p class="subtitle">Imported rows with missing or invalid data &mdash; accept them as they are, move them for cleansing, or re-check them with different required fields</p>
    </div>
    <div class="actions-row" style="margin:0;">
        <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/indigent/import_registry.php">Import another file</a>
        <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/indigent/cleansing.php">Cleansing queue (<?= number_format($pending['cleansing']) ?>)</a>
        <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/indigent/list.php">Applications</a>
    </div>
</div>

<div class="card" id="bulkCard" style="display:none;">
    <h2 id="bulkTitle">Working&hellip;</h2>
    <div class="prog"><div id="bulkBar"></div></div>
    <p id="bulkStats" class="hint"></p>
    <p class="hint">Keep this page open. If it is interrupted, run the same action again &mdash; rows already handled are not repeated.</p>
</div>

<?php if ($batches): ?>
<div class="card">
    <h2>Import batches</h2>
    <div class="table-wrap">
    <table>
        <thead><tr><th>#</th><th>File</th><th>Imported</th><th>By</th><th>Rows</th><th>Imported</th><th>Rejected</th><th>Awaiting decision</th><th>In cleansing</th><th>Discarded</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($batches as $b):
            $s = $byStatus[$b['id']] ?? [];
            $imp = (int)$b['created_count'] + (int)$b['updated_count'] + ($s['imported'] ?? 0); ?>
            <tr<?= (int)$b['id'] === $batchId ? ' style="background:#fff8e8;"' : '' ?>>
                <td><?= (int)$b['id'] ?></td>
                <td><?= e($b['file_name']) ?><?= $b['status'] !== 'done' ? ' <span class="badge badge-progress">' . e($b['status']) . '</span>' : '' ?>
                    <?php if ($b['area_province'] || $b['phase']): ?><br><span class="hint"><?= e(implode(' › ', array_filter([$b['area_province'], $b['area_district'], $b['area_local']]))) ?><?= $b['phase'] ? ' &middot; Phase ' . (int)$b['phase'] : '' ?></span><?php endif; ?></td>
                <td><?= format_datetime($b['imported_at']) ?></td>
                <td><?= e($b['full_name']) ?></td>
                <td><?= number_format((int)$b['total_rows']) ?></td>
                <td><?= number_format($imp) ?></td>
                <td><?= number_format($s['rejected'] ?? 0) ?></td>
                <td><?= ($s['exception'] ?? 0) ? '<span class="badge badge-overdue">' . number_format($s['exception']) . '</span>' : '0' ?></td>
                <td><?= ($s['cleansing'] ?? 0) ? '<span class="badge badge-progress">' . number_format($s['cleansing']) . '</span>' : '0' ?></td>
                <td><?= number_format($s['discarded'] ?? 0) ?></td>
                <td><a href="?batch=<?= (int)$b['id'] ?>">Show</a></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php if ($batchId): ?><p class="hint"><a href="<?= APP_BASE_URL ?>/indigent/exceptions.php">Show exceptions from all batches</a></p><?php endif; ?>
</div>
<?php endif; ?>

<?php if ($plan && $plan['steps']):
    $nf = fn($n) => $n >= 10000 ? number_format(round($n, -3)) : number_format($n);
    [$holdLo, $holdHi] = $plan['hold_range'];
    $importable = min($plan['total'] - $holdLo, $plan['steps'][0]['rows'] + $plan['steps'][1]['rows'] + $plan['steps'][2]['rows']); ?>
<div class="card" id="planCard" style="border-left:4px solid var(--orange, #f29900);">
    <h2 style="margin-bottom:4px;">Recommended plan for the <?= number_format($plan['total']) ?> rows awaiting a decision<?= $batchId ? ' in batch #' . $batchId : '' ?></h2>
    <p style="margin-top:0;">Following the four steps in order would import about <strong><?= $nf($importable) ?></strong> rows
        (<?= $plan['total'] ? number_format(floor($importable / $plan['total'] * 1000) / 10, 1) : 0 ?>%) and leave <strong><?= $holdLo === $holdHi ? number_format($holdHi) : number_format($holdLo) . '–' . number_format($holdHi) ?></strong>
        for correction. Nothing changes until you run a step; the page re-plans after each one.</p>
    <p class="hint" style="margin-top:-6px;">How the plan is made: each field is judged by what it is for (identity, eligibility and location are never guessed) and by the evidence in this data —
        how often it is blank across the whole batch, and whether the same record holds the value. Row estimates come from <?= number_format($plan['sample']) ?> rows sampled across the batch;
        the rows needing correction are counted exactly.</p>
    <ol class="plan-steps">
        <?php foreach ($plan['steps'] as $i => $s): ?>
            <li class="<?= $s['fields'] ? '' : 'is-empty' ?>">
                <div class="plan-head">
                    <strong><?= e($s['title']) ?></strong>
                    <span class="plan-rows"><?= $s['fields'] ? ($s['key'] === 'hold' ? 'up to ' . number_format($s['rows']) : '≈ ' . $nf($s['rows'])) . ' rows' : 'nothing to do' ?></span>
                </div>
                <?php if ($s['fields']): ?>
                    <div class="plan-fields">
                        <?php foreach ($s['fields'] as $f): ?>
                            <span class="plan-chip" title="<?= e($f['reason']) ?>"><?= e($f['label']) ?> <small><?= number_format($f['missing'] + $f['invalid']) ?></small></span>
                        <?php endforeach; ?>
                    </div>
                    <p class="hint" style="margin:6px 0;"><?= e($s['what']) ?> <span class="plan-why">Why: <?= e($s['fields'][0]['reason']) ?><?= count($s['fields']) > 1 ? ' (hover a field for its reason)' : '' ?></span></p>
                    <?php if ($s['needs_batch'] && !$batchId): ?>
                        <span class="hint">Choose a batch above (“Show”) to use this step — required fields are set per batch.</span>
                    <?php else: ?>
                        <button type="button" class="btn btn-sm<?= $i === 0 || ($i === 1 && !$plan['steps'][0]['fields']) ? '' : ' btn-secondary' ?>" data-plan="<?= $s['key'] ?>">Run step <?= $i + 1 ?></button>
                    <?php endif; ?>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ol>
</div>
<?php endif; ?>

<div class="card">
    <h2>Fields with missing data<?= $batchId ? ' — batch #' . $batchId : '' ?></h2>
    <?php if ($needBuild): ?>
        <p id="buildMsg">Building the field summary for <?= count($needBuild) ?> batch(es)&hellip; <span id="buildPct">0%</span></p>
        <div class="prog"><div id="buildBar"></div></div>
    <?php elseif (!$fieldCounts): ?>
        <p class="hint" style="margin-top:0;">No rows awaiting a decision.</p>
    <?php else: ?>
    <p class="hint" style="margin-top:0;">Rows awaiting a decision, by the column causing the exception (a row with several gaps counts under each). Click a field to show only those rows.</p>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Field</th><th>Missing</th><th>Invalid</th><th>Recommendation</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($fieldCounts as $f => $c): $rec = $plan['fields'][$f] ?? null; ?>
            <tr<?= $f === $field ? ' style="background:#fff8e8;"' : '' ?>>
                <td><strong><?= e($f) ?></strong> <span class="hint"><?= e($fields[$f][0] ?? '') ?></span></td>
                <td><?= number_format($c['missing'] ?? 0) ?></td>
                <td><?= number_format($c['invalid'] ?? 0) ?></td>
                <td style="max-width:460px;"><?php if ($rec): [$al, $ab] = $actionBadge[$rec['action']]; ?>
                        <span class="badge <?= $ab ?>"><?= e($al) ?></span> <span class="hint"><?= e($rec['role_label']) ?></span>
                        <div class="hint" style="margin-top:2px;"><?= e($rec['reason']) ?></div>
                    <?php endif; ?></td>
                <td><a href="?<?= http_build_query(array_filter(['batch' => $batchId ?: null, 'field' => $f])) ?>">Show rows</a></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>
</div>

<?php if ($selBatch && $selBatch['status'] === 'done' && ($byStatus[$selBatch['id']]['exception'] ?? 0) > 0): ?>
<div class="card">
    <h2>Re-check batch #<?= (int)$selBatch['id'] ?> with different required fields</h2>
    <p class="hint" style="margin-top:0;">If a column is blank for most rows because the source system doesn't hold it, untick it here. Every row awaiting a decision in this batch is checked again: rows that now pass are <strong>imported</strong>, the rest stay on this report with their remaining issues.</p>
    <div class="actions-row">
        <button type="button" class="btn btn-sm btn-secondary" data-rc="none">None</button>
        <button type="button" class="btn btn-sm btn-secondary" data-rc="defaults">Recommended</button>
    </div>
    <div class="check-columns" id="recheckBox">
        <?php foreach ($fields as $name => [$label]): ?>
            <label title="<?= e($label) ?>"><input type="checkbox" value="<?= e($name) ?>" <?= in_array($name, $recheckDefault, true) ? 'checked' : '' ?>> <?= e($name) ?>
                <?php if (!empty($fieldCounts[$name]['missing'])): ?><span class="hint">(<?= number_format($fieldCounts[$name]['missing']) ?> blank)</span><?php endif; ?></label>
        <?php endforeach; ?>
    </div>
    <button type="button" class="btn" id="btnRecheck" style="margin-top:12px;">Re-check &amp; import rows that pass</button>
</div>
<?php endif; ?>

<div class="card">
    <h2>Rows awaiting a decision (<?= $total === null ? '…' : number_format($total) ?>)<?= $field ? ' — ' . e($field) . ' <a class="hint" href="?' . http_build_query(array_filter(['batch' => $batchId ?: null])) . '">clear field filter</a>' : '' ?></h2>
    <?php if (!$rows): ?>
        <p>No exceptions waiting<?= $page > 1 ? ' on this page' : '' ?>. <?= $pending['cleansing'] ? '<a href="' . APP_BASE_URL . '/indigent/cleansing.php">' . number_format($pending['cleansing']) . ' row(s) are in the cleansing queue.</a>' : '' ?></p>
    <?php else: ?>
    <form method="post" id="excForm">
        <?= csrf_field() ?>
        <input type="hidden" name="batch" value="<?= $batchId ?>">
        <input type="hidden" name="field" value="<?= e($field) ?>">
        <input type="hidden" name="action" id="action" value="">
        <div class="actions-row">
            <button type="button" class="btn" data-act="accept" data-scope="selected">Accept selected as they are</button>
            <button type="button" class="btn btn-secondary" data-act="cleanse" data-scope="selected">Move selected to cleansing</button>
            <span class="hint" style="align-self:center;">or for every row in this view<?= $total !== null ? ' (' . number_format($total) . ')' : '' ?>:</span>
            <button type="button" class="btn btn-secondary" data-act="accept" data-scope="all">Accept all</button>
            <button type="button" class="btn btn-secondary" data-act="cleanse" data-scope="all">Move all to cleansing</button>
            <a class="btn btn-secondary" href="?<?= $filterQs ? $filterQs . '&' : '' ?>download=csv">Download report (CSV)</a>
        </div>
        <div class="table-wrap">
        <table>
            <thead><tr><th><input type="checkbox" id="selAll" title="Select all on this page"></th><th>Batch / row</th><th>Reference</th><th>Name</th><th>ID number</th><th>Location</th><th>Issues</th></tr></thead>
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
                    <td><?= e(implode(', ', array_filter([$d['Area'] ?? '', $d['Local_Municipality'] ?? '', ($d['Province2'] ?? '') ?: ($d['Province'] ?? '')]))) ?></td>
                    <td>
                        <?php foreach ($issues as $i): ?>
                            <span class="badge <?= $i['problem'] === 'missing' ? 'badge-progress' : 'badge-overdue' ?>" title="<?= e($i['detail']) ?>" style="margin:1px 0;"><?= e($i['problem'] === 'missing' ? $i['field'] : $i['field'] . ' ✗') ?></span>
                        <?php endforeach; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </form>
    <p class="hint"><span class="badge badge-progress">Field</span> = blank &nbsp; <span class="badge badge-overdue">Field ✗</span> = invalid value (hover for detail).
        <strong>Accept as is</strong> imports the row now and records its gaps on the application (flagged “Data gaps” in the list). <strong>Move to cleansing</strong> holds it in the <a href="<?= APP_BASE_URL ?>/indigent/cleansing.php">cleansing queue</a> to be corrected first.</p>
    <div class="actions-row">
        <?php if ($page > 1): ?><a class="btn btn-sm btn-secondary" href="?<?= $filterQs ? $filterQs . '&' : '' ?>page=<?= $page - 1 ?>">&larr; Previous</a><?php endif; ?>
        <span class="hint" style="align-self:center;">Page <?= $page ?><?= $total ? ' of ' . number_format(max(1, (int)ceil($total / $perPage))) : '' ?></span>
        <?php if ($hasNext): ?><a class="btn btn-sm btn-secondary" href="?<?= $filterQs ? $filterQs . '&' : '' ?>page=<?= $page + 1 ?>">Next &rarr;</a><?php endif; ?>
    </div>
    <?php endif; ?>
</div>

<style>
    .prog { height: 14px; background: #eef2f5; border-radius: 7px; overflow: hidden; margin: 4px 0 12px; }
    .prog > div { height: 100%; width: 0; background: var(--orange, #f29900); transition: width .3s ease; }
    .check-columns { display: grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: 4px 16px; margin-top: 12px; font-size: 13px; }
    .check-columns label { display: flex; align-items: center; gap: 6px; font-weight: normal; margin: 0; }
    .plan-steps { margin: 10px 0 0; padding-left: 22px; display: flex; flex-direction: column; gap: 12px; }
    .plan-steps li { padding-left: 4px; }
    .plan-steps li.is-empty { color: #8a96a0; }
    .plan-head { display: flex; justify-content: space-between; gap: 10px; flex-wrap: wrap; align-items: baseline; }
    .plan-rows { font-variant-numeric: tabular-nums; font-weight: 600; color: var(--brand, #1d3b53); }
    .plan-fields { display: flex; flex-wrap: wrap; gap: 4px; margin-top: 4px; }
    .plan-chip { font-size: 12px; padding: 2px 8px; border-radius: 999px; background: var(--gray-bg, #f3f5f7); border: 1px solid var(--border, #dde3e8); cursor: help; }
    .plan-chip small { opacity: .7; margin-left: 2px; }
</style>
<script>
(function () {
    var API = '<?= APP_BASE_URL ?>/indigent/import_registry_api.php';
    var CSRF = <?= json_encode(csrf_token()) ?>;
    var BATCH = <?= $batchId ?>, FIELD = <?= json_encode($field) ?>, TOTAL = <?= json_encode($total) ?>;
    var NEED_BUILD = <?= json_encode($needBuild) ?>;
    var DEFAULTS = <?= json_encode(indigent_registry_default_checked()) ?>;
    var PLAN = <?= json_encode($plan ? ['drop' => $plan['drop_fields'], 'checked' => $plan['checked'], 'steps' => array_map(fn($s) => ['key' => $s['key'], 'title' => $s['title'], 'rows' => $s['rows']], $plan['steps'])] : null) ?>;
    var $ = function (id) { return document.getElementById(id); };
    function nf(n) { return Number(n || 0).toLocaleString(); }
    function sleep(ms) { return new Promise(function (r) { setTimeout(r, ms); }); }

    function post(action, batch, fields) {
        var fd = new FormData();
        Object.keys(fields || {}).forEach(function (k) {
            [].concat(fields[k]).forEach(function (v) { fd.append(k, v); });
        });
        return fetch(API + '?action=' + action + '&batch=' + batch, { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-Token': CSRF }, body: fd })
            .then(function (r) { return r.text().then(function (t) {
                var j; try { j = JSON.parse(t); } catch (e) { throw new Error('Server error (HTTP ' + r.status + ')'); }
                if (j.error) { throw new Error(j.error); }
                return j;
            }); });
    }

    // Build missing field summaries, then reload.
    (async function () {
        if (!NEED_BUILD.length) { return; }
        for (var i = 0; i < NEED_BUILD.length; i++) {
            var errors = 0;
            while (true) {
                var s;
                try { s = await post('counts', NEED_BUILD[i]); errors = 0; } catch (e) { if (++errors > 4) { $('buildMsg').textContent = 'Could not build the summary: ' + e.message; return; } await sleep(3000); continue; }
                var pct = Math.round(((i + (s.percent || 0) / 100) / NEED_BUILD.length) * 100);
                $('buildBar').style.width = pct + '%';
                $('buildPct').textContent = pct + '%';
                if (s.built) { break; }
                if (s.waiting) { $('buildMsg').firstChild.textContent = 'The field summary will be built as soon as batch #' + NEED_BUILD[i] + ' finishes importing… '; }
                if (s.busy || s.waiting) { await sleep(10000); } // another tab is building, or the import is still running
            }
        }
        location.reload();
    })();

    // Bulk actions over every matching row, in steps.
    async function bulk(op, extra, title) {
        $('bulkCard').style.display = '';
        $('bulkTitle').textContent = title;
        window.scrollTo(0, 0);
        window.onbeforeunload = function () { return 'Still working.'; };
        var cursor = 0, sums = { processed: 0, imported: 0, rejected: 0, moved: 0, remaining_exceptions: 0, fixed: 0 }, errors = 0;
        try {
            while (true) {
                var s;
                try {
                    s = await post('bulk', BATCH, Object.assign({ op: op, field: FIELD, cursor: cursor }, extra || {}));
                    errors = 0;
                } catch (e) {
                    if (++errors > 4) { throw e; }
                    await sleep(3000);
                    continue;
                }
                cursor = s.cursor;
                Object.keys(sums).forEach(function (k) { sums[k] += s[k] || 0; });
                if (TOTAL) { $('bulkBar').style.width = Math.min(100, Math.round(sums.processed / TOTAL * 100)) + '%'; }
                $('bulkStats').textContent = nf(sums.processed) + (TOTAL ? ' of ' + nf(TOTAL) : '') + ' rows handled: '
                    + (op === 'autofix' ? nf(sums.fixed) + ' filled from the record, ' : '') + nf(sums.imported) + ' imported, '
                    + nf(sums.rejected) + ' rejected (duplicates), ' + nf(sums.moved) + ' moved to cleansing'
                    + (['recheck', 'autofix', 'accept_noncritical', 'cleanse_critical'].indexOf(op) !== -1 ? ', ' + nf(sums.remaining_exceptions) + ' still need a decision' : '') + '.';
                if (s.done) { break; }
            }
            $('bulkBar').style.width = '100%';
            $('bulkTitle').textContent = 'Done';
            window.onbeforeunload = null;
            setTimeout(function () { location.reload(); }, 1500);
        } catch (e) {
            window.onbeforeunload = null;
            $('bulkTitle').textContent = 'Stopped: ' + e.message;
        }
    }

    var form = $('excForm');
    if (form) {
        $('selAll').addEventListener('change', function () {
            form.querySelectorAll('.rowcb').forEach(function (cb) { cb.checked = $('selAll').checked; });
        });
        form.querySelectorAll('[data-act]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var act = btn.getAttribute('data-act'), scope = btn.getAttribute('data-scope');
                if (scope === 'all') {
                    var n = TOTAL === null ? 'all matching' : nf(TOTAL);
                    if (!confirm(act === 'accept'
                        ? 'Import ' + n + ' row(s) as they are, with their missing/invalid data recorded on each application?'
                        : 'Move ' + n + ' row(s) to the cleansing queue?')) { return; }
                    bulk(act, {}, act === 'accept' ? 'Accepting rows as they are…' : 'Moving rows to cleansing…');
                    return;
                }
                var k = form.querySelectorAll('.rowcb:checked').length;
                if (!k) { alert('Tick at least one row first.'); return; }
                if (!confirm(act === 'accept' ? 'Import ' + k + ' row(s) as they are?' : 'Move ' + k + ' row(s) to the cleansing queue?')) { return; }
                $('action').value = act;
                form.submit();
            });
        });
    }

    // Recommended plan steps (includes/indigent_exception_advice.php). Each runs over every row awaiting a decision.
    document.querySelectorAll('[data-plan]').forEach(function (b) {
        b.addEventListener('click', function () {
            var key = b.getAttribute('data-plan');
            var step = PLAN.steps.filter(function (s) { return s.key === key; })[0];
            var msg = {
                drop: 'Stop requiring ' + PLAN.drop.length + ' field(s) for batch #' + BATCH + ' and re-check its rows? Rows whose only problems were these blanks are imported (about ' + nf(step.rows) + ').',
                fix: 'Fill blank fields from the same record (each change is logged) and import the rows that are then complete (about ' + nf(step.rows) + ')?',
                accept: 'Import the rows whose only remaining gaps are minor (about ' + nf(step.rows) + '), with the gaps recorded on each application?',
                hold: 'Move the rows that still have an identity, eligibility, location or document problem (up to ' + nf(step.rows) + ') to the cleansing queue?'
            }[key];
            if (!confirm(msg)) { return; }
            FIELD = '';
            if (key === 'drop') {
                var keep = PLAN.checked.filter(function (f) { return PLAN.drop.indexOf(f) === -1; });
                bulk('recheck', { 'checked[]': keep }, 'Step 1: ' + step.title + '…');
            } else {
                bulk({ fix: 'autofix', accept: 'accept_noncritical', hold: 'cleanse_critical' }[key], {}, step.title + '…');
            }
        });
    });

    document.querySelectorAll('[data-rc]').forEach(function (b) {
        b.addEventListener('click', function () {
            var mode = b.getAttribute('data-rc');
            document.querySelectorAll('#recheckBox input').forEach(function (cb) { cb.checked = mode === 'defaults' && DEFAULTS.indexOf(cb.value) !== -1; });
        });
    });
    if ($('btnRecheck')) {
        $('btnRecheck').addEventListener('click', function () {
            var checked = [].slice.call(document.querySelectorAll('#recheckBox input:checked')).map(function (cb) { return cb.value; });
            if (!confirm('Re-check every row awaiting a decision in batch #' + BATCH + ' with ' + checked.length + ' required field(s), and import the rows that pass?')) { return; }
            FIELD = '';
            bulk('recheck', { 'checked[]': checked }, 'Re-checking batch #' + BATCH + '…');
        });
    }
})();
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
