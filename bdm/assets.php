<?php
/**
 * BDM > Stock on Hand — asset register and report. Filter by province, district and
 * municipality (plus type, product, condition, status, capture dates, search); shows
 * stock on hand (in-stock assets) by product and condition, a breakdown by location,
 * and the captured assets. Export (CSV / Excel) uses the same filters.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/assets.php';
require_login();

$user = current_user();
$canCapture = in_array($user['role'], ASSET_CAPTURE_ROLES, true);
$canManage = in_array($user['role'], ASSET_MANAGE_ROLES, true);
$canDelete = $user['role'] === 'admin'; // administrators only (super admins included)
$f = asset_filters($_GET);
[$where, $params] = asset_where($pdo, $f);
$qs = http_build_query(array_filter($f));

// --- Delete captured stock (administrators only) -------------------------------
// Either the ticked rows, or every item matching the current filters (which must be confirmed by typing DELETE).
// Deleting an item also deletes its audit history (asset_audits cascade).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete') {
    if (!$canDelete) {
        http_response_code(403);
        exit('Only an administrator can delete captured stock.');
    }
    csrf_verify();
    $back = '/bdm/assets.php' . ($qs ? '?' . $qs : '');
    if (($_POST['scope'] ?? '') === 'filter') {
        if (strtoupper(trim((string)($_POST['confirm_text'] ?? ''))) !== 'DELETE') {
            flash('error', 'Nothing was deleted: type DELETE to confirm deleting every item that matches the filters.');
            redirect($back);
        }
        $s = $pdo->prepare("SELECT a.id FROM assets a $where");
        $s->execute($params);
        $ids = array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
    } else {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])))));
    }
    if (!$ids) {
        flash('error', 'Tick at least one item to delete.');
        redirect($back);
    }
    $deleted = $audits = 0;
    $tags = [];
    $pdo->beginTransaction();
    try {
        foreach (array_chunk($ids, 1000) as $chunk) {
            $in = implode(',', $chunk);
            $tags = array_merge($tags, $pdo->query("SELECT asset_tag FROM assets WHERE id IN ($in) LIMIT 30")->fetchAll(PDO::FETCH_COLUMN));
            $audits += (int)$pdo->query("SELECT COUNT(*) FROM asset_audits WHERE asset_id IN ($in)")->fetchColumn();
            $deleted += $pdo->exec("DELETE FROM assets WHERE id IN ($in)");
        }
        $pdo->exec('DELETE FROM bdm_report_cache'); // the BDM AI Report recalculates without the deleted stock
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        flash('error', 'Nothing was deleted: ' . $e->getMessage());
        redirect($back);
    }
    access_audit($pdo, 'bdm_asset_delete', (int)$user['id'], 'Deleted ' . $deleted . ' stock item(s)' . ($audits ? " and $audits audit record(s)" : '')
        . (($_POST['scope'] ?? '') === 'filter' ? ' (all matching filters' . ($qs ? ': ' . urldecode($qs) : '') . ')' : '')
        . ': ' . implode(', ', array_slice($tags, 0, 30)) . ($deleted > 30 ? ', …' : ''));
    flash('success', number_format($deleted) . ' stock item(s) deleted' . ($audits ? ', with ' . number_format($audits) . ' audit record(s)' : '') . '.');
    redirect($back);
}

// Headline figures and stock on hand for the filtered set.
$k = $pdo->prepare("SELECT COUNT(*) total, SUM(a.status = 'in_stock') in_stock, SUM(a.status = 'issued') issued, SUM(a.status = 'written_off') written_off,
                           SUM(a.status = 'in_stock' AND a.asset_condition = 'new') stock_new, SUM(a.status = 'in_stock' AND a.asset_condition = 'damaged') stock_damaged,
                           SUM(a.status = 'in_stock' AND a.asset_condition = 'for_repair') stock_repair, SUM(a.serial_capture_method = 'scanned') scanned,
                           SUM(a.latitude IS NOT NULL) with_gps
                    FROM assets a $where");
$k->execute($params);
$kpi = array_map('intval', $k->fetch());

$stockWhere = $where ? $where . " AND a.status = 'in_stock'" : "WHERE a.status = 'in_stock'";
$st = $pdo->prepare("SELECT t.name type_name, p.sku, p.name product_name, a.asset_condition, COUNT(*) n
                     FROM assets a JOIN asset_products p ON p.id = a.product_id JOIN asset_types t ON t.id = a.asset_type_id
                     $stockWhere GROUP BY p.id, a.asset_condition ORDER BY t.sort_order, p.name");
$st->execute($params);
$stock = [];
foreach ($st as $r) {
    $key = $r['sku'];
    $stock[$key] ??= ['type' => $r['type_name'], 'product' => $r['product_name'], 'new' => 0, 'damaged' => 0, 'for_repair' => 0];
    $stock[$key][$r['asset_condition']] += (int)$r['n'];
}

// Breakdown one level below the current location filter.
[$levelCol, $levelLabel, $levelParam] = $f['district'] !== '' ? ['a.local_municipality', 'Municipality', 'local']
    : ($f['province'] !== '' ? ['a.district', 'District', 'district'] : ['a.province', 'Province', 'province']);
$lb = $pdo->prepare("SELECT $levelCol name, COUNT(*) total, SUM(a.status = 'in_stock') in_stock, SUM(a.status = 'in_stock' AND a.asset_condition <> 'new') needs_attention
                     FROM assets a $where GROUP BY $levelCol ORDER BY total DESC");
$lb->execute($params);
$byLocation = $lb->fetchAll();

$perPage = 50;
$page = max(1, (int)($_GET['page'] ?? 1));
$pages = max(1, (int)ceil($kpi['total'] / $perPage));
$page = min($page, $pages);
$ls = $pdo->prepare(asset_select_sql($where) . ' ORDER BY a.captured_on DESC, a.id DESC LIMIT ' . $perPage . ' OFFSET ' . (($page - 1) * $perPage));
$ls->execute($params);
$assets = $ls->fetchAll();

$types = asset_types_tree($pdo, false);
$products = asset_products($pdo, false);
$districtOpts = $f['province'] !== '' ? array_column(sa_districts_for_province($f['province']), 'district') : [];
$localOpts = $f['district'] !== '' ? sa_locals_for_district($f['province'], $f['district']) : [];
$conditionBadge = ['new' => 'badge-closed', 'damaged' => 'badge-overdue', 'for_repair' => 'badge-progress'];
$statusBadge = ['in_stock' => 'badge-open', 'issued' => 'badge-role', 'written_off' => 'badge-role'];
$scope = $f['local'] !== '' ? $f['local'] : ($f['district'] !== '' ? $f['district'] : ($f['province'] !== '' ? $f['province'] : 'All provinces'));

$pageTitle = 'Stock on Hand';
include __DIR__ . '/../includes/header.php';
?>
<div class="page-header">
    <div>
        <h1>Stock on Hand</h1>
        <p class="subtitle">BDM stock on hand and captured stock by location</p>
    </div>
    <div class="actions-row no-print" style="margin:0;">
        <?php if ($canCapture): ?><a class="btn" href="<?= APP_BASE_URL ?>/bdm/asset_form.php">+ Capture stock</a>
            <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/bdm/asset_audit.php">Audit (scan)</a><?php endif; ?>
        <?php if ($canManage): ?><a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/bdm/asset_import.php">Import CSV / Excel</a><?php endif; ?>
        <?php if (is_super_admin()): ?><a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/bdm/asset_setup.php">Asset setup</a><?php endif; ?>
    </div>
</div>

<div class="card no-print">
    <form method="get" class="form-grid" style="margin:0;">
        <div class="field">
            <label for="province">Province</label>
            <select id="province" name="province" onchange="this.form.district.value=''; this.form.local && (this.form.local.value=''); this.form.submit()">
                <option value="">All provinces</option>
                <?php foreach (sa_provinces() as $p): ?><option value="<?= e($p) ?>" <?= $f['province'] === $p ? 'selected' : '' ?>><?= e($p) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="district">District</label>
            <select id="district" name="district" onchange="this.form.local.value=''; this.form.submit()" <?= $districtOpts ? '' : 'disabled' ?>>
                <option value="">All districts</option>
                <?php foreach ($districtOpts as $d): ?><option value="<?= e($d) ?>" <?= $f['district'] === $d ? 'selected' : '' ?>><?= e($d) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="local">Municipality</label>
            <select id="local" name="local" onchange="this.form.submit()" <?= $localOpts ? '' : 'disabled' ?>>
                <option value="">All municipalities</option>
                <?php foreach ($localOpts as $l): ?><option value="<?= e($l) ?>" <?= $f['local'] === $l ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="type">Asset type</label>
            <select id="type" name="type">
                <option value="">All types</option>
                <?php foreach ($types as $t): ?><option value="<?= (int)$t['id'] ?>" <?= $f['type'] === (int)$t['id'] ? 'selected' : '' ?>><?= str_repeat('&nbsp;&nbsp;&nbsp;', $t['depth']) . e($t['name']) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="product">Product</label>
            <select id="product" name="product">
                <option value="">All products</option>
                <?php foreach ($products as $p): ?><option value="<?= (int)$p['id'] ?>" <?= $f['product'] === (int)$p['id'] ? 'selected' : '' ?>><?= e($p['name']) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="condition">Condition</label>
            <select id="condition" name="condition">
                <option value="">Any condition</option>
                <?php foreach (asset_conditions() as $key => $label): ?><option value="<?= $key ?>" <?= $f['condition'] === $key ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="status">Status</label>
            <select id="status" name="status">
                <option value="">Any status</option>
                <?php foreach (asset_statuses() as $key => $label): ?><option value="<?= $key ?>" <?= $f['status'] === $key ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="audit">Audit</label>
            <select id="audit" name="audit">
                <option value="">Any</option>
                <?php foreach (['due' => 'Due for audit (never / over ' . ASSET_AUDIT_DUE_DAYS . ' days / not found)', 'never' => 'Never audited', 'not_found' => 'Not found at last audit', 'recent' => 'Audited in the last ' . ASSET_AUDIT_DUE_DAYS . ' days'] as $key => $label): ?>
                    <option value="<?= $key ?>" <?= $f['audit'] === $key ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field"><label for="from">Captured from</label><input type="date" id="from" name="from" value="<?= e($f['from']) ?>"></div>
        <div class="field"><label for="to">Captured to</label><input type="date" id="to" name="to" value="<?= e($f['to']) ?>"></div>
        <div class="field full"><label for="q">Search serial number / asset tag / captured by / location detail</label><input type="text" id="q" name="q" value="<?= e($f['q']) ?>"></div>
        <div class="field">
            <button type="submit" class="btn btn-secondary">Filter</button>
            <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/bdm/assets.php">Reset</a>
        </div>
    </form>
</div>

<div class="card">
    <div style="display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap;">
        <h2 style="margin:0;">Summary &mdash; <?= e($scope) ?></h2>
        <div class="actions-row no-print" style="margin:0;">
            <a class="btn btn-secondary btn-sm" href="<?= APP_BASE_URL ?>/bdm/asset_export.php?format=csv<?= $qs ? '&' . $qs : '' ?>">Export CSV</a>
            <a class="btn btn-secondary btn-sm" href="<?= APP_BASE_URL ?>/bdm/asset_export.php?format=excel<?= $qs ? '&' . $qs : '' ?>">Export Excel</a>
            <button type="button" class="btn btn-secondary btn-sm" onclick="window.print()">Print</button>
        </div>
    </div>
    <div class="stats-grid" style="margin-top:14px;">
        <div class="stat-tile"><div class="stat-num"><?= number_format($kpi['total']) ?></div><div class="stat-label">Assets captured</div></div>
        <div class="stat-tile is-good"><div class="stat-num"><?= number_format($kpi['in_stock']) ?></div><div class="stat-label">Stock on hand</div></div>
        <div class="stat-tile"><div class="stat-num"><?= number_format($kpi['stock_new']) ?></div><div class="stat-label">In stock &mdash; new</div></div>
        <div class="stat-tile is-warn"><div class="stat-num"><?= number_format($kpi['stock_damaged']) ?></div><div class="stat-label">In stock &mdash; damaged</div></div>
        <div class="stat-tile is-warn"><div class="stat-num"><?= number_format($kpi['stock_repair']) ?></div><div class="stat-label">In stock &mdash; for repair</div></div>
        <div class="stat-tile"><div class="stat-num"><?= number_format($kpi['issued']) ?></div><div class="stat-label">Issued / installed</div></div>
        <div class="stat-tile"><div class="stat-num"><?= number_format($kpi['scanned']) ?></div><div class="stat-label">Serials scanned</div></div>
        <div class="stat-tile"><div class="stat-num"><?= number_format($kpi['with_gps']) ?></div><div class="stat-label">With GPS</div></div>
    </div>
</div>

<div class="card">
    <h2>Stock on hand by product</h2>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Asset type</th><th>Product</th><th>SKU</th><th>New</th><th>Damaged</th><th>For repair</th><th>Total on hand</th></tr></thead>
        <tbody>
        <?php $tot = ['new' => 0, 'damaged' => 0, 'for_repair' => 0]; foreach ($stock as $sku => $s): foreach ($tot as $c => $_) { $tot[$c] += $s[$c]; } ?>
            <tr><td><?= e($s['type']) ?></td><td><?= e($s['product']) ?></td><td><?= e($sku) ?></td>
                <td><?= number_format($s['new']) ?></td><td><?= number_format($s['damaged']) ?></td><td><?= number_format($s['for_repair']) ?></td>
                <td><strong><?= number_format($s['new'] + $s['damaged'] + $s['for_repair']) ?></strong></td></tr>
        <?php endforeach; ?>
        <?php if ($stock): ?>
            <tr style="background:#f6f8fa;"><td colspan="3"><strong>Total</strong></td><td><strong><?= number_format($tot['new']) ?></strong></td><td><strong><?= number_format($tot['damaged']) ?></strong></td><td><strong><?= number_format($tot['for_repair']) ?></strong></td><td><strong><?= number_format(array_sum($tot)) ?></strong></td></tr>
        <?php else: ?>
            <tr><td colspan="7">No stock on hand for this selection.</td></tr>
        <?php endif; ?>
        </tbody>
    </table>
    </div>
</div>

<div class="card">
    <h2>By <?= strtolower($levelLabel) ?></h2>
    <div class="table-wrap">
    <table>
        <thead><tr><th><?= $levelLabel ?></th><th>Assets captured</th><th>Stock on hand</th><th>In stock needing attention (damaged / for repair)</th></tr></thead>
        <tbody>
        <?php foreach ($byLocation as $r): $link = $levelParam !== 'local' ? '?' . http_build_query(array_filter(array_merge($f, [$levelParam => $r['name']]))) : null; ?>
            <tr><td><?= $link ? '<a href="' . e($link) . '">' . e($r['name']) . '</a>' : e($r['name']) ?></td><td><?= number_format((int)$r['total']) ?></td><td><?= number_format((int)$r['in_stock']) ?></td><td><?= number_format((int)$r['needs_attention']) ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$byLocation): ?><tr><td colspan="4">No assets captured for this selection.</td></tr><?php endif; ?>
        </tbody>
    </table>
    </div>
</div>

<div class="card">
    <h2>Captured assets (<?= number_format($kpi['total']) ?>)</h2>
    <?php if ($canDelete && $assets): ?>
    <form method="post" action="<?= e(APP_BASE_URL . '/bdm/assets.php' . ($qs ? '?' . $qs : '')) ?>" id="deleteForm" class="no-print">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="delete">
        <input type="hidden" name="scope" id="deleteScope" value="ids">
        <input type="hidden" name="confirm_text" id="deleteConfirm" value="">
        <div class="stock-bulk">
            <label style="display:flex; gap:6px; align-items:center; margin:0; font-weight:600;"><input type="checkbox" id="checkAll" style="width:auto;"> Select all on this page</label>
            <span class="hint" id="selCount">0 selected</span>
            <?php if ($kpi['total'] > count($assets)): ?>
                <button type="button" class="btn btn-secondary btn-sm" id="selectFilter" hidden>Select all <?= number_format($kpi['total']) ?> matching the filters</button>
            <?php endif; ?>
            <button type="submit" class="btn btn-sm btn-danger" id="deleteBtn" disabled>Delete selected</button>
            <span class="hint">Administrators only. Deleting an item also deletes its audit history and can't be undone.</span>
        </div>
    </form>
    <?php endif; ?>
    <div class="table-wrap">
    <table>
        <thead><tr><?php if ($canDelete && $assets): ?><th class="no-print" style="width:28px;"></th><?php endif; ?><th>Asset tag</th><th>Product</th><th>Serial number</th><th>Condition</th><th>Status</th><th>Location</th><th>Captured by</th><th>Date captured</th><th>Last audited</th><th class="no-print"></th></tr></thead>
        <tbody>
        <?php foreach ($assets as $a): ?>
            <tr>
                <?php if ($canDelete): ?><td class="no-print"><input type="checkbox" name="ids[]" value="<?= (int)$a['id'] ?>" form="deleteForm" class="rowCheck" style="width:auto;" aria-label="Select <?= e($a['asset_tag']) ?>"></td><?php endif; ?>
                <td><?= e($a['asset_tag']) ?></td>
                <td><?= e($a['product_name']) ?><br><span class="hint"><?= e($a['type_name']) ?></span></td>
                <td style="font-family:Consolas,monospace;"><?= $a['serial_number'] ? e($a['serial_number']) : '<span class="hint">—</span>' ?><?= $a['serial_capture_method'] === 'scanned' ? ' <span class="hint" title="Scanned with camera">📷</span>' : '' ?></td>
                <td><span class="badge <?= $conditionBadge[$a['asset_condition']] ?>"><?= e(asset_conditions()[$a['asset_condition']]) ?></span></td>
                <td><span class="badge <?= $statusBadge[$a['status']] ?>"><?= e(asset_statuses()[$a['status']]) ?></span></td>
                <td><?= e($a['local_municipality']) ?><br><span class="hint"><?= e(implode(' · ', array_filter([$a['site_name'], $a['location_detail'], $a['district']]))) ?></span>
                    <?php if ($a['latitude'] !== null): ?><br><a class="hint" href="https://www.google.com/maps?q=<?= e($a['latitude']) ?>,<?= e($a['longitude']) ?>" target="_blank" rel="noopener">GPS <?= e(round((float)$a['latitude'], 5) . ', ' . round((float)$a['longitude'], 5)) ?></a><?php endif; ?></td>
                <td><?= e($a['captured_by_name']) ?></td>
                <td><?= format_date($a['captured_on']) ?></td>
                <td><?php [$al, $ab] = asset_audit_state($a); ?><span class="badge <?= $ab ?>"><?= e($al) ?></span></td>
                <td class="no-print" style="white-space:nowrap;"><?php if ($canCapture): ?><a href="<?= APP_BASE_URL ?>/bdm/asset_audit.php?code=<?= urlencode($a['asset_tag']) ?>">Audit</a> &middot; <a href="<?= APP_BASE_URL ?>/bdm/asset_form.php?id=<?= (int)$a['id'] ?>">Edit</a><?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$assets): ?><tr><td colspan="11">No assets match these filters.<?= $canCapture ? ' <a href="' . APP_BASE_URL . '/bdm/asset_form.php">Capture the first one</a>.' : '' ?></td></tr><?php endif; ?>
        </tbody>
    </table>
    </div>
    <?php if ($pages > 1): $pq = fn($p) => http_build_query(array_filter(array_merge($f, ['page' => $p]))); ?>
    <div class="actions-row no-print" style="margin-top:12px; align-items:center;">
        <?php if ($page > 1): ?><a class="btn btn-sm btn-secondary" href="?<?= $pq($page - 1) ?>">&larr; Previous</a><?php endif; ?>
        <span class="hint">Page <?= number_format($page) ?> of <?= number_format($pages) ?></span>
        <?php if ($page < $pages): ?><a class="btn btn-sm btn-secondary" href="?<?= $pq($page + 1) ?>">Next &rarr;</a><?php endif; ?>
    </div>
    <?php endif; ?>
</div>

<?php if ($canDelete && $assets): ?>
<script>
(function () {
    var form = document.getElementById('deleteForm'), all = document.getElementById('checkAll'), boxes = document.querySelectorAll('.rowCheck'),
        count = document.getElementById('selCount'), btn = document.getElementById('deleteBtn'), scope = document.getElementById('deleteScope'),
        confirmText = document.getElementById('deleteConfirm'), selFilter = document.getElementById('selectFilter'), total = <?= (int)$kpi['total'] ?>;
    function checked() { return document.querySelectorAll('.rowCheck:checked').length; }
    function update() {
        var n = checked(), whole = scope.value === 'filter';
        count.textContent = whole ? 'All ' + total.toLocaleString() + ' matching the filters selected' : n + ' selected';
        btn.disabled = !whole && n === 0;
        btn.textContent = whole ? 'Delete all ' + total.toLocaleString() : (n ? 'Delete ' + n + ' selected' : 'Delete selected');
        all.checked = n > 0 && n === boxes.length;
        all.indeterminate = n > 0 && n < boxes.length;
        if (selFilter) selFilter.hidden = whole || n !== boxes.length;
    }
    all.addEventListener('change', function () { boxes.forEach(function (b) { b.checked = all.checked; }); scope.value = 'ids'; update(); });
    boxes.forEach(function (b) { b.addEventListener('change', function () { scope.value = 'ids'; update(); }); });
    if (selFilter) selFilter.addEventListener('click', function () { scope.value = 'filter'; update(); });
    form.addEventListener('submit', function (ev) {
        if (scope.value === 'filter') {
            var typed = prompt('This deletes ALL ' + total.toLocaleString() + ' stock items matching the current filters, with their audit history. It cannot be undone.\n\nType DELETE to confirm.');
            if (typed === null || typed.trim().toUpperCase() !== 'DELETE') { ev.preventDefault(); if (typed !== null) alert('Nothing was deleted: you need to type DELETE.'); return; }
            confirmText.value = typed;
        } else if (!confirm('Delete ' + checked() + ' stock item(s) and their audit history? This cannot be undone.')) {
            ev.preventDefault();
        }
    });
    update();
})();
</script>
<?php endif; ?>
<style>
    .stock-bulk { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; padding: 10px 12px; margin-bottom: 10px; background: var(--gray-bg); border: 1px solid var(--border); border-radius: 6px; }
    .stat-tile.is-good .stat-num { color: #1e8e3e; }
    .stat-tile.is-warn .stat-num { color: #c5221f; }
    @media print { .no-print { display: none !important; } }
</style>

<?php include __DIR__ . '/../includes/footer.php'; ?>
