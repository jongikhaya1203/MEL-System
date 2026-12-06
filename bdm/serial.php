<?php
/**
 * BDM > Serial history — everything recorded about one set-top box (or dish) serial, end to end:
 * Procurement -> Issued Stock -> approvals files -> installation -> payment (with its full
 * payment history) -> Stock on Hand, plus the checks that matter for paying for it: never
 * procured or issued, recorded twice, phase or beneficiary mismatch, payment holds.
 * Every register is indexed by serial key, so this reads live data (no cache).
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/bdm_approvals.php';
require_once __DIR__ . '/../includes/bdm_payments.php';
require_once __DIR__ . '/../includes/privacy.php';
require_role(['admin', 'manager']);

$s = trim((string)($_GET['s'] ?? ''));
$k = $s !== '' ? bdm_key_serial($s) : null;
$found = false;
$rec = ['procured' => [], 'issued' => [], 'approval' => [], 'installed' => [], 'events' => [], 'assets' => []];
$suggest = [];

if ($k) {
    $q = fn(string $sql) => (function () use ($pdo, $sql, $k) { $st = $pdo->prepare($sql); $st->execute(array_fill(0, substr_count($sql, '?'), $k)); return $st->fetchAll(); })();
    $rec['procured'] = $q('SELECT p.*, (p.stb_key = ?) AS as_stb FROM bdm_procurement p WHERE p.stb_key = ? OR p.dish_key = ? ORDER BY p.id');
    $rec['issued'] = $q('SELECT i.*, (i.stb_key = ?) AS as_stb FROM bdm_issued i WHERE i.stb_key = ? OR i.dish_key = ? ORDER BY i.id');
    $rec['approval'] = $q('SELECT r.*, (r.stb_key = ?) AS as_stb, b.file_name, b.agency, b.province AS batch_province, b.imported_at, u.full_name AS decided_by_name
                           FROM bdm_approval_rows r JOIN bdm_approval_batches b ON b.id = r.batch_id LEFT JOIN users u ON u.id = r.decided_by
                           WHERE r.stb_key = ? OR r.dish_key = ? ORDER BY r.id');
    $rec['installed'] = $q('SELECT i.*, (i.serial_key = ?) AS as_stb, ua.full_name AS approver, up.full_name AS payer
                            FROM bdm_installations i LEFT JOIN users ua ON ua.id = i.payment_approved_by LEFT JOIN users up ON up.id = i.paid_by
                            WHERE i.serial_key = ? OR i.dish_key = ? ORDER BY i.id');
    $rec['assets'] = $q('SELECT a.*, p.name AS product, p.sku FROM assets a LEFT JOIN asset_products p ON p.id = a.product_id WHERE a.serial_key = ? ORDER BY a.id');
    if ($rec['installed']) {
        $ids = implode(',', array_map('intval', array_column($rec['installed'], 'id')));
        $rec['events'] = $pdo->query("SELECT e.*, r.action, r.note, r.created_at, r.id AS run_id, u.full_name AS actor
                                      FROM bdm_payment_events e JOIN bdm_payment_runs r ON r.id = e.run_id LEFT JOIN users u ON u.id = r.actor_id
                                      WHERE e.installation_id IN ($ids) ORDER BY e.id")->fetchAll();
        // Live payment holds for the USAASA installations still awaiting approval.
        $holds = $pdo->query('SELECT i.id, ' . bdm_pay_hold_reasons_sql() . " h FROM bdm_installations i WHERE i.id IN ($ids) AND i.agency = 'USAASA' AND i.payment_status = 'pending'")
            ->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    $found = (bool)array_filter($rec);
    if (!$found && strlen($k) >= 4) {
        // Not an exact match: offer serials starting with what was typed (index range scans).
        foreach (['SELECT DISTINCT serial_number s FROM bdm_installations WHERE serial_key LIKE ?', 'SELECT DISTINCT stb_serial s FROM bdm_issued WHERE stb_key LIKE ?',
                     'SELECT DISTINCT stb_serial s FROM bdm_procurement WHERE stb_key LIKE ?'] as $sql) {
            $st = $pdo->prepare($sql . ' LIMIT 10');
            $st->execute([$k . '%']);
            $suggest = array_merge($suggest, $st->fetchAll(PDO::FETCH_COLUMN));
        }
        $suggest = array_slice(array_values(array_unique(array_filter($suggest))), 0, 10);
    }
    if ($rec['installed'] || $rec['issued'] || $rec['approval']) {
        pii_log($pdo, 'view', 'bdm_installations', null, count($rec['installed']), "serial history: $s");
    }
    pii_revealed($pdo, 'bdm_installations');
}

// --- What it adds up to ---------------------------------------------------------------------------
$asDish = $found && !array_filter(array_merge($rec['procured'], $rec['issued'], $rec['approval'], $rec['installed']), fn($r) => (int)$r['as_stb'] === 1) && !$rec['assets'];
$n = fn(string $st) => count($rec[$st]);
$approved = count(array_filter($rec['installed'], fn($r) => in_array($r['payment_status'], ['approved', 'paid'], true)));
$paid = count(array_filter($rec['installed'], fn($r) => $r['payment_status'] === 'paid'));
$inStock = count(array_filter($rec['assets'], fn($a) => $a['status'] === 'in_stock'));
$stages = [
    ['Procured', $n('procured'), 'Procurement'],
    ['Issued', $n('issued'), 'Issued Stock'],
    ['Installed', $n('installed'), 'Installations'],
    ['Approved for payment', $approved, 'USAASA payments'],
    ['Paid', $paid, 'USAASA payments'],
];
$flags = []; // [severity, text]
if ($found) {
    if ($n('installed') && !$n('procured') && !$asDish) {
        $flags[] = ['serious', 'Installed, but this serial is not in any Procurement file.'];
    }
    if ($n('installed') && !$n('issued')) {
        $flags[] = ['serious', 'Installed, but never recorded as issued to an installer.'];
    }
    if ($approved && (!$n('issued') || (!$n('procured') && !$asDish))) {
        $flags[] = ['critical', 'Approved for payment' . ($paid ? ' and paid' : '') . ' although the box was not fully reconciled (procured and issued).'];
    }
    foreach (['procured' => 'Procurement', 'issued' => 'Issued Stock', 'installed' => 'installations'] as $st => $label) {
        if ($n($st) > 1) {
            $flags[] = ['serious', "Recorded {$n($st)} times in $label."];
        }
    }
    $phases = array_unique(array_merge(array_column($rec['procured'], 'phase'), array_column($rec['issued'], 'phase'), array_column($rec['installed'], 'phase')));
    if (count($phases) > 1) {
        $flags[] = ['warning', 'Recorded under different phases: ' . implode(', ', array_map(fn($p) => bdm_appr_phase_label((int)$p), $phases)) . '.'];
    }
    $issIds = array_filter(array_column($rec['issued'], 'id_key'));
    $instIds = array_filter(array_map(fn($r) => strlen((string)$r['id_number']) >= 6 ? $r['id_number'] : null, $rec['installed']));
    if ($issIds && $instIds && !array_intersect($issIds, $instIds)) {
        $flags[] = ['serious', 'Issued against one beneficiary ID number, but installed at a different one.'];
    }
    foreach ($holds ?? [] as $instId => $h) {
        if ($h !== '') {
            $flags[] = ['warning', 'On payment hold: ' . implode('; ', bdm_pay_hold_labels($h)) . '.'];
        }
    }
    if (array_filter($rec['approval'], fn($r) => $r['decision'] === 'rejected') && $n('installed')) {
        $flags[] = ['warning', 'Rejected in an approvals file, but an installation with this serial exists.'];
    }
}
$sev = ['critical' => ['rc-critical', '&#10007;'], 'serious' => ['rc-serious', '&#9888;'], 'warning' => ['rc-warning', '&#9888;']];
$displaySerial = $rec['installed'][0]['serial_number'] ?? $rec['issued'][0]['stb_serial'] ?? $rec['procured'][0]['stb_serial'] ?? $s;
$decisionLabel = ['pending' => 'Awaiting decision', 'added' => 'Added (clean)', 'approved' => 'Approved', 'rejected' => 'Rejected'];

$pageTitle = 'Serial history';
include __DIR__ . '/../includes/header.php';
?>
<style>
.num { text-align: right; font-variant-numeric: tabular-nums; }
.sh-strip { display: flex; flex-wrap: wrap; gap: 0; margin: 4px 0 18px; }
.sh-step { flex: 1 1 140px; padding: 10px 14px; border: 1px solid var(--border); margin-left: -1px; background: #fff; }
.sh-step:first-child { border-radius: 6px 0 0 6px; margin-left: 0; }
.sh-step:last-child { border-radius: 0 6px 6px 0; }
.sh-step .lbl { font-size: 12px; text-transform: uppercase; letter-spacing: .04em; color: #5b6b78; }
.sh-step .st { font-size: 18px; font-weight: 700; margin-top: 2px; }
.sh-step.yes .st { color: #0a5c3b; }
.sh-step.no .st { color: #a0a9b1; }
.rc-status { display: inline-flex; gap: 5px; align-items: center; font-size: 12.5px; font-weight: 600; padding: 3px 10px; border-radius: 999px; }
.rc-warning { background: #fff2d6; color: #7a5200; }
.rc-serious { background: #fde7d9; color: #9a3412; }
.rc-critical { background: #fdecea; color: #a50e0e; }
.rc-good { background: #e1f3ea; color: #0a5c3b; }
.sh-table td { vertical-align: top; font-size: 13px; }
.mono { font-family: Consolas, monospace; }
</style>

<div class="page-header">
    <div>
        <h1>Serial history</h1>
        <p class="subtitle">One set-top box or dish, end to end: procured, issued, installed, approved, paid, in stock</p>
    </div>
    <div class="actions-row" style="margin:0;"><a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/bdm/reconciliation.php">Reconciliation</a></div>
</div>

<div class="card">
    <form method="get" style="display:flex; gap:8px; align-items:flex-end; flex-wrap:wrap;">
        <div class="field" style="margin:0; flex:1 1 280px; max-width:420px;"><label for="s">STB or dish serial number</label>
            <input type="text" id="s" name="s" value="<?= e($s) ?>" autofocus autocomplete="off" class="mono" placeholder="e.g. 251000086864BF"></div>
        <button type="submit" class="btn">Look up</button>
    </form>
    <?php if ($s !== '' && !$found): ?>
        <p style="margin-bottom:0;">No record of <strong class="mono"><?= e($s) ?></strong> in Procurement, Issued Stock, approvals files, installations or Stock on Hand.
            <?php if ($suggest): ?><br>Serials starting with it: <?php foreach ($suggest as $sg): ?><a class="mono" href="?s=<?= e(urlencode($sg)) ?>"><?= e($sg) ?></a> <?php endforeach; ?><?php endif; ?></p>
    <?php endif; ?>
</div>

<?php if ($found): ?>
<h2 class="mono" style="margin-bottom:4px;"><?= e($displaySerial) ?> <span class="hint" style="font-family:inherit; font-size:14px; font-weight:400;"><?= $asDish ? 'antenna/dish serial' : 'set-top box serial' ?></span></h2>
<div class="sh-strip">
    <?php foreach ($stages as [$label, $cnt, $where]): ?>
        <div class="sh-step <?= $cnt ? 'yes' : 'no' ?>" title="<?= e($where) ?>"><div class="lbl"><?= e($label) ?></div>
            <div class="st"><?= $cnt ? '&#10003;' . ($cnt > 1 ? " <small>×$cnt</small>" : '') : '&mdash;' ?></div></div>
    <?php endforeach; ?>
    <div class="sh-step <?= $inStock ? 'yes' : 'no' ?>" title="Stock on Hand"><div class="lbl">In stock</div><div class="st"><?= $inStock ? '&#10003;' : '&mdash;' ?></div></div>
</div>

<div class="card">
    <h2>Checks</h2>
    <?php if (!$flags): ?>
        <span class="rc-status rc-good">&#10003; Nothing unusual — every register agrees.</span>
    <?php else: ?>
        <div style="display:flex; flex-direction:column; gap:6px; align-items:flex-start;">
            <?php foreach ($flags as [$level, $text]): [$cls, $icon] = $sev[$level]; ?><span class="rc-status <?= $cls ?>"><?= $icon ?> <?= e($text) ?></span><?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<div class="card">
    <h2>Procurement <span class="hint">(<?= $n('procured') ?>)</span></h2>
    <?php if (!$rec['procured']): ?><p class="hint" style="margin:0;">Not in any procurement file.</p><?php else: ?>
    <div class="table-wrap"><table class="sh-table">
        <thead><tr><th>Phase</th><th>Recorded as</th><th>Supplier</th><th>From</th><th>File</th><th>Imported</th></tr></thead>
        <tbody><?php foreach ($rec['procured'] as $r): ?>
            <tr><td><?= e(bdm_appr_phase_label((int)$r['phase'])) ?></td><td><?= $r['as_stb'] ? 'STB ' . e($r['stb_serial']) : 'Dish ' . e((string)$r['dish_serial']) ?></td>
                <td><?= e((string)$r['supplier']) ?></td><td><?= e((string)$r['source_org']) ?></td><td><?= e((string)$r['source_file']) ?></td><td><?= e(format_datetime($r['imported_at'])) ?></td></tr>
        <?php endforeach; ?></tbody>
    </table></div><?php endif; ?>
</div>

<div class="card">
    <h2>Issued stock <span class="hint">(<?= $n('issued') ?>)</span></h2>
    <?php if (!$rec['issued']): ?><p class="hint" style="margin:0;">Never recorded as issued.</p><?php else: ?>
    <div class="table-wrap"><table class="sh-table">
        <thead><tr><th>Phase</th><th>Distribution no.</th><th>Issued on</th><th>To installer</th><th>Beneficiary ID<?= pii_reveal_toggle() ?></th><th>Reported</th><th>From / file</th></tr></thead>
        <tbody><?php foreach ($rec['issued'] as $r): ?>
            <tr><td><?= e(bdm_appr_phase_label((int)$r['phase'])) ?></td><td><?= e((string)$r['distribution_number']) ?></td>
                <td><?= $r['issue_date'] ? e(format_date($r['issue_date'])) : '—' ?></td><td><?= e((string)$r['installer_name']) ?></td>
                <td class="mono"><?= $r['id_number'] ? e(pii_id($r['id_number'])) : '—' ?></td>
                <td><?= $r['install_status'] === 'installed' ? 'Installed' : 'Not installed' ?></td><td><?= e((string)$r['source_org']) ?><div class="hint"><?= e((string)$r['source_file']) ?></div></td></tr>
        <?php endforeach; ?></tbody>
    </table></div><?php endif; ?>
</div>

<div class="card">
    <h2>Approvals files <span class="hint">(<?= $n('approval') ?>)</span></h2>
    <?php if (!$rec['approval']): ?><p class="hint" style="margin:0;">Not in any USAASA or Sentech approvals file.</p><?php else: ?>
    <div class="table-wrap"><table class="sh-table">
        <thead><tr><th>File</th><th>Agency</th><th>Phase</th><th>Beneficiary</th><th>Completed</th><th>Decision</th></tr></thead>
        <tbody><?php foreach ($rec['approval'] as $r): ?>
            <tr><td><a href="<?= APP_BASE_URL ?>/bdm/approval_batch.php?id=<?= (int)$r['batch_id'] ?>"><?= e($r['file_name']) ?></a><div class="hint">row <?= (int)$r['source_row'] ?> · <?= e(format_datetime($r['imported_at'])) ?></div></td>
                <td><?= e($r['agency']) ?></td><td><?= $r['phase'] !== null ? e(bdm_appr_phase_label((int)$r['phase'])) : '<span class="hint">' . e((string)$r['phase_raw']) . '</span>' ?></td>
                <td><?= e(trim(($r['initials'] ?? '') . ' ' . ($r['beneficiary_name'] ?? ''))) ?><div class="hint mono"><?= $r['id_number'] ? 'ID ' . e(pii_id($r['id_number'])) : '' ?></div></td>
                <td><?= $r['completed_on'] ? e(format_date($r['completed_on'])) : '—' ?></td>
                <td><?= e($decisionLabel[$r['decision']] ?? $r['decision']) ?><?= $r['decided_by_name'] ? '<div class="hint">' . e($r['decided_by_name']) . ($r['decided_at'] ? ', ' . e(format_datetime($r['decided_at'])) : '') . '</div>' : '' ?>
                    <?= $r['decision_note'] ? '<div class="hint">“' . e($r['decision_note']) . '”</div>' : '' ?></td></tr>
        <?php endforeach; ?></tbody>
    </table></div><?php endif; ?>
</div>

<div class="card">
    <h2>Installations and payment <span class="hint">(<?= $n('installed') ?>)</span></h2>
    <?php if (!$rec['installed']): ?><p class="hint" style="margin:0;">No installation recorded.</p><?php else: ?>
    <div class="table-wrap"><table class="sh-table">
        <thead><tr><th>Agency / phase</th><th>Beneficiary</th><th>Installed</th><th>Where</th><th>Installer</th><th>Payment</th></tr></thead>
        <tbody><?php foreach ($rec['installed'] as $r): [$pl] = PAY_STATUSES[$r['payment_status']] ?? [$r['payment_status']]; ?>
            <tr><td><?= e((string)$r['agency']) ?: '<span class="hint">—</span>' ?><div class="hint"><?= e(bdm_appr_phase_label((int)$r['phase'])) ?></div></td>
                <td><?= e($r['full_name']) ?><div class="hint mono"><?= $r['id_number'] ? 'ID ' . e(pii_id($r['id_number'])) : '' ?></div>
                    <?= $r['application_id'] ? '<div class="hint"><a href="' . APP_BASE_URL . '/indigent/view.php?id=' . (int)$r['application_id'] . '">Application</a></div>' : '' ?></td>
                <td><?= $r['installed_on'] ? e(format_date($r['installed_on'])) : '—' ?></td>
                <td><?= e(implode(', ', array_filter([$r['local_municipality'], $r['province']]))) ?></td>
                <td><?= e((string)$r['installer_name']) ?><div class="hint"><?= e((string)$r['installation_company']) ?></div></td>
                <td><?php if ($r['agency'] === 'USAASA'): ?><strong><?= e($pl) ?></strong>
                        <?= $r['approver'] ? '<div class="hint">Approved by ' . e($r['approver']) . ', ' . e(format_datetime($r['payment_approved_at'])) . '</div>' : '' ?>
                        <?= $r['payer'] ? '<div class="hint">Paid — marked by ' . e($r['payer']) . ', ' . e(format_datetime($r['paid_at'])) . '</div>' : '' ?>
                        <?= $r['invoice_number'] ? '<div class="hint">Invoice ' . e($r['invoice_number']) . ($r['invoice_amount'] !== null ? ' · ' . e(bdm_pay_money((float)$r['invoice_amount'])) : '') . '</div>' : '' ?>
                        <div class="hint"><a href="<?= APP_BASE_URL ?>/bdm/payments.php?q=<?= e(urlencode((string)$r['serial_number'])) ?>&amp;history=<?= (int)$r['id'] ?>#history">Payments page</a></div>
                    <?php else: ?><span class="hint">Not paid through USAASA payments</span><?php endif; ?></td></tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <?php if ($rec['events']): ?>
        <h3 style="margin-top:14px;">Payment history</h3>
        <div class="table-wrap"><table class="sh-table">
            <thead><tr><th>When</th><th>Action</th><th>By</th><th>From → to</th><th>Note</th><th>Run</th></tr></thead>
            <tbody><?php foreach ($rec['events'] as $ev): ?>
                <tr><td><?= e(format_datetime($ev['created_at'])) ?></td><td><?= e(PAY_ACTIONS[$ev['action']][2] ?? $ev['action']) ?>
                        <?php foreach (bdm_pay_hold_labels($ev['hold_reasons']) as $hl): ?><div class="hint">Overrode: <?= e($hl) ?></div><?php endforeach; ?></td>
                    <td><?= e($ev['actor'] ?? 'Unknown user') ?></td><td><?= e(PAY_STATUSES[$ev['from_status']][0]) ?> → <?= e(PAY_STATUSES[$ev['to_status']][0]) ?></td>
                    <td><?= $ev['note'] ? e($ev['note']) : '—' ?></td><td>#<?= (int)$ev['run_id'] ?></td></tr>
            <?php endforeach; ?></tbody>
        </table></div>
    <?php endif; ?>
    <?php endif; ?>
</div>

<div class="card">
    <h2>Stock on Hand <span class="hint">(<?= $n('assets') ?>)</span></h2>
    <?php if (!$rec['assets']): ?><p class="hint" style="margin:0;">Not captured in Stock on Hand.</p><?php else: ?>
    <div class="table-wrap"><table class="sh-table">
        <thead><tr><th>Asset tag</th><th>Product</th><th>Status / condition</th><th>Where</th><th>Captured</th><th>Last audit</th></tr></thead>
        <tbody><?php foreach ($rec['assets'] as $a): ?>
            <tr><td class="mono"><?= e($a['asset_tag']) ?></td><td><?= e((string)$a['product']) ?><div class="hint"><?= e((string)$a['sku']) ?></div></td>
                <td><?= e(ucfirst(str_replace('_', ' ', $a['status']))) ?><div class="hint"><?= e(ucfirst(str_replace('_', ' ', (string)$a['asset_condition']))) ?></div></td>
                <td><?= e(implode(', ', array_filter([$a['location_detail'], $a['local_municipality'], $a['province']]))) ?></td>
                <td><?= e((string)$a['captured_by_name']) ?><div class="hint"><?= $a['captured_on'] ? e(format_date($a['captured_on'])) : '' ?></div></td>
                <td><?= $a['last_audited_on'] ? e(format_date($a['last_audited_on'])) . '<div class="hint">' . e((string)$a['last_audit_outcome']) . '</div>' : '<span class="hint">Never</span>' ?></td></tr>
        <?php endforeach; ?></tbody>
    </table></div><?php endif; ?>
</div>
<?php endif; ?>

<?php include __DIR__ . '/../includes/footer.php'; ?>
