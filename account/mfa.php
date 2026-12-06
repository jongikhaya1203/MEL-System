<?php
/**
 * Two-step sign-in (TOTP authenticator app) for the signed-in user: set it up,
 * get new recovery codes, or turn it off (only where the role doesn't require it).
 * Accounts whose role requires it (MFA_REQUIRED_ROLES, includes/security.php)
 * are sent here by require_login() until it is set up.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_login();

$sessionUser = current_user();
$stmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
$stmt->execute([$sessionUser['id']]);
$me = $stmt->fetch();
$enabled = mfa_enabled($me);
$required = mfa_required_for_role($me['role']);
$issuer = get_site_settings($pdo)['site_name'] ?? APP_NAME;
$newCodes = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = (string)($_POST['action'] ?? '');
    $code = (string)($_POST['code'] ?? '');

    if ($action === 'enable' && !$enabled) {
        $secret = (string)($_SESSION['mfa_setup_secret'] ?? '');
        $step = $secret !== '' ? totp_verify($secret, $code) : null;
        if ($step === null) {
            flash('error', 'That code is not right. Scan the QR code again if needed, then enter the 6-digit code your app shows now.');
            redirect('/account/mfa.php');
        }
        [$newCodes, $hashes] = mfa_new_recovery_codes();
        $pdo->prepare('UPDATE users SET mfa_secret = ?, mfa_enabled_at = NOW(), mfa_last_step = ?, mfa_recovery_codes = ? WHERE id = ?')
            ->execute([encrypt_secret($secret), $step, json_encode($hashes), $me['id']]);
        unset($_SESSION['mfa_setup_secret']);
        $_SESSION['user']['mfa_enroll_required'] = false;
        $_SESSION['user']['mfa_verified'] = true;
        access_audit($pdo, 'mfa_enabled', (int)$me['id'], 'Two-step sign-in set up');
        $enabled = true;
        // Falls through to show the recovery codes once.
    } elseif ($action === 'new_codes' && $enabled) {
        if (totp_verify(mfa_secret_of($me), $code, $me['mfa_last_step'] !== null ? (int)$me['mfa_last_step'] : null) === null) {
            flash('error', 'That code is not right — enter the current 6-digit code from your authenticator app.');
            redirect('/account/mfa.php');
        }
        [$newCodes, $hashes] = mfa_new_recovery_codes();
        $pdo->prepare('UPDATE users SET mfa_recovery_codes = ? WHERE id = ?')->execute([json_encode($hashes), $me['id']]);
        access_audit($pdo, 'mfa_recovery_codes_renewed', (int)$me['id'], 'New recovery codes generated');
    } elseif ($action === 'disable' && $enabled) {
        if ($required) {
            flash('error', 'Your role requires two-step sign-in, so it can\'t be turned off. To move it to a new phone, ask a super admin to reset it, then set it up again.');
            redirect('/account/mfa.php');
        }
        if (totp_verify(mfa_secret_of($me), $code, $me['mfa_last_step'] !== null ? (int)$me['mfa_last_step'] : null) === null) {
            flash('error', 'That code is not right — enter the current 6-digit code from your authenticator app.');
            redirect('/account/mfa.php');
        }
        $pdo->prepare('UPDATE users SET mfa_secret = NULL, mfa_enabled_at = NULL, mfa_last_step = NULL, mfa_recovery_codes = NULL WHERE id = ?')->execute([$me['id']]);
        access_audit($pdo, 'mfa_disabled', (int)$me['id'], 'Two-step sign-in turned off by the user');
        flash('success', 'Two-step sign-in is turned off.');
        redirect('/account/mfa.php');
    } else {
        redirect('/account/mfa.php');
    }
}

if (!$enabled && empty($_SESSION['mfa_setup_secret'])) {
    $_SESSION['mfa_setup_secret'] = totp_new_secret();
}
$setupSecret = $_SESSION['mfa_setup_secret'] ?? '';
$uri = $setupSecret ? totp_uri($setupSecret, $me['username'], $issuer) : '';
$codesLeft = $enabled ? count(json_decode((string)$me['mfa_recovery_codes'], true) ?: []) : 0;

$pageTitle = 'Two-step sign-in';
include __DIR__ . '/../includes/header.php';
?>
<div class="page-header">
    <div>
        <h1>Two-step sign-in</h1>
        <p class="subtitle">A 6-digit code from an authenticator app on your phone, as well as your password</p>
    </div>
</div>

<?php if ($newCodes): ?>
<div class="card" style="border:2px solid var(--orange);">
    <h2>Your recovery codes — save them now</h2>
    <p>Each code signs you in once if you don't have your phone. Store them somewhere safe (a password manager, or printed and locked away).
        <strong>They won't be shown again.</strong></p>
    <pre style="font-size:16px; line-height:1.8; padding:12px; background:var(--gray-bg); border-radius:6px; columns:2;"><?= e(implode("\n", $newCodes)) ?></pre>
    <button type="button" class="btn btn-secondary btn-sm" onclick="window.print()">Print</button>
    <a class="btn btn-sm" href="<?= APP_BASE_URL ?>/index.php">I have saved them — continue</a>
</div>
<?php elseif (!$enabled): ?>
<div class="card" style="max-width:760px;">
    <?php if ($required): ?>
        <div class="alert alert-warning">Your role (<?= e(portal_base_role($me['role'])) ?>) requires two-step sign-in. Set it up to continue.</div>
    <?php endif; ?>
    <ol style="line-height:1.7;">
        <li>Install an authenticator app on your phone — Microsoft Authenticator, Google Authenticator or similar.</li>
        <li>In the app, add an account and scan this QR code:
            <div id="mfaQr" style="margin:10px 0; width:200px; height:200px; background:#fff; padding:8px;"></div>
            <div class="hint">Can't scan? Choose “enter a setup key” in the app and type:
                <code style="font-size:15px; letter-spacing:1px; user-select:all;"><?= e(trim(chunk_split($setupSecret, 4, ' '))) ?></code>
                (account: <?= e($me['username']) ?>, time-based)</div></li>
        <li>Enter the 6-digit code the app now shows:</li>
    </ol>
    <form method="post" style="display:flex; gap:10px; align-items:flex-end; flex-wrap:wrap;">
        <?= csrf_field() ?><input type="hidden" name="action" value="enable">
        <div class="field" style="margin:0;"><label for="code">Code</label>
            <input type="text" id="code" name="code" inputmode="numeric" autocomplete="one-time-code" required maxlength="7" style="max-width:150px; font-size:20px; letter-spacing:3px;"></div>
        <button type="submit" class="btn">Turn on two-step sign-in</button>
    </form>
</div>
<script>window.QRCode || document.write('<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"><\/script>');</script>
<script>
(function () {
    var box = document.getElementById('mfaQr');
    if (window.QRCode) {
        new QRCode(box, { text: <?= json_encode($uri) ?>, width: 184, height: 184, correctLevel: QRCode.CorrectLevel.M });
    } else {
        box.style.display = 'none'; // offline: the setup key below still works
    }
})();
</script>
<?php else: ?>
<div class="card" style="max-width:760px;">
    <p><span class="badge badge-closed">&#10003; On</span> since <?= e(format_datetime($me['mfa_enabled_at'])) ?>.
        <?= $codesLeft ?> recovery code<?= $codesLeft === 1 ? '' : 's' ?> left.</p>
    <form method="post" style="display:flex; gap:10px; align-items:flex-end; flex-wrap:wrap; margin-bottom:12px;">
        <?= csrf_field() ?>
        <div class="field" style="margin:0;"><label for="code2">Current code from your app</label>
            <input type="text" id="code2" name="code" inputmode="numeric" autocomplete="one-time-code" required maxlength="7" style="max-width:150px;"></div>
        <button type="submit" name="action" value="new_codes" class="btn btn-secondary">Get new recovery codes</button>
        <?php if (!$required): ?><button type="submit" name="action" value="disable" class="btn btn-danger">Turn off</button><?php endif; ?>
    </form>
    <p class="hint" style="margin:0;">New phone? <?= $required ? 'Ask a super admin to reset your two-step sign-in, then set it up again on the new phone.' : 'Turn it off and set it up again on the new phone.' ?></p>
</div>
<?php endif; ?>

<?php include __DIR__ . '/../includes/footer.php'; ?>
