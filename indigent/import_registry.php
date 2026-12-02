<?php
/**
 * Indigent Applications > Import (registry format) — upload a CSV or Excel file in the
 * 57-column registry layout. Files of any size: the browser uploads in 8 MB chunks
 * and the server imports in resumable ~20-second steps (see import_registry_api.php),
 * with a progress bar. Clean rows are imported; rows with missing or invalid data go
 * to the exception report (exceptions.php).
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/indigent_registry.php';
require_role(['admin', 'manager']);

$fields = indigent_registry_fields();
$defaults = indigent_registry_default_checked();
$user = current_user();

$openStmt = $pdo->prepare(
    "SELECT id, file_name, status, file_size, bytes_received, csv_size, csv_offset, total_rows, imported_at, error,
            area_province, area_district, area_local, phase
     FROM indigent_import_batches
     WHERE status IN ('uploading','processing','failed') AND (imported_by = ? OR ? = 'admin')
     ORDER BY id DESC LIMIT 10"
);
$openStmt->execute([$user['id'], $user['role']]);
$openBatches = $openStmt->fetchAll();

$pageTitle = 'Import applications (registry format)';
include __DIR__ . '/../includes/header.php';
?>
<div class="page-header">
    <div>
        <h1>Import applications &mdash; registry format</h1>
        <p class="subtitle">Bulk-load beneficiary applications from a CSV or Excel (.xlsx) file in the SACitizen &hellip; Area layout, with an exception report for missing data</p>
    </div>
    <div class="actions-row" style="margin:0;">
        <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/indigent/exceptions.php">Exception report</a>
        <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/indigent/cleansing.php">Cleansing queue</a>
    </div>
</div>

<?php if ($openBatches): ?>
<div class="card">
    <h2>Unfinished imports</h2>
    <div class="table-wrap">
    <table>
        <thead><tr><th>#</th><th>File</th><th>Area &amp; phase</th><th>Started</th><th>Status</th><th>Progress</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($openBatches as $ob):
            $pct = $ob['status'] === 'uploading'
                ? ((int)$ob['file_size'] ? round($ob['bytes_received'] / $ob['file_size'] * 100) . '% uploaded' : '')
                : ((int)$ob['csv_size'] ? round($ob['csv_offset'] / $ob['csv_size'] * 100) . '% processed, ' . number_format((int)$ob['total_rows']) . ' rows' : 'preparing'); ?>
            <tr>
                <td><?= (int)$ob['id'] ?></td>
                <td><?= e($ob['file_name']) ?> <span class="hint">(<?= number_format($ob['file_size'] / 1048576, 1) ?> MB)</span></td>
                <td><?= e(implode(' › ', array_filter([$ob['area_province'], $ob['area_district'], $ob['area_local']])) ?: 'All areas') ?>
                    <?= $ob['phase'] ? '<br><span class="badge badge-progress">Phase ' . (int)$ob['phase'] . '</span>' : '' ?></td>
                <td><?= format_datetime($ob['imported_at']) ?></td>
                <td><?= e(ucfirst($ob['status'])) ?><?= $ob['error'] ? '<br><span class="hint" style="color:#c5221f;">' . e($ob['error']) . '</span>' : '' ?></td>
                <td><?= e($pct) ?></td>
                <td style="white-space:nowrap;">
                    <?php if ($ob['status'] === 'processing'): ?>
                        <button type="button" class="btn btn-sm" data-resume="<?= (int)$ob['id'] ?>">Resume</button>
                    <?php elseif ($ob['status'] === 'failed'): ?>
                        <button type="button" class="btn btn-sm" data-resume="<?= (int)$ob['id'] ?>" data-retry="1">Retry</button>
                    <?php elseif ($ob['status'] === 'uploading'): ?>
                        <span class="hint">Select the same file below to continue uploading.</span>
                    <?php endif; ?>
                    <button type="button" class="btn btn-sm btn-secondary" data-cancel="<?= (int)$ob['id'] ?>">Cancel</button>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>
<?php endif; ?>

<div class="card" id="progressCard" style="display:none;">
    <h2 id="progTitle">Importing&hellip;</h2>
    <div class="prog-label"><span>Upload</span><span id="upText">0%</span></div>
    <div class="prog"><div id="upBar"></div></div>
    <div class="prog-label"><span id="procLabel">Processing</span><span id="procText">waiting</span></div>
    <div class="prog"><div id="procBar"></div></div>
    <p id="progStats" class="hint" style="margin-top:10px;"></p>
    <p id="progMsg"></p>
    <p class="hint">You can leave this page open while it runs. If it is interrupted, come back to this page and click <strong>Resume</strong> under Unfinished imports &mdash; it continues from where it stopped.</p>
</div>

<form id="importForm">
    <div class="card">
        <h2>1. Choose the file</h2>
        <div class="form-grid">
            <div class="field full">
                <label for="import_file">CSV or Excel (.xlsx) file &mdash; any size</label>
                <input type="file" id="import_file" name="import_file" accept=".csv,.xlsx" required>
            </div>
            <div class="field">
                <label for="mode">If a row matches an existing application (same ReferenceNumber or IDNumber)</label>
                <select id="mode" name="mode">
                    <option value="reject_duplicates">Reject it as a duplicate (default)</option>
                    <option value="update">Update the existing application</option>
                </select>
            </div>
        </div>
        <p class="hint">The first row must hold the column names. Columns are matched by name (any order, any case), so extra columns are ignored and missing ones are left blank. Comma, semicolon, tab and pipe separated CSVs are all recognised. Expected columns:</p>
        <p class="hint" style="font-family:Consolas,monospace; font-size:12px; line-height:1.6;"><?= e(implode('  ', array_keys($fields))) ?></p>
        <p class="hint">Large files are uploaded in pieces and imported in steps with a progress bar. CSV is fastest for very large files; an .xlsx is converted to CSV on the server first.</p>
    </div>

    <div class="card">
        <h2>2. Identify the import &mdash; area and phase</h2>
        <p class="hint" style="margin-top:0;">Say which province, district and municipality this file covers, and which phase it belongs to.
            Rows with a blank province / district / municipality are filled in from the area chosen here; rows whose location lies
            <strong>outside</strong> it go to the exception report (accept or cleanse them there). Leave the area blank to take each row's own location.
            The phase is recorded on every application imported from this file, so the register, exports and exception report can be split by phase.</p>
        <div class="form-grid">
            <div class="field">
                <label for="province">Province</label>
                <select id="province" name="province">
                    <option value="">All provinces (from each row)</option>
                    <?php foreach (sa_provinces() as $p): ?>
                        <option value="<?= e($p) ?>"><?= e($p) ?></option>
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
            <div class="field">
                <label for="phase">Phase</label>
                <select id="phase" name="phase">
                    <option value="">Not assigned</option>
                    <?php foreach (indigent_import_phases() as $n => $label): ?>
                        <option value="<?= $n ?>"><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
    </div>

    <div class="card">
        <h2>3. Which fields must be filled in?</h2>
        <p class="hint" style="margin-top:0;">A row with a blank value in any ticked column goes to the <strong>exception report</strong> instead of being imported, where you decide to accept it as it is or move it for cleansing. Invalid values (ID checksum, unknown province, non-numeric income, unreadable dates, bad email) are always reported.</p>
        <div class="actions-row">
            <button type="button" class="btn btn-sm btn-secondary" data-check="defaults">Recommended</button>
            <button type="button" class="btn btn-sm btn-secondary" data-check="all">All columns</button>
            <button type="button" class="btn btn-sm btn-secondary" data-check="none">None</button>
        </div>
        <div class="check-columns">
            <?php foreach ($fields as $name => [$label]): ?>
                <label title="<?= e($label) ?>"><input type="checkbox" name="checked[]" value="<?= e($name) ?>" <?= in_array($name, $defaults, true) ? 'checked' : '' ?>> <?= e($name) ?></label>
            <?php endforeach; ?>
        </div>
    </div>

    <button type="submit" class="btn" id="btnStart">Import &amp; build exception report</button>
    <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/indigent/list.php">Cancel</a>
</form>

<style>
    .check-columns { display: grid; grid-template-columns: repeat(auto-fill, minmax(230px, 1fr)); gap: 4px 16px; margin-top: 12px; font-size: 13px; }
    .check-columns label { display: flex; align-items: center; gap: 6px; font-weight: normal; margin: 0; }
    .prog { height: 14px; background: #eef2f5; border-radius: 7px; overflow: hidden; margin: 4px 0 12px; }
    .prog > div { height: 100%; width: 0; background: var(--orange, #f29900); transition: width .3s ease; }
    .prog-label { display: flex; justify-content: space-between; font-size: 13px; }
</style>
<script src="<?= APP_BASE_URL ?>/assets/js/broadband_forms.js"></script>
<script>
BroadbandForms.municipalities(<?= json_encode(sa_municipal_structure(), JSON_UNESCAPED_UNICODE) ?>, {});
</script>
<script>
(function () {
    var API ='<?= APP_BASE_URL ?>/indigent/import_registry_api.php';
    var CSRF = <?= json_encode(csrf_token()) ?>;
    var BASE = '<?= APP_BASE_URL ?>';
    var OPEN = <?= json_encode(array_map(fn($b) => ['id' => (int)$b['id'], 'name' => $b['file_name'], 'size' => (int)$b['file_size'], 'received' => (int)$b['bytes_received'], 'status' => $b['status']], $openBatches)) ?>;
    var defaults = <?= json_encode($defaults) ?>;

    document.querySelectorAll('[data-check]').forEach(function (b) {
        b.addEventListener('click', function () {
            var mode = b.getAttribute('data-check');
            document.querySelectorAll('input[name="checked[]"]').forEach(function (cb) {
                cb.checked = mode === 'all' || (mode === 'defaults' && defaults.indexOf(cb.value) !== -1);
            });
        });
    });

    var $ = function (id) { return document.getElementById(id); };
    function mb(n) { return (n / 1048576).toFixed(1) + ' MB'; }
    function nf(n) { return Number(n || 0).toLocaleString(); }
    function show() {
        $('progressCard').style.display = '';
        $('importForm').style.display = 'none';
        window.scrollTo(0, 0);
        // While the import runs, leaving this page would pause it (and the browser asks "Leave site?"),
        // so links open in a new tab instead — the exception report and cleansing queue stay usable.
        document.querySelectorAll('a[href]').forEach(function (a) {
            if (a.getAttribute('href').charAt(0) !== '#') { a.target = '_blank'; a.rel = 'noopener'; }
        });
        $('progMsg').insertAdjacentHTML('beforebegin', '<p class="hint">Links on this page open in a new tab while the import runs, so it keeps going.</p>');
    }
    function fail(msg) {
        $('progTitle').textContent = 'Import stopped';
        $('progMsg').innerHTML = '<span style="color:#c5221f;"></span> <a href="">Reload this page</a> to resume or cancel it.';
        $('progMsg').firstChild.textContent = msg;
        window.onbeforeunload = null;
    }
    function sleep(ms) { return new Promise(function (r) { setTimeout(r, ms); }); }

    function call(action, batch, opts) {
        opts = opts || {};
        var url = API + '?action=' + action + (batch ? '&batch=' + batch : '') + (opts.query || '');
        return fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-Token': CSRF }, body: opts.body || null })
            .then(function (r) {
                return r.text().then(function (t) {
                    var j;
                    try { j = JSON.parse(t); } catch (e) { throw new Error('Server error (HTTP ' + r.status + '): ' + t.replace(/<[^>]+>/g, ' ').trim().slice(0, 300)); }
                    if (!r.ok && !('received' in j)) { throw new Error(j.error || ('HTTP ' + r.status)); }
                    return j;
                });
            });
    }

    async function upload(file, batch, chunk, from) {
        var offset = from || 0;
        while (offset < file.size) {
            var end = Math.min(offset + chunk, file.size), tries = 0, res;
            while (true) {
                try {
                    res = await call('chunk', batch, { query: '&offset=' + offset, body: file.slice(offset, end) });
                    if (res.error && res.received === undefined) { throw new Error(res.error); }
                    break;
                } catch (e) {
                    if (++tries >= 5) { throw e; }
                    await sleep(1500 * tries);
                }
            }
            offset = res.received;
            var pct = Math.round(offset / file.size * 100);
            $('upBar').style.width = pct + '%';
            $('upText').textContent = pct + '% (' + mb(offset) + ' of ' + mb(file.size) + ')';
        }
    }

    async function process(batch) {
        $('upBar').style.width = '100%';
        if ($('upText').textContent === '0%') { $('upText').textContent = 'done'; }
        var errors = 0, s;
        while (true) {
            try {
                s = await call('process', batch);
                errors = 0;
            } catch (e) {
                if (++errors >= 5) { throw e; }
                await sleep(3000);
                continue;
            }
            if (s.busy) { await sleep(3000); }
            if (s.phase === 'converted') { $('procLabel').textContent = 'Processing (Excel file converted)'; }
            $('procBar').style.width = (s.percent || 0) + '%';
            $('procText').textContent = s.csv_size > 0 ? (s.percent || 0) + '%' : 'preparing file…';
            $('progStats').textContent = nf(s.total_rows) + ' rows read: ' + nf(s.created_count) + ' created, ' + nf(s.updated_count) + ' updated, '
                + nf(s.rejected_count) + ' rejected as duplicates, ' + nf(s.exception_rows) + ' with missing/invalid data.';
            if (s.status === 'failed') { throw new Error(s.error || 'The import failed.'); }
            if (s.status === 'cancelled') { throw new Error('The import was cancelled.'); }
            if (s.status === 'done') { return s; }
        }
    }

    function finished(s) {
        window.onbeforeunload = null;
        $('progTitle').textContent = 'Import complete';
        var msg = (s.header_notes ? s.header_notes + ' ' : '');
        $('progMsg').innerHTML = '';
        $('progMsg').appendChild(document.createTextNode(msg));
        var a = document.createElement('a');
        a.className = 'btn';
        a.href = s.exception_rows > 0 ? BASE + '/indigent/exceptions.php?batch=' + s.id : BASE + '/indigent/list.php';
        a.textContent = s.exception_rows > 0 ? 'Open the exception report (' + nf(s.exception_rows) + ' rows)' : 'View applications';
        $('progMsg').appendChild(document.createElement('br'));
        $('progMsg').appendChild(a);
    }

    $('importForm').addEventListener('submit', async function (ev) {
        ev.preventDefault();
        var file = $('import_file').files[0];
        if (!file) { return; }
        var resume = OPEN.filter(function (b) { return b.status === 'uploading' && b.name === file.name && b.size === file.size; })[0];
        show();
        window.onbeforeunload = function () { return 'The import is still running.'; };
        try {
            var batch, chunk = 8 * 1024 * 1024, from = 0;
            if (resume) {
                batch = resume.id; from = resume.received;
                $('progTitle').textContent = 'Resuming upload of ' + file.name + '…';
            } else {
                var fd = new FormData($('importForm'));
                fd.delete('import_file');
                fd.append('file_name', file.name);
                fd.append('file_size', file.size);
                var st = await fetch(API + '?action=start', { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-Token': CSRF }, body: fd })
                    .then(function (r) { return r.json(); });
                if (st.error) { throw new Error(st.error); }
                batch = st.batch; chunk = st.chunk;
                $('progTitle').textContent = 'Importing ' + file.name + ' (' + mb(file.size) + ')…';
            }
            await upload(file, batch, chunk, from);
            await call('finish', batch);
            finished(await process(batch));
        } catch (e) {
            fail(e.message);
        }
    });

    document.querySelectorAll('[data-resume]').forEach(function (b) {
        b.addEventListener('click', async function () {
            var id = b.getAttribute('data-resume');
            show();
            $('progTitle').textContent = 'Resuming import #' + id + '…';
            $('upText').textContent = 'done';
            window.onbeforeunload = function () { return 'The import is still running.'; };
            try {
                if (b.getAttribute('data-retry')) { await call('retry', id); }
                finished(await process(id));
            } catch (e) { fail(e.message); }
        });
    });
    document.querySelectorAll('[data-cancel]').forEach(function (b) {
        b.addEventListener('click', async function () {
            if (!confirm('Cancel this import? Rows already imported stay imported; the rest of the file is dropped.')) { return; }
            try { await call('cancel', b.getAttribute('data-cancel')); location.reload(); } catch (e) { alert(e.message); }
        });
    });
})();
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
