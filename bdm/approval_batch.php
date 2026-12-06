<?php
/**
 * BDM > Approvals > one imported file — its exceptions and duplicates, the
 * rows waiting for approval, and the decisions: add clean rows to the
 * baseline, approve flagged rows into it, or reject them. CSV export of any
 * view doubles as the exception report. See includes/bdm_approvals.php.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/bdm_approvals.php';
require_role(['admin', 'manager']);
require_once __DIR__ . '/../includes/privacy.php';
pii_revealed($pdo, 'bdm_approval_rows');

$user = current_user();
$id = (int)($_GET['id'] ?? 0);
$s = $pdo->prepare('SELECT b.*, u.full_name FROM bdm_approval_batches b LEFT JOIN users u ON u.id = b.imported_by WHERE b.id = ?');
$s->execute([$id]);
$batch = $s->fetch();
if (!$batch) {
    http_response_code(404);
    flash('error', 'That approval file no longer exists.');
    redirect('/bdm/approvals.php');
}

$VIEWS = [
    'all' => ['All rows', '1 = 1'],
    'awaiting' => ['Awaiting approval', "r.decision = 'pending' AND NOT " . BDM_APPR_CLEAN],
    'exceptions' => ['Exceptions', 'r.exception_count > 0'],
    'duplicates' => ['Duplicates', '(r.dup_file | r.dup_base) > 0'],
    'clean' => ['Clean', BDM_APPR_CLEAN],
    'baseline' => ['In baseline', "r.decision IN ('added', 'approved')"],
    'rejected' => ['Rejected', "r.decision = 'rejected'"],
];
$show = isset($VIEWS[$_GET['show'] ?? '']) ? $_GET['show'] : 'all';
$check = isset(BDM_APPR_CHECKS[$_GET['check'] ?? '']) ? $_GET['check'] : '';
$where = "r.batch_id = $id AND " . $VIEWS[$show][1] . ($check ? ' AND ((r.dup_file | r.dup_base) & ' . BDM_APPR_CHECKS[$check][0] . ') > 0' : '');
$qs = fn(array $extra = []) => '?' . http_build_query(array_filter(array_merge(['id' => $id, 'show' => $show === 'all' ? null : $show, 'check' => $check ?: null], $extra), fn($v) => $v !== null && $v !== ''));

// --- Decisions ---------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = (string)($_POST['action'] ?? '');
    $ids = array_values(array_filter(array_map('intval', (array)($_POST['ids'] ?? []))));
    $note = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 255) ?: null;
    $pdo->beginTransaction();
    try {
        if ($action === 'add_clean') {
            bdm_appr_flag_base($pdo, $id); // the baseline may have changed since the file was checked
            $n = bdm_appr_add_to_baseline($pdo, $id, BDM_APPR_CLEAN, 'added', (int)$user['id']);
            $msg = $n ? number_format($n) . ' clean row(s) added to the baseline.' : 'No clean rows were left to add.';
        } elseif ($action === 'approve' || $action === 'reject') {
            if (!$ids) {
                throw new RuntimeException('Tick at least one row first.');
            }
            if ($action === 'approve') {
                $n = bdm_appr_add_to_baseline($pdo, $id, 'r.id IN (' . implode(',', $ids) . ')', 'approved', (int)$user['id'], $note);
                $noPhase = (int)$pdo->query("SELECT COUNT(*) FROM bdm_approval_rows WHERE batch_id = $id AND decision = 'pending' AND phase IS NULL AND id IN (" . implode(',', $ids) . ')')->fetchColumn();
                $msg = number_format($n) . ' row(s) approved and added to the baseline.'
                    . ($noPhase ? ' ' . number_format($noPhase) . ' row(s) were not added because their BDM Phase is not 1–4; reject them and re-import them corrected.' : '');
            } else {
                $n = bdm_appr_reject($pdo, $id, $ids, (int)$user['id'], $note);
                $msg = number_format($n) . ' row(s) rejected; they stay out of the baseline.';
            }
        } elseif ($action === 'recheck') {
            $msg = 'Re-checked against the current baseline.';
        } else {
            throw new RuntimeException('Unknown action.');
        }
        bdm_appr_flag_base($pdo, $id); // remaining rows now compare with the updated baseline
        bdm_appr_compare_invalidate($pdo); // rejected rows leave the Sentech-against-USAASA comparison
        $pdo->commit();
        access_audit($pdo, 'bdm_approval_' . $action, (int)$user['id'], "Approval file #$id: $msg");
        flash('success', $msg);
    } catch (Throwable $e) {
        $pdo->rollBack();
        flash('error', $e instanceof RuntimeException ? $e->getMessage() : 'Nothing was changed: ' . $e->getMessage());
    }
    redirect('/bdm/approval_batch.php' . $qs());
}

// --- CSV export (exception report) --------------------------------------------
$DECISIONS = ['pending' => 'Not decided', 'added' => 'Added to baseline (clean)', 'approved' => 'Approved into baseline', 'rejected' => 'Rejected'];
if (isset($_GET['export'])) {
    pii_log($pdo, 'export', 'bdm_approval_rows', null, null, "batch=$id · " . http_build_query($_GET));
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="bdm_approvals_' . $id . '_' . $show . ($check ? '_' . $check : '') . '_' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    $fields = array_keys(bdm_appr_columns());
    fputcsv($out, array_merge(['File row', 'Agency', 'Province'], array_column(bdm_appr_columns(), 0), ['Check result', 'Issues', 'Decision', 'Decision note']));
    $rs = $pdo->query("SELECT r.* FROM bdm_approval_rows r WHERE $where ORDER BY r.source_row");
    while ($r = $rs->fetch()) {
        fputcsv($out, array_merge([$r['source_row'], $batch['agency'], $batch['province']], array_map(fn($f) => $r[$f], $fields),
            [ucfirst(bdm_appr_row_state($r)), implode('; ', bdm_appr_issues($r)), $DECISIONS[$r['decision']], $r['decision_note']]));
    }
    exit;
}

// --- Page data -----------------------------------------------------------------
$st = bdm_appr_stats($pdo, $id);
$viewCounts = [];
foreach ($VIEWS as $k => [, $cond]) {
    $viewCounts[$k] = (int)$pdo->query("SELECT COUNT(*) FROM bdm_approval_rows r WHERE r.batch_id = $id AND $cond")->fetchColumn();
}
$exReasons = [];
foreach ($pdo->query("SELECT exceptions FROM bdm_approval_rows WHERE batch_id = $id AND exception_count > 0")->fetchAll(PDO::FETCH_COLUMN) as $json) {
    foreach (json_decode($json, true) ?: [] as $msg) {
        // Group "Missing: A, B" per field, and value-specific messages by their wording without the value.
        $parts = str_starts_with($msg, 'Missing: ') ? array_map(fn($f) => "$f is blank", explode(', ', substr($msg, 9))) : [preg_replace('/ "[^"]*"/', '', $msg)];
        foreach ($parts as $p) {
            $exReasons[$p] = ($exReasons[$p] ?? 0) + 1;
        }
    }
}
arsort($exReasons);

$perPage = 50;
$total = $viewCounts[$show];
if ($check) {
    $total = (int)$pdo->query("SELECT COUNT(*) FROM bdm_approval_rows r WHERE $where")->fetchColumn();
}
$pages = max(1, (int)ceil($total / $perPage));
$page = min($pages, max(1, (int)($_GET['page'] ?? 1)));
$rows = $pdo->query("SELECT r.*, u.full_name decided_by_name FROM bdm_approval_rows r LEFT JOIN users u ON u.id = r.decided_by
                     WHERE $where ORDER BY r.source_row LIMIT $perPage OFFSET " . (($page - 1) * $perPage))->fetchAll();
$matches = [];
foreach ($rows as $r) {
    if ($r['dup_file'] || $r['dup_base']) {
        $matches[$r['id']] = bdm_appr_matches($pdo, $r);
    }
}
$pendingOnPage = count(array_filter($rows, fn($r) => $r['decision'] === 'pending'));

$pageTitle = 'Approvals — ' . $batch['file_name'];
include __DIR__ . '/../includes/header.php';
?>
<style>
.pr-tabs { display: flex; flex-wrap: wrap; gap: 6px; margin: 0 0 14px; }
.pr-tab { padding: 6px 13px; border: 1px solid var(--border); border-radius: 999px; background: #fff; color: var(--text); text-decoration: none; font-size: 13px; }
.pr-tab:hover { border-color: var(--orange); }
.pr-tab.is-active { background: var(--brand); border-color: var(--brand); color: #fff; }
.pr-tab small { opacity: .75; margin-left: 4px; }
.num { text-align: right; font-variant-numeric: tabular-nums; }
.appr-table td { vertical-align: top; font-size: 13px; }
.appr-table .stack div { white-space: nowrap; }
.appr-table .stack span { color: #6b7783; font-size: 11.5px; margin-right: 4px; }
.appr-issues { margin: 0; padding-left: 16px; min-width: 220px; }
.appr-issues li { margin-bottom: 2px; }
.appr-bulk { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; padding: 10px 12px; background: var(--gray-bg); border: 1px solid var(--border); border-radius: 6px; margin-bottom: 10px; }
.appr-bulk input[type=text] { flex: 1 1 260px; max-width: 420px; }
.appr-match { font-size: 12px; margin-top: 4px; }
.appr-match summary { cursor: pointer; color: var(--brand); }
.appr-match ul { margin: 4px 0 0; padding-left: 16px; }
.row-flag-exception td:first-child { box-shadow: inset 3px 0 0 var(--red); }
.row-flag-duplicate td:first-child { box-shadow: inset 3px 0 0 var(--orange); }
</style>

<div class="page-header">
    <div>
        <h1><?= e($batch['file_name']) ?></h1>
        <p class="subtitle"><?= $batch['phase'] !== null ? e(bdm_appr_phase_label((int)$batch['phase'])) . ' · ' : '' ?><?= e($batch['agency']) ?> · <?= e($batch['province']) ?> ·<?= $batch['mode'] === 'baseline' ? 'Updated the baseline' : 'Check only' ?>
            · imported <?= e(format_datetime($batch['imported_at'])) ?><?= $batch['full_name'] ? ' by ' . e($batch['full_name']) : '' ?></p>
    </div>
    <div class="actions-row" style="margin:0;">
        <a class="btn btn-secondary" href="<?= e($qs(['export' => 1])) ?>">Export <?= e(strtolower($VIEWS[$show][0])) ?> (CSV)</a>
        <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/bdm/approvals.php">All files</a>
    </div>
</div>

<div class="stats-grid">
    <div class="stat-tile"><div class="stat-num"><?= number_format($st['total']) ?></div><div class="stat-label">Rows in the file</div></div>
    <div class="stat-tile"><div class="stat-num"><?= number_format($st['clean']) ?></div><div class="stat-label">&#10003; Clean</div></div>
    <div class="stat-tile<?= $st['exceptions'] ? ' is-overdue' : '' ?>"><div class="stat-num"><?= number_format($st['exceptions']) ?></div><div class="stat-label"><?= $st['exceptions'] ? '&#9888; ' : '' ?>With exceptions</div></div>
    <div class="stat-tile<?= $st['duplicates'] ? ' is-overdue' : '' ?>"><div class="stat-num"><?= number_format($st['duplicates']) ?></div><div class="stat-label"><?= $st['duplicates'] ? '&#9888; ' : '' ?>Flagged as duplicates</div></div>
    <div class="stat-tile"><div class="stat-num"><?= number_format($st['added'] + $st['approved']) ?></div><div class="stat-label">In the baseline (<?= number_format($st['approved']) ?> approved)</div></div>
    <div class="stat-tile"><div class="stat-num"><?= number_format($st['awaiting']) ?></div><div class="stat-label">Awaiting approval</div></div>
</div>

<?php if ($st['clean_pending']): ?>
<div class="card" style="display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap;">
    <div><strong><?= number_format($st['clean_pending']) ?> clean row(s)</strong> are not in the baseline yet.
        <span class="hint">They are re-checked against the baseline first, so a row that has become a duplicate since the import is held back.</span></div>
    <form method="post" action="<?= e($qs()) ?>">
        <?= csrf_field() ?><input type="hidden" name="action" value="add_clean">
        <button type="submit" class="btn">Add clean rows to the baseline</button>
    </form>
</div>
<?php endif; ?>

<div class="card">
    <div style="display:flex; justify-content:space-between; gap:10px; flex-wrap:wrap; align-items:flex-start;">
        <h2 style="margin:0 0 10px;">What was flagged</h2>
        <form method="post" action="<?= e($qs()) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="recheck">
            <button type="submit" class="btn btn-secondary btn-sm" title="Compare the undecided rows with the baseline as it is now">Re-check against baseline</button></form>
    </div>
    <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap:16px;">
        <div class="table-wrap">
        <table>
            <thead><tr><th>Duplicate check</th><th class="num">In this file</th><th class="num">Already in baseline</th></tr></thead>
            <tbody>
            <?php foreach (BDM_APPR_CHECKS as $c => [, $label]): $any = $st["f_$c"] + $st["b_$c"]; ?>
                <tr>
                    <td><?= $any ? '<a href="' . e($qs(['show' => 'duplicates', 'check' => $c, 'page' => null])) . '">' . e($label) . '</a>' : e($label) ?></td>
                    <td class="num"><?= $st["f_$c"] ? '&#9888; ' . number_format($st["f_$c"]) : '<span class="hint">0</span>' ?></td>
                    <td class="num"><?= $st["b_$c"] ? '&#9888; ' . number_format($st["b_$c"]) : '<span class="hint">0</span>' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <div class="table-wrap" style="max-height:260px; overflow:auto;">
        <table>
            <thead><tr><th>Exception</th><th class="num">Rows</th></tr></thead>
            <tbody>
            <?php if (!$exReasons): ?><tr><td colspan="2"><span class="badge badge-closed">&#10003; None</span> Every row has all mandatory fields filled and valid.</td></tr><?php endif; ?>
            <?php foreach (array_slice($exReasons, 0, 60, true) as $why => $n): ?>
                <tr><td><?= e($why) ?></td><td class="num"><?= number_format($n) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </div>
</div>

<div class="card">
    <nav class="pr-tabs" aria-label="Rows">
        <?php foreach ($VIEWS as $k => [$label]): ?>
            <a class="pr-tab<?= $show === $k ? ' is-active' : '' ?>" href="<?= e($qs(['show' => $k === 'all' ? null : $k, 'check' => null, 'page' => null])) ?>"><?= e($label) ?><small><?= number_format($viewCounts[$k]) ?></small></a>
        <?php endforeach; ?>
    </nav>
    <?php if ($check): ?>
        <p class="hint" style="margin-top:0;">Showing rows flagged for a duplicate <strong><?= e(strtolower(BDM_APPR_CHECKS[$check][1])) ?></strong> (<?= number_format($total) ?>).
            <a href="<?= e($qs(['check' => null, 'page' => null])) ?>">Show all <?= e(strtolower($VIEWS[$show][0])) ?></a></p>
    <?php endif; ?>

    <?php if (!$rows): ?>
        <p class="hint">No rows in this view.</p>
    <?php else: ?>
    <form method="post" action="<?= e($qs(['page' => $page > 1 ? $page : null])) ?>" id="decideForm">
        <?= csrf_field() ?>
        <?php if ($pendingOnPage): ?>
        <div class="appr-bulk">
            <label style="display:flex; gap:6px; align-items:center; margin:0;"><input type="checkbox" id="checkAll" style="width:auto;"> Select all on this page</label>
            <input type="text" name="note" maxlength="255" placeholder="Reason / note (optional, saved with the decision)">
            <button type="submit" name="action" value="approve" class="btn btn-sm">Approve into baseline</button>
            <button type="submit" name="action" value="reject" class="btn btn-secondary btn-sm">Reject</button>
            <span class="hint" id="selCount">0 selected</span>
        </div>
        <?php endif; ?>
        <div class="table-wrap">
        <table class="appr-table">
            <thead><tr><th></th><th>Row</th><th>Result</th><th>Phase</th><th>Beneficiary<?= pii_reveal_toggle() ?></th><th>Address</th><th>Devices</th><th>Dates</th><th>Installer / task</th><th>Issues</th><th>Decision</th></tr></thead>
            <tbody>
            <?php foreach ($rows as $r): $state = bdm_appr_row_state($r); $issues = bdm_appr_issues($r); ?>
                <tr class="row-flag-<?= $state ?>">
                    <td><?php if ($r['decision'] === 'pending'): ?><input type="checkbox" name="ids[]" value="<?= (int)$r['id'] ?>" class="rowCheck" style="width:auto;" aria-label="Select row <?= (int)$r['source_row'] ?>"><?php endif; ?></td>
                    <td class="num"><?= (int)$r['source_row'] ?></td>
                    <td><?= $state === 'clean' ? '<span class="badge badge-closed">&#10003; Clean</span>' : ($state === 'exception' ? '<span class="badge badge-overdue">&#9888; Exception</span>' : '<span class="badge badge-progress">&#9888; Duplicate</span>') ?>
                        <?php if ($state === 'exception' && ($r['dup_file'] || $r['dup_base'])): ?><div style="margin-top:3px;"><span class="badge badge-progress">&#9888; Duplicate</span></div><?php endif; ?></td>
                    <td><?= $r['phase'] === null ? '<span class="hint">' . e($r['phase_raw'] ?? '—') . '</span>' : ((int)$r['phase'] === BDM_APPR_BASELINE ? 'Baseline' : (int)$r['phase']) ?></td>
                    <td><strong><?= e(trim(($r['initials'] ?? '') . ' ' . ($r['beneficiary_name'] ?? ''))) ?: '<span class="hint">—</span>' ?></strong>
                        <div class="hint">ID <?= $r['id_number'] ? e(pii_id($r['id_number'])) : '—' ?></div><div class="hint"><?= e(pii_phone($r['contact_number'])) ?></div></td>
                    <td style="min-width:160px;"><?= e($r['address'] ?? '') ?></td>
                    <td class="stack">
                        <div><span>STB</span><?= e($r['stb_serial'] ?? '—') ?></div>
                        <div><span>Smart card</span><?= e($r['smart_card_number'] ?? '—') ?></div>
                        <div><span>LNB</span><?= e($r['lnb_serial'] ?? '—') ?></div>
                        <div><span>Dish</span><?= e($r['dish_serial'] ?? '—') ?></div>
                    </td>
                    <td class="stack">
                        <div><span>Completed</span><?= $r['completed_on'] ? e(format_date($r['completed_on'])) : e($r['completed_raw'] ?? '—') ?></div>
                        <div><span>Closed</span><?= $r['closed_on'] ? e(format_date($r['closed_on'])) : e($r['closed_raw'] ?? '—') ?></div>
                    </td>
                    <td><?= e($r['installer_name'] ?? '') ?><div class="hint"><?= e(implode(' · ', array_filter([$r['task_name'], $r['task_type'], $r['state']]))) ?></div></td>
                    <td>
                        <?php if ($issues): ?><ul class="appr-issues"><?php foreach ($issues as $i): ?><li><?= e($i) ?></li><?php endforeach; ?></ul><?php else: ?><span class="hint">None</span><?php endif; ?>
                        <?php if (!empty($matches[$r['id']])): ?>
                            <details class="appr-match"><summary>Where are the duplicates?</summary><ul>
                            <?php foreach ($matches[$r['id']] as $m): ?>
                                <li><strong><?= e($m['check']) ?> <?= e((string)$m['value']) ?></strong>:
                                    <?php if ($m['file']): ?>also on file row<?= count($m['file']) > 1 ? 's' : '' ?> <?= e(implode(', ', $m['file'])) ?><?= $m['base'] ? '; ' : '' ?><?php endif; ?>
                                    <?php if ($m['base']): ?>in the baseline:
                                        <?= e(implode('; ', array_map(fn($b) => 'Phase ' . $b['phase'] . ' ' . $b['full_name'] . ($b['agency'] ? ' (' . $b['agency'] . ', ' . $b['province'] . ')' : ($b['province'] ? ' (' . $b['province'] . ')' : '')) . ($b['installed_on'] ? ', installed ' . format_date($b['installed_on']) : ''), $m['base']))) ?>
                                    <?php endif; ?></li>
                            <?php endforeach; ?>
                            </ul></details>
                        <?php endif; ?>
                    </td>
                    <td><?php if ($r['decision'] === 'pending'): ?><span class="hint">Not decided</span>
                        <?php else: ?><span class="badge <?= $r['decision'] === 'rejected' ? 'badge-overdue' : 'badge-closed' ?>"><?= $r['decision'] === 'rejected' ? '&#10007;' : '&#10003;' ?> <?= e($DECISIONS[$r['decision']]) ?></span>
                            <div class="hint"><?= e(trim(($r['decided_by_name'] ?? '') . ', ' . format_datetime($r['decided_at']), ', ')) ?></div>
                            <?php if ($r['decision_note']): ?><div class="hint">“<?= e($r['decision_note']) ?>”</div><?php endif; ?>
                        <?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </form>
    <?php if ($pages > 1): ?>
        <div style="display:flex; gap:8px; align-items:center; margin-top:10px;">
            <?php if ($page > 1): ?><a class="btn btn-secondary btn-sm" href="<?= e($qs(['page' => $page - 1])) ?>">&larr; Previous</a><?php endif; ?>
            <span class="hint">Page <?= $page ?> of <?= $pages ?> (<?= number_format($total) ?> rows)</span>
            <?php if ($page < $pages): ?><a class="btn btn-secondary btn-sm" href="<?= e($qs(['page' => $page + 1])) ?>">Next &rarr;</a><?php endif; ?>
        </div>
    <?php endif; ?>
    <?php endif; ?>
</div>

<script>
(function () {
    var all = document.getElementById('checkAll'), boxes = document.querySelectorAll('.rowCheck'), count = document.getElementById('selCount');
    function update() { if (count) count.textContent = document.querySelectorAll('.rowCheck:checked').length + ' selected'; }
    if (all) all.addEventListener('change', function () { boxes.forEach(function (b) { b.checked = all.checked; }); update(); });
    boxes.forEach(function (b) { b.addEventListener('change', update); });
    var form = document.getElementById('decideForm');
    if (form) form.addEventListener('submit', function (ev) {
        var n = document.querySelectorAll('.rowCheck:checked').length, act = ev.submitter ? ev.submitter.value : '';
        if (!n) { ev.preventDefault(); alert('Tick at least one row first.'); return; }
        if (act === 'approve' && !confirm('Approve ' + n + ' row(s) and add them to the baseline, even though they were flagged?')) ev.preventDefault();
        if (act === 'reject' && !confirm('Reject ' + n + ' row(s)? They will stay out of the baseline.')) ev.preventDefault();
    });
})();
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
