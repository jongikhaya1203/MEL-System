<?php
/**
 * BDM > Approvals > USAASA payment approvals — every installation that came
 * from a USAASA approvals file (bdm_installations.agency = 'USAASA'), per
 * Baseline and Phase 1-4, moves through:
 *   Awaiting payment approval -> Approved for payment -> Paid
 * Works on ticked installations or on every installation matching the filters
 * (phases can hold hundreds of thousands of rows).
 *
 * Controls (includes/bdm_payments.php): installations with a payment hold
 * (no or duplicate STB serial, duplicate ID number, duplicate invoice) are
 * skipped by "Approve for payment" — only an admin can override, per ticked
 * installation, with a reason; the approver can't also mark as paid; marking
 * paid and undoing need a note; every action is kept in an append-only history;
 * an action on everything matching the filters is confirmed on the server by
 * typing the number of installations it will change.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/bdm_approvals.php';
require_once __DIR__ . '/../includes/bdm_payments.php';
require_once __DIR__ . '/../includes/privacy.php';
require_role(['admin', 'manager']);
pii_revealed($pdo, 'bdm_installations');

$user = current_user();
$uid = (int)$user['id'];
$isAdmin = $user['role'] === 'admin';
$holdSql = bdm_pay_hold_sql();

// --- Filters -----------------------------------------------------------------------
$phaseGet = (string)($_GET['phase'] ?? '');
$phase = $phaseGet === 'baseline' ? BDM_APPR_BASELINE : (isset(BDM_PHASES[(int)$phaseGet]) ? (int)$phaseGet : null);
// 'held' = awaiting payment approval with at least one payment hold.
$status = isset(PAY_STATUSES[$_GET['status'] ?? '']) || ($_GET['status'] ?? '') === 'held' ? $_GET['status'] : '';
$province = in_array($_GET['province'] ?? '', sa_provinces(), true) ? $_GET['province'] : '';
$q = trim((string)($_GET['q'] ?? ''));
$phaseParam = $phase === null ? null : ($phase === BDM_APPR_BASELINE ? 'baseline' : $phase);
$qs = fn(array $extra = []) => '?' . http_build_query(array_filter(array_merge(['phase' => $phaseParam, 'status' => $status ?: null,
    'province' => $province ?: null, 'q' => $q !== '' ? $q : null], $extra), fn($v) => $v !== null && $v !== ''));

$where = ["i.agency = 'USAASA'"];
$params = [];
if ($phase !== null) {
    $where[] = 'i.phase = ?';
    $params[] = $phase;
}
if ($province) {
    $where[] = 'i.province = ?';
    $params[] = $province;
}
if ($q !== '') {
    $where[] = '(i.serial_number LIKE ? OR i.id_number LIKE ? OR i.full_name LIKE ?)';
    array_push($params, "%$q%", "%$q%", "%$q%");
}
$whereNoStatus = $where;
$paramsNoStatus = $params;
if ($status === 'held') {
    $where[] = "i.payment_status = 'pending' AND $holdSql";
} elseif ($status) {
    $where[] = 'i.payment_status = ?';
    $params[] = $status;
}
$whereSql = 'WHERE ' . implode(' AND ', $where);
$scopeLabel = implode(' · ', array_filter([$phase !== null ? bdm_appr_phase_label($phase) : 'All phases', $province, $q !== '' ? "search \"$q\"" : null]));

// --- Actions (ticked installations, or every one matching the filters) --------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    set_time_limit(0);
    $action = (string)($_POST['action'] ?? '');
    $note = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 255) ?: null;
    $back = '/bdm/payments.php' . $qs();
    if (!isset(PAY_ACTIONS[$action])) {
        flash('error', 'Choose what to do with the selected installations.');
        redirect($back);
    }
    [$from, $to, $label, $needsNote, $adminOnly, $tickedOnly] = PAY_ACTIONS[$action];
    $whole = ($_POST['scope'] ?? '') === 'filter';
    if ($adminOnly && !$isAdmin) {
        flash('error', "$label is restricted to an admin.");
        redirect($back);
    }
    if ($tickedOnly && $whole) {
        flash('error', "$label works on ticked installations only — check each one, tick it, and give the reason.");
        redirect($back);
    }
    if ($needsNote && mb_strlen((string)$note) < PAY_NOTE_MIN) {
        flash('error', "$label needs a note of at least " . PAY_NOTE_MIN . ' characters — '
            . ($action === 'paid' ? 'the payment reference (payment run, EFT or invoice reference).' : 'the reason, so the history shows why.'));
        redirect($back);
    }

    if ($whole) {
        $scopeSql = implode(' AND ', $whereNoStatus);
        $bind = $paramsNoStatus;
        $runScope = "Everything matching: $scopeLabel";
    } else {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])))));
        if (!$ids) {
            flash('error', 'Tick at least one installation first.');
            redirect($back);
        }
        $scopeSql = 'i.id IN (' . implode(',', $ids) . ')';
        $bind = [];
        $runScope = count($ids) . ' ticked installation(s) · ' . $scopeLabel;
    }

    $pv = bdm_pay_preview($pdo, $action, $scopeSql, $bind, $uid);
    $skipped = [];
    if ($action === 'approve' && $pv['held']) {
        $skipped[] = number_format($pv['held']) . ' on payment hold (see “Held — needs checking”)';
    }
    if ($action === 'approve_override' && $pv['at_step'] - $pv['eligible']) {
        $skipped[] = number_format($pv['at_step'] - $pv['eligible']) . ' with no payment hold (use “Approve for payment”)';
    }
    if ($action === 'paid' && $pv['own']) {
        $skipped[] = number_format($pv['own']) . ' you approved for payment yourself — another user must mark those as paid';
    }
    if ($pv['eligible'] === 0) {
        flash('error', 'Nothing changed — none of the selected installations can be moved by “' . $label . '”'
            . ($skipped ? ': ' . implode('; ', $skipped) . '.' : ' (none are ' . strtolower(PAY_STATUSES[$from][0]) . ').'));
        redirect($back);
    }

    // A whole-filter action is confirmed on the server: the user types the number it will change.
    if ($whole) {
        $typed = isset($_POST['confirm_count']) ? (int)preg_replace('/\D/', '', (string)$_POST['confirm_count']) : null;
        if ($typed !== $pv['eligible']) {
            $pageTitle = 'Confirm: ' . $label;
            include __DIR__ . '/../includes/header.php';
            ?>
            <div class="card" style="max-width:720px;">
                <h1 style="margin-top:0;">Confirm: <?= e($label) ?></h1>
                <?php if ($typed !== null): ?><div class="alert alert-error">The number typed doesn't match. Nothing was changed.</div><?php endif; ?>
                <table>
                    <tr><th style="width:45%;">Applies to</th><td><?= e($runScope) ?></td></tr>
                    <tr><th>Will move</th><td><strong><?= number_format($pv['eligible']) ?></strong> installation(s) from <em><?= e(PAY_STATUSES[$from][0]) ?></em> to <em><?= e(PAY_STATUSES[$to][0]) ?></em></td></tr>
                    <tr><th>Invoice total</th><td><?= e(bdm_pay_money($pv['amount'])) ?></td></tr>
                    <?php if ($skipped): ?><tr><th>Skipped</th><td><?= e(implode('; ', $skipped)) ?></td></tr><?php endif; ?>
                    <tr><th>Note</th><td><?= $note ? e($note) : '<span class="hint">None</span>' ?></td></tr>
                </table>
                <form method="post" action="<?= e($qs()) ?>" style="margin-top:14px;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="<?= e($action) ?>">
                    <input type="hidden" name="scope" value="filter">
                    <input type="hidden" name="note" value="<?= e((string)$note) ?>">
                    <div class="field">
                        <label for="confirm_count">Type <strong><?= number_format($pv['eligible']) ?></strong> to confirm</label>
                        <input type="text" id="confirm_count" name="confirm_count" inputmode="numeric" autocomplete="off" required autofocus style="max-width:220px;">
                    </div>
                    <button type="submit" class="btn"><?= e($label) ?> — <?= number_format($pv['eligible']) ?> installation(s)</button>
                    <a class="btn btn-secondary" href="<?= e(APP_BASE_URL . $back) ?>">Cancel</a>
                </form>
            </div>
            <?php
            include __DIR__ . '/../includes/footer.php';
            exit;
        }
    }

    session_write_close(); // a large update mustn't block the user's other pages (flash() reopens the session)
    try {
        $res = bdm_pay_run($pdo, $action, $scopeSql, $bind, $uid, $note, $runScope);
    } catch (RuntimeException $ex) {
        flash('error', $ex->getMessage());
        redirect($back);
    }
    access_audit($pdo, 'bdm_payment_' . $action, $uid, "$label: {$res['n']} USAASA installation(s) · run #{$res['run_id']} · $runScope"
        . ($note ? " · note: $note" : ''));
    flash('success', number_format($res['n']) . " installation(s): $label (run #{$res['run_id']}, invoice total " . bdm_pay_money($res['amount']) . ').'
        . ($skipped ? ' Skipped: ' . implode('; ', $skipped) . '.' : ''));
    redirect($back);
}

// --- CSV exports --------------------------------------------------------------------------
if (isset($_GET['export_run'])) {
    pii_log($pdo, 'export', 'bdm_installations', null, null, 'payment run #' . (int)$_GET['export_run']);
    $run =$pdo->prepare('SELECT r.*, u.full_name actor FROM bdm_payment_runs r LEFT JOIN users u ON u.id = r.actor_id WHERE r.id = ?');
    $run->execute([(int)$_GET['export_run']]);
    if (!$run = $run->fetch()) {
        http_response_code(404);
        exit('No such payment run.');
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="bdm_usaasa_payment_run_' . (int)$run['id'] . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Run', 'Action', 'By', 'At', 'Note', 'Phase', 'Beneficiary', 'ID number', 'STB serial', 'Province', 'Invoice number', 'Invoice amount', 'From', 'To', 'Holds overridden']);
    $s = $pdo->prepare('SELECT e.*, i.phase, i.full_name, i.id_number, i.serial_number, i.province, i.invoice_number
                        FROM bdm_payment_events e LEFT JOIN bdm_installations i ON i.id = e.installation_id WHERE e.run_id = ? ORDER BY e.id');
    $s->execute([(int)$run['id']]);
    while ($r = $s->fetch()) {
        fputcsv($out, [$run['id'], PAY_ACTIONS[$run['action']][2] ?? $run['action'], $run['actor'], $run['created_at'], $run['note'],
            $r['phase'] !== null ? bdm_appr_phase_label((int)$r['phase']) : '(installation deleted)', $r['full_name'], $r['id_number'], $r['serial_number'],
            $r['province'], $r['invoice_number'], $r['invoice_amount'], PAY_STATUSES[$r['from_status']][0], PAY_STATUSES[$r['to_status']][0],
            implode('; ', bdm_pay_hold_labels($r['hold_reasons']))]);
    }
    exit;
}
if (isset($_GET['export'])) {
    pii_log($pdo, 'export', 'bdm_installations', null, null, 'USAASA payments · ' . http_build_query($_GET));
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="bdm_usaasa_payments_' . ($phaseParam ?? 'all') . ($status ? "_$status" : '') . '_' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Phase', 'Beneficiary', 'ID number', 'STB serial', 'Province', 'Completed', 'Invoice number', 'Invoice amount', 'Payment status', 'Payment holds',
        'Approved for payment by', 'Approved at', 'Paid marked by', 'Paid at', 'Note']);
    $s = $pdo->prepare('SELECT i.phase, i.full_name, i.id_number, i.serial_number, i.province, i.installed_on, i.invoice_number, i.invoice_amount, i.payment_status,
                               ' . bdm_pay_hold_reasons_sql() . " holds, ua.full_name approver, i.payment_approved_at, up.full_name payer, i.paid_at, i.payment_note
                        FROM bdm_installations i LEFT JOIN users ua ON ua.id = i.payment_approved_by LEFT JOIN users up ON up.id = i.paid_by
                        $whereSql ORDER BY i.phase, i.id");
    $s->execute($params);
    while ($r = $s->fetch(PDO::FETCH_NUM)) {
        $r[0] = bdm_appr_phase_label((int)$r[0]);
        $r[8] = PAY_STATUSES[$r[8]][0];
        $r[9] = implode('; ', bdm_pay_hold_labels($r[9]));
        fputcsv($out, $r);
    }
    exit;
}

// --- Figures ----------------------------------------------------------------------------
// Per phase and status, within the province / search filter; 'held' = awaiting approval with a hold.
$cntWhere = array_filter($whereNoStatus, fn($w) => !str_starts_with($w, 'i.phase'));
$cntParams = array_values(array_filter($paramsNoStatus, fn($p, $k) => !($phase !== null && $k === 0), ARRAY_FILTER_USE_BOTH));
$s = $pdo->prepare("SELECT i.phase, i.payment_status, COUNT(*) n, SUM(i.payment_status = 'pending' AND $holdSql) held
                    FROM bdm_installations i WHERE " . implode(' AND ', $cntWhere) . ' GROUP BY i.phase, i.payment_status');
$s->execute($cntParams);
$grid = [];
$heldGrid = [];
foreach ($s as $r) {
    $grid[(int)$r['phase']][$r['payment_status']] = (int)$r['n'];
    $heldGrid[(int)$r['phase']] = ($heldGrid[(int)$r['phase']] ?? 0) + (int)$r['held'];
}
$phaseRows = [BDM_APPR_BASELINE => 'Baseline'] + BDM_PHASES;
$inScope = $phase === null ? $grid : [$phase => $grid[$phase] ?? []];
$tot = ['pending' => 0, 'approved' => 0, 'paid' => 0];
foreach ($inScope as $byStatus) {
    foreach ($byStatus as $st => $n) {
        $tot[$st] += $n;
    }
}
$all = array_sum($tot);
$heldTot = $phase === null ? array_sum($heldGrid) : ($heldGrid[$phase] ?? 0);

// --- One installation's payment history (?history=id) ----------------------------------------
$history = null;
if ($historyId = (int)($_GET['history'] ?? 0)) {
    $h = $pdo->prepare("SELECT i.id, i.full_name, i.serial_number, i.phase, " . bdm_pay_hold_reasons_sql() . " holds FROM bdm_installations i WHERE i.id = ? AND i.agency = 'USAASA'");
    $h->execute([$historyId]);
    if ($history = $h->fetch()) {
        $h = $pdo->prepare('SELECT e.*, r.action, r.note, r.created_at, r.id run_id, u.full_name actor
                            FROM bdm_payment_events e JOIN bdm_payment_runs r ON r.id = e.run_id LEFT JOIN users u ON u.id = r.actor_id
                            WHERE e.installation_id = ? ORDER BY e.id');
        $h->execute([$historyId]);
        $history['events'] = $h->fetchAll();
    }
}

// --- Recent payment runs ----------------------------------------------------------------------
$runs = $pdo->query('SELECT r.*, u.full_name actor FROM bdm_payment_runs r LEFT JOIN users u ON u.id = r.actor_id ORDER BY r.id DESC LIMIT 15')->fetchAll();

// --- List ---------------------------------------------------------------------------------
$perPage = 50;
$c = $pdo->prepare("SELECT COUNT(*) FROM bdm_installations i $whereSql");
$c->execute($params);
$total = (int)$c->fetchColumn();
$pages = max(1, (int)ceil($total / $perPage));
$page = min($pages, max(1, (int)($_GET['page'] ?? 1)));
$s = $pdo->prepare("SELECT i.id, i.phase, i.full_name, i.id_number, i.serial_number, i.province, i.local_municipality, i.installed_on, i.payment_status,
                           i.payment_approved_at, i.payment_approved_by, i.paid_at, i.payment_note, ua.full_name approver, up.full_name payer,
                           IF(i.payment_status = 'pending', " . bdm_pay_hold_reasons_sql() . ", '') holds
                    FROM bdm_installations i LEFT JOIN users ua ON ua.id = i.payment_approved_by LEFT JOIN users up ON up.id = i.paid_by
                    $whereSql ORDER BY i.phase, i.id LIMIT $perPage OFFSET " . (($page - 1) * $perPage));
$s->execute($params);
$rows = $s->fetchAll();
$pct = fn($n, $d) => $d ? round($n / $d * 100) . '%' : '—';

$pageTitle = 'USAASA payment approvals';
include __DIR__ . '/../includes/header.php';
?>
<style>
.pr-tabs { display: flex; flex-wrap: wrap; gap: 6px; margin: 0 0 14px; }
.pr-tab { padding: 7px 14px; border: 1px solid var(--border); border-radius: 999px; background: #fff; color: var(--text); text-decoration: none; font-size: 13.5px; }
.pr-tab:hover { border-color: var(--orange); }
.pr-tab.is-active { background: var(--brand); border-color: var(--brand); color: #fff; }
.pr-tab small { opacity: .75; margin-left: 4px; }
.num { text-align: right; font-variant-numeric: tabular-nums; }
.pay-bar { display: flex; height: 10px; border-radius: 999px; overflow: hidden; background: #e9edf1; min-width: 140px; }
.pay-bar span { display: block; height: 100%; }
.pay-bar .s-approved { background: #f0a35e; }
.pay-bar .s-paid { background: var(--orange); }
.pay-bulk { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; padding: 10px 12px; background: var(--gray-bg); border: 1px solid var(--border); border-radius: 6px; margin-bottom: 10px; }
.pay-bulk input[type=text] { flex: 1 1 220px; max-width: 360px; }
.pay-filter { display: flex; flex-wrap: wrap; gap: 10px; align-items: flex-end; margin-bottom: 12px; }
.pay-filter .field { margin: 0; min-width: 180px; }
.pay-hold { display: inline-block; margin: 2px 4px 0 0; padding: 1px 7px; border-radius: 999px; background: #fdf3f3; border: 1px solid #e6b8b8; color: #9b2c2c; font-size: 12px; }
tr.is-active td { background: var(--gray-bg); }
</style>

<div class="page-header">
    <div>
        <h1>USAASA payment approvals</h1>
        <p class="subtitle">Installations from USAASA approvals files, tracked from approval for payment to paid, per Baseline and Phase 1–4</p>
    </div>
    <div class="actions-row" style="margin:0;">
        <a class="btn btn-secondary" href="<?= e($qs(['export' => 1])) ?>">Export this list (CSV)</a>
        <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/bdm/approvals.php">Approvals</a>
    </div>
</div>

<nav class="pr-tabs" aria-label="Phase">
    <a class="pr-tab<?= $phase === null ? ' is-active' : '' ?>" href="<?= e($qs(['phase' => null, 'page' => null])) ?>">Baseline and all phases<small><?= number_format(array_sum(array_map('array_sum', $grid))) ?></small></a>
    <?php foreach ($phaseRows as $n => $label): ?>
        <a class="pr-tab<?= $phase === $n ? ' is-active' : '' ?>" href="<?= e($qs(['phase' => $n === BDM_APPR_BASELINE ? 'baseline' : $n, 'page' => null])) ?>"><?= e($label) ?><small><?= number_format(array_sum($grid[$n] ?? [])) ?></small></a>
    <?php endforeach; ?>
</nav>

<div class="stats-grid">
    <div class="stat-tile"><div class="stat-num"><?= number_format($all) ?></div><div class="stat-label">USAASA installations<?= $phase !== null ? ' — ' . e(bdm_appr_phase_label($phase)) : '' ?></div></div>
    <?php foreach (PAY_STATUSES as $st => [$label]): ?>
        <a class="stat-tile" href="<?= e($qs(['status' => $st, 'page' => null])) ?>#list" style="text-decoration:none; color:inherit;"><div class="stat-num"><?= number_format($tot[$st]) ?></div><div class="stat-label"><?= e($label) ?> (<?= $pct($tot[$st], $all) ?>)</div></a>
    <?php endforeach; ?>
    <a class="stat-tile" href="<?= e($qs(['status' => 'held', 'page' => null])) ?>#list" style="text-decoration:none; color:inherit;"><div class="stat-num"><?= number_format($heldTot) ?></div><div class="stat-label">Held — needs checking before payment approval</div></a>
</div>

<?php if ($history): ?>
<div class="card" id="history">
    <h2>Payment history — <?= e($history['full_name']) ?> <span class="hint" style="font-family:Consolas,monospace;"><?= e($history['serial_number'] ?? '') ?></span></h2>
    <?php if ($history['holds']): ?><p><?php foreach (bdm_pay_hold_labels($history['holds']) as $hl): ?><span class="pay-hold"><?= e($hl) ?></span><?php endforeach; ?></p><?php endif; ?>
    <?php if (!$history['events']): ?>
        <p class="hint">No payment actions yet — awaiting payment approval since it was added.</p>
    <?php else: ?>
    <div class="table-wrap"><table>
        <thead><tr><th>When</th><th>Action</th><th>By</th><th>From → to</th><th>Note</th><th>Run</th></tr></thead>
        <tbody>
        <?php foreach ($history['events'] as $ev): ?>
            <tr>
                <td><?= e(format_datetime($ev['created_at'])) ?></td>
                <td><?= e(PAY_ACTIONS[$ev['action']][2] ?? $ev['action']) ?><?php foreach (bdm_pay_hold_labels($ev['hold_reasons']) as $hl): ?><div><span class="pay-hold">Overrode: <?= e($hl) ?></span></div><?php endforeach; ?></td>
                <td><?= e($ev['actor'] ?? 'Unknown user') ?></td>
                <td><?= e(PAY_STATUSES[$ev['from_status']][0]) ?> → <?= e(PAY_STATUSES[$ev['to_status']][0]) ?></td>
                <td><?= $ev['note'] ? e($ev['note']) : '<span class="hint">—</span>' ?></td>
                <td><a href="<?= e($qs(['export_run' => $ev['run_id']])) ?>">#<?= (int)$ev['run_id'] ?></a></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
    <a class="btn btn-secondary btn-sm" href="<?= e($qs(['history' => null])) ?>">Close</a>
</div>
<?php endif; ?>

<div class="card">
    <h2>Payment by phase<?= $province ? ' — ' . e($province) : '' ?></h2>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Phase</th><th class="num">Installations</th><th class="num">Awaiting approval</th><th class="num">of which held</th><th class="num">Approved for payment</th><th class="num">Paid</th><th>Progress</th></tr></thead>
        <tbody>
        <?php foreach ($phaseRows as $n => $label): $g = $grid[$n] ?? []; $t = array_sum($g); ?>
            <tr<?= $phase === $n ? ' class="is-active"' : '' ?>>
                <td><a href="<?= e($qs(['phase' => $n === BDM_APPR_BASELINE ? 'baseline' : $n, 'page' => null])) ?>"><?= e($label) ?></a></td>
                <td class="num"><?= number_format($t) ?></td>
                <td class="num"><?= number_format($g['pending'] ?? 0) ?></td>
                <td class="num"><?= number_format($heldGrid[$n] ?? 0) ?></td>
                <td class="num"><?= number_format($g['approved'] ?? 0) ?></td>
                <td class="num"><?= number_format($g['paid'] ?? 0) ?></td>
                <td><?php if ($t): ?>
                        <div class="pay-bar" title="<?= e(number_format($g['paid'] ?? 0) . ' paid, ' . number_format($g['approved'] ?? 0) . ' approved for payment, ' . number_format($g['pending'] ?? 0) . ' awaiting') ?>">
                            <span class="s-paid" style="width:<?= round(($g['paid'] ?? 0) / $t * 100, 1) ?>%"></span><span class="s-approved" style="width:<?= round(($g['approved'] ?? 0) / $t * 100, 1) ?>%"></span>
                        </div><span class="hint"><?= $pct($g['paid'] ?? 0, $t) ?> paid</span>
                    <?php else: ?><span class="hint">No USAASA installations</span><?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <p class="hint" style="margin-bottom:0;">Installations come from <a href="<?= APP_BASE_URL ?>/bdm/approvals.php">Approvals</a> files with agency USAASA, once they are in the baseline (added clean or approved).
        Darker bar: paid; lighter: approved for payment. <strong>Held</strong>: no STB serial, the STB serial, ID number or invoice is on another installation too,
        or the STB serial isn't on any <a href="<?= APP_BASE_URL ?>/bdm/procurement.php">procurement</a> record — these are skipped by
        “Approve for payment”; an admin can approve ticked ones with “Approve held (override)” and a reason.</p>
</div>

<div class="card" id="list">
    <form method="get" class="pay-filter">
        <?php if ($phaseParam !== null): ?><input type="hidden" name="phase" value="<?= e((string)$phaseParam) ?>"><?php endif; ?>
        <div class="field">
            <label for="status">Payment status</label>
            <select id="status" name="status" onchange="this.form.submit()">
                <option value="">All</option>
                <?php foreach (PAY_STATUSES as $st => [$label]): ?><option value="<?= $st ?>" <?= $status === $st ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
                <option value="held" <?= $status === 'held' ? 'selected' : '' ?>>Held — needs checking</option>
            </select>
        </div>
        <div class="field">
            <label for="province">Province</label>
            <select id="province" name="province" onchange="this.form.submit()">
                <option value="">All provinces</option>
                <?php foreach (sa_provinces() as $p): ?><option value="<?= e($p) ?>" <?= $province === $p ? 'selected' : '' ?>><?= e($p) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="field"><label for="q">STB serial, ID number or name</label><input type="text" id="q" name="q" value="<?= e($q) ?>"></div>
        <button type="submit" class="btn btn-secondary btn-sm">Search</button>
    </form>

    <?php if (!$rows): ?>
        <p class="hint">No USAASA installations match these filters.</p>
    <?php else: ?>
    <form method="post" action="<?= e($qs(['page' => $page > 1 ? $page : null])) ?>" id="payForm" data-busy="Updating the payment status.">
        <?= csrf_field() ?>
        <input type="hidden" name="scope" id="payScope" value="ids">
        <div class="pay-bulk">
            <label style="display:flex; gap:6px; align-items:center; margin:0; font-weight:600;"><input type="checkbox" id="checkAll" style="width:auto;"> Select all on this page</label>
            <span class="hint" id="selCount">0 selected</span>
            <?php if ($total > count($rows)): ?><button type="button" class="btn btn-secondary btn-sm" id="selectFilter" hidden>Select all <?= number_format($total) ?> matching the filters</button><?php endif; ?>
            <input type="text" name="note" id="payNote" maxlength="255" placeholder="Note — payment reference when marking paid, reason when undoing or overriding">
            <?php foreach (PAY_ACTIONS as $key => [, , $label, $needsNote, $adminOnly, $tickedOnly]): if ($adminOnly && !$isAdmin) { continue; } ?>
                <button type="submit" name="action" value="<?= $key ?>" class="btn btn-sm<?= str_starts_with($key, 'undo') || $tickedOnly ? ' btn-secondary' : '' ?>"
                        data-note="<?= $needsNote ? 1 : 0 ?>" data-ticked="<?= $tickedOnly ? 1 : 0 ?>"><?= e($label) ?></button>
            <?php endforeach; ?>
        </div>
        <p class="hint" style="margin-top:-4px;">Each action only changes installations at the right step. Held installations are skipped by <em>Approve for payment</em>;
            you can't mark as paid an installation you approved yourself; marking paid, undoing and overriding need a note. Every action is kept in the payment history below.</p>
        <div class="table-wrap">
        <table>
            <thead><tr><th></th><th>Phase</th><th>Beneficiary<?= pii_reveal_toggle() ?></th><th>STB serial</th><th>Location</th><th>Completed</th><th>Payment status</th><th>Approved for payment</th><th>Paid</th></tr></thead>
            <tbody>
            <?php foreach ($rows as $r): [$sl, $sb, $si] = PAY_STATUSES[$r['payment_status']]; ?>
                <tr>
                    <td><input type="checkbox" name="ids[]" value="<?= (int)$r['id'] ?>" class="rowCheck" style="width:auto;" aria-label="Select <?= e($r['full_name']) ?>"></td>
                    <td><?= e(bdm_appr_phase_label((int)$r['phase'])) ?></td>
                    <td><?= e($r['full_name']) ?><div class="hint">ID <?= $r['id_number'] ? e(pii_id($r['id_number'])) : '—' ?></div></td>
                    <td style="font-family:Consolas,monospace;"><?= $r['serial_number'] ? '<a href="' . APP_BASE_URL . '/bdm/serial.php?s=' . e(urlencode($r['serial_number'])) . '" title="Full history of this box">' . e($r['serial_number']) . '</a>' : '—' ?></td>
                    <td><?= e(implode(', ', array_filter([$r['local_municipality'], $r['province']]))) ?: '<span class="hint">—</span>' ?></td>
                    <td><?= $r['installed_on'] ? e(format_date($r['installed_on'])) : '<span class="hint">—</span>' ?></td>
                    <td><span class="badge <?= $sb ?>"><?= $si ?> <?= e($sl) ?></span>
                        <?php foreach (bdm_pay_hold_labels($r['holds']) as $hl): ?><div><span class="pay-hold"><?= e($hl) ?></span></div><?php endforeach; ?>
                        <?php if ($r['payment_note']): ?><div class="hint">“<?= e($r['payment_note']) ?>”</div><?php endif; ?>
                        <div><a class="hint" href="<?= e($qs(['history' => $r['id'], 'page' => $page > 1 ? $page : null])) ?>#history">History</a></div></td>
                    <td><?= $r['payment_approved_at'] ? e($r['approver'] ?? 'Unknown user') . ((int)$r['payment_approved_by'] === $uid ? ' <span class="hint">(you)</span>' : '') . '<div class="hint">' . e(format_datetime($r['payment_approved_at'])) . '</div>' : '<span class="hint">—</span>' ?></td>
                    <td><?= $r['paid_at'] ? e($r['payer'] ?? 'Unknown user') . '<div class="hint">' . e(format_datetime($r['paid_at'])) . '</div>' : '<span class="hint">—</span>' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </form>
    <?php if ($pages > 1): ?>
        <div style="display:flex; gap:8px; align-items:center; margin-top:10px;">
            <?php if ($page > 1): ?><a class="btn btn-secondary btn-sm" href="<?= e($qs(['page' => $page - 1])) ?>#list">&larr; Previous</a><?php endif; ?>
            <span class="hint">Page <?= $page ?> of <?= $pages ?> (<?= number_format($total) ?> installations)</span>
            <?php if ($page < $pages): ?><a class="btn btn-secondary btn-sm" href="<?= e($qs(['page' => $page + 1])) ?>#list">Next &rarr;</a><?php endif; ?>
        </div>
    <?php endif; ?>
    <?php endif; ?>
</div>

<div class="card" id="runs">
    <h2>Payment history — recent actions</h2>
    <?php if (!$runs): ?>
        <p class="hint">No payment actions yet.</p>
    <?php else: ?>
    <div class="table-wrap"><table>
        <thead><tr><th>Run</th><th>When</th><th>Action</th><th>By</th><th>Applies to</th><th class="num">Installations</th><th class="num">Invoice total</th><th>Note</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($runs as $run): ?>
            <tr>
                <td>#<?= (int)$run['id'] ?></td>
                <td><?= e(format_datetime($run['created_at'])) ?></td>
                <td><?= e(PAY_ACTIONS[$run['action']][2] ?? $run['action']) ?></td>
                <td><?= e($run['actor'] ?? 'Unknown user') ?></td>
                <td><?= e((string)$run['scope']) ?></td>
                <td class="num"><?= number_format((int)$run['installations']) ?></td>
                <td class="num"><?= e(bdm_pay_money((float)$run['invoice_total'])) ?></td>
                <td><?= $run['note'] ? e($run['note']) : '<span class="hint">—</span>' ?></td>
                <td><a class="btn btn-secondary btn-sm" href="<?= e($qs(['export_run' => $run['id']])) ?>">CSV</a></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <p class="hint" style="margin-bottom:0;">Kept permanently — undoing a step adds a new action here rather than erasing the earlier one.</p>
    <?php endif; ?>
</div>

<script>
(function () {
    var form = document.getElementById('payForm');
    if (!form) { return; }
    var all = document.getElementById('checkAll'), boxes = document.querySelectorAll('.rowCheck'), count = document.getElementById('selCount'),
        scope = document.getElementById('payScope'), selFilter = document.getElementById('selectFilter'), note = document.getElementById('payNote'),
        total = <?= (int)$total ?>, noteMin = <?= PAY_NOTE_MIN ?>;
    function n() { return document.querySelectorAll('.rowCheck:checked').length; }
    function update() {
        var whole = scope.value === 'filter', k = n();
        count.textContent = whole ? 'All ' + total.toLocaleString() + ' matching the filters selected' : k + ' selected';
        all.checked = k > 0 && k === boxes.length;
        if (selFilter) { selFilter.hidden = whole || k !== boxes.length; }
    }
    all.addEventListener('change', function () { boxes.forEach(function (b) { b.checked = all.checked; }); scope.value = 'ids'; update(); });
    boxes.forEach(function (b) { b.addEventListener('change', function () { scope.value = 'ids'; update(); }); });
    if (selFilter) { selFilter.addEventListener('click', function () { scope.value = 'filter'; update(); }); }
    form.addEventListener('submit', function (ev) {
        var btn = ev.submitter, act = btn ? btn.textContent.trim() : 'Update', whole = scope.value === 'filter', k = n();
        if (!whole && !k) { ev.preventDefault(); alert('Tick at least one installation first.'); return; }
        if (btn && btn.dataset.ticked === '1' && whole) { ev.preventDefault(); alert(act + ' works on ticked installations only.'); return; }
        if (btn && btn.dataset.note === '1' && note.value.trim().length < noteMin) {
            ev.preventDefault(); alert(act + ' needs a note of at least ' + noteMin + ' characters (payment reference or reason).'); note.focus(); return;
        }
        // A whole-filter action goes to a confirmation page that shows the count and invoice total.
        if (!whole && !confirm(act + ' — ' + k + ' ticked installation(s) that are at the right step?')) { ev.preventDefault(); }
    });
    update();
})();
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
