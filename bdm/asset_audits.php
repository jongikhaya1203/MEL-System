<?php
/**
 * BDM > Asset Audit > Audit history — every asset audit, filterable by province /
 * district / municipality (where the asset was recorded at the time of the audit),
 * outcome, audit dates and search; with summary counts, audit coverage of the register
 * and a CSV export.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/assets.php';
require_login();

$f = [
    'province' => in_array($_GET['province'] ?? '', sa_provinces(), true) ? $_GET['province'] : '',
    'district' => trim((string)($_GET['district'] ?? '')),
    'local' => trim((string)($_GET['local'] ?? '')),
    'outcome' => array_key_exists($_GET['outcome'] ?? '', asset_audit_outcomes()) ? $_GET['outcome'] : '',
    'from' => parse_import_date((string)($_GET['from'] ?? '')) ?? '',
    'to' => parse_import_date((string)($_GET['to'] ?? '')) ?? '',
    'q' => trim((string)($_GET['q'] ?? '')),
];
if ($f['province'] === '') { $f['district'] = ''; }
if ($f['district'] === '') { $f['local'] = ''; }
$w = [];
$p = [];
foreach (['province' => 'au.prev_province', 'district' => 'au.prev_district', 'local' => 'au.prev_local', 'outcome' => 'au.outcome'] as $k => $col) {
    if ($f[$k] !== '') { $w[] = "$col = ?"; $p[] = $f[$k]; }
}
if ($f['from'] !== '') { $w[] = 'au.audited_on >= ?'; $p[] = $f['from']; }
if ($f['to'] !== '') { $w[] = 'au.audited_on <= ?'; $p[] = $f['to']; }
if ($f['q'] !== '') {
    $w[] = '(a.serial_number LIKE ? OR a.asset_tag LIKE ? OR au.auditor_name LIKE ?)';
    array_push($p, "%{$f['q']}%", "%{$f['q']}%", "%{$f['q']}%");
}
$where = $w ? 'WHERE ' . implode(' AND ', $w) : '';
$from = "FROM asset_audits au JOIN assets a ON a.id = au.asset_id JOIN asset_products pr ON pr.id = a.product_id
         LEFT JOIN asset_locations pl ON pl.id = au.prev_location_id LEFT JOIN asset_locations nl ON nl.id = au.new_location_id $where";
$select = "SELECT au.*, a.asset_tag, a.serial_number, pr.name AS product, pl.name AS prev_site, nl.name AS new_site $from";
$qs = http_build_query(array_filter($f));

if (($_GET['export'] ?? '') === 'csv') {
    set_time_limit(0);
    session_write_close();
    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    $s = $pdo->prepare("$select ORDER BY au.audited_on DESC, au.id DESC");
    $s->execute($p);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="bdm_asset_audits_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Audit Date', 'Audited By', 'Asset Tag', 'Serial Number', 'Product', 'Outcome', 'Serial Captured By',
        'Recorded Province', 'Recorded District', 'Recorded Municipality', 'Recorded Site', 'Recorded Location Detail', 'Recorded Latitude', 'Recorded Longitude',
        'Found Province', 'Found District', 'Found Municipality', 'Found Site', 'Found Location Detail',
        'Condition Before', 'Condition After', 'Audit Latitude', 'Audit Longitude', 'Notes']);
    while ($r = $s->fetch()) {
        fputcsv($out, [$r['audited_on'], $r['auditor_name'], $r['asset_tag'], $r['serial_number'], $r['product'], asset_audit_outcomes()[$r['outcome']],
            $r['serial_capture_method'] === 'scanned' ? 'Scanned' : 'Typed',
            $r['prev_province'], $r['prev_district'], $r['prev_local'], $r['prev_site'], $r['prev_location_detail'], $r['prev_latitude'], $r['prev_longitude'],
            $r['new_province'], $r['new_district'], $r['new_local'], $r['new_site'], $r['new_location_detail'],
            asset_conditions()[$r['prev_condition']] ?? $r['prev_condition'], asset_conditions()[$r['new_condition'] ?? ''] ?? '', $r['latitude'], $r['longitude'], $r['notes']]);
    }
    fclose($out);
    exit;
}

$k = $pdo->prepare("SELECT COUNT(*) total, SUM(au.outcome = 'confirmed') confirmed, SUM(au.outcome = 'location_changed') moved,
                           SUM(au.outcome = 'not_found') not_found, COUNT(DISTINCT au.asset_id) assets $from");
$k->execute($p);
$kpi = array_map('intval', $k->fetch());
// Audit coverage of the register (in the same location filter).
$af = asset_filters(['province' => $f['province'], 'district' => $f['district'], 'local' => $f['local']]);
[$aw, $ap] = asset_where($pdo, $af);
$due = (int)ASSET_AUDIT_DUE_DAYS;
$c = $pdo->prepare("SELECT COUNT(*) total, SUM(a.last_audited_on IS NULL) never,
                           SUM(a.last_audited_on IS NULL OR a.last_audited_on < CURDATE() - INTERVAL $due DAY OR a.last_audit_outcome = 'not_found') due
                    FROM assets a $aw");
$c->execute($ap);
$cov = array_map('intval', $c->fetch());

$perPage = 50;
$page = max(1, (int)($_GET['page'] ?? 1));
$pages = max(1, (int)ceil($kpi['total'] / $perPage));
$page = min($page, $pages);
$s = $pdo->prepare("$select ORDER BY au.audited_on DESC, au.id DESC LIMIT $perPage OFFSET " . (($page - 1) * $perPage));
$s->execute($p);
$audits = $s->fetchAll();
$districtOpts = $f['province'] !== '' ? array_column(sa_districts_for_province($f['province']), 'district') : [];
$localOpts = $f['district'] !== '' ? sa_locals_for_district($f['province'], $f['district']) : [];
$outcomeBadge = ['confirmed' => 'badge-closed', 'location_changed' => 'badge-progress', 'not_found' => 'badge-overdue'];
$canAudit = in_array(current_user()['role'], ASSET_CAPTURE_ROLES, true);

$pageTitle = 'Asset audit history';
include __DIR__ . '/../includes/header.php';
?>
<div class="page-header">
    <div>
        <h1>Asset audit history</h1>
        <p class="subtitle">Every audit &mdash; whether the asset was where the register said, moved, or missing</p>
    </div>
    <div class="actions-row" style="margin:0;">
        <?php if ($canAudit): ?><a class="btn" href="<?= APP_BASE_URL ?>/bdm/asset_audit.php">Audit an asset</a><?php endif; ?>
        <a class="btn btn-secondary" href="?<?= $qs ? $qs . '&' : '' ?>export=csv">Export CSV</a>
    </div>
</div>

<div class="card">
    <form method="get" class="form-grid" style="margin:0;">
        <div class="field"><label for="province">Province</label>
            <select id="province" name="province" onchange="this.form.district.value=''; this.form.local.value=''; this.form.submit()">
                <option value="">All provinces</option><?php foreach (sa_provinces() as $pv): ?><option <?= $f['province'] === $pv ? 'selected' : '' ?>><?= e($pv) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="district">District</label>
            <select id="district" name="district" onchange="this.form.local.value=''; this.form.submit()"><option value="">All districts</option><?php foreach ($districtOpts as $d): ?><option <?= $f['district'] === $d ? 'selected' : '' ?>><?= e($d) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="local">Municipality</label>
            <select id="local" name="local" onchange="this.form.submit()"><option value="">All municipalities</option><?php foreach ($localOpts as $l): ?><option <?= $f['local'] === $l ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="outcome">Outcome</label>
            <select id="outcome" name="outcome"><option value="">Any outcome</option><?php foreach (asset_audit_outcomes() as $key => $label): ?><option value="<?= $key ?>" <?= $f['outcome'] === $key ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="from">Audited from</label><input type="date" id="from" name="from" value="<?= e($f['from']) ?>"></div>
        <div class="field"><label for="to">Audited to</label><input type="date" id="to" name="to" value="<?= e($f['to']) ?>"></div>
        <div class="field full"><label for="q">Search serial / asset tag / auditor</label><input type="text" id="q" name="q" value="<?= e($f['q']) ?>"></div>
        <div class="field"><button class="btn btn-secondary">Filter</button> <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/bdm/asset_audits.php">Reset</a></div>
    </form>
</div>

<div class="card">
    <div class="stats-grid">
        <div class="stat-tile"><div class="stat-num"><?= number_format($kpi['total']) ?></div><div class="stat-label">Audits</div></div>
        <div class="stat-tile is-good"><div class="stat-num"><?= number_format($kpi['confirmed']) ?></div><div class="stat-label">Location confirmed</div></div>
        <div class="stat-tile is-warn"><div class="stat-num"><?= number_format($kpi['moved']) ?></div><div class="stat-label">Location changed</div></div>
        <div class="stat-tile is-warn"><div class="stat-num"><?= number_format($kpi['not_found']) ?></div><div class="stat-label">Not found</div></div>
        <div class="stat-tile"><div class="stat-num"><?= $cov['total'] ? round(($cov['total'] - $cov['never']) / $cov['total'] * 100) . '%' : '—' ?></div><div class="stat-label">Register audited at least once</div></div>
        <div class="stat-tile is-warn"><div class="stat-num"><?= number_format($cov['due']) ?></div><div class="stat-label"><a href="<?= APP_BASE_URL ?>/bdm/assets.php?<?= e(http_build_query(array_filter(['province' => $f['province'], 'district' => $f['district'], 'local' => $f['local'], 'audit' => 'due']))) ?>">Assets due for audit</a> (never, &gt;<?= ASSET_AUDIT_DUE_DAYS ?> days, or not found)</div></div>
    </div>
</div>

<div class="card">
    <h2>Audits (<?= number_format($kpi['total']) ?>)</h2>
    <div class="table-wrap"><table>
        <thead><tr><th>Date</th><th>Asset</th><th>Outcome</th><th>Recorded location</th><th>Found at</th><th>Condition</th><th>Audited by</th></tr></thead>
        <tbody>
        <?php foreach ($audits as $r): ?>
            <tr>
                <td><?= format_date($r['audited_on']) ?></td>
                <td><?= e($r['asset_tag']) ?><br><span class="hint" style="font-family:Consolas,monospace;"><?= e((string)$r['serial_number']) ?></span><?= $r['serial_capture_method'] === 'scanned' ? ' <span class="hint" title="Serial scanned">📷</span>' : '' ?><br><span class="hint"><?= e($r['product']) ?></span></td>
                <td><span class="badge <?= $outcomeBadge[$r['outcome']] ?>"><?= e(asset_audit_outcomes()[$r['outcome']]) ?></span></td>
                <td><?= e($r['prev_local']) ?><br><span class="hint"><?= e(implode(' · ', array_filter([$r['prev_site'], $r['prev_location_detail'], $r['prev_district']]))) ?></span></td>
                <td><?php if ($r['outcome'] === 'not_found'): ?><span class="hint">—</span>
                    <?php else: ?><?= e($r['new_local']) ?><br><span class="hint"><?= e(implode(' · ', array_filter([$r['new_site'], $r['new_location_detail'], $r['new_district']]))) ?></span><?php endif; ?>
                    <?= $r['latitude'] !== null ? '<br><a class="hint" href="https://www.google.com/maps?q=' . e($r['latitude'] . ',' . $r['longitude']) . '" target="_blank" rel="noopener">GPS</a>' : '' ?></td>
                <td><?= e(asset_conditions()[$r['prev_condition']] ?? $r['prev_condition']) ?><?= $r['new_condition'] && $r['new_condition'] !== $r['prev_condition'] ? ' → ' . e(asset_conditions()[$r['new_condition']]) : '' ?></td>
                <td><?= e($r['auditor_name']) ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$audits): ?><tr><td colspan="7">No audits match these filters.</td></tr><?php endif; ?>
        </tbody>
    </table></div>
    <?php if ($pages > 1): $pq = fn($n) => http_build_query(array_filter(array_merge($f, ['page' => $n]))); ?>
    <div class="actions-row" style="margin-top:12px; align-items:center;">
        <?php if ($page > 1): ?><a class="btn btn-sm btn-secondary" href="?<?= $pq($page - 1) ?>">&larr; Previous</a><?php endif; ?>
        <span class="hint">Page <?= $page ?> of <?= $pages ?></span>
        <?php if ($page < $pages): ?><a class="btn btn-sm btn-secondary" href="?<?= $pq($page + 1) ?>">Next &rarr;</a><?php endif; ?>
    </div>
    <?php endif; ?>
</div>

<style>.stat-tile.is-good .stat-num { color: #1e8e3e; } .stat-tile.is-warn .stat-num { color: #c5221f; }</style>
<?php include __DIR__ . '/../includes/footer.php'; ?>
