<?php
/**
 * BDM > Asset Capture > Setup (super admin only) — maintains the hierarchies asset
 * capture uses: asset types (a tree: e.g. Set-Top Boxes › DTT Set-Top Box), the
 * product catalogue (each product belongs to a type), and named sites / depots under a
 * province › district › municipality. Items in use are deactivated rather than deleted,
 * so captured assets keep their history.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/assets.php';
require_super_admin();

$tab = in_array($_GET['tab'] ?? $_POST['tab'] ?? '', ['types', 'products', 'sites'], true) ? ($_GET['tab'] ?? $_POST['tab']) : 'types';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $do = $_POST['do'] ?? '';
    $id = (int)($_POST['id'] ?? 0);
    $v = fn($k) => trim((string)($_POST[$k] ?? ''));
    try {
        if ($tab === 'types' && $do === 'save') {
            $parent = (int)$v('parent_id') ?: null;
            if ($id && $parent && in_array($parent, asset_type_descendants($pdo, $id), true)) {
                throw new RuntimeException('A type cannot sit under itself or one of its own sub-types.');
            }
            if ($v('name') === '' || $v('code') === '') {
                throw new RuntimeException('Enter a code and a name.');
            }
            $vals = [$parent, strtoupper(preg_replace('/[^A-Za-z0-9-]/', '', $v('code'))), $v('name'), $v('description') ?: null, (int)$v('sort_order')];
            if ($id) {
                $pdo->prepare('UPDATE asset_types SET parent_id = ?, code = ?, name = ?, description = ?, sort_order = ? WHERE id = ?')->execute([...$vals, $id]);
            } else {
                $pdo->prepare('INSERT INTO asset_types (parent_id, code, name, description, sort_order) VALUES (?, ?, ?, ?, ?)')->execute($vals);
            }
            flash('success', 'Asset type "' . $v('name') . '" saved.');
        } elseif ($tab === 'products' && $do === 'save') {
            if ($v('name') === '' || $v('sku') === '' || !(int)$v('asset_type_id')) {
                throw new RuntimeException('Enter a SKU, a name and an asset type.');
            }
            $vals = [(int)$v('asset_type_id'), strtoupper($v('sku')), $v('name'), $v('manufacturer') ?: null, $v('model') ?: null, $v('description') ?: null];
            if ($id) {
                $pdo->prepare('UPDATE asset_products SET asset_type_id = ?, sku = ?, name = ?, manufacturer = ?, model = ?, description = ? WHERE id = ?')->execute([...$vals, $id]);
                // Assets follow their product's type.
                $pdo->prepare('UPDATE assets SET asset_type_id = ? WHERE product_id = ?')->execute([(int)$v('asset_type_id'), $id]);
            } else {
                $pdo->prepare('INSERT INTO asset_products (asset_type_id, sku, name, manufacturer, model, description) VALUES (?, ?, ?, ?, ?, ?)')->execute($vals);
            }
            flash('success', 'Product "' . $v('name') . '" saved.');
        } elseif ($tab === 'sites' && $do === 'save') {
            if ($v('name') === '' || !sa_validate_municipality($v('province'), $v('district'), $v('local_municipality'))) {
                throw new RuntimeException('Enter a name and choose a valid province, district and municipality.');
            }
            $lat = $v('latitude') !== '' ? (float)str_replace(',', '.', $v('latitude')) : null;
            $lng = $v('longitude') !== '' ? (float)str_replace(',', '.', $v('longitude')) : null;
            $vals = [$v('name'), $v('location_type') ?: 'Site', $v('province'), $v('district'), $v('local_municipality'), $lat, $lng];
            if ($id) {
                $pdo->prepare('UPDATE asset_locations SET name = ?, location_type = ?, province = ?, district = ?, local_municipality = ?, latitude = ?, longitude = ? WHERE id = ?')->execute([...$vals, $id]);
            } else {
                $pdo->prepare('INSERT INTO asset_locations (name, location_type, province, district, local_municipality, latitude, longitude) VALUES (?, ?, ?, ?, ?, ?, ?)')->execute($vals);
            }
            flash('success', 'Site "' . $v('name') . '" saved.');
        } elseif ($do === 'toggle' && $id) {
            $table = ['types' => 'asset_types', 'products' => 'asset_products', 'sites' => 'asset_locations'][$tab];
            $pdo->prepare("UPDATE $table SET is_active = 1 - is_active WHERE id = ?")->execute([$id]);
            flash('success', 'Updated.');
        } elseif ($do === 'delete' && $id) {
            [$table, $usedSql] = [
                'types' => ['asset_types', 'SELECT (SELECT COUNT(*) FROM assets WHERE asset_type_id = ?) + (SELECT COUNT(*) FROM asset_products WHERE asset_type_id = ?) + (SELECT COUNT(*) FROM asset_types WHERE parent_id = ?)'],
                'products' => ['asset_products', 'SELECT COUNT(*) FROM assets WHERE product_id = ? + 0 * ? + 0 * ?'],
                'sites' => ['asset_locations', 'SELECT COUNT(*) FROM assets WHERE location_id = ? + 0 * ? + 0 * ?'],
            ][$tab];
            $u = $pdo->prepare($usedSql);
            $u->execute([$id, $id, $id]);
            if ((int)$u->fetchColumn() > 0) {
                throw new RuntimeException('This is in use (by assets, products or sub-types) — deactivate it instead.');
            }
            $pdo->prepare("DELETE FROM $table WHERE id = ?")->execute([$id]);
            flash('success', 'Deleted.');
        }
    } catch (PDOException $e) {
        flash('error', $e->getCode() === '23000' ? 'That code / SKU / site name is already used.' : 'Could not save: ' . $e->getMessage());
    } catch (RuntimeException $e) {
        flash('error', $e->getMessage());
    }
    redirect('/bdm/asset_setup.php?tab=' . $tab);
}

$types = asset_types_tree($pdo, false);
$products = asset_products($pdo, false);
$sites = asset_locations_list($pdo, false);
$usage = [
    'types' => $pdo->query('SELECT asset_type_id, COUNT(*) FROM assets GROUP BY asset_type_id')->fetchAll(PDO::FETCH_KEY_PAIR),
    'products' => $pdo->query('SELECT product_id, COUNT(*) FROM assets GROUP BY product_id')->fetchAll(PDO::FETCH_KEY_PAIR),
    'sites' => $pdo->query('SELECT location_id, COUNT(*) FROM assets WHERE location_id IS NOT NULL GROUP BY location_id')->fetchAll(PDO::FETCH_KEY_PAIR),
];
$edit = null;
if ((int)($_GET['edit'] ?? 0)) {
    $list = ['types' => $types, 'products' => $products, 'sites' => $sites][$tab];
    foreach ($list as $row) {
        if ((int)$row['id'] === (int)$_GET['edit']) {
            $edit = $row;
        }
    }
}

$pageTitle = 'Asset setup';
include __DIR__ . '/../includes/header.php';
?>
<div class="page-header">
    <div>
        <h1>Asset setup</h1>
        <p class="subtitle">Super admin &mdash; the asset type hierarchy, product catalogue and sites used when capturing BDM assets</p>
    </div>
    <div class="actions-row" style="margin:0;"><a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/bdm/assets.php">Asset register</a></div>
</div>

<div class="actions-row">
    <?php foreach (['types' => 'Asset types', 'products' => 'Product catalogue', 'sites' => 'Sites / depots'] as $k => $label): ?>
        <a class="btn <?= $tab === $k ? '' : 'btn-secondary' ?>" href="?tab=<?= $k ?>"><?= $label ?></a>
    <?php endforeach; ?>
</div>

<?php $row = fn($k) => e((string)($edit[$k] ?? '')); ?>

<?php if ($tab === 'types'): ?>
<div class="card">
    <h2><?= $edit ? 'Edit type' : 'Add an asset type' ?></h2>
    <form method="post" class="form-grid">
        <?= csrf_field() ?><input type="hidden" name="tab" value="types"><input type="hidden" name="do" value="save"><input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
        <div class="field"><label>Parent type</label>
            <select name="parent_id"><option value="">— Top level —</option>
                <?php foreach ($types as $t): if ($edit && in_array((int)$t['id'], asset_type_descendants($pdo, (int)$edit['id']), true)) { continue; } ?>
                    <option value="<?= (int)$t['id'] ?>" <?= (int)($edit['parent_id'] ?? 0) === (int)$t['id'] ? 'selected' : '' ?>><?= str_repeat('&nbsp;&nbsp;&nbsp;', $t['depth']) . e($t['name']) ?></option>
                <?php endforeach; ?></select></div>
        <div class="field"><label>Code *</label><input type="text" name="code" value="<?= $row('code') ?>" required placeholder="e.g. STB-DTT"></div>
        <div class="field"><label>Name *</label><input type="text" name="name" value="<?= $row('name') ?>" required></div>
        <div class="field"><label>Sort order</label><input type="text" inputmode="numeric" name="sort_order" value="<?= $row('sort_order') ?: 0 ?>"></div>
        <div class="field full"><label>Description</label><input type="text" name="description" value="<?= $row('description') ?>"></div>
        <div class="field"><button class="btn"><?= $edit ? 'Save type' : 'Add type' ?></button> <?php if ($edit): ?><a class="btn btn-secondary" href="?tab=types">Cancel</a><?php endif; ?></div>
    </form>
</div>
<div class="card">
    <h2>Asset type hierarchy</h2>
    <div class="table-wrap"><table>
        <thead><tr><th>Type</th><th>Code</th><th>Products</th><th>Assets</th><th>Status</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($types as $t): $nProducts = count(array_filter($products, fn($p) => (int)$p['asset_type_id'] === (int)$t['id'])); ?>
            <tr<?= $t['is_active'] ? '' : ' style="opacity:.55;"' ?>>
                <td style="padding-left:<?= 10 + $t['depth'] * 22 ?>px;"><?= $t['depth'] ? '└ ' : '' ?><strong><?= e($t['name']) ?></strong><?= $t['description'] ? '<br><span class="hint">' . e($t['description']) . '</span>' : '' ?></td>
                <td><?= e($t['code']) ?></td><td><?= $nProducts ?></td><td><?= number_format((int)($usage['types'][$t['id']] ?? 0)) ?></td>
                <td><?= $t['is_active'] ? 'Active' : 'Inactive' ?></td>
                <td style="white-space:nowrap;"><?= setup_actions('types', (int)$t['id'], (bool)$t['is_active']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
</div>
<?php endif; ?>

<?php if ($tab === 'products'): ?>
<div class="card">
    <h2><?= $edit ? 'Edit product' : 'Add a product to the catalogue' ?></h2>
    <form method="post" class="form-grid">
        <?= csrf_field() ?><input type="hidden" name="tab" value="products"><input type="hidden" name="do" value="save"><input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
        <div class="field"><label>Asset type *</label>
            <select name="asset_type_id" required><option value="">Select…</option>
                <?php foreach ($types as $t): ?><option value="<?= (int)$t['id'] ?>" <?= (int)($edit['asset_type_id'] ?? 0) === (int)$t['id'] ? 'selected' : '' ?>><?= str_repeat('&nbsp;&nbsp;&nbsp;', $t['depth']) . e($t['name']) ?></option><?php endforeach; ?>
            </select></div>
        <div class="field"><label>SKU *</label><input type="text" name="sku" value="<?= $row('sku') ?>" required placeholder="e.g. BDM-STB-DTT-STD"></div>
        <div class="field"><label>Name *</label><input type="text" name="name" value="<?= $row('name') ?>" required></div>
        <div class="field"><label>Manufacturer</label><input type="text" name="manufacturer" value="<?= $row('manufacturer') ?>"></div>
        <div class="field"><label>Model</label><input type="text" name="model" value="<?= $row('model') ?>"></div>
        <div class="field full"><label>Description</label><input type="text" name="description" value="<?= $row('description') ?>"></div>
        <div class="field"><button class="btn"><?= $edit ? 'Save product' : 'Add product' ?></button> <?php if ($edit): ?><a class="btn btn-secondary" href="?tab=products">Cancel</a><?php endif; ?></div>
    </form>
</div>
<div class="card">
    <h2>Product catalogue</h2>
    <div class="table-wrap"><table>
        <thead><tr><th>Product</th><th>SKU</th><th>Asset type</th><th>Manufacturer / model</th><th>Assets</th><th>Status</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($products as $p): ?>
            <tr<?= $p['is_active'] ? '' : ' style="opacity:.55;"' ?>>
                <td><strong><?= e($p['name']) ?></strong><?= $p['description'] ? '<br><span class="hint">' . e($p['description']) . '</span>' : '' ?></td>
                <td><?= e($p['sku']) ?></td><td><?= e($p['type_name']) ?></td><td><?= e(trim(($p['manufacturer'] ?? '') . ' ' . ($p['model'] ?? ''))) ?: '<span class="hint">—</span>' ?></td>
                <td><?= number_format((int)($usage['products'][$p['id']] ?? 0)) ?></td><td><?= $p['is_active'] ? 'Active' : 'Inactive' ?></td>
                <td style="white-space:nowrap;"><?= setup_actions('products', (int)$p['id'], (bool)$p['is_active']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
</div>
<?php endif; ?>

<?php if ($tab === 'sites'): ?>
<div class="card">
    <h2><?= $edit ? 'Edit site' : 'Add a site / depot' ?></h2>
    <p class="hint" style="margin-top:0;">Optional named places under a municipality (warehouses, depots, offices, installation sites). Capturers can pick one; every asset still records its province, district and municipality.</p>
    <form method="post" class="form-grid" id="siteForm">
        <?= csrf_field() ?><input type="hidden" name="tab" value="sites"><input type="hidden" name="do" value="save"><input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
        <div class="field"><label>Name *</label><input type="text" name="name" value="<?= $row('name') ?>" required></div>
        <div class="field"><label>Kind</label>
            <select name="location_type"><?php foreach (['Depot', 'Warehouse', 'Office', 'Installation site', 'Site'] as $k): ?><option <?= ($edit['location_type'] ?? 'Depot') === $k ? 'selected' : '' ?>><?= $k ?></option><?php endforeach; ?></select></div>
        <div class="field"><label>Province *</label>
            <select name="province" id="s_province" required><option value="">Select…</option><?php foreach (sa_provinces() as $p): ?><option <?= ($edit['province'] ?? '') === $p ? 'selected' : '' ?>><?= e($p) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label>District *</label><select name="district" id="s_district" required></select></div>
        <div class="field"><label>Municipality *</label><select name="local_municipality" id="s_local" required></select></div>
        <div class="field"><label>Latitude</label><input type="text" name="latitude" value="<?= $row('latitude') ?>"></div>
        <div class="field"><label>Longitude</label><input type="text" name="longitude" value="<?= $row('longitude') ?>"></div>
        <div class="field"><button class="btn"><?= $edit ? 'Save site' : 'Add site' ?></button> <?php if ($edit): ?><a class="btn btn-secondary" href="?tab=sites">Cancel</a><?php endif; ?></div>
    </form>
</div>
<div class="card">
    <h2>Sites / depots</h2>
    <div class="table-wrap"><table>
        <thead><tr><th>Site</th><th>Kind</th><th>Province</th><th>District</th><th>Municipality</th><th>GPS</th><th>Assets</th><th>Status</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($sites as $s): ?>
            <tr<?= $s['is_active'] ? '' : ' style="opacity:.55;"' ?>>
                <td><strong><?= e($s['name']) ?></strong></td><td><?= e($s['location_type']) ?></td><td><?= e($s['province']) ?></td><td><?= e($s['district']) ?></td><td><?= e($s['local_municipality']) ?></td>
                <td><?= $s['latitude'] !== null ? e(round((float)$s['latitude'], 5) . ', ' . round((float)$s['longitude'], 5)) : '<span class="hint">—</span>' ?></td>
                <td><?= number_format((int)($usage['sites'][$s['id']] ?? 0)) ?></td><td><?= $s['is_active'] ? 'Active' : 'Inactive' ?></td>
                <td style="white-space:nowrap;"><?= setup_actions('sites', (int)$s['id'], (bool)$s['is_active']) ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$sites): ?><tr><td colspan="9">No sites yet.</td></tr><?php endif; ?>
        </tbody>
    </table></div>
</div>
<script>
(function () {
    var MUNI = <?= json_encode(sa_municipal_structure(), JSON_UNESCAPED_UNICODE) ?>;
    var selD = <?= json_encode($edit['district'] ?? '') ?>, selL = <?= json_encode($edit['local_municipality'] ?? '') ?>;
    var p = document.getElementById('s_province'), d = document.getElementById('s_district'), l = document.getElementById('s_local');
    function opts(el, list, ph, cur) { el.innerHTML = '<option value="">' + ph + '</option>'; list.forEach(function (x) { var o = new Option(x, x); o.selected = x === cur; el.add(o); }); }
    function fillD() { opts(d, (MUNI[p.value] || []).map(function (x) { return x.district; }), 'Select…', selD); }
    function fillL() { var r = (MUNI[p.value] || []).filter(function (x) { return x.district === d.value; })[0]; opts(l, r ? r.locals : [], 'Select…', selL); }
    p.addEventListener('change', function () { selD = selL = ''; fillD(); fillL(); });
    d.addEventListener('change', function () { selL = ''; fillL(); });
    fillD(); fillL();
})();
</script>
<?php endif; ?>

<?php
/** Edit / activate-deactivate / delete buttons for a setup row. */
function setup_actions(string $tab, int $id, bool $active): string
{
    $form = fn($do, $label, $class, $confirm = '') => '<form method="post" style="display:inline;"' . ($confirm ? ' onsubmit="return confirm(\'' . $confirm . '\')"' : '') . '>'
        . csrf_field() . '<input type="hidden" name="tab" value="' . $tab . '"><input type="hidden" name="do" value="' . $do . '"><input type="hidden" name="id" value="' . $id . '">'
        . '<button class="btn btn-sm ' . $class . '">' . $label . '</button></form> ';
    return '<a class="btn btn-sm btn-secondary" href="?tab=' . $tab . '&edit=' . $id . '">Edit</a> '
        . $form('toggle', $active ? 'Deactivate' : 'Activate', 'btn-secondary')
        . $form('delete', 'Delete', 'btn-danger', 'Delete this permanently? Only possible if nothing uses it.');
}
?>

<?php include __DIR__ . '/../includes/footer.php'; ?>
