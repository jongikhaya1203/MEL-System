<?php
/**
 * BDM > Reconciliation — follows every set-top box (and dish) serial from
 * Procurement to Issued Stock to installation, and shows what didn't make it
 * through: procured but not issued, issued but not installed, installed
 * without being issued or procured, plus phase and beneficiary mismatches.
 * See includes/bdm_reconciliation.php.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/bdm_reconciliation.php';
require_once __DIR__ . '/../includes/privacy.php';
require_role(['admin', 'manager']);

$TYPES = bdm_recon_types();
$type = isset($TYPES[$_GET['type'] ?? '']) ? $_GET['type'] : 'stb';
$T = $TYPES[$type];
$CATS = bdm_recon_categories($type);
$CHECKS = bdm_recon_checks();
$phase = isset(BDM_PHASES[(int)($_GET['phase'] ?? 0)]) ? (int)$_GET['phase'] : 0;
$cat = isset($CATS[$_GET['cat'] ?? '']) ? $_GET['cat'] : '';
$check = isset($CHECKS[$_GET['check'] ?? '']) ? $_GET['check'] : '';
$q = trim((string)($_GET['q'] ?? ''));
$qKey = $q !== '' ? bdm_key_serial($q) : null;
$qs = fn(array $extra = []) => '?' . http_build_query(array_filter(array_merge(['type' => $type === 'stb' ? null : $type, 'phase' => $phase ?: null,
    'cat' => $cat ?: null, 'check' => $check ?: null, 'q' => $q !== '' ? $q : null], $extra), fn($v) => $v !== null && $v !== ''));

// The reconciliation is read from a cached build (bdm_recon); rebuilding it reads every register,
// so it happens on request (button below, or cron/bdm_recon_rebuild.php), not on every page view.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'rebuild') {
    csrf_verify();
    set_time_limit(0);
    session_write_close();
    try {
        $secs = bdm_recon_rebuild($pdo, $type, (int)current_user()['id']);
        flash('success', $T['label'] . " reconciliation rebuilt in $secs seconds.");
    } catch (RuntimeException $ex) {
        flash('error', $ex->getMessage());
    }
    redirect('/bdm/reconciliation.php' . $qs());
}
$meta = bdm_recon_meta($pdo, $type);
$stale = $meta['gen'] && $meta['signature'] !== bdm_recon_signature($pdo);
$R = bdm_recon_from($type, (int)$meta['gen']);
$rebuildForm = fn(string $label) => '<form method="post" style="display:inline;" onsubmit="this.querySelector(\'button\').disabled=true; this.querySelector(\'button\').textContent=\'Rebuilding… (a few minutes)\';">'
    . csrf_field() . '<input type="hidden" name="action" value="rebuild"><button type="submit" class="btn btn-sm">' . e($label) . '</button></form>';
$phaseSql = $phase ? '(r.phases & ' . (1 << ($phase - 1)) . ') > 0' : '1 = 1';
$listWhere = $phaseSql . ($cat ? ' AND r.code = ' . $pdo->quote($cat) : '') . ($check ? ' AND ' . $CHECKS[$check][1] : '')
    . ($q !== '' ? ' AND r.k LIKE ' . $pdo->quote('%' . ($qKey ?? strtoupper(preg_replace('/[^a-z0-9]/i', '', $q))) . '%') : '');
$stageNames = array_keys($T['stages']);

// --- CSV export of the current list ---------------------------------------------
if (isset($_GET['export']) && $meta['gen']) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="bdm_reconciliation_' . $type . ($phase ? "_phase$phase" : '') . ($cat ? "_$cat" : '') . ($check ? "_$check" : '') . '_' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, array_merge([$T['serial'], 'Result'], array_map('ucfirst', $stageNames), $T['stock'] ? ['In Stock on Hand'] : [], ['Cross-checks']));
    $last = '';
    do {
        $keys = $pdo->query("SELECT r.* FROM $R AND $listWhere AND r.k > " . $pdo->quote($last) . ' ORDER BY r.k LIMIT 1000')->fetchAll();
        $det = bdm_recon_details($pdo, $type, array_column($keys, 'k'));
        foreach ($keys as $r) {
            $serial = '';
            foreach ($stageNames as $s) {
                $serial = $serial ?: ($det[$s][$r['k']][0]['serial'] ?? '');
            }
            $flags = array_keys(array_filter($CHECKS, fn($c, $key) => bdm_recon_flag($r, $key), ARRAY_FILTER_USE_BOTH));
            fputcsv($out, array_merge([$serial ?: $r['k'], $CATS[$r['code']][0] ?? $r['code']],
                array_map(fn($s) => bdm_recon_describe($s, $det[$s][$r['k']] ?? []), $stageNames),
                $T['stock'] ? [$r['in_stock'] ? 'Yes' : 'No'] : [], [implode('; ', array_map(fn($f) => $CHECKS[$f][0], $flags))]));
            $last = $r['k'];
        }
    } while (count($keys) === 1000);
    exit;
}

/** "STB serial" stays as it is; "Antenna/dish serial" becomes "antenna/dish serial" mid-sentence. */
function bdm_recon_serial_lc(string $s): string
{
    return str_starts_with($s, 'STB') ? $s : lcfirst($s);
}

/** Whether a recon row trips a cross-check (same rules as bdm_recon_checks()'s SQL). */
function bdm_recon_flag(array $r, string $check): bool
{
    return match ($check) {
        'payment' => ((int)$r['pay_approved'] + (int)$r['paid']) > 0 && $r['code'] !== '111',
        'phase' => $r['phase_lo'] !== null && $r['phase_lo'] !== $r['phase_hi'],
        'beneficiary' => $r['iss_id'] !== null && $r['inst_id'] !== null && $r['iss_id'] !== $r['inst_id'],
        'repeat' => $r['procured'] > 1 || $r['issued'] > 1 || $r['installed'] > 1,
    };
}

// --- Figures -------------------------------------------------------------------
$tot = $pdo->query("SELECT COUNT(*) serials, SUM(r.procured > 0) procured, SUM(r.issued > 0) issued, SUM(r.installed > 0) installed,
                           SUM(r.code = '111') reconciled, SUM(r.code = '100' AND r.in_stock > 0) proc_in_stock
                    FROM $R AND $phaseSql")->fetch();
$tot = array_map('intval', $tot);
$byCat = $pdo->query("SELECT r.code, COUNT(*) n FROM $R AND $phaseSql GROUP BY r.code")->fetchAll(PDO::FETCH_KEY_PAIR);
$checkCounts = [];
foreach ($CHECKS as $key => [, $sql]) {
    $checkCounts[$key] = (int)$pdo->query("SELECT COUNT(*) FROM $R AND $phaseSql AND $sql")->fetchColumn();
}
$phaseCounts = [];
foreach (BDM_PHASES as $n => $l) {
    $phaseCounts[$n] = (int)$pdo->query("SELECT COUNT(*) FROM $R AND (r.phases & " . (1 << ($n - 1)) . ') > 0')->fetchColumn();
}
// By phase: how far each phase's serials got.
$byPhase = [];
foreach (BDM_PHASES as $n => $l) {
    $bit = 1 << ($n - 1);
    $byPhase[$n] = array_map('intval', $pdo->query("SELECT COUNT(*) serials, SUM(r.procured > 0) procured, SUM(r.issued > 0) issued, SUM(r.installed > 0) installed,
                                                    SUM(r.code = '111') reconciled FROM $R AND (r.phases & $bit) > 0")->fetch());
}

// --- List ----------------------------------------------------------------------------
$perPage = 50;
$total = (int)$pdo->query("SELECT COUNT(*) FROM $R AND $listWhere")->fetchColumn();
$pages = max(1, (int)ceil($total / $perPage));
$page = min($pages, max(1, (int)($_GET['page'] ?? 1)));
$rows = ($cat || $check || $q !== '') ? $pdo->query("SELECT r.* FROM $R AND $listWhere ORDER BY r.k LIMIT $perPage OFFSET " . (($page - 1) * $perPage))->fetchAll() : [];
$det = bdm_recon_details($pdo, $type, array_column($rows, 'k'));
$statusIcon = ['good' => '&#10003;', 'info' => '&#8505;', 'warning' => '&#9888;', 'serious' => '&#9888;', 'critical' => '&#10007;'];
$pct = fn($n, $d) => $d ? round($n / $d * 100) . '%' : '—';

$pageTitle = 'BDM Reconciliation';
include __DIR__ . '/../includes/header.php';
?>
<style>
.pr-tabs { display: flex; flex-wrap: wrap; gap: 6px; margin: 0 0 14px; }
.pr-tab { padding: 7px 14px; border: 1px solid var(--border); border-radius: 999px; background: #fff; color: var(--text); text-decoration: none; font-size: 13.5px; }
.pr-tab:hover { border-color: var(--orange); }
.pr-tab.is-active { background: var(--brand); border-color: var(--brand); color: #fff; }
.pr-tab small { opacity: .75; margin-left: 4px; }
.num { text-align: right; font-variant-numeric: tabular-nums; }
.rc-flow { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 12px; margin-bottom: 18px; }
.rc-stage { border: 1px solid var(--border); border-radius: 6px; padding: 12px 14px; background: #fff; position: relative; }
.rc-stage .n { font-size: 24px; font-weight: 700; color: var(--brand); font-variant-numeric: tabular-nums; }
.rc-stage .lbl { font-size: 12px; text-transform: uppercase; letter-spacing: .04em; color: #5b6b78; }
.rc-bar { display: inline-block; height: 8px; background: var(--orange); border-radius: 0 4px 4px 0; vertical-align: middle; margin-right: 6px; min-width: 2px; }
.rc-status { display: inline-flex; gap: 5px; align-items: center; font-size: 12px; font-weight: 600; padding: 2px 9px; border-radius: 999px; white-space: nowrap; }
.rc-good { background: #e1f3ea; color: #0a5c3b; }
.rc-info { background: #e8f0fb; color: #1d4f91; }
.rc-warning { background: #fff2d6; color: #7a5200; }
.rc-serious { background: #fde7d9; color: #9a3412; }
.rc-critical { background: #fdecea; color: #a50e0e; }
.rc-table td { vertical-align: top; font-size: 13px; }
.rc-table td.stage { min-width: 200px; }
.rc-none { color: #a0a9b1; }
tr.is-active td { background: var(--gray-bg); }
</style>

<div class="page-header">
    <div>
        <h1>BDM Reconciliation</h1>
        <p class="subtitle">Follows every serial from Procurement to Issued Stock to installation, and shows what didn't make it through</p>
    </div>
    <div class="actions-row" style="margin:0;">
        <a class="btn btn-secondary" href="<?= e($qs(['export' => 1])) ?>">Export <?= $cat || $check || $q !== '' ? 'this list' : 'all ' . e(strtolower($T['label'])) ?> (CSV)</a>
    </div>
</div>

<nav class="pr-tabs" aria-label="Item type">
    <?php foreach ($TYPES as $key => $t): ?>
        <a class="pr-tab<?= $type === $key ? ' is-active' : '' ?>" href="<?= e($qs(['type' => $key === 'stb' ? null : $key, 'cat' => null, 'check' => null, 'page' => null])) ?>"><?= e($t['label']) ?> <small>by <?= e(bdm_recon_serial_lc($t['serial'])) ?></small></a>
    <?php endforeach; ?>
</nav>
<?php if (!$meta['gen']): ?>
    <div class="alert alert-warning">The <?= e(strtolower($T['label'])) ?> reconciliation hasn't been built yet. Building it reads every Procurement, Issued Stock and
        installation record and takes a few minutes. <?= $rebuildForm('Build it now') ?></div>
<?php elseif ($stale): ?>
    <div class="alert alert-warning">Built <?= e(format_datetime($meta['built_at'])) ?> (took <?= (int)$meta['build_seconds'] ?>s). Imports, decisions, payments or stock
        have changed since, so these figures may be out of date. <?= $rebuildForm('Rebuild now') ?></div>
<?php else: ?>
    <p class="hint">Up to date — built <?= e(format_datetime($meta['built_at'])) ?> from the current registers (took <?= (int)$meta['build_seconds'] ?>s). <?= $rebuildForm('Rebuild') ?></p>
<?php endif; ?>
<nav class="pr-tabs" aria-label="Phase">
    <a class="pr-tab<?= $phase === 0 ? ' is-active' : '' ?>" href="<?= e($qs(['phase' => null, 'page' => null])) ?>">All phases</a>
    <?php foreach (BDM_PHASES as $n => $label): ?>
        <a class="pr-tab<?= $phase === $n ? ' is-active' : '' ?>" href="<?= e($qs(['phase' => $n, 'page' => null])) ?>"><?= e($label) ?><small><?= number_format($phaseCounts[$n]) ?></small></a>
    <?php endforeach; ?>
</nav>

<?php if (!$tot['serials']): ?>
    <?php if ($meta['gen']): ?><div class="card">
        <p>No <?= e(strtolower($T['label'])) ?> to reconcile<?= $phase ? ' for ' . e(BDM_PHASES[$phase]) : '' ?> yet. Serials come from
            <a href="<?= APP_BASE_URL ?>/bdm/procurement.php">Procurement</a>, <a href="<?= APP_BASE_URL ?>/bdm/issued.php">Issued Stock</a> and installations
            (<a href="<?= APP_BASE_URL ?>/bdm/progress_import.php">Progress Report imports</a> and <a href="<?= APP_BASE_URL ?>/bdm/approvals.php">Approvals</a>).</p>
    </div><?php endif; ?>
<?php else: ?>

<div class="rc-flow">
    <div class="rc-stage"><div class="lbl">Serials found</div><div class="n"><?= number_format($tot['serials']) ?></div><div class="hint">in any register</div></div>
    <?php if (isset($T['stages']['procured'])): ?>
    <div class="rc-stage"><div class="lbl">Procured</div><div class="n"><?= number_format($tot['procured']) ?></div><div class="hint">Procurement</div></div>
    <?php endif; ?>
    <div class="rc-stage"><div class="lbl">Issued</div><div class="n"><?= number_format($tot['issued']) ?></div><div class="hint">Issued Stock</div></div>
    <div class="rc-stage"><div class="lbl">Installed</div><div class="n"><?= number_format($tot['installed']) ?></div><div class="hint">Installations</div></div>
    <div class="rc-stage"><div class="lbl">&#10003; Reconciled</div><div class="n"><?= $pct($tot['reconciled'], $tot['serials']) ?></div><div class="hint"><?= number_format($tot['reconciled']) ?> procured, issued and installed</div></div>
</div>

<div class="card">
    <h2>Where each serial got to<?= $phase ? ' — ' . e(BDM_PHASES[$phase]) : '' ?></h2>
    <p class="hint" style="margin-top:0;">Each <?= e(bdm_recon_serial_lc($T['serial'])) ?> is placed in exactly one row. Click a row to list the serials.</p>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Result</th><th>What it means</th><th class="num">Serials</th><th>Share</th></tr></thead>
        <tbody>
        <?php $maxCat = max(1, ...array_values($byCat ?: [0])); foreach ($CATS as $code => [$label, $what, $status]): $n = (int)($byCat[$code] ?? 0); ?>
            <tr<?= $cat === $code ? ' class="is-active"' : '' ?>>
                <td><?php if ($n): ?><a href="<?= e($qs(['cat' => $code, 'check' => null, 'page' => null])) ?>#list"><?php endif; ?><span class="rc-status rc-<?= $status ?>"><?= $statusIcon[$status] ?> <?= e($label) ?></span><?php if ($n): ?></a><?php endif; ?></td>
                <td class="hint" style="margin:0;"><?= e($what) ?><?= $code === '100' && $tot['proc_in_stock'] ? ' ' . number_format($tot['proc_in_stock']) . ' of them are in Stock on Hand.' : '' ?></td>
                <td class="num"><?= number_format($n) ?></td>
                <td style="white-space:nowrap;"><span class="rc-bar" style="width:<?= round($n / $maxCat * 140) ?>px;" aria-hidden="true"></span><?= $pct($n, $tot['serials']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>

<div class="card">
    <h2>Cross-checks</h2>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Check</th><th>What it means</th><th class="num">Serials</th></tr></thead>
        <tbody>
        <?php foreach ($CHECKS as $key => [$label, , $what]): $n = $checkCounts[$key]; ?>
            <tr<?= $check === $key ? ' class="is-active"' : '' ?>>
                <td><?php if ($n): ?><a href="<?= e($qs(['check' => $key, 'cat' => null, 'page' => null])) ?>#list"><span class="rc-status rc-serious">&#9888; <?= e($label) ?></span></a>
                    <?php else: ?><span class="rc-status rc-good">&#10003; <?= e($label) ?></span><?php endif; ?></td>
                <td class="hint"><?= e($what) ?></td>
                <td class="num"><?= number_format($n) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>

<div class="card">
    <h2>By phase</h2>
    <p class="hint" style="margin-top:0;">A serial counts in every phase it is recorded under, so a phase mismatch is counted in both phases.</p>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Phase</th><th class="num">Serials</th><?php if (isset($T['stages']['procured'])): ?><th class="num">Procured</th><?php endif; ?><th class="num">Issued</th><th class="num">Installed</th><th>Reconciled</th></tr></thead>
        <tbody>
        <?php foreach (BDM_PHASES as $n => $label): $p = $byPhase[$n]; ?>
            <tr<?= $phase === $n ? ' class="is-active"' : '' ?>>
                <td><a href="<?= e($qs(['phase' => $n, 'page' => null])) ?>"><?= e($label) ?></a></td>
                <td class="num"><?= number_format($p['serials']) ?></td>
                <?php if (isset($T['stages']['procured'])): ?><td class="num"><?= number_format($p['procured']) ?></td><?php endif; ?>
                <td class="num"><?= number_format($p['issued']) ?></td>
                <td class="num"><?= number_format($p['installed']) ?></td>
                <td><?= $p['serials'] ? '<span class="rc-bar" style="width:' . round($p['reconciled'] / $p['serials'] * 100) . 'px;" aria-hidden="true"></span>' . $pct($p['reconciled'], $p['serials']) . ' <span class="hint">(' . number_format($p['reconciled']) . ')</span>' : '<span class="hint">No serials</span>' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>
<?php endif; ?>

<div class="card" id="list">
    <div style="display:flex; justify-content:space-between; gap:10px; flex-wrap:wrap; align-items:flex-end;">
        <h2 style="margin:0;"><?= $cat ? e($CATS[$cat][0]) : ($check ? e($CHECKS[$check][0]) : 'Look up a serial') ?><?= ($cat || $check) && $phase ? ' — ' . e(BDM_PHASES[$phase]) : '' ?></h2>
        <form method="get" style="display:flex; gap:6px; align-items:flex-end;">
            <?php foreach (['type' => $type === 'stb' ? '' : $type, 'phase' => $phase ?: '', 'cat' => $cat, 'check' => $check] as $k => $v): if ($v === '' || $v === 0) continue; ?>
                <input type="hidden" name="<?= $k ?>" value="<?= e((string)$v) ?>">
            <?php endforeach; ?>
            <div class="field" style="margin:0;"><label for="q"><?= e($T['serial']) ?> contains</label><input type="text" id="q" name="q" value="<?= e($q) ?>" style="min-width:220px;"></div>
            <button type="submit" class="btn btn-secondary btn-sm">Search</button>
            <?php if ($cat || $check || $q !== ''): ?><a class="btn btn-secondary btn-sm" href="<?= e($qs(['cat' => null, 'check' => null, 'q' => null, 'page' => null])) ?>">Clear</a><?php endif; ?>
        </form>
    </div>
    <?php if (!$cat && !$check && $q === ''): ?>
        <p class="hint">Click a result or cross-check above, or search for a serial, to list the serials and where each was recorded.</p>
    <?php elseif (!$rows): ?>
        <p class="hint" style="margin-top:12px;">No serials match.</p>
    <?php else: ?>
        <p class="hint"><?= number_format($total) ?> serial(s).</p>
        <div class="table-wrap">
        <table class="rc-table">
            <thead><tr><th><?= e($T['serial']) ?></th><th>Result</th><?php foreach ($stageNames as $s): ?><th><?= e(ucfirst($s)) ?></th><?php endforeach; ?><?php if ($T['stock']): ?><th>Stock on Hand</th><?php endif; ?><th>Cross-checks</th></tr></thead>
            <tbody>
            <?php foreach ($rows as $r): [$cl, , $cs] = $CATS[$r['code']] ?? [$r['code'], '', 'info'];
                $serial = ''; foreach ($stageNames as $s) { $serial = $serial ?: ($det[$s][$r['k']][0]['serial'] ?? ''); }
                $flags = array_filter(array_keys($CHECKS), fn($c) => bdm_recon_flag($r, $c)); ?>
                <tr>
                    <td style="font-family:Consolas,monospace; white-space:nowrap;"><a href="<?= APP_BASE_URL ?>/bdm/serial.php?s=<?= e(urlencode($serial ?: $r['k'])) ?>" title="Full history of this serial"><strong><?= e($serial ?: $r['k']) ?></strong></a></td>
                    <td><span class="rc-status rc-<?= $cs ?>"><?= $statusIcon[$cs] ?> <?= e($cl) ?></span></td>
                    <?php foreach ($stageNames as $s): $d = bdm_recon_describe($s, $det[$s][$r['k']] ?? []); ?>
                        <td class="stage"><?= $d !== '' ? e($d) : '<span class="rc-none">&mdash; not recorded</span>' ?></td>
                    <?php endforeach; ?>
                    <?php if ($T['stock']): ?><td><?= $r['in_stock'] ? '&#10003; In stock' : '<span class="rc-none">&mdash;</span>' ?></td><?php endif; ?>
                    <td><?= $flags ? implode(' ', array_map(fn($f) => '<span class="rc-status rc-serious">&#9888; ' . e($CHECKS[$f][0]) . '</span>', $flags)) : '<span class="rc-none">None</span>' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php if ($pages > 1): ?>
            <div style="display:flex; gap:8px; align-items:center; margin-top:10px;">
                <?php if ($page > 1): ?><a class="btn btn-secondary btn-sm" href="<?= e($qs(['page' => $page - 1])) ?>#list">&larr; Previous</a><?php endif; ?>
                <span class="hint">Page <?= $page ?> of <?= $pages ?></span>
                <?php if ($page < $pages): ?><a class="btn btn-secondary btn-sm" href="<?= e($qs(['page' => $page + 1])) ?>#list">Next &rarr;</a><?php endif; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
