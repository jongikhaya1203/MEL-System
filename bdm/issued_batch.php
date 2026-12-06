<?php
/**
 * BDM > Issued Stock > one imported file — its exceptions and duplicates, the
 * rows waiting for approval, and the decisions: add clean rows to the
 * issued-stock baseline, approve flagged rows into it, or reject them. CSV
 * export of any view doubles as the exception report.
 * See includes/bdm_issued.php.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/bdm_issued.php';
require_role(['admin', 'manager']);
require_once __DIR__ . '/../includes/privacy.php';
pii_revealed($pdo, 'bdm_issued_rows');

$user = current_user();
$id = (int)($_GET['id'] ?? 0);
$s = $pdo->prepare('SELECT b.*, u.full_name FROM bdm_issued_batches b LEFT JOIN users u ON u.id = b.imported_by WHERE b.id = ?');
$s->execute([$id]);
$batch = $s->fetch();
if (!$batch) {
    flash('error', 'That issued-stock file no longer exists.');
    redirect('/bdm/issued.php');
}

$VIEWS = [
    'all' => ['All rows', '1 = 1'],
    'awaiting' => ['Awaiting approval', "r.decision = 'pending' AND NOT " . BDM_ISS_CLEAN],
    'exceptions' => ['Exceptions', 'r.exception_count > 0'],
    'duplicates' => ['Duplicates', '(r.dup_file | r.dup_base) > 0'],
    'clean' => ['Clean', BDM_ISS_CLEAN],
    'baseline' => ['In baseline', "r.decision IN ('added', 'approved')"],
    'rejected' => ['Rejected', "r.decision = 'rejected'"],
];
$show = isset($VIEWS[$_GET['show'] ?? '']) ? $_GET['show'] : 'all';
$check = isset(BDM_ISS_CHECKS[$_GET['check'] ?? '']) ? $_GET['check'] : '';
$where = "r.batch_id = $id AND " . $VIEWS[$show][1] . ($check ? ' AND ((r.dup_file | r.dup_base) & ' . BDM_ISS_CHECKS[$check][0] . ') > 0' : '');
$qs = fn(array $extra = []) => '?' . http_build_query(array_filter(array_merge(['id' => $id, 'show' => $show === 'all' ? null : $show, 'check' => $check ?: null], $extra), fn($v) => $v !== null && $v !== ''));

// --- Decisions ---------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    set_time_limit(0);       // adding 200,000 clean rows to the baseline can take longer than the 2-minute default
    session_write_close();   // ...and mustn't block the user's other pages meanwhile; reopened before flash()
    $action = (string)($_POST['action'] ?? '');
    $ids = array_values(array_filter(array_map('intval', (array)($_POST['ids'] ?? []))));
    $note = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 255) ?: null;
    $pdo->beginTransaction();
    try {
        if ($action === 'add_clean') {
            bdm_iss_flag($pdo, $id, false); // the baseline may have changed since the file was checked
            $n = bdm_iss_add_to_baseline($pdo, $id, BDM_ISS_CLEAN, 'added', (int)$user['id']);
            $msg = $n ? number_format($n) . ' clean row(s) added to the issued-stock baseline.' : 'No clean rows were left to add.';
        } elseif ($action === 'approve' || $action === 'reject') {
            if (!$ids) {
                throw new RuntimeException('Tick at least one row first.');
            }
            if ($action === 'approve') {
                $n = bdm_iss_add_to_baseline($pdo, $id, 'r.id IN (' . implode(',', $ids) . ')', 'approved', (int)$user['id'], $note);
                $msg = number_format($n) . ' row(s) approved and added to the issued-stock baseline.';
            } else {
                $n = bdm_iss_reject($pdo, $id, $ids, (int)$user['id'], $note);
                $msg = number_format($n) . ' row(s) rejected; they stay out of the baseline.';
            }
        } elseif ($action === 'recheck') {
            $msg = 'Re-checked against the current issued-stock baseline.';
        } else {
            throw new RuntimeException('Unknown action.');
        }
        bdm_iss_flag($pdo, $id, false); // remaining rows now compare with the updated baseline
        bdm_iss_refresh_summary($pdo, $id);
        $pdo->commit();
        access_audit($pdo, 'bdm_issued_' . $action, (int)$user['id'], "Issued-stock file #$id: $msg");
        session_start();
        flash('success', $msg);
    } catch (Throwable $e) {
        $pdo->rollBack();
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        flash('error', $e instanceof RuntimeException ? $e->getMessage() : 'Nothing was changed: ' . $e->getMessage());
    }
    redirect('/bdm/issued_batch.php' . $qs());
}

// --- CSV export (exception report) --------------------------------------------
$DECISIONS = ['pending' => 'Not decided', 'added' => 'Added to baseline (clean)', 'approved' => 'Approved into baseline', 'rejected' => 'Rejected'];
$FIELDS = ['distribution_number', 'issue_raw', 'id_number', 'installer_name', 'stb_serial', 'dish_serial', 'box_type', 'source_file', 'stb_supplier', 'antenna_supplier'];
if (isset($_GET['export'])) {
    pii_log($pdo, 'export', 'bdm_issued_rows', null, null, "batch=$id · " . http_build_query($_GET));
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="bdm_issued_' . $id . '_' . $show . ($check ? '_' . $check : '') . '_' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, array_merge(['File row', 'Phase'], array_column(bdm_iss_columns(), 0), ['Check result', 'Issues', 'Decision', 'Decision note']));
    $rs = $pdo->query("SELECT r.* FROM bdm_issued_rows r WHERE $where ORDER BY r.source_row");
    while ($r = $rs->fetch()) {
        fputcsv($out, array_merge([$r['source_row'], bdm_iss_phase_label((int)$batch['phase'])], array_map(fn($f) => $r[$f], $FIELDS),
            [ucfirst(bdm_iss_row_state($r)), implode('; ', bdm_iss_issues($r)), $DECISIONS[$r['decision']], $r['decision_note']]));
    }
    exit;
}

// --- Page data -----------------------------------------------------------------
// Totals come from the file's stored summary (kept current on import and on every decision).
$st = bdm_iss_summary($pdo, $batch);
$viewCounts = ['all' => $st['total'], 'awaiting' => $st['awaiting'], 'exceptions' => $st['exceptions'], 'duplicates' => $st['duplicates'],
               'clean' => $st['clean'], 'baseline' => $st['added'] + $st['approved'], 'rejected' => $st['rejected']];
$exReasons = [];
foreach ($pdo->query("SELECT exceptions FROM bdm_issued_rows WHERE batch_id = $id AND exception_count > 0")->fetchAll(PDO::FETCH_COLUMN) as $json) {
    foreach (json_decode($json, true) ?: [] as $msg) {
        $parts = str_starts_with($msg, 'Missing: ') ? array_map(fn($f) => "$f is blank", explode(', ', substr($msg, 9))) : [preg_replace('/ "[^"]*"/', '', $msg)];
        foreach ($parts as $p) {
            $p = preg_replace('/^issue_date \d{2} \w{3} \d{4} /', 'issue_date ', $p);
            $exReasons[$p] = ($exReasons[$p] ?? 0) + 1;
        }
    }
}
arsort($exReasons);

$perPage = 50;
$total = $check ? (int)$pdo->query("SELECT COUNT(*) FROM bdm_issued_rows r WHERE $where")->fetchColumn() : $viewCounts[$show];
$pages = max(1, (int)ceil($total / $perPage));
$page = min($pages, max(1, (int)($_GET['page'] ?? 1)));
$rows = $pdo->query("SELECT r.*, u.full_name decided_by_name FROM bdm_issued_rows r LEFT JOIN users u ON u.id = r.decided_by
                     WHERE $where ORDER BY r.source_row LIMIT $perPage OFFSET " . (($page - 1) * $perPage))->fetchAll();
$matches = [];
foreach ($rows as $r) {
    if ($r['dup_file'] || $r['dup_base']) {
        $matches[$r['id']] = bdm_iss_matches($pdo, $r);
    }
}
$pendingOnPage = count(array_filter($rows, fn($r) => $r['decision'] === 'pending'));

$pageTitle = 'Issued Stock — ' . $batch['file_name'];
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
        <p class="subtitle"><?= e(BDM_ISS_STATUSES[$batch['install_status']][1] ?? 'Issued stock') ?> · <?= $batch['source_org'] ? 'from ' . e($batch['source_org']) . ' · ' : '' ?><?= e(bdm_iss_phase_label((int)$batch['phase'])) ?> · <?= $batch['mode'] === 'baseline' ? 'Updated the baseline' : 'Check only' ?>
            · imported <?= e(format_datetime($batch['imported_at'])) ?><?= $batch['full_name'] ? ' by ' . e($batch['full_name']) : '' ?></p>
    </div>
    <div class="actions-row" style="margin:0;">
        <a class="btn btn-secondary" href="<?= e($qs(['export' => 1])) ?>">Export <?= e(strtolower($VIEWS[$show][0])) ?> (CSV)</a>
        <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/bdm/issued.php?status=<?= e($batch['install_status']) ?>&amp;phase=<?= e((string)bdm_iss_phase_param((int)$batch['phase'])) ?>">All files</a>
    </div>
</div>

<div class="stats-grid">
    <div class="stat-tile"><div class="stat-num"><?= number_format($st['total']) ?></div><div class="stat-label">Rows in the file</div></div>
    <div class="stat-tile"><div class="stat-num"><?= number_format($st['clean']) ?></div><div class="stat-label">&#10003; Clean</div></div>
    <div class="stat-tile<?= $st['exceptions'] ? ' is-overdue' : '' ?>"><div class="stat-num"><?= number_format($st['exceptions']) ?></div><div class="stat-label"><?= $st['exceptions'] ? '&#9888; ' : '' ?>With exceptions</div></div>
    <div class="stat-tile<?= $st['duplicates'] ? ' is-overdue' : '' ?>"><div class="stat-num"><?= number_format($st['duplicates']) ?></div><div class="stat-label"><?= $st['duplicates'] ? '&#9888; ' : '' ?>Flagged as duplicates</div></div>
    <div class="stat-tile"><div class="stat-num"><?= number_format($st['added'] + $st['approved']) ?></div><div class="stat-label">In the baseline (<?= number_format($st['approved']) ?> approved)</div></div>
    <div class="stat-tile"><div class="stat-num"><?= number_format($st['awaiting']) ?></div><div class="stat-label">Awaiting approval</div></div>
    <?php if ($batch['install_status'] === 'installed'): ?><div class="stat-tile"><div class="stat-num"><?= number_format($st['promoted']) ?><?= $st['promotable'] > $st['promoted'] ? ' <small class="hint">of ' . number_format($st['promotable']) . '</small>' : '' ?></div><div class="stat-label">Moved from not installed to installed</div></div><?php endif; ?>
</div>

<?php if ($st['clean_pending']): ?>
<div class="card" style="display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap;">
    <div><strong><?= number_format($st['clean_pending']) ?> clean row(s)</strong> are not in the issued-stock baseline yet.
        <span class="hint">They are re-checked against the baseline first, so a row that has become a duplicate since the import is held back.</span></div>
    <form method="post" action="<?= e($qs()) ?>" data-busy="Adding the clean rows to the issued-stock baseline. A large file takes a minute or two.">
        <?= csrf_field() ?><input type="hidden" name="action" value="add_clean">
        <button type="submit" class="btn">Add clean rows to the baseline</button>
    </form>
</div>
<?php endif; ?>

<div class="card">
    <div style="display:flex; justify-content:space-between; gap:10px; flex-wrap:wrap; align-items:flex-start;">
        <h2 style="margin:0 0 10px;">What was flagged</h2>
        <form method="post" action="<?= e($qs()) ?>" data-busy="Re-checking every undecided row against the issued-stock baseline."><?= csrf_field() ?><input type="hidden" name="action" value="recheck">
            <button type="submit" class="btn btn-secondary btn-sm" title="Compare the undecided rows with the issued-stock baseline as it is now">Re-check against baseline</button></form>
    </div>
    <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap:16px;">
        <div class="table-wrap">
        <table>
            <thead><tr><th>Duplicate check</th><th class="num">In this file</th><th class="num">Already in baseline</th></tr></thead>
            <tbody>
            <?php foreach (BDM_ISS_CHECKS as $c => [, $label]): $any = $st["f_$c"] + $st["b_$c"]; ?>
                <tr>
                    <td><?= $any ? '<a href="' . e($qs(['show' => 'duplicates', 'check' => $c, 'page' => null])) . '">' . e($label) . '</a>' : e($label) ?></td>
                    <td class="num"><?= $st["f_$c"] ? '&#9888; ' . number_format($st["f_$c"]) : '<span class="hint">0</span>' ?></td>
                    <td class="num"><?= $st["b_$c"] ? '&#9888; ' . number_format($st["b_$c"]) : '<span class="hint">0</span>' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <div class="table-wrap" style="max-height:240px; overflow:auto;">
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
        <p class="hint" style="margin-top:0;">Showing rows flagged for a duplicate <strong><?= e(strtolower(BDM_ISS_CHECKS[$check][1])) ?></strong> (<?= number_format($total) ?>).
            <a href="<?= e($qs(['check' => null, 'page' => null])) ?>">Show all <?= e(strtolower($VIEWS[$show][0])) ?></a></p>
    <?php endif; ?>

    <?php if (!$rows): ?>
        <p class="hint">No rows in this view.</p>
    <?php else: ?>
    <form method="post" action="<?= e($qs(['page' => $page > 1 ? $page : null])) ?>" id="decideForm" data-busy="Saving your decision on the ticked rows.">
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
            <thead><tr><th></th><th>Row</th><th>Result</th><th>Distribution / issued</th><th>Beneficiary ID<?= pii_reveal_toggle() ?> / installer</th><th>Serials</th><th>Box type</th><th>Suppliers</th><th>Source file</th><th>Issues</th><th>Decision</th></tr></thead>
            <tbody>
            <?php foreach ($rows as $r): $state = bdm_iss_row_state($r); $issues = bdm_iss_issues($r); ?>
                <tr class="row-flag-<?= $state ?>">
                    <td><?php if ($r['decision'] === 'pending'): ?><input type="checkbox" name="ids[]" value="<?= (int)$r['id'] ?>" class="rowCheck" style="width:auto;" aria-label="Select row <?= (int)$r['source_row'] ?>"><?php endif; ?></td>
                    <td class="num"><?= (int)$r['source_row'] ?></td>
                    <td><?= $state === 'clean' ? '<span class="badge badge-closed">&#10003; Clean</span>' : ($state === 'exception' ? '<span class="badge badge-overdue">&#9888; Exception</span>' : '<span class="badge badge-progress">&#9888; Duplicate</span>') ?>
                        <?php if ($state === 'exception' && ($r['dup_file'] || $r['dup_base'])): ?><div style="margin-top:3px;"><span class="badge badge-progress">&#9888; Duplicate</span></div><?php endif; ?></td>
                    <td><strong><?= e($r['distribution_number'] ?? '—') ?></strong><div class="hint"><?= $r['issue_date'] ? e(format_date($r['issue_date'])) : e($r['issue_raw'] ?? '—') ?></div></td>
                    <td><?= $r['id_number'] ? e(pii_id($r['id_number'])) : '—' ?><div class="hint"><?= e($r['installer_name'] ?? '') ?></div></td>
                    <td class="stack"><div><span>STB</span><?= e($r['stb_serial'] ?? '—') ?></div><div><span>Dish</span><?= e($r['dish_serial'] ?? '—') ?></div></td>
                    <td><?= e($r['box_type'] ?? '—') ?></td>
                    <td class="stack"><div><span>STB</span><?= e($r['stb_supplier'] ?? '—') ?></div><div><span>Antenna</span><?= e($r['antenna_supplier'] ?? '—') ?></div></td>
                    <td><?= e($r['source_file'] ?? '—') ?><?php if ($r['promotes_id']): ?><div style="margin-top:4px;"><span class="badge badge-closed" title="This box is in the baseline as issued, not installed"><?= in_array($r['decision'], ['added', 'approved'], true) ? '&#10003; Moved to installed' : '&#8635; Moves stock to installed' ?></span></div><?php endif; ?></td>
                    <td>
                        <?php if ($issues): ?><ul class="appr-issues"><?php foreach ($issues as $i): ?><li><?= e($i) ?></li><?php endforeach; ?></ul><?php else: ?><span class="hint">None</span><?php endif; ?>
                        <?php if (!empty($matches[$r['id']])): ?>
                            <details class="appr-match"><summary>Where are the duplicates?</summary><ul>
                            <?php foreach ($matches[$r['id']] as $m): ?>
                                <li><strong><?= e($m['check']) ?> <?= e((string)$m['value']) ?></strong>:
                                    <?php if ($m['file']): ?>also on file row<?= count($m['file']) > 1 ? 's' : '' ?> <?= e(implode(', ', $m['file'])) ?><?= $m['base'] ? '; ' : '' ?><?php endif; ?>
                                    <?php if ($m['base']): ?>already issued:
                                        <?= e(implode('; ', array_map(fn($b) => bdm_iss_phase_label((int)$b['phase']) . ', ' . ($b['distribution_number'] ?? 'no distribution number')
                                            . ($b['issue_date'] ? ' on ' . format_date($b['issue_date']) : '') . ($b['installer_name'] ? ' to ' . $b['installer_name'] : '') . ' (' . strtolower(BDM_ISS_STATUSES[$b['install_status']][0] ?? '') . ')', $m['base']))) ?>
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
        if (act === 'approve' && !confirm('Approve ' + n + ' row(s) and add them to the issued-stock baseline, even though they were flagged?')) ev.preventDefault();
        if (act === 'reject' && !confirm('Reject ' + n + ' row(s)? They will stay out of the baseline.')) ev.preventDefault();
    });
})();
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
