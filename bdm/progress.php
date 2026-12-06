<?php
/**
 * BDM > Progress Report — installation progress for Phase 1, 2, 3 and 4 from
 * the imported beneficiary installations (bdm/progress_import.php), with
 * duplicate checks on serial numbers, ID numbers, beneficiary names,
 * addresses and invoices. See includes/bdm_progress.php.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/bdm_approvals.php'; // also loads bdm_progress.php; BDM_AGENCIES
require_role(['admin', 'manager']);
require_once __DIR__ . '/../includes/privacy.php';
pii_revealed($pdo, 'bdm_installations');

// Phase tabs: Phase 1-4 and Baseline (installations from before the phases, approved from Baseline
// approvals files; stored as phase 0). Here 5 stands for the Baseline tab, ?phase=baseline in links.
const PR_BASELINE_TAB = 5;
$PHASE_TABS = BDM_PHASES + [PR_BASELINE_TAB => 'Baseline'];
$phaseGet = (string)($_GET['phase'] ?? '');
$phase = $phaseGet === 'baseline' ? PR_BASELINE_TAB : (isset(BDM_PHASES[(int)$phaseGet]) ? (int)$phaseGet : 0);
$dbPhase = $phase === PR_BASELINE_TAB ? BDM_APPR_BASELINE : $phase;
$phaseParam = fn($p) => $p === PR_BASELINE_TAB ? 'baseline' : ($p ?: null);
$checks = bdm_dup_checks();
$dup = isset($checks[$_GET['dup'] ?? '']) ? $_GET['dup'] : '';
$area = bdm_area_from_request($_GET);
$areaLabel = bdm_area_label($area);
// Agency: USAASA / Sentech come from BDM Approvals files; 'none' = installations without one (Progress Report imports).
$agency = in_array($_GET['agency'] ?? '', BDM_AGENCIES, true) || ($_GET['agency'] ?? '') === 'none' ? $_GET['agency'] : '';
$agencyLabel = $agency === 'none' ? 'No agency recorded' : $agency;
$areaSql = bdm_area_condition($pdo, $area) . ($agency === 'none' ? ' AND agency IS NULL' : ($agency ? ' AND agency = ' . $pdo->quote($agency) : ''));
$scope = ($phase ? "phase = $dbPhase" : '1 = 1') . " AND $areaSql";
$dupScope = ($phase || $area['province'] || $agency) ? $scope : ''; // duplicate groups that touch the selection
$scopeLabel = ($phase ? $PHASE_TABS[$phase] : 'All phases') . ($agencyLabel ? ' · ' . $agencyLabel : '') . ($areaLabel ? ' · ' . $areaLabel : '');
$areaParams = array_filter(['agency' => $agency, 'province' => $area['province'], 'district_municipality' => $area['district'], 'local_municipality' => $area['local']]);
$agencyCounts = $pdo->query("SELECT COALESCE(agency, 'none') a, COUNT(*) n FROM bdm_installations GROUP BY a")->fetchAll(PDO::FETCH_KEY_PAIR);
// "By province" becomes "by district" / "by local municipality" / "by town" as the area narrows.
[$placeCol, $placeName] = $area['local'] ? ['town', 'town'] : ($area['district'] ? ['local_municipality', 'local municipality']
    : ($area['province'] ? ['district', 'district'] : ['province', 'province']));

// --- CSV exports -------------------------------------------------------------
$csvFields = ['phase' => 'Phase', 'agency' => 'Agency', 'reference_number' => 'Reference', 'full_name' => 'Beneficiary', 'id_number' => 'ID Number',
    'contact_number' => 'Cellphone', 'address' => 'Address', 'town' => 'Town', 'local_municipality' => 'Local Municipality',
    'district' => 'District', 'province' => 'Province', 'serial_number' => 'Serial Number', 'dish_serial' => 'Dish Serial', 'box_type' => 'Box Type',
    'installer_name' => 'Installer', 'installation_company' => 'Installation Company', 'task_id' => 'Task ID', 'installed_on' => 'Installation Date',
    'status' => 'Status', 'invoice_number' => 'Invoice Number', 'invoice_amount' => 'Invoice Amount', 'invoice_date' => 'Invoice Date'];
if (($_GET['export'] ?? '') !== '') {
    $isDup = $_GET['export'] === 'dup' && $dup;
    $name = $isDup ? "bdm_duplicate_{$dup}_" : 'bdm_installations_';
    pii_log($pdo, 'export', 'bdm_installations');
    header('Content-Type: text/csv; charset=utf-8');
    $areaSlug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(trim(($agency === 'none' ? 'no-agency' : $agency) . ' ' . ($area['local'] ?: $area['district'] ?: $area['province'])))), '-');
    header('Content-Disposition: attachment; filename="' . $name . ($phase ? ($phase === PR_BASELINE_TAB ? 'baseline_' : "phase{$phase}_") : 'all_') . ($areaSlug ? $areaSlug . '_' : '') . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    if ($isDup) {
        $col = $checks[$dup]['col'];
        $valid = $dup === 'id' ? "CHAR_LENGTH($col) >= 6" : "$col IS NOT NULL";
        $having = 'COUNT(*) > 1' . ($dupScope !== '' ? " AND SUM($dupScope) > 0" : '');
        fputcsv($out, array_merge(['Duplicate group', 'Records in group'], array_values($csvFields)));
        $s = $pdo->query("SELECT i.*, g.n FROM bdm_installations i
                          JOIN (SELECT $col k, COUNT(*) n FROM bdm_installations WHERE $valid GROUP BY $col HAVING $having) g ON i.$col = g.k
                          ORDER BY g.n DESC, i.$col, i.phase, i.installed_on");
        while ($r = $s->fetch()) {
            fputcsv($out, array_merge([$r[$col], $r['n']], array_map(fn($f) => $f === 'phase' ? bdm_appr_phase_label((int)$r[$f]) : $r[$f], array_keys($csvFields))));
        }
    } else {
        fputcsv($out, array_values($csvFields));
        $s = $pdo->query("SELECT * FROM bdm_installations WHERE $scope ORDER BY phase, installed_on, id");
        while ($r = $s->fetch()) {
            fputcsv($out, array_map(fn($f) => $f === 'phase' ? bdm_appr_phase_label((int)$r[$f]) : $r[$f], array_keys($csvFields)));
        }
    }
    exit;
}

// --- Figures -----------------------------------------------------------------
$flagged = '(' . implode(' OR ', array_map(fn($k) => 'COALESCE(' . bdm_dup_condition($k) . ', 0)', array_keys($checks))) . ')';
$k = $pdo->query("SELECT COUNT(*) total, COUNT(DISTINCT id_number) beneficiaries, SUM(application_id IS NOT NULL) matched,
                         COUNT(DISTINCT invoice_key) invoices, COALESCE(SUM(invoice_amount), 0) invoiced,
                         MIN(installed_on) first_on, MAX(installed_on) last_on, SUM($flagged) flagged
                  FROM bdm_installations i WHERE $scope")->fetch();
$overview = $pdo->query("SELECT phase, COUNT(*) total, COUNT(DISTINCT id_number) beneficiaries, COUNT(DISTINCT invoice_key) invoices,
                                COALESCE(SUM(invoice_amount), 0) invoiced, MIN(installed_on) first_on, MAX(installed_on) last_on,
                                SUM($flagged) flagged, MAX(imported_at) last_import
                         FROM bdm_installations i WHERE $areaSql GROUP BY phase")->fetchAll(PDO::FETCH_UNIQUE);
$maxPhase = max(1, ...array_map(fn($r) => (int)$r['total'], $overview ?: [['total' => 0]]));
$byPlace = $pdo->query("SELECT COALESCE(NULLIF($placeCol, ''), 'Not stated') label, COUNT(*) n FROM bdm_installations WHERE $scope GROUP BY label ORDER BY n DESC")->fetchAll();
if (in_array($placeCol, ['district', 'local_municipality'], true)) {
    // Files spell names differently ("Sekhukhune" / "Sekhukhune District Municipality"): merge under the official name.
    $official = [];
    foreach (sa_municipal_structure()[$area['province']] ?? [] as $row) {
        foreach ($placeCol === 'district' ? [$row['district']] : ($row['district'] === $area['district'] ? $row['locals'] : []) as $name) {
            $official[sa_municipality_key($name)] = $name;
        }
    }
    $merged = [];
    foreach ($byPlace as $r) {
        $key = $r['label'] === 'Not stated' ? "\0" : sa_municipality_key($r['label']);
        $merged[$key] = ['label' => $official[$key] ?? $merged[$key]['label'] ?? $r['label'], 'n' => ($merged[$key]['n'] ?? 0) + $r['n']];
    }
    $byPlace = array_values($merged);
    usort($byPlace, fn($a, $b) => $b['n'] <=> $a['n']);
}
if (count($byPlace) > 15) {
    $other = array_sum(array_column(array_slice($byPlace, 14), 'n'));
    $byPlace = array_merge(array_slice($byPlace, 0, 14), [['label' => 'Other ' . $placeName . 's', 'n' => $other]]);
}
$byMonth = $pdo->query("SELECT DATE_FORMAT(installed_on, '%Y-%m') m, COUNT(*) n FROM bdm_installations
                        WHERE $scope AND installed_on IS NOT NULL GROUP BY m ORDER BY m DESC LIMIT 24")->fetchAll();
$byMonth = array_reverse($byMonth);
$companies = $pdo->query("SELECT COALESCE(NULLIF(installation_company, ''), 'Not stated') label, COUNT(*) n FROM bdm_installations
                          WHERE $scope GROUP BY label ORDER BY n DESC")->fetchAll();
if (count($companies) > 8) {
    $other = array_sum(array_column(array_slice($companies, 7), 'n'));
    $companies = array_merge(array_slice($companies, 0, 7), [['label' => 'Other companies', 'n' => $other]]);
}
$dupSummary = [];
foreach ($checks as $key => $c) {
    $dupSummary[$key] = bdm_dup_summary($pdo, $key, $dupScope);
}

// --- Duplicate drill-down ----------------------------------------------------
$perPage = 25;
$page = max(1, (int)($_GET['page'] ?? 1));
$groups = $records = [];
$groupTotal = 0;
if ($dup) {
    [$groups, $groupTotal] = bdm_dup_groups($pdo, $dup, $dupScope, $perPage, ($page - 1) * $perPage);
    $records = bdm_dup_records($pdo, $dup, array_column($groups, 'k'));
}
// Installations in the drill-down that fall inside the selected phase / area are highlighted.
$inScope = [];
if ($dupScope !== '' && $records) {
    $ids = array_map('intval', array_column(array_merge(...array_values($records)), 'id'));
    $inScope = array_flip($pdo->query('SELECT id FROM bdm_installations WHERE id IN (' . implode(',', $ids) . ") AND $dupScope")->fetchAll(PDO::FETCH_COLUMN));
}
$pages = max(1, (int)ceil($groupTotal / $perPage));
$canImport = in_array(current_user()['role'], ['admin', 'manager'], true);
$qs = function (array $extra) use ($phase, $areaParams, $dup, $phaseParam): string {
    $p = array_merge(['phase' => $phase], $areaParams, ['dup' => $dup ?: null], $extra);
    if (array_key_exists('phase', $p)) {
        $p['phase'] = $p['phase'] === null ? null : $phaseParam((int)$p['phase']); // the Baseline tab is ?phase=baseline
    }
    return '?' . http_build_query(array_filter($p, fn($v) => $v !== null && $v !== ''));
};
$money = fn($v) => 'R ' . number_format((float)$v, 2);

/** Horizontal single-series bars (one hue); every bar has its value at the end and a hover title. */
function pr_hbars(array $rows, string $unit): string
{
    if (!$rows) {
        return '<p class="hint">No data yet.</p>';
    }
    $max = max(1, max(array_column($rows, 'n')));
    $html = '<div class="pr-hbars" role="list">';
    foreach ($rows as $r) {
        $pct = round($r['n'] / $max * 100, 1);
        $tip = e($r['label']) . ': ' . number_format($r['n']) . ' ' . $unit;
        $html .= '<div class="pr-hbar" role="listitem" title="' . $tip . '"><span class="pr-hbar-label">' . e($r['label']) . '</span>'
            . '<span class="pr-hbar-track"><span class="pr-hbar-fill" style="width:' . $pct . '%"></span></span>'
            . '<span class="pr-hbar-val">' . number_format($r['n']) . '</span></div>';
    }
    return $html . '</div>';
}

$pageTitle = 'BDM Progress Report';
include __DIR__ . '/../includes/header.php';
?>
<style>
.pr-tabs { display: flex; flex-wrap: wrap; gap: 6px; margin: 0 0 18px; }
.pr-tab { padding: 7px 14px; border: 1px solid var(--border); border-radius: 999px; background: #fff; color: var(--text); text-decoration: none; font-size: 13.5px; }
.pr-tab:hover { border-color: var(--orange); }
.pr-tab.is-active { background: var(--brand); border-color: var(--brand); color: #fff; }
.pr-tab small { opacity: .75; margin-left: 4px; }
.chart-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 16px; }
.chart-card { border: 1px solid var(--border); border-radius: 6px; padding: 14px; background: #fff; min-width: 0; }
.chart-card h3 { margin: 0 0 10px; font-size: 14px; color: var(--brand); }
.pr-hbars { display: grid; gap: 6px; }
.pr-hbar { display: grid; grid-template-columns: minmax(90px, 34%) 1fr auto; align-items: center; gap: 8px; font-size: 13px; }
.pr-hbar-label { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: #46545f; }
.pr-hbar-track { height: 14px; }
.pr-hbar-fill { display: block; height: 100%; min-width: 2px; background: var(--orange); border-radius: 0 4px 4px 0; }
.pr-hbar:hover .pr-hbar-fill { background: var(--orange-dark); }
.pr-hbar-val { color: var(--text); font-variant-numeric: tabular-nums; min-width: 3ch; text-align: right; }
.pr-cols { display: flex; align-items: flex-end; gap: 2px; height: 180px; border-bottom: 1px solid var(--border); padding-top: 18px; }
.pr-col { flex: 1; min-width: 6px; height: 100%; display: flex; align-items: flex-end; position: relative; }
.pr-col span { display: block; width: 100%; background: var(--orange); border-radius: 4px 4px 0 0; min-height: 2px; }
.pr-col:hover span { background: var(--orange-dark); }
.pr-col:hover::after { content: attr(data-tip); position: absolute; bottom: 100%; left: 50%; transform: translateX(-50%); white-space: nowrap;
    background: var(--brand); color: #fff; font-size: 12px; padding: 3px 7px; border-radius: 4px; margin-bottom: 4px; z-index: 2; pointer-events: none; }
.pr-axis { display: flex; justify-content: space-between; font-size: 11.5px; color: #6b7783; margin-top: 4px; }
.pr-phasebar { display: inline-block; height: 8px; background: var(--orange); border-radius: 0 4px 4px 0; vertical-align: middle; margin-right: 6px; }
.dup-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 12px; }
.dup-tile { display: block; border: 1px solid var(--border); border-radius: 6px; padding: 12px 14px; background: #fff; color: var(--text); text-decoration: none; border-top: 3px solid var(--accent); }
.dup-tile.has-dups { border-top-color: var(--red); }
.dup-tile.is-active { box-shadow: 0 0 0 2px var(--brand); }
.dup-tile .n { font-size: 24px; font-weight: 700; color: var(--brand); }
.dup-tile .lbl { font-size: 12px; text-transform: uppercase; letter-spacing: .04em; color: #5b6b78; }
.dup-group { margin-bottom: 14px; }
.dup-group-head { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; background: var(--gray-bg); padding: 7px 10px; border-radius: 6px 6px 0 0; border: 1px solid var(--border); border-bottom: none; font-size: 13.5px; }
.dup-group .table-wrap { border-radius: 0 0 6px 6px; }
.dup-hit { background: #fff2d6; }
.pr-filter { display: flex; flex-wrap: wrap; gap: 10px; align-items: flex-end; margin: -6px 0 18px; }
.pr-filter .field { margin: 0; flex: 1 1 200px; max-width: 280px; }
.pr-filter .field label { font-size: 12.5px; }
.pr-filter-actions { display: flex; gap: 6px; padding-bottom: 2px; }
</style>

<div class="page-header">
    <div>
        <h1>BDM Progress Report</h1>
        <p class="subtitle">Beneficiary installations by phase, with duplicate checks on serial numbers, ID numbers, names, addresses and invoices</p>
    </div>
    <div class="actions-row" style="margin:0;">
        <a class="btn btn-secondary" href="<?= e($qs(['export' => 'all'])) ?>">Export <?= e($scopeLabel) ?> (CSV)</a>
        <?php if ($canImport): ?><a class="btn" href="<?= APP_BASE_URL ?>/bdm/progress_import.php<?= isset(BDM_PHASES[$phase]) ? '?phase=' . $phase : '' ?>">Import installations</a><?php endif; ?>
    </div>
</div>

<nav class="pr-tabs" aria-label="Phase">
    <a class="pr-tab<?= $phase === 0 ? ' is-active' : '' ?>" href="<?= e($qs(['phase' => null])) ?>">All phases<small><?= number_format(array_sum(array_column($overview, 'total'))) ?></small></a>
    <?php foreach ($PHASE_TABS as $n => $label): ?>
        <a class="pr-tab<?= $phase === $n ? ' is-active' : '' ?>" href="<?= e($qs(['phase' => $n])) ?>"><?= e($label) ?><small><?= number_format($overview[$n === PR_BASELINE_TAB ? BDM_APPR_BASELINE : $n]['total'] ?? 0) ?></small></a>
    <?php endforeach; ?>
</nav>

<form method="get" class="pr-filter" aria-label="Filter by agency and area">
    <?php if ($phase): ?><input type="hidden" name="phase" value="<?= e((string)$phaseParam($phase)) ?>"><?php endif; ?>
    <?php if ($dup): ?><input type="hidden" name="dup" value="<?= e($dup) ?>"><?php endif; ?>
    <div class="field">
        <label for="agency">USAASA or Sentech</label>
        <select id="agency" name="agency">
            <option value="">All agencies</option>
            <?php foreach (BDM_AGENCIES as $a): ?>
                <option value="<?= e($a) ?>" <?= $agency === $a ? 'selected' : '' ?>><?= e($a) ?> (<?= number_format($agencyCounts[$a] ?? 0) ?>)</option>
            <?php endforeach; ?>
            <option value="none" <?= $agency === 'none' ? 'selected' : '' ?>>No agency recorded (<?= number_format($agencyCounts['none'] ?? 0) ?>)</option>
        </select>
    </div>
    <div class="field">
        <label for="province">Province</label>
        <select id="province" name="province">
            <option value="">All provinces</option>
            <?php foreach (sa_provinces() as $p): ?>
                <option value="<?= e($p) ?>" <?= $area['province'] === $p ? 'selected' : '' ?>><?= e($p) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="field">
        <label for="district_municipality">District municipality</label>
        <select id="district_municipality" name="district_municipality"></select>
    </div>
    <div class="field">
        <label for="local_municipality">Local municipality</label>
        <select id="local_municipality" name="local_municipality"></select>
    </div>
    <div class="pr-filter-actions">
        <button type="submit" class="btn btn-sm">Apply</button>
        <?php if ($area['province'] || $agency): ?><a class="btn btn-secondary btn-sm" href="<?= e('?' . http_build_query(array_filter(['phase' => $phaseParam($phase), 'dup' => $dup ?: null]))) ?>">Clear filters</a><?php endif; ?>
    </div>
</form>
<script src="<?= APP_BASE_URL ?>/assets/js/broadband_forms.js"></script>
<script>
BroadbandForms.municipalities(<?= json_encode(sa_municipal_structure(), JSON_UNESCAPED_UNICODE) ?>,
    <?= json_encode(['province' => (string)$area['province'], 'district' => (string)$area['district'], 'local' => (string)$area['local']], JSON_UNESCAPED_UNICODE) ?>);
</script>

<?php if (!(int)$k['total']): ?>
    <div class="card">
        <p>No installations <?= $agency ? '(' . e($agencyLabel) . ') ' : '' ?><?= $areaLabel ? 'in ' . e($areaLabel) . ' ' : '' ?>have been imported for <?= e($phase ? $PHASE_TABS[$phase] : 'any phase') ?> yet.</p>
        <?php if ($canImport): ?><a class="btn" href="<?= APP_BASE_URL ?><?= $phase === PR_BASELINE_TAB ? '/bdm/approvals.php' : '/bdm/progress_import.php' . (isset(BDM_PHASES[$phase]) ? '?phase=' . $phase : '') ?>"><?= $phase === PR_BASELINE_TAB ? 'Import a Baseline file (Approvals)' : 'Import installations' ?></a><?php endif; ?>
    </div>
<?php else: ?>

<div class="stats-grid">
    <div class="stat-tile"><div class="stat-num"><?= number_format($k['total']) ?></div><div class="stat-label">Installations</div></div>
    <div class="stat-tile"><div class="stat-num"><?= number_format($k['beneficiaries']) ?></div><div class="stat-label">Beneficiaries (unique ID numbers)</div></div>
    <div class="stat-tile"><div class="stat-num"><?= $k['total'] ? round($k['matched'] / $k['total'] * 100) : 0 ?>%</div><div class="stat-label">Matched to an application (<?= number_format($k['matched']) ?>)</div></div>
    <div class="stat-tile" title="<?= e($money($k['invoiced'])) ?>"><div class="stat-num" style="white-space:nowrap;"><?= e($k['invoiced'] >= 1000000 ? 'R ' . number_format($k['invoiced'] / 1000000, 2) . ' m' : $money($k['invoiced'])) ?></div><div class="stat-label">Invoiced (<?= number_format($k['invoices']) ?> invoices)</div></div>
    <div class="stat-tile<?= $k['flagged'] ? ' is-overdue' : '' ?>"><div class="stat-num"><?= number_format($k['flagged']) ?></div><div class="stat-label"><?= $k['flagged'] ? '&#9888; ' : '' ?>Installations with a duplicate</div></div>
</div>

<div class="card">
    <h2>Progress by phase<?= $agencyLabel || $areaLabel ? ' — ' . e(implode(' · ', array_filter([$agencyLabel, $areaLabel]))) : '' ?></h2>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Phase</th><th>Installations</th><th style="text-align:right;">Beneficiaries</th><th style="text-align:right;">Invoices</th>
            <th style="text-align:right;">Invoiced</th><th>Installed between</th><th style="text-align:right;">With a duplicate</th><th>Last import</th></tr></thead>
        <tbody>
        <?php foreach ($PHASE_TABS as $n => $label): $o = $overview[$n === PR_BASELINE_TAB ? BDM_APPR_BASELINE : $n] ?? null; ?>
            <tr<?= $phase === $n ? ' style="background:var(--gray-bg);"' : '' ?>>
                <td><a href="<?= e($qs(['phase' => $n, 'dup' => null])) ?>"><?= e($label) ?></a></td>
                <?php if ($o): ?>
                    <td><span class="pr-phasebar" style="width:<?= round($o['total'] / $maxPhase * 120) ?>px;" aria-hidden="true"></span><?= number_format($o['total']) ?></td>
                    <td style="text-align:right;"><?= number_format($o['beneficiaries']) ?></td>
                    <td style="text-align:right;"><?= number_format($o['invoices']) ?></td>
                    <td style="text-align:right;"><?= e($money($o['invoiced'])) ?></td>
                    <td><?= $o['first_on'] ? e(format_date($o['first_on']) . ' – ' . format_date($o['last_on'])) : '<span class="hint">No dates</span>' ?></td>
                    <td style="text-align:right;"><?= $o['flagged'] ? '<span class="badge badge-overdue">&#9888; ' . number_format($o['flagged']) . '</span>' : '<span class="badge badge-closed">&#10003; None</span>' ?></td>
                    <td><?= e(format_datetime($o['last_import'])) ?></td>
                <?php else: ?>
                    <td colspan="7" class="hint"><?= $areaLabel || $agency ? 'No installations for this selection' : 'Not imported yet' ?><?= $canImport ? ' — <a href="' . APP_BASE_URL . ($n === PR_BASELINE_TAB ? '/bdm/approvals.php' : '/bdm/progress_import.php?phase=' . $n) . '">import</a>' : '' ?></td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>

<div class="card">
    <h2>Duplicate checks — <?= e($scopeLabel) ?></h2>
    <p class="hint" style="margin-top:0;">Each check compares every installation across all phases and areas<?= $dupScope !== '' ? ' and shows the groups that include an installation in ' . e($scopeLabel) : '' ?>. Blank values are never counted. Click a check to see the installations involved.</p>
    <div class="dup-grid">
        <?php foreach ($checks as $key => $c): $s = $dupSummary[$key]; ?>
            <a class="dup-tile<?= $s['grp'] ? ' has-dups' : '' ?><?= $dup === $key ? ' is-active' : '' ?>" href="<?= e($qs(['dup' => $key])) ?>#dup-detail" title="<?= e($c['what']) ?>">
                <div class="lbl"><?= e($c['label']) ?></div>
                <div class="n"><?= number_format($s['grp']) ?></div>
                <div class="hint"><?= $s['grp'] ? '&#9888; ' . number_format($s['recs']) . ' installations share a value' . ($s['cross_phase'] ? ', ' . number_format($s['cross_phase']) . ' group(s) span phases' : '') : '&#10003; No duplicates' ?></div>
            </a>
        <?php endforeach; ?>
    </div>
</div>

<?php if ($dup): $c = $checks[$dup]; $field = ['serial' => 'serial_number', 'id' => 'id_number', 'name' => 'full_name', 'address' => 'address', 'invoice' => 'invoice_number'][$dup]; ?>
<div class="card" id="dup-detail">
    <div style="display:flex; justify-content:space-between; gap:10px; flex-wrap:wrap; align-items:flex-start;">
        <div>
            <h2 style="margin-bottom:4px;">Duplicate <?= e(strtolower($c['label'])) ?> — <?= e($scopeLabel) ?></h2>
            <p class="hint" style="margin-top:0;"><?= e($c['what']) ?> <?= number_format($groupTotal) ?> group(s).</p>
        </div>
        <div>
            <?php if ($groupTotal): ?><a class="btn btn-secondary btn-sm" href="<?= e($qs(['export' => 'dup'])) ?>">Export these duplicates (CSV)</a><?php endif; ?>
            <a class="btn btn-secondary btn-sm" href="<?= e($qs(['dup' => null])) ?>">Close</a>
        </div>
    </div>
    <?php if (!$groups): ?>
        <p><span class="badge badge-closed">&#10003; No duplicates</span> No two installations share <?= e(strtolower(rtrim($c['label'], 's'))) ?>.</p>
    <?php endif; ?>
    <?php foreach ($groups as $g): $recs = $records[$g['k']] ?? []; ?>
        <div class="dup-group">
            <div class="dup-group-head">
                <strong><?= e($field === 'id_number' ? pii_id($recs[0][$field] ?? $g['k']) : ($recs[0][$field] ?? $g['k'])) ?></strong>
                <span class="badge badge-overdue"><?= (int)$g['n'] ?> installations</span>
                <span class="hint"><?= e(implode(', ', array_map(fn($p) => bdm_appr_phase_label((int)$p), explode(',', $g['phases'])))) ?><?= strpos($g['phases'], ',') !== false ? ' — spans phases' : '' ?></span>
            </div>
            <div class="table-wrap">
            <table>
                <thead><tr><th>Phase</th><th>Beneficiary</th><th>ID number<?= pii_reveal_toggle() ?></th><th>Serial number</th><th>Address</th><th>Invoice</th><th>Installed</th><th>Installer / company · agency</th></tr></thead>
                <tbody>
                <?php foreach ($recs as $r): ?>
                    <tr<?= isset($inScope[$r['id']]) ? ' class="dup-hit" title="In the selected phase / area"' : '' ?>>
                        <td><?= (int)$r['phase'] === BDM_APPR_BASELINE ? 'Baseline' : (int)$r['phase'] ?></td>
                        <td><?= e($r['full_name']) ?><?php if ($r['application_id']): ?><div class="hint"><a href="<?= APP_BASE_URL ?>/indigent/view.php?id=<?= (int)$r['application_id'] ?>">Application</a></div><?php endif; ?></td>
                        <td><?= e(pii_id($r['id_number'])) ?></td>
                        <td><?= e($r['serial_number'] ?? '') ?></td>
                        <td><?= e($r['address'] ?? '') ?><?php if ($r['local_municipality'] || $r['province']): ?><div class="hint"><?= e(implode(', ', array_filter([$r['local_municipality'], $r['province']]))) ?></div><?php endif; ?></td>
                        <td><?= e($r['invoice_number'] ?? '') ?><?php if ($r['invoice_amount'] !== null): ?><div class="hint"><?= e($money($r['invoice_amount'])) ?></div><?php endif; ?></td>
                        <td><?= $r['installed_on'] ? e(format_date($r['installed_on'])) : '' ?></td>
                        <td><?= e($r['installer_name'] ?? '') ?><?php if ($r['installation_company'] || $r['agency']): ?><div class="hint"><?= e(implode(' · ', array_filter([$r['installation_company'], $r['agency']]))) ?></div><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </div>
    <?php endforeach; ?>
    <?php if ($pages > 1): ?>
        <div style="display:flex; gap:8px; align-items:center;">
            <?php if ($page > 1): ?><a class="btn btn-secondary btn-sm" href="<?= e($qs(['page' => $page - 1])) ?>#dup-detail">&larr; Previous</a><?php endif; ?>
            <span class="hint">Page <?= $page ?> of <?= $pages ?></span>
            <?php if ($page < $pages): ?><a class="btn btn-secondary btn-sm" href="<?= e($qs(['page' => $page + 1])) ?>#dup-detail">Next &rarr;</a><?php endif; ?>
        </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<div class="chart-grid">
    <div class="chart-card">
        <h3>Installations by <?= e($placeName) ?> — <?= e($scopeLabel) ?></h3>
        <?= pr_hbars($byPlace, 'installations') ?>
    </div>
    <div class="chart-card">
        <h3>Installations per month — <?= e($scopeLabel) ?></h3>
        <?php if ($byMonth): $maxM = max(1, max(array_column($byMonth, 'n'))); ?>
            <div class="pr-cols" role="img" aria-label="Installations per month, <?= e($byMonth[0]['m']) ?> to <?= e(end($byMonth)['m']) ?>">
                <?php foreach ($byMonth as $m): $lbl = date('M Y', strtotime($m['m'] . '-01')); ?>
                    <div class="pr-col" data-tip="<?= e($lbl . ': ' . number_format($m['n'])) ?>" title="<?= e($lbl . ': ' . number_format($m['n'])) ?>"><span style="height:<?= round($m['n'] / $maxM * 100, 1) ?>%"></span></div>
                <?php endforeach; ?>
            </div>
            <div class="pr-axis"><span><?= e(date('M Y', strtotime($byMonth[0]['m'] . '-01'))) ?></span><span>Peak <?= number_format($maxM) ?> / month</span><span><?= e(date('M Y', strtotime(end($byMonth)['m'] . '-01'))) ?></span></div>
            <details style="margin-top:8px;"><summary class="hint">Show as table</summary>
                <table style="margin-top:6px;"><thead><tr><th>Month</th><th style="text-align:right;">Installations</th></tr></thead><tbody>
                <?php foreach ($byMonth as $m): ?><tr><td><?= e(date('M Y', strtotime($m['m'] . '-01'))) ?></td><td style="text-align:right;"><?= number_format($m['n']) ?></td></tr><?php endforeach; ?>
                </tbody></table>
            </details>
        <?php else: ?>
            <p class="hint">No installation dates in the imported files.</p>
        <?php endif; ?>
    </div>
    <div class="chart-card">
        <h3>Installations by company — <?= e($scopeLabel) ?></h3>
        <?= pr_hbars($companies, 'installations') ?>
    </div>
</div>
<?php endif; ?>

<?php include __DIR__ . '/../includes/footer.php'; ?>
