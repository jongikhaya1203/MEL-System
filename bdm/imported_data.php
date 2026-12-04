<?php
/**
 * BDM > Delete imported data — super admin only. Lists every BDM import
 * (beneficiary registry, older beneficiary CSV, assets) and permanently
 * deletes the chosen imports, or all of them, after the super admin types
 * DELETE and re-enters their password. See includes/bdm_purge.php.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/bdm_purge.php';
require_super_admin();

$me = current_user();
$action = $_GET['action'] ?? '';

// Progress step, called repeatedly by the page while a deletion job runs.
if ($action === 'step' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    header('Content-Type: application/json');
    $job = $_SESSION['bdm_purge'] ?? null;
    if (!$job) {
        echo json_encode(['status' => 'none']);
        exit;
    }
    set_time_limit(120);
    try {
        $finished = bdm_purge_step($pdo, $job, 4.0);
    } catch (Throwable $e) {
        $_SESSION['bdm_purge'] = $job;
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Deletion stopped: ' . $e->getMessage() . ' — press Continue to retry.']);
        exit;
    }
    $d = $job['done'];
    if ($finished) {
        unset($_SESSION['bdm_purge']);
        $summary = sprintf('%d import(s): %s staged row(s), %s application(s), %s asset(s), %s installation(s), %s file(s).', $d['imports'],
            number_format($d['rows']), number_format($d['applications']), number_format($d['assets']), number_format($d['installations'] ?? 0), number_format($d['files']));
        access_audit($pdo, 'bdm_import_purge', null, ($job['all'] ? 'Deleted ALL imported BDM data — ' : 'Deleted imported BDM data — ')
            . $summary . ' Imports: ' . implode('; ', $job['labels']));
        flash('success', 'Imported data deleted. ' . $summary);
        echo json_encode(['status' => 'done']);
        exit;
    }
    $_SESSION['bdm_purge'] = $job;
    echo json_encode(['status' => 'running', 'percent' => bdm_purge_percent($job), 'done' => $d,
                      'remaining' => count($job['batches']) + count($job['logs'])]);
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === '') {
    csrf_verify();
    $scope = ($_POST['scope'] ?? '') === 'all' ? 'all' : array_map('strval', (array)($_POST['runs'] ?? []));
    $password = (string)($_POST['password'] ?? '');

    // Re-confirm it is really the super admin at the keyboard.
    $s = $pdo->prepare('SELECT * FROM users WHERE id = ?');
    $s->execute([$me['id']]);
    $meRow = $s->fetch();
    $adError = null;
    $passwordOk = $meRow && ($meRow['auth_source'] === 'ad'
        ? (bool)ad_login($pdo, $meRow['username'], $password, $meRow, $adError)
        : password_verify($password, $meRow['password_hash']));

    if (!empty($_SESSION['bdm_purge'])) {
        $error = 'A deletion is already in progress — continue it below first.';
    } elseif (strtoupper(trim((string)($_POST['confirm'] ?? ''))) !== 'DELETE') {
        $typed = trim((string)($_POST['confirm'] ?? ''));
        $error = 'Type the word DELETE in the confirmation box' . ($typed !== '' ? ' (it had "' . mb_substr($typed, 0, 40) . '")' : ' — it was empty') . '.';
    } elseif (!$passwordOk) {
        $error = 'Your password was not correct.';
        access_audit($pdo, 'bdm_import_purge_denied', null, 'Wrong password on the imported BDM data deletion page.');
    } else {
        [$job, $error] = bdm_purge_start($pdo, $scope);
        if ($job) {
            $_SESSION['bdm_purge'] = $job;
            access_audit($pdo, 'bdm_import_purge_started', null, ($job['all'] ? 'ALL imports: ' : '') . implode('; ', $job['labels']));
            redirect('/bdm/imported_data.php');
        }
    }
}

$job = $_SESSION['bdm_purge'] ?? null;
$runs = $job ? [] : bdm_import_runs($pdo);
$deletable = array_filter($runs, fn($r) => $r['deletable']);
$totals = ['staged' => 0, 'applications' => 0, 'assets' => 0, 'installations' => 0];
foreach ($deletable as $r) {
    foreach ($totals as $k => $v) {
        $totals[$k] += $r[$k];
    }
}
$chosen = array_map('strval', (array)($_POST['runs'] ?? []));

$pageTitle = 'Delete imported data';
include __DIR__ . '/../includes/header.php';
?>
<div class="page-header">
    <div>
        <h1>Delete imported data</h1>
        <p class="subtitle">BDM — permanently remove data that came in through an import. Super admin only.</p>
    </div>
</div>

<?php if ($job): ?>
<div class="card" id="purgeCard">
    <h2>Deleting imported data&hellip;</h2>
    <p class="hint" style="margin-top:0;">Keep this page open until it finishes. If it is interrupted, come back here and press Continue — it picks up where it stopped.</p>
    <div style="background:var(--gray-bg); border-radius:6px; height:14px; overflow:hidden; margin:12px 0;">
        <div id="purgeBar" style="background:var(--red); height:100%; width:<?= bdm_purge_percent($job) ?>%; transition:width .3s;"></div>
    </div>
    <div id="purgeText"><?= bdm_purge_percent($job) ?>%</div>
    <div id="purgeError" class="alert alert-error" style="display:none; margin-top:10px;"></div>
    <button type="button" class="btn" id="purgeContinue" style="display:none; margin-top:10px;">Continue</button>
    <div class="hint" style="margin-top:10px;">Imports: <?= e(implode('; ', $job['labels'])) ?></div>
</div>
<script>
(function () {
    var token = <?= json_encode(csrf_token()) ?>, url = <?= json_encode(APP_BASE_URL . '/bdm/imported_data.php?action=step') ?>;
    var bar = document.getElementById('purgeBar'), text = document.getElementById('purgeText');
    var err = document.getElementById('purgeError'), cont = document.getElementById('purgeContinue');
    function fmt(n) { return Number(n).toLocaleString(); }
    function step() {
        var body = new FormData(); body.append('csrf_token', token);
        fetch(url, { method: 'POST', body: body, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (s) {
                if (s.status === 'done' || s.status === 'none') { location.href = <?= json_encode(APP_BASE_URL . '/bdm/imported_data.php') ?>; return; }
                if (s.status === 'error') { throw new Error(s.message); }
                bar.style.width = s.percent + '%';
                text.textContent = s.percent + '% — deleted ' + fmt(s.done.rows) + ' staged rows, ' + fmt(s.done.applications)
                    + ' applications, ' + fmt(s.done.assets) + ' assets, ' + fmt(s.done.installations || 0) + ' installations; ' + s.remaining + ' import(s) still to finish';
                step();
            })
            .catch(function (e) { err.textContent = e.message || 'The connection dropped.'; err.style.display = ''; cont.style.display = ''; });
    }
    cont.addEventListener('click', function () { err.style.display = 'none'; cont.style.display = 'none'; step(); });
    step();
})();
</script>
<?php else: ?>

<div class="alert alert-warning">
    <strong>&#9888; Deleting cannot be undone.</strong> Deleting an import removes the applications, assets or installations it created, its staged rows
    (exception report and cleansing queue), its uploaded file and its import log. Records captured by hand are never deleted,
    and neither are records that an import only updated.
</div>
<form method="post" id="purgeForm">
    <?= csrf_field() ?>
    <div class="card">
        <h2>BDM imports (<?= count($runs) ?>)</h2>
        <?php if (!$runs): ?>
            <p class="hint">There is no imported BDM data.</p>
        <?php else: ?>
        <div class="table-wrap">
        <table>
            <thead><tr><th style="width:30px;"></th><th>Import</th><th>File</th><th>Imported</th><th>Status</th>
                <th style="text-align:right;">Staged rows</th><th style="text-align:right;">Applications</th><th style="text-align:right;">Assets</th><th style="text-align:right;">Installations</th></tr></thead>
            <tbody>
            <?php foreach ($runs as $r): ?>
                <tr>
                    <td><?php if ($r['deletable']): ?><input type="checkbox" name="runs[]" value="<?= e($r['key']) ?>" class="runPick" style="width:auto;" <?= in_array($r['key'], $chosen, true) ? 'checked' : '' ?> aria-label="Select <?= e($r['ref']) ?>"><?php endif; ?></td>
                    <td><strong><?= e($r['ref']) ?></strong><div class="hint"><?= e($r['type']) ?></div></td>
                    <td><?= e($r['file']) ?><?php if ($r['note']): ?><div class="hint"><?= e($r['note']) ?></div><?php endif; ?></td>
                    <td><?= e(format_datetime($r['when'])) ?><div class="hint"><?= e($r['by'] ?? '') ?></div></td>
                    <td><?= e(ucfirst($r['status'])) ?></td>
                    <td style="text-align:right;"><?= number_format($r['staged']) ?></td>
                    <td style="text-align:right;"><?= number_format($r['applications']) ?></td>
                    <td style="text-align:right;"><?= number_format($r['assets']) ?></td>
                    <td style="text-align:right;"><?= number_format($r['installations']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
            <tfoot><tr><th></th><th colspan="4">All deletable imports (<?= count($deletable) ?>)</th>
                <th style="text-align:right;"><?= number_format($totals['staged']) ?></th><th style="text-align:right;"><?= number_format($totals['applications']) ?></th>
                <th style="text-align:right;"><?= number_format($totals['assets']) ?></th><th style="text-align:right;"><?= number_format($totals['installations']) ?></th></tr></tfoot>
        </table>
        </div>
        <p class="hint">Staged rows are the rows read from the file; the exact number is counted as they are deleted.</p>
        <?php endif; ?>
    </div>

    <?php if ($deletable): ?>
    <div class="card" style="border-top:3px solid var(--red);">
        <h2>Confirm deletion</h2>
        <div class="field">
            <label style="display:flex; gap:6px; align-items:center;"><input type="radio" name="scope" value="selected" style="width:auto;" <?= ($_POST['scope'] ?? 'selected') !== 'all' ? 'checked' : '' ?>> Delete the imports ticked above</label>
            <label style="display:flex; gap:6px; align-items:center;"><input type="radio" name="scope" value="all" style="width:auto;" <?= ($_POST['scope'] ?? '') === 'all' ? 'checked' : '' ?>> Delete <strong>all</strong> imported BDM data (<?= count($deletable) ?> imports)</label>
        </div>
        <?php if ($error): ?><div class="alert alert-error" id="purgeError" role="alert" style="margin-bottom:10px;"><strong>Not deleted:</strong> <?= e($error) ?></div><?php endif; ?>
        <!-- Gives password managers a username field to fill, so they leave the confirmation box alone. -->
        <input type="text" name="account" autocomplete="username" value="<?= e($me['username']) ?>" readonly hidden>
        <div class="form-grid">
            <div class="field">
                <label for="confirm">Type the word <strong>DELETE</strong> to confirm</label>
                <input type="text" id="confirm" name="confirm" autocomplete="off" autocapitalize="characters" spellcheck="false"
                       data-lpignore="true" data-1p-ignore placeholder="DELETE" required>
            </div>
            <div class="field">
                <label for="password">Your password</label>
                <input type="password" id="password" name="password" autocomplete="current-password" required>
            </div>
        </div>
        <button type="submit" class="btn btn-danger">Delete permanently</button>
    </div>
    <?php endif; ?>
</form>
<script>
(function () {
    var f = document.getElementById('purgeForm');
    if (!f) return;
    var shown = document.getElementById('purgeError');
    if (shown) { shown.scrollIntoView({ block: 'center' }); }
    f.addEventListener('submit', function (ev) {
        var all = f.querySelector('input[name="scope"]:checked').value === 'all';
        var n = f.querySelectorAll('.runPick:checked').length;
        if (!all && n === 0) { ev.preventDefault(); alert('Tick at least one import, or choose "Delete all imported BDM data".'); return; }
        var c = document.getElementById('confirm');
        if (c.value.trim().toUpperCase() !== 'DELETE') { ev.preventDefault(); alert('Type the word DELETE in the confirmation box.'); c.focus(); c.select(); return; }
        if (!confirm(all ? 'Permanently delete ALL imported BDM data?' : 'Permanently delete the ' + n + ' selected import(s)?')) ev.preventDefault();
    });
})();
</script>
<?php endif; ?>

<?php include __DIR__ . '/../includes/footer.php'; ?>
