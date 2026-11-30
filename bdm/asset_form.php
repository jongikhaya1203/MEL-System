<?php
/**
 * BDM > Asset Capture — capture a new asset or edit one. Product comes from the
 * catalogue (filtered by asset type); serial number is typed or scanned with the
 * phone camera; location is province > district > municipality from the municipal
 * reference list, with an optional site and GPS. "Save & capture another" keeps the
 * product and location so a stack of stock can be scanned quickly.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/assets.php';
require_role(ASSET_CAPTURE_ROLES);

$user = current_user();
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$editing = null;
if ($id) {
    $s = $pdo->prepare('SELECT * FROM assets WHERE id = ?');
    $s->execute([$id]);
    $editing = $s->fetch();
    if (!$editing) {
        flash('error', 'Asset not found.');
        redirect('/bdm/assets.php');
    }
}
$errors = [];
$values = $editing ?: [
    'captured_by_name' => $user['full_name'], 'captured_on' => date('Y-m-d'), 'asset_condition' => 'new', 'status' => 'in_stock',
    'serial_capture_method' => 'manual',
];
// "Save & capture another" carries these forward.
// (The audit screen also sends serial_number + serial_capture_method when a scanned serial isn't registered yet.)
foreach (['product_id', 'asset_condition', 'province', 'district', 'local_municipality', 'location_id', 'location_detail', 'captured_by_name', 'captured_on', 'serial_number', 'serial_capture_method'] as $k) {
    if (!$editing && isset($_GET[$k])) {
        $values[$k] = $_GET[$k];
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    [$clean, $errors] = asset_validate($pdo, $_POST, $editing ? $id : null);
    if (!$editing) {
        unset($clean['status']); // new assets always start as stock on hand
    }
    if (!$errors) {
        if ($editing) {
            asset_update($pdo, $id, $clean, (int)$user['id']);
            flash('success', "Asset {$editing['asset_tag']} updated.");
            redirect('/bdm/assets.php');
        }
        $newId = asset_insert($pdo, $clean, (int)$user['id']);
        $tag = $pdo->query('SELECT asset_tag FROM assets WHERE id = ' . $newId)->fetchColumn();
        flash('success', "Asset $tag captured" . ($clean['serial_number'] ? " (serial {$clean['serial_number']})" : '') . ' and added to stock on hand.');
        if (($_POST['next'] ?? '') === 'another') {
            redirect('/bdm/asset_form.php?' . http_build_query(array_intersect_key($clean, array_flip(['product_id', 'asset_condition', 'province', 'district', 'local_municipality', 'location_id', 'location_detail', 'captured_by_name', 'captured_on']))));
        }
        redirect('/bdm/assets.php');
    }
    $values = array_merge($values, $_POST);
}

$types = asset_types_tree($pdo);
$products = asset_products($pdo);
$sites = asset_locations_list($pdo);
$selectedProduct = (int)($values['product_id'] ?? 0);
$selectedType = 0;
foreach ($products as $p) {
    if ((int)$p['id'] === $selectedProduct) {
        $selectedType = (int)$p['asset_type_id'];
    }
}

$pageTitle = $editing ? 'Edit asset ' . $editing['asset_tag'] : 'Capture asset';
include __DIR__ . '/../includes/header.php';
?>
<div class="page-header">
    <div>
        <h1><?= $editing ? 'Edit asset ' . e($editing['asset_tag']) : 'Capture asset' ?></h1>
        <p class="subtitle">BDM asset register &mdash; captured assets are added to stock on hand</p>
    </div>
    <div class="actions-row" style="margin:0;"><a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/bdm/assets.php">Asset register</a></div>
</div>

<?php if ($errors): ?>
    <div class="alert alert-error"><strong>Please fix:</strong><ul style="margin:6px 0 0 18px;"><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<form method="post" id="assetForm" autocomplete="off">
    <?= csrf_field() ?>
    <input type="hidden" name="id" value="<?= $id ?>">
    <input type="hidden" name="serial_capture_method" id="serial_capture_method" value="<?= e($values['serial_capture_method'] ?? 'manual') ?>">

    <div class="card">
        <h2>Asset</h2>
        <div class="form-grid">
            <div class="field">
                <label for="type_filter">Asset type</label>
                <select id="type_filter">
                    <option value="">All types</option>
                    <?php foreach ($types as $t): ?>
                        <option value="<?= (int)$t['id'] ?>" <?= (int)$t['id'] === $selectedType ? 'selected' : '' ?>><?= str_repeat('&nbsp;&nbsp;&nbsp;', $t['depth']) . e($t['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="product_id">Product (catalogue) *</label>
                <select id="product_id" name="product_id" required></select>
            </div>
            <div class="field full">
                <label for="serial_number">Serial number</label>
                <div style="display:flex; gap:8px;">
                    <input type="text" id="serial_number" name="serial_number" value="<?= e($values['serial_number'] ?? '') ?>" style="flex:1; font-family:Consolas,monospace;" placeholder="Type it, or scan the barcode / QR code">
                    <button type="button" class="btn btn-secondary" id="scanBtn" style="white-space:nowrap;">Scan with camera</button>
                </div>
                <p class="hint" id="scanHint">On a phone, <strong>Scan with camera</strong> reads the barcode or QR code on the box or label (the page must be opened over HTTPS or on this computer). Otherwise type the number.</p>
                <video id="scanVideo" style="display:none; width:100%; max-width:420px; margin-top:8px; border-radius:6px; background:#000;" playsinline muted></video>
                <button type="button" class="btn btn-secondary btn-sm" id="cancelScanBtn" style="display:none; margin-top:8px;">Cancel scan</button>
            </div>
            <div class="field">
                <label>Condition *</label>
                <div class="radio-row">
                    <?php foreach (asset_conditions() as $k => $label): ?>
                        <label><input type="radio" name="asset_condition" value="<?= $k ?>" <?= ($values['asset_condition'] ?? '') === $k ? 'checked' : '' ?> required> <?= e($label) ?></label>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php if ($editing): ?>
            <div class="field">
                <label for="status">Stock status</label>
                <select id="status" name="status">
                    <?php foreach (asset_statuses() as $k => $label): ?>
                        <option value="<?= $k ?>" <?= ($values['status'] ?? '') === $k ? 'selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
                <p class="hint">Only <em>In stock</em> assets count as stock on hand.</p>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="card">
        <h2>Location</h2>
        <div class="form-grid">
            <div class="field">
                <label for="province">Province *</label>
                <select id="province" name="province" required>
                    <option value="">Select province…</option>
                    <?php foreach (sa_provinces() as $p): ?>
                        <option value="<?= e($p) ?>" <?= ($values['province'] ?? '') === $p ? 'selected' : '' ?>><?= e($p) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="district">District *</label>
                <select id="district" name="district" required></select>
            </div>
            <div class="field">
                <label for="local_municipality">Municipality *</label>
                <select id="local_municipality" name="local_municipality" required></select>
            </div>
            <div class="field">
                <label for="location_id">Site / depot (optional)</label>
                <select id="location_id" name="location_id"></select>
            </div>
            <div class="field full">
                <label for="location_detail">Location detail (optional)</label>
                <input type="text" id="location_detail" name="location_detail" value="<?= e($values['location_detail'] ?? '') ?>" placeholder="e.g. village, household, storeroom shelf">
            </div>
            <div class="field">
                <label for="latitude">Latitude</label>
                <input type="text" id="latitude" name="latitude" value="<?= e((string)($values['latitude'] ?? '')) ?>" inputmode="decimal">
            </div>
            <div class="field">
                <label for="longitude">Longitude</label>
                <input type="text" id="longitude" name="longitude" value="<?= e((string)($values['longitude'] ?? '')) ?>" inputmode="decimal">
            </div>
            <div class="field full">
                <button type="button" class="btn btn-secondary btn-sm" id="gpsBtn">Use my current location (GPS)</button>
                <span class="hint" id="gpsStatus"></span>
            </div>
        </div>
    </div>

    <div class="card">
        <h2>Capture details</h2>
        <div class="form-grid">
            <div class="field">
                <label for="captured_by_name">Captured by *</label>
                <input type="text" id="captured_by_name" name="captured_by_name" value="<?= e($values['captured_by_name'] ?? '') ?>" required>
            </div>
            <div class="field">
                <label for="captured_on">Date captured *</label>
                <input type="date" id="captured_on" name="captured_on" value="<?= e($values['captured_on'] ?? '') ?>" max="<?= date('Y-m-d') ?>" required>
            </div>
            <div class="field full">
                <label for="notes">Notes</label>
                <textarea id="notes" name="notes" rows="2"><?= e($values['notes'] ?? '') ?></textarea>
            </div>
        </div>
        <?php if ($editing): ?><p class="hint">Asset <?= e($editing['asset_tag']) ?> &middot; recorded <?= format_datetime($editing['created_at']) ?><?= $editing['updated_at'] !== $editing['created_at'] ? ', last updated ' . format_datetime($editing['updated_at']) : '' ?>.</p><?php endif; ?>
    </div>

    <div class="actions-row">
        <button type="submit" class="btn" name="next" value="list"><?= $editing ? 'Save changes' : 'Save asset' ?></button>
        <?php if (!$editing): ?><button type="submit" class="btn btn-secondary" name="next" value="another">Save &amp; capture another</button><?php endif; ?>
        <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/bdm/assets.php">Cancel</a>
    </div>
</form>

<style>.radio-row { display: flex; gap: 18px; flex-wrap: wrap; padding-top: 6px; } .radio-row label { display: flex; gap: 6px; align-items: center; font-weight: normal; margin: 0; }</style>
<script src="<?= APP_BASE_URL ?>/assets/vendor/zxing.min.js"></script>
<script src="<?= APP_BASE_URL ?>/assets/js/serial_scan.js"></script>
<script>
(function () {
    var MUNI = <?= json_encode(sa_municipal_structure(), JSON_UNESCAPED_UNICODE) ?>;
    var PRODUCTS = <?= json_encode(array_map(fn($p) => ['id' => (int)$p['id'], 'type' => (int)$p['asset_type_id'], 'label' => $p['name'] . ' (' . $p['sku'] . ')'], $products), JSON_UNESCAPED_UNICODE) ?>;
    var TYPE_KIDS = <?= json_encode(array_reduce($types, function ($c, $t) { $c[(int)$t['id']] = (int)$t['parent_id']; return $c; }, []), JSON_FORCE_OBJECT) ?>;
    var SITES = <?= json_encode(array_map(fn($s) => ['id' => (int)$s['id'], 'name' => $s['name'] . ' (' . $s['location_type'] . ')', 'p' => $s['province'], 'd' => $s['district'], 'l' => $s['local_municipality'], 'lat' => $s['latitude'], 'lng' => $s['longitude']], $sites), JSON_UNESCAPED_UNICODE) ?>;
    var sel = { product: <?= json_encode((string)($values['product_id'] ?? '')) ?>, district: <?= json_encode($values['district'] ?? '') ?>, local: <?= json_encode($values['local_municipality'] ?? '') ?>, site: <?= json_encode((string)($values['location_id'] ?? '')) ?> };
    var $ = function (id) { return document.getElementById(id); };

    function fill(select, items, placeholder, selected) {
        select.innerHTML = '';
        var o = document.createElement('option'); o.value = ''; o.textContent = placeholder; select.appendChild(o);
        items.forEach(function (it) {
            var op = document.createElement('option'); op.value = it.value; op.textContent = it.label;
            if (String(it.value) === String(selected)) { op.selected = true; }
            select.appendChild(op);
        });
    }
    // Is type t equal to, or below, type root?
    function under(t, root) { while (t) { if (t === root) { return true; } t = TYPE_KIDS[t] || 0; } return false; }
    function products() {
        var root = parseInt($('type_filter').value || '0', 10);
        fill($('product_id'), PRODUCTS.filter(function (p) { return !root || under(p.type, root); }).map(function (p) { return { value: p.id, label: p.label }; }), 'Select product…', sel.product);
    }
    function districts() {
        fill($('district'), (MUNI[$('province').value] || []).map(function (d) { return { value: d.district, label: d.district }; }), $('province').value ? 'Select district…' : 'Select province first…', sel.district);
    }
    function locals() {
        var row = (MUNI[$('province').value] || []).filter(function (d) { return d.district === $('district').value; })[0];
        fill($('local_municipality'), (row ? row.locals : []).map(function (l) { return { value: l, label: l }; }), row ? 'Select municipality…' : 'Select district first…', sel.local);
    }
    function sites() {
        var list = SITES.filter(function (s) { return s.p === $('province').value && s.d === $('district').value && s.l === $('local_municipality').value; });
        fill($('location_id'), list.map(function (s) { return { value: s.id, label: s.name }; }), list.length ? 'No specific site' : 'No sites set up for this municipality', sel.site);
    }
    $('type_filter').addEventListener('change', function () { sel.product = ''; products(); });
    $('product_id').addEventListener('change', function () { sel.product = this.value; });
    $('province').addEventListener('change', function () { sel.district = sel.local = sel.site = ''; districts(); locals(); sites(); });
    $('district').addEventListener('change', function () { sel.local = sel.site = ''; locals(); sites(); });
    $('local_municipality').addEventListener('change', function () { sel.site = ''; sites(); });
    $('location_id').addEventListener('change', function () {
        var s = SITES.filter(function (x) { return String(x.id) === $('location_id').value; })[0];
        if (s && s.lat && !$('latitude').value) { $('latitude').value = s.lat; $('longitude').value = s.lng; $('gpsStatus').textContent = ' Site coordinates filled in.'; }
    });
    products(); districts(); locals(); sites();

    // GPS
    $('gpsBtn').addEventListener('click', function () {
        if (!navigator.geolocation) { $('gpsStatus').textContent = ' This browser cannot provide a location.'; return; }
        $('gpsStatus').textContent = ' Getting location…';
        navigator.geolocation.getCurrentPosition(function (p) {
            $('latitude').value = p.coords.latitude.toFixed(7);
            $('longitude').value = p.coords.longitude.toFixed(7);
            $('gpsStatus').textContent = ' Location captured (accuracy about ' + Math.round(p.coords.accuracy) + ' m).';
        }, function (err) { $('gpsStatus').textContent = ' Could not get location: ' + err.message; }, { enableHighAccuracy: true, timeout: 15000 });
    });

    // Serial scan (shared scanner: assets/js/serial_scan.js).
    $('serial_number').addEventListener('input', function () { $('serial_capture_method').value = 'manual'; });
    SerialScan.attach({
        button: $('scanBtn'), cancel: $('cancelScanBtn'), video: $('scanVideo'), hint: $('scanHint'),
        onFound: function (text) {
            $('serial_number').value = text;
            $('serial_capture_method').value = 'scanned';
            $('scanHint').textContent = 'Serial number scanned: ' + text + ' — check it matches the label.';
        }
    });
})();
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
