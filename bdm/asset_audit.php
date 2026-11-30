<?php
/**
 * BDM > Asset Audit — scan (or type) a serial number or asset tag and the asset's latest
 * recorded details fill in automatically: product, condition, status, location (province,
 * district, municipality, site, detail, GPS), who captured it, and when it was last
 * audited. The auditor confirms the location is still valid, records that it has moved
 * (new location pre-filled from the old one), or that it was not found; condition and GPS
 * are captured too. Each audit is kept with a before / after snapshot and the asset
 * record is updated, so the next scan shows the new state.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/assets.php';
require_role(ASSET_CAPTURE_ROLES);

$user = current_user();
$code = trim((string)($_GET['code'] ?? $_POST['code'] ?? ''));
$method = ($_GET['method'] ?? $_POST['serial_capture_method'] ?? '') === 'scanned' ? 'scanned' : 'manual';
$asset = $code !== '' ? asset_find_by_code($pdo, $code) : null;
$errors = [];
$form = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    if (!$asset) {
        flash('error', 'That asset could not be found — scan it again.');
        redirect('/bdm/asset_audit.php');
    }
    $errors = asset_record_audit($pdo, $asset, $_POST, (int)$user['id']);
    if (!$errors) {
        $label = asset_audit_outcomes()[$_POST['outcome']];
        flash($_POST['outcome'] === 'not_found' ? 'warning' : 'success', "Audit saved for {$asset['asset_tag']}" . ($asset['serial_number'] ? " (serial {$asset['serial_number']})" : '') . ": $label. Scan the next asset.");
        redirect('/bdm/asset_audit.php');
    }
    $form = $_POST;
}

$history = $asset ? asset_audit_history($pdo, (int)$asset['id']) : [];
$sites = asset_locations_list($pdo);
$recent = $pdo->prepare('SELECT au.audited_at, au.outcome, a.asset_tag, a.serial_number, p.name product, au.new_local, au.prev_local
                         FROM asset_audits au JOIN assets a ON a.id = au.asset_id JOIN asset_products p ON p.id = a.product_id
                         WHERE au.audited_by_user = ? AND au.audited_on = CURDATE() ORDER BY au.id DESC LIMIT 10');
$recent->execute([$user['id']]);
$recent = $recent->fetchAll();
$outcomeBadge = ['confirmed' => 'badge-closed', 'location_changed' => 'badge-progress', 'not_found' => 'badge-overdue'];
$f = fn($k, $default = '') => e((string)($form[$k] ?? $default));

$pageTitle = 'Asset audit';
include __DIR__ . '/../includes/header.php';
?>
<div class="page-header">
    <div>
        <h1>Asset audit</h1>
        <p class="subtitle">Scan an asset to confirm it is still where the register says &mdash; or record where it is now</p>
    </div>
    <div class="actions-row" style="margin:0;">
        <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/bdm/asset_audits.php">Audit history</a>
        <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/bdm/assets.php?audit=due">Assets due for audit</a>
    </div>
</div>

<div class="card">
    <h2>1. Scan the asset</h2>
    <form method="get" id="findForm" style="margin:0;">
        <input type="hidden" name="method" id="method" value="manual">
        <div style="display:flex; gap:8px; flex-wrap:wrap;">
            <input type="text" name="code" id="code" value="<?= e($code) ?>" placeholder="Serial number or asset tag" style="flex:1; min-width:220px; font-family:Consolas,monospace;" autofocus>
            <button type="button" class="btn" id="scanBtn">Scan with camera</button>
            <button type="submit" class="btn btn-secondary">Find</button>
        </div>
        <p class="hint" id="scanHint">Scan the barcode / QR code on the asset, or type its serial number or asset tag (spaces and dashes don't matter).</p>
        <video id="scanVideo" style="display:none; width:100%; max-width:420px; border-radius:6px; background:#000;" playsinline muted></video>
        <button type="button" class="btn btn-secondary btn-sm" id="cancelScanBtn" style="display:none; margin-top:8px;">Cancel scan</button>
    </form>
</div>

<?php if ($code !== '' && !$asset): ?>
    <div class="alert alert-warning">
        No asset is registered with serial number or asset tag <strong><?= e($code) ?></strong>.
        <a href="<?= APP_BASE_URL ?>/bdm/asset_form.php?<?= e(http_build_query(['serial_number' => $code, 'serial_capture_method' => $method])) ?>">Capture it as a new asset</a> with this serial number filled in.
    </div>
<?php endif; ?>

<?php if ($asset): [$auditLabel, $auditBadge] = asset_audit_state($asset); ?>
<?php if ($errors): ?>
    <div class="alert alert-error"><strong>Please fix:</strong><ul style="margin:6px 0 0 18px;"><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<div class="card">
    <h2>2. Asset on record</h2>
    <p class="hint" style="margin-top:0;">Filled in from the asset's latest history &mdash; <?= $asset['last_audited_on'] ? 'its last audit on ' . format_date($asset['last_audited_on']) . ' by ' . e($asset['last_audited_by']) : 'its capture on ' . format_date($asset['captured_on']) . ' (it has not been audited before)' ?>.</p>
    <dl class="detail-grid">
        <dt>Asset</dt><dd><strong><?= e($asset['asset_tag']) ?></strong> &mdash; <?= e($asset['product_name']) ?> <span class="hint">(<?= e($asset['sku']) ?>, <?= e($asset['type_name']) ?>)</span></dd>
        <dt>Serial number</dt><dd style="font-family:Consolas,monospace;"><?= $asset['serial_number'] ? e($asset['serial_number']) : '<span class="hint">none</span>' ?></dd>
        <dt>Condition / status</dt><dd><?= e(asset_conditions()[$asset['asset_condition']]) ?> &middot; <?= e(asset_statuses()[$asset['status']]) ?></dd>
        <dt>Recorded location</dt><dd><strong><?= e($asset['local_municipality']) ?></strong>, <?= e($asset['district']) ?>, <?= e($asset['province']) ?>
            <?= $asset['site_name'] ? '<br>Site: ' . e($asset['site_name']) : '' ?><?= $asset['location_detail'] ? '<br>' . e($asset['location_detail']) : '' ?>
            <?php if ($asset['latitude'] !== null): ?><br><a href="https://www.google.com/maps?q=<?= e($asset['latitude']) ?>,<?= e($asset['longitude']) ?>" target="_blank" rel="noopener">GPS <?= e($asset['latitude'] . ', ' . $asset['longitude']) ?></a><?php else: ?><br><span class="hint">No GPS on record</span><?php endif; ?></dd>
        <dt>Captured</dt><dd><?= format_date($asset['captured_on']) ?> by <?= e($asset['captured_by_name']) ?></dd>
        <dt>Last audited</dt><dd><span class="badge <?= $auditBadge ?>"><?= e($auditLabel) ?></span>
            <?php if ($asset['last_audited_on']): ?> by <?= e($asset['last_audited_by']) ?> &mdash; <?= e(asset_audit_outcomes()[$asset['last_audit_outcome']] ?? '') ?><?php endif; ?></dd>
    </dl>
</div>

<form method="post" id="auditForm">
    <?= csrf_field() ?>
    <input type="hidden" name="code" value="<?= e($code) ?>">
    <input type="hidden" name="serial_capture_method" value="<?= $method ?>">
    <div class="card">
        <h2>3. Audit</h2>
        <div class="field">
            <label>Is the asset at the recorded location?</label>
            <div class="outcome-row">
                <?php foreach (['confirmed' => 'Yes — location confirmed', 'location_changed' => 'No — it has moved', 'not_found' => 'Asset not found'] as $k => $label): ?>
                    <label class="outcome-opt"><input type="radio" name="outcome" value="<?= $k ?>" <?= ($form['outcome'] ?? '') === $k ? 'checked' : '' ?> required> <?= $label ?></label>
                <?php endforeach; ?>
            </div>
        </div>

        <div id="newLocation" style="display:none; margin-top:12px;">
            <h3 style="margin:0 0 6px;">Where it is now</h3>
            <p class="hint" style="margin-top:0;">Pre-filled with the recorded location &mdash; change what is different.</p>
            <div class="form-grid">
                <div class="field"><label for="province">Province</label>
                    <select id="province" name="province"><?php foreach (sa_provinces() as $p): ?><option <?= ($form['province'] ?? $asset['province']) === $p ? 'selected' : '' ?>><?= e($p) ?></option><?php endforeach; ?></select></div>
                <div class="field"><label for="district">District</label><select id="district" name="district"></select></div>
                <div class="field"><label for="local_municipality">Municipality</label><select id="local_municipality" name="local_municipality"></select></div>
                <div class="field"><label for="location_id">Site / depot</label><select id="location_id" name="location_id"></select></div>
                <div class="field full"><label for="location_detail">Location detail</label><input type="text" id="location_detail" name="location_detail" value="<?= $f('location_detail', (string)$asset['location_detail']) ?>"></div>
            </div>
        </div>

        <div class="form-grid" id="foundFields" style="margin-top:12px;">
            <div class="field">
                <label>Condition now</label>
                <div class="outcome-row">
                    <?php foreach (asset_conditions() as $k => $label): ?>
                        <label><input type="radio" name="asset_condition" value="<?= $k ?>" <?= ($form['asset_condition'] ?? $asset['asset_condition']) === $k ? 'checked' : '' ?>> <?= e($label) ?></label>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <div class="form-grid" style="margin-top:12px;">
            <div class="field"><label for="latitude">GPS at audit &mdash; latitude</label><input type="text" id="latitude" name="latitude" value="<?= $f('latitude') ?>" inputmode="decimal"></div>
            <div class="field"><label for="longitude">Longitude</label><input type="text" id="longitude" name="longitude" value="<?= $f('longitude') ?>" inputmode="decimal"></div>
            <div class="field full"><button type="button" class="btn btn-secondary btn-sm" id="gpsBtn">Use my current location (GPS)</button> <span class="hint" id="gpsStatus"></span></div>
            <div class="field"><label for="auditor_name">Audited by *</label><input type="text" id="auditor_name" name="auditor_name" value="<?= $f('auditor_name', $user['full_name']) ?>" required></div>
            <div class="field"><label for="audited_on">Audit date *</label><input type="date" id="audited_on" name="audited_on" value="<?= $f('audited_on', date('Y-m-d')) ?>" max="<?= date('Y-m-d') ?>" required></div>
            <div class="field full"><label for="notes">Notes</label><textarea id="notes" name="notes" rows="2"><?= $f('notes') ?></textarea></div>
        </div>
    </div>
    <div class="actions-row">
        <button type="submit" class="btn">Save audit</button>
        <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/bdm/asset_audit.php">Cancel</a>
    </div>
</form>

<div class="card">
    <h2>Audit history for <?= e($asset['asset_tag']) ?></h2>
    <?php if (!$history): ?>
        <p class="hint" style="margin:0;">Never audited &mdash; captured <?= format_date($asset['captured_on']) ?> by <?= e($asset['captured_by_name']) ?> in <?= e($asset['local_municipality']) ?>.</p>
    <?php else: ?>
    <div class="table-wrap"><table>
        <thead><tr><th>Date</th><th>Audited by</th><th>Outcome</th><th>Recorded location then</th><th>Found at</th><th>Condition</th><th>Notes</th></tr></thead>
        <tbody>
        <?php foreach ($history as $h): ?>
            <tr>
                <td><?= format_date($h['audited_on']) ?></td><td><?= e($h['auditor_name']) ?></td>
                <td><span class="badge <?= $outcomeBadge[$h['outcome']] ?>"><?= e(asset_audit_outcomes()[$h['outcome']]) ?></span></td>
                <td><?= e($h['prev_local']) ?><?= $h['prev_site'] ? ' · ' . e($h['prev_site']) : '' ?><?= $h['prev_location_detail'] ? '<br><span class="hint">' . e($h['prev_location_detail']) . '</span>' : '' ?></td>
                <td><?= $h['outcome'] === 'not_found' ? '<span class="hint">—</span>' : e($h['new_local']) . ($h['new_site'] ? ' · ' . e($h['new_site']) : '') . ($h['new_location_detail'] ? '<br><span class="hint">' . e($h['new_location_detail']) . '</span>' : '') ?>
                    <?= $h['latitude'] !== null ? '<br><span class="hint">GPS ' . e(round((float)$h['latitude'], 5) . ', ' . round((float)$h['longitude'], 5)) . '</span>' : '' ?></td>
                <td><?= e(asset_conditions()[$h['prev_condition']] ?? $h['prev_condition']) ?><?= $h['new_condition'] && $h['new_condition'] !== $h['prev_condition'] ? ' → ' . e(asset_conditions()[$h['new_condition']] ?? $h['new_condition']) : '' ?></td>
                <td><?= e((string)$h['notes']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($recent): ?>
<div class="card">
    <h2>Your audits today (<?= count($recent) ?>)</h2>
    <div class="table-wrap"><table>
        <thead><tr><th>Time</th><th>Asset</th><th>Serial</th><th>Product</th><th>Outcome</th><th>Municipality</th></tr></thead>
        <tbody>
        <?php foreach ($recent as $r): ?>
            <tr><td><?= date('H:i', strtotime($r['audited_at'])) ?></td><td><?= e($r['asset_tag']) ?></td><td style="font-family:Consolas,monospace;"><?= e((string)$r['serial_number']) ?></td>
                <td><?= e($r['product']) ?></td><td><span class="badge <?= $outcomeBadge[$r['outcome']] ?>"><?= e(asset_audit_outcomes()[$r['outcome']]) ?></span></td><td><?= e($r['new_local'] ?? $r['prev_local']) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
</div>
<?php endif; ?>

<style>
    .outcome-row { display: flex; gap: 10px 18px; flex-wrap: wrap; padding-top: 6px; }
    .outcome-row label { display: flex; gap: 6px; align-items: center; font-weight: normal; margin: 0; }
    .outcome-opt { border: 1px solid var(--border); border-radius: 6px; padding: 10px 14px; background: #fff; cursor: pointer; }
    .outcome-opt:has(input:checked) { border-color: var(--orange, #f29900); background: #fff8e8; }
</style>
<script src="<?= APP_BASE_URL ?>/assets/vendor/zxing.min.js"></script>
<script src="<?= APP_BASE_URL ?>/assets/js/serial_scan.js"></script>
<script>
(function () {
    var $ = function (id) { return document.getElementById(id); };
    // Scanning fills the box and looks the asset up straight away.
    SerialScan.attach({
        button: $('scanBtn'), cancel: $('cancelScanBtn'), video: $('scanVideo'), hint: $('scanHint'),
        onFound: function (text) { $('code').value = text; $('method').value = 'scanned'; $('scanHint').textContent = 'Scanned ' + text + ' — looking it up…'; $('findForm').submit(); }
    });
    $('code').addEventListener('input', function () { $('method').value = 'manual'; });
    if (!$('auditForm')) { return; }

    var MUNI = <?= json_encode(sa_municipal_structure(), JSON_UNESCAPED_UNICODE) ?>;
    var SITES = <?= json_encode(array_map(fn($s) => ['id' => (int)$s['id'], 'name' => $s['name'] . ' (' . $s['location_type'] . ')', 'p' => $s['province'], 'd' => $s['district'], 'l' => $s['local_municipality']], $sites), JSON_UNESCAPED_UNICODE) ?>;
    var sel = { d: <?= json_encode($form['district'] ?? $asset['district'] ?? '') ?>, l: <?= json_encode($form['local_municipality'] ?? $asset['local_municipality'] ?? '') ?>, s: <?= json_encode((string)($form['location_id'] ?? $asset['location_id'] ?? '')) ?> };
    function opts(el, list, ph, cur) {
        el.innerHTML = '';
        el.add(new Option(ph, ''));
        list.forEach(function (x) { var o = new Option(x.label, x.value); o.selected = String(x.value) === String(cur); el.add(o); });
    }
    function fillD() { opts($('district'), (MUNI[$('province').value] || []).map(function (d) { return { value: d.district, label: d.district }; }), 'Select district…', sel.d); }
    function fillL() { var r = (MUNI[$('province').value] || []).filter(function (d) { return d.district === $('district').value; })[0]; opts($('local_municipality'), (r ? r.locals : []).map(function (l) { return { value: l, label: l }; }), 'Select municipality…', sel.l); }
    function fillS() { var l = SITES.filter(function (s) { return s.p === $('province').value && s.d === $('district').value && s.l === $('local_municipality').value; }); opts($('location_id'), l.map(function (s) { return { value: s.id, label: s.name }; }), l.length ? 'No specific site' : 'No sites in this municipality', sel.s); }
    $('province').addEventListener('change', function () { sel.d = sel.l = sel.s = ''; fillD(); fillL(); fillS(); });
    $('district').addEventListener('change', function () { sel.l = sel.s = ''; fillL(); fillS(); });
    $('local_municipality').addEventListener('change', function () { sel.s = ''; fillS(); });
    fillD(); fillL(); fillS();

    function outcomeChanged() {
        var v = (document.querySelector('input[name=outcome]:checked') || {}).value;
        $('newLocation').style.display = v === 'location_changed' ? '' : 'none';
        $('foundFields').style.display = v === 'not_found' ? 'none' : '';
        ['province', 'district', 'local_municipality'].forEach(function (id) { $(id).required = v === 'location_changed'; });
    }
    document.querySelectorAll('input[name=outcome]').forEach(function (r) { r.addEventListener('change', outcomeChanged); });
    outcomeChanged();

    $('gpsBtn').addEventListener('click', function () {
        if (!navigator.geolocation) { $('gpsStatus').textContent = ' This browser cannot provide a location.'; return; }
        $('gpsStatus').textContent = ' Getting location…';
        navigator.geolocation.getCurrentPosition(function (p) {
            $('latitude').value = p.coords.latitude.toFixed(7);
            $('longitude').value = p.coords.longitude.toFixed(7);
            $('gpsStatus').textContent = ' Location captured (accuracy about ' + Math.round(p.coords.accuracy) + ' m).';
        }, function (err) { $('gpsStatus').textContent = ' Could not get location: ' + err.message; }, { enableHighAccuracy: true, timeout: 15000 });
    });
})();
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
