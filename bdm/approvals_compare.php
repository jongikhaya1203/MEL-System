<?php
/**
 * BDM > Approvals > Sentech against USAASA — compares what Sentech approved with
 * what USAASA approved, by province: the rows of each agency's approvals files
 * (bdm_approval_rows, any decision except "rejected"). Comparing the files, not
 * the baseline, matters: the same box approved by both agencies is held as a
 * duplicate in the baseline, so it would otherwise drop out of the comparison.
 * Rows are matched on the STB serial (spaces, dashes and letter case ignored).
 * For each province (the approvals file's province): approved by each agency,
 * in both, Sentech only, USAASA only, and boxes the two agencies placed in a
 * different province or phase. Optional phase filter (the row's phase).
 * Rows without an STB serial can't be matched and are counted apart.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/bdm_approvals.php';
require_once __DIR__ . '/../includes/bdm_appr_gap.php';
require_role(['admin', 'manager']);
require_once __DIR__ . '/../includes/privacy.php';

set_time_limit(300); // the first view after a change rebuilds the stored comparison
session_write_close();
// --- Filters -----------------------------------------------------------------------
$phaseGet = (string)($_GET['phase'] ?? '');
$phase = $phaseGet === 'baseline' ? BDM_APPR_BASELINE : (isset(BDM_PHASES[(int)$phaseGet]) ? (int)$phaseGet : null);
$phaseParam = $phase === null ? null : ($phase === BDM_APPR_BASELINE ? 'baseline' : $phase);
// What a drill-down lists: key => [label, condition on the comparison table c, what it means].
$CATS = [
    'both' => ['In both', 'c.u > 0 AND c.s > 0', 'Approved by USAASA and by Sentech — agreed.'],
    's_only' => ['Sentech only', 'c.s > 0 AND c.u = 0', 'Approved by Sentech, but not (yet) by USAASA.'],
    'u_only' => ['USAASA only', 'c.u > 0 AND c.s = 0', 'Approved by USAASA, but not in any Sentech approval.'],
    'prov_diff' => ['Different province', 'c.u > 0 AND c.s > 0 AND c.u_prov <> c.s_prov', 'In both, but USAASA and Sentech recorded different provinces.'],
    'phase_diff' => ['Different phase', 'c.u > 0 AND c.s > 0 AND c.u_phase <> c.s_phase', 'In both, but USAASA and Sentech recorded different phases.'],
];
$cat = isset($CATS[$_GET['cat'] ?? '']) ? $_GET['cat'] : '';
$province = in_array($_GET['province'] ?? '', sa_provinces(), true) || ($_GET['province'] ?? '') === 'none' ? $_GET['province'] : '';
// ?view=report: the gap analysis report (why USAASA does not agree with Sentech) and the installer watch list.
$view = ($_GET['view'] ?? '') === 'report' ? 'report' : '';
$qs = fn(array $extra = []) => '?' . http_build_query(array_filter(array_merge(['view' => $view ?: null, 'phase' => $phaseParam, 'cat' => $cat ?: null, 'province' => $province ?: null,
    'q' => trim((string)($_GET['q'] ?? '')) ?: null], $extra),
    fn($v) => $v !== null && $v !== ''));

// --- One row per STB serial approved by USAASA and/or Sentech --------------------------------
// Stored in bdm_approval_compare (built when first needed, cleared when approval data changes; ?refresh=1 rebuilds).
$builtAt = bdm_appr_compare_ensure($pdo, $phase, !empty($_GET['refresh']));
$cmp = 'bdm_approval_compare c WHERE c.phase_key = ' . $pdo->quote($phase === null ? 'any' : (string)$phase);

// --- Gap analysis report: exports -------------------------------------------------------------
if ($view === 'report' && isset($_GET['export'])) {
    pii_log($pdo, 'export', 'bdm_approval_compare');
    $export = (string)$_GET['export'];
    $installer = isset($_GET['installer']) ? (string)$_GET['installer'] : null;
    $slug = fn(string $s) => trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($s)), '-');
    $suffix = ($installer !== null ? '_' . $slug($installer) : '') . ($phaseParam !== null ? "_phase-$phaseParam" : '') . '_' . date('Ymd') . '.csv';
    $csv = function (string $name) use ($suffix) {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $name . $suffix . '"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        return $out;
    };
    if ($export === 'gaps') {
        bdm_appr_gap_export_gaps($pdo, $phase, $csv('sentech_gap_register'), $installer);
        exit;
    }
    if ($export === 'installer_rows' && $installer !== null) {
        bdm_appr_gap_export_installer_rows($pdo, $phase, $csv('installer_flagged_rows'), $installer);
        exit;
    }
    if ($export === 'installers') {
        [$gap] = bdm_appr_gap_report($pdo, $phase, $builtAt);
        $out = $csv('installer_submission_scorecard');
        $flagLabels = bdm_appr_gap_flags();
        fputcsv($out, ['Rank', 'Installer', 'Main provinces', 'Sentech rows', 'Agreed by USAASA', 'Not approved by USAASA', 'No STB serial', 'Not agreed %', 'Declined %',
            'Exceptions %', 'Shared STB %', 'Missing component serials %', 'Closed before completed %', 'Beneficiary with >1 STB %', 'Score (0-100)', 'Band',
            'On watch list (' . BDM_GAP_MIN_ROWS . '+ rows)', 'Main issues']);
        $rank = 0;
        foreach ($gap['installers'] as $i) {
            $p = fn($k) => round($i['rates'][$k] * 100, 1);
            fputcsv($out, [++$rank, $i['name'], implode(', ', $i['provinces']), $i['n'], $i['agreed'], $i['gap'], $i['no_serial'], $p('gap'), $p('declined'),
                $p('any_exception'), $p('s_shared'), $p('components'), $p('closed_before'), $p('multi_box'), $i['score'], bdm_appr_gap_band($i['score'])[0],
                $i['n'] >= BDM_GAP_MIN_ROWS ? 'Yes' : 'No (too few rows)', implode('; ', array_map(fn($k) => BDM_GAP_SCORE_LABELS[$k], $i['top']))]);
        }
        exit;
    }
}

// By province (the USAASA province where USAASA has it, else Sentech's).
$byProv = [];
foreach ($pdo->query("SELECT COALESCE(c.prov, 'none') p, SUM(c.u > 0) usaasa, SUM(c.s > 0) sentech, SUM(c.u > 0 AND c.s > 0) both_n,
                             SUM(c.s > 0 AND c.u = 0) s_only, SUM(c.u > 0 AND c.s = 0) u_only,
                             SUM(c.u > 0 AND c.s > 0 AND c.u_prov <> c.s_prov) prov_diff, SUM(c.u > 0 AND c.s > 0 AND c.u_phase <> c.s_phase) phase_diff
                      FROM $cmp GROUP BY p") as $r) {
    $byProv[$r['p']] = array_map('intval', $r);
}
$provRows = [];
foreach (array_merge(sa_provinces(), ['none']) as $p) {
    if (isset($byProv[$p]) || $p !== 'none') {
        $provRows[$p] = $byProv[$p] ?? ['usaasa' => 0, 'sentech' => 0, 'both_n' => 0, 's_only' => 0, 'u_only' => 0, 'prov_diff' => 0, 'phase_diff' => 0];
    }
}
$tot = array_fill_keys(['usaasa', 'sentech', 'both_n', 's_only', 'u_only', 'prov_diff', 'phase_diff'], 0);
foreach ($provRows as $r) {
    foreach ($tot as $k => $_) {
        $tot[$k] += $r[$k];
    }
}
// Approval rows without an STB serial can't be compared.
$noSerial = $pdo->prepare("SELECT b.agency, COUNT(*) FROM bdm_approval_rows r JOIN bdm_approval_batches b ON b.id = r.batch_id
    WHERE b.agency IN ('USAASA', 'Sentech') AND r.stb_key IS NULL AND r.decision <> 'rejected'" . ($phase !== null ? ' AND r.phase = ?' : '') . ' GROUP BY b.agency');
$noSerial->execute($phase !== null ? [$phase] : []);
$noSerial = $noSerial->fetchAll(PDO::FETCH_KEY_PAIR);

// Gap analysis report as a PowerPoint deck or a Word document (needs the province figures above).
if ($view === 'report' && in_array($_GET['export'] ?? '', ['pptx', 'docx'], true)) {
    require __DIR__ . '/../includes/bdm_appr_gap_prepare.php';
    require __DIR__ . '/../includes/bdm_appr_gap_' . $_GET['export'] . '.php';
    exit;
}

// --- Drill-down list -----------------------------------------------------------------------
// Optional serial search inside the list (compared as the normalised key: no spaces / dashes, upper case).
$serialQ = strtoupper(preg_replace('/[^a-z0-9]/i', '', (string)($_GET['q'] ?? '')));
$listWhere = $cat ? $CATS[$cat][1] . ($province ? ($province === 'none' ? ' AND c.prov IS NULL' : ' AND c.prov = ' . $pdo->quote($province)) : '')
    . ($serialQ !== '' ? ' AND c.k LIKE ' . $pdo->quote('%' . $serialQ . '%') : '') : '';
$perPage = 50;
$total = $listWhere ? (int)$pdo->query("SELECT COUNT(*) FROM $cmp AND $listWhere")->fetchColumn() : 0;
$pages = max(1, (int)ceil($total / $perPage));
$page = min($pages, max(1, (int)($_GET['page'] ?? 1)));
$details = function (array $keys) use ($pdo): array {
    if (!$keys) {
        return [];
    }
    $out = [];
    // Each agency's first approval row for the box, with its file, decision and (once in the baseline) USAASA payment status.
    $s = $pdo->query("SELECT r.stb_key k, b.agency, b.province, b.file_name, b.id batch_id, r.stb_serial serial_number, TRIM(CONCAT(COALESCE(r.initials, ''), ' ', COALESCE(r.beneficiary_name, ''))) full_name,
                             r.id_number, r.phase, r.completed_on installed_on, r.decision, i.payment_status
                      FROM bdm_approval_rows r JOIN bdm_approval_batches b ON b.id = r.batch_id LEFT JOIN bdm_installations i ON i.approval_row_id = r.id
                      WHERE b.agency IN ('USAASA', 'Sentech') AND r.decision <> 'rejected' AND r.stb_key IN (" . implode(',', array_map([$pdo, 'quote'], $keys)) . ') ORDER BY r.id');
    foreach ($s as $r) {
        $out[$r['k']][$r['agency']] ??= $r;
    }
    return $out;
};
$DECISIONS = ['pending' => 'not decided', 'added' => 'in baseline', 'approved' => 'approved into baseline'];
$describe = fn(?array $r) => $r ? ($r['phase'] !== null ? bdm_appr_phase_label((int)$r['phase']) : 'No phase') . ' · ' . $r['full_name'] . ($r['id_number'] ? ' · ID ' . $r['id_number'] : '')
    . ' · ' . $r['province'] . ($r['installed_on'] ? ' · completed ' . format_date($r['installed_on']) : '') . ' · ' . ($DECISIONS[$r['decision']] ?? $r['decision'])
    . ' (' . $r['file_name'] . ')' : '';

if (isset($_GET['export']) && $listWhere) {
    pii_log($pdo, 'export', 'bdm_approval_compare');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="bdm_sentech_vs_usaasa_' . $cat . ($province ? '_' . strtolower(str_replace(' ', '-', $province)) : '') . ($phaseParam !== null ? "_phase-$phaseParam" : '') . '_' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['STB serial', 'Result', 'USAASA', 'Sentech']);
    $last = '';
    do {
        $keys = $pdo->query("SELECT c.k FROM $cmp AND $listWhere AND c.k > " . $pdo->quote($last) . ' ORDER BY c.k LIMIT 1000')->fetchAll(PDO::FETCH_COLUMN);
        $det = $details($keys);
        foreach ($keys as $k) {
            $u = $det[$k]['USAASA'] ?? null;
            $s = $det[$k]['Sentech'] ?? null;
            fputcsv($out, [($u ?? $s)['serial_number'] ?? $k, $CATS[$cat][0], $describe($u), $describe($s)]);
            $last = $k;
        }
    } while (count($keys) === 1000);
    exit;
}
$keys = $listWhere ? $pdo->query("SELECT c.k FROM $cmp AND $listWhere ORDER BY c.k LIMIT $perPage OFFSET " . (($page - 1) * $perPage))->fetchAll(PDO::FETCH_COLUMN) : [];
$det = $details($keys);
$pct = fn($n, $d) => $d ? round($n / $d * 100) . '%' : '—';
$provLabel = fn($p) => $p === 'none' ? 'Province not recorded' : $p;

$pageTitle = 'Sentech against USAASA approvals';
include __DIR__ . '/../includes/header.php';
?>
<style>
.pr-tabs { display: flex; flex-wrap: wrap; gap: 6px; margin: 0 0 14px; }
.pr-tab { padding: 7px 14px; border: 1px solid var(--border); border-radius: 999px; background: #fff; color: var(--text); text-decoration: none; font-size: 13.5px; }
.pr-tab:hover { border-color: var(--orange); }
.pr-tab.is-active { background: var(--brand); border-color: var(--brand); color: #fff; }
.num { text-align: right; font-variant-numeric: tabular-nums; }
.cmp-bar { display: flex; height: 10px; border-radius: 999px; overflow: hidden; background: #e9edf1; min-width: 140px; }
.cmp-bar span { display: block; height: 100%; }
.cmp-bar .b-both { background: var(--orange); }
.cmp-bar .b-s { background: #f4c89e; }
.cmp-bar .b-u { background: #c9d3dc; }
.cmp-key { display: inline-flex; gap: 12px; flex-wrap: wrap; font-size: 12.5px; color: #46545f; }
.cmp-key i { display: inline-block; width: 10px; height: 10px; border-radius: 2px; margin-right: 4px; vertical-align: -1px; }
.cmp-table td a { text-decoration: none; }
tr.is-active td { background: var(--gray-bg); }
tr.total td { font-weight: 700; background: #f6f8fa; }
.cmp-list td { vertical-align: top; font-size: 13px; }
.cmp-none { color: #a0a9b1; }
</style>

<?php if ($view === 'report'): include __DIR__ . '/../includes/bdm_appr_gap_view.php'; else: ?>

<div class="page-header">
    <div>
        <h1>Sentech against USAASA approvals</h1>
        <p class="subtitle">What Sentech approved compared with what USAASA approved — rows of each agency's approvals files, matched by STB serial, per province</p>
    </div>
    <div class="actions-row" style="margin:0;">
        <a class="btn btn-primary" href="<?= e($qs(['view' => 'report', 'cat' => null, 'province' => null, 'q' => null, 'page' => null])) ?>">Gap analysis report</a>
        <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/bdm/approvals.php">Approvals</a>
        <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/bdm/payments.php">USAASA payments</a>
    </div>
</div>

<nav class="pr-tabs" aria-label="Phase">
    <a class="pr-tab<?= $phase === null ? ' is-active' : '' ?>" href="<?= e($qs(['phase' => null, 'page' => null])) ?>">Any phase</a>
    <?php foreach ([BDM_APPR_BASELINE => 'Baseline'] + BDM_PHASES as $n => $label): ?>
        <a class="pr-tab<?= $phase === $n ? ' is-active' : '' ?>" href="<?= e($qs(['phase' => $n === BDM_APPR_BASELINE ? 'baseline' : $n, 'page' => null])) ?>"><?= e($label) ?></a>
    <?php endforeach; ?>
</nav>

<div class="stats-grid">
    <div class="stat-tile"><div class="stat-num"><?= number_format($tot['usaasa']) ?></div><div class="stat-label">Approved by USAASA</div></div>
    <div class="stat-tile"><div class="stat-num"><?= number_format($tot['sentech']) ?></div><div class="stat-label">Approved by Sentech</div></div>
    <div class="stat-tile"><div class="stat-num"><?= number_format($tot['both_n']) ?></div><div class="stat-label">&#10003; In both (<?= $pct($tot['both_n'], $tot['usaasa'] + $tot['sentech'] - $tot['both_n']) ?> agree)</div></div>
    <div class="stat-tile<?= $tot['s_only'] ? ' is-overdue' : '' ?>"><div class="stat-num"><?= number_format($tot['s_only']) ?></div><div class="stat-label"><?= $tot['s_only'] ? '&#9888; ' : '' ?>Sentech only</div></div>
    <div class="stat-tile<?= $tot['u_only'] ? ' is-overdue' : '' ?>"><div class="stat-num"><?= number_format($tot['u_only']) ?></div><div class="stat-label"><?= $tot['u_only'] ? '&#9888; ' : '' ?>USAASA only</div></div>
</div>

<div class="card">
    <div style="display:flex; justify-content:space-between; gap:10px; flex-wrap:wrap; align-items:baseline;">
        <h2 style="margin:0 0 8px;">By province<?= $phase !== null ? ' — ' . e(bdm_appr_phase_label($phase)) : '' ?></h2>
        <span class="cmp-key"><span><i style="background:var(--orange)"></i>In both</span><span><i style="background:#f4c89e"></i>Sentech only</span><span><i style="background:#c9d3dc"></i>USAASA only</span></span>
    </div>
    <p class="hint" style="margin-top:0;">Click a number to list the boxes. A box is counted under the province of its USAASA approvals file (or Sentech's, if USAASA hasn't approved it). Rejected rows are left out.
        Figures as of <?= e(format_datetime($builtAt)) ?> (rebuilt automatically after imports and decisions) · <a href="<?= e($qs(['refresh' => 1, 'cat' => null, 'province' => null, 'page' => null])) ?>">Refresh now</a>.
        <?= $phase !== null ? 'Only installations recorded under ' . e(bdm_appr_phase_label($phase)) . ' are compared.' : '' ?></p>
    <div class="table-wrap">
    <table class="cmp-table">
        <thead><tr><th>Province</th><th class="num">USAASA</th><th class="num">Sentech</th><th class="num">In both</th><th class="num">Sentech only</th><th class="num">USAASA only</th>
            <th class="num">Different province</th><th class="num">Different phase</th><th>Agreement</th></tr></thead>
        <tbody>
        <?php foreach ($provRows as $p => $r): $union = $r['usaasa'] + $r['sentech'] - $r['both_n'];
            $cell = fn($key, $n, $warn = false) => $n ? '<a href="' . e($qs(['cat' => $key, 'province' => $p, 'page' => null])) . '#list">' . ($warn ? '&#9888; ' : '') . number_format($n) . '</a>' : '<span class="hint">0</span>'; ?>
            <tr<?= $province === $p ? ' class="is-active"' : '' ?>>
                <td><?= e($provLabel($p)) ?></td>
                <td class="num"><?= number_format($r['usaasa']) ?></td>
                <td class="num"><?= number_format($r['sentech']) ?></td>
                <td class="num"><?= $cell('both', $r['both_n']) ?></td>
                <td class="num"><?= $cell('s_only', $r['s_only'], true) ?></td>
                <td class="num"><?= $cell('u_only', $r['u_only'], true) ?></td>
                <td class="num"><?= $cell('prov_diff', $r['prov_diff'], true) ?></td>
                <td class="num"><?= $cell('phase_diff', $r['phase_diff'], true) ?></td>
                <td><?php if ($union): ?>
                        <div class="cmp-bar" title="<?= e(number_format($r['both_n']) . ' in both, ' . number_format($r['s_only']) . ' Sentech only, ' . number_format($r['u_only']) . ' USAASA only') ?>">
                            <span class="b-both" style="width:<?= round($r['both_n'] / $union * 100, 1) ?>%"></span><span class="b-s" style="width:<?= round($r['s_only'] / $union * 100, 1) ?>%"></span><span class="b-u" style="width:<?= round($r['u_only'] / $union * 100, 1) ?>%"></span>
                        </div><span class="hint"><?= $pct($r['both_n'], $union) ?> agree</span>
                    <?php else: ?><span class="hint">No approvals</span><?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
            <tr class="total">
                <td>All provinces</td>
                <td class="num"><?= number_format($tot['usaasa']) ?></td>
                <td class="num"><?= number_format($tot['sentech']) ?></td>
                <td class="num"><?= number_format($tot['both_n']) ?></td>
                <td class="num"><?= number_format($tot['s_only']) ?></td>
                <td class="num"><?= number_format($tot['u_only']) ?></td>
                <td class="num"><?= number_format($tot['prov_diff']) ?></td>
                <td class="num"><?= number_format($tot['phase_diff']) ?></td>
                <td><?= $pct($tot['both_n'], $tot['usaasa'] + $tot['sentech'] - $tot['both_n']) ?> agree</td>
            </tr>
        </tbody>
    </table>
    </div>
    <?php if ($noSerial): ?>
        <p class="hint" style="margin-bottom:0;">Approval rows not compared (no STB serial): <?= e(implode(', ', array_map(fn($a, $n) => number_format($n) . " $a", array_keys($noSerial), $noSerial))) ?> row(s).</p>
    <?php endif; ?>
</div>

<?php if ($cat): ?>
<div class="card" id="list">
    <div style="display:flex; justify-content:space-between; gap:10px; flex-wrap:wrap; align-items:flex-start;">
        <div>
            <h2 style="margin-bottom:4px;"><?= e($CATS[$cat][0]) ?><?= $province ? ' — ' . e($provLabel($province)) : '' ?><?= $phase !== null ? ' — ' . e(bdm_appr_phase_label($phase)) : '' ?></h2>
            <p class="hint" style="margin-top:0;"><?= e($CATS[$cat][2]) ?> <?= number_format($total) ?> box(es).</p>
        </div>
        <div style="display:flex; gap:6px; flex-wrap:wrap; align-items:flex-start;">
            <form method="get" action="#list" style="display:flex; gap:6px;">
                <?php foreach (['phase' => $phaseParam, 'cat' => $cat, 'province' => $province] as $hk => $hv): if ($hv === null || $hv === '') continue; ?>
                    <input type="hidden" name="<?= $hk ?>" value="<?= e((string)$hv) ?>">
                <?php endforeach; ?>
                <input type="text" name="q" value="<?= e((string)($_GET['q'] ?? '')) ?>" placeholder="Find an STB serial" style="width:180px;" aria-label="Find an STB serial">
                <button type="submit" class="btn btn-secondary btn-sm">Find</button>
            </form>
            <?php if ($total): ?><a class="btn btn-secondary btn-sm" href="<?= e($qs(['export' => 1, 'page' => null])) ?>">Export this list (CSV)</a><?php endif; ?>
            <a class="btn btn-secondary btn-sm" href="<?= e($qs(['cat' => null, 'province' => null, 'q' => null, 'page' => null])) ?>">Close</a>
        </div>
    </div>
    <?php if ($keys): ?>
    <div class="table-wrap">
    <table class="cmp-list">
        <thead><tr><th>STB serial</th><th>USAASA approval</th><th>Sentech approval</th><th>USAASA payment</th></tr></thead>
        <tbody>
        <?php foreach ($keys as $k): $u = $det[$k]['USAASA'] ?? null; $s = $det[$k]['Sentech'] ?? null; ?>
            <tr>
                <td style="font-family:Consolas,monospace; white-space:nowrap;"><strong><?= e(($u ?? $s)['serial_number'] ?? $k) ?></strong></td>
                <td><?= $u ? e($describe($u)) : '<span class="cmp-none">&mdash; not approved by USAASA</span>' ?></td>
                <td><?= $s ? e($describe($s)) : '<span class="cmp-none">&mdash; not in any Sentech approval</span>' ?></td>
                <td><?= $u ? e(['pending' => 'Awaiting payment approval', 'approved' => 'Approved for payment', 'paid' => 'Paid'][$u['payment_status']] ?? '') : '<span class="cmp-none">&mdash;</span>' ?></td>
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
<?php endif; ?>
<?php endif; // view ?>

<?php include __DIR__ . '/../includes/footer.php'; ?>
