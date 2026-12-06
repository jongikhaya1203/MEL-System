<?php
/**
 * Second step of sign-in for accounts with two-step sign-in: the 6-digit code
 * from the authenticator app, or a one-time recovery code. Reached only from
 * login.php after the password (or directory sign-in) was right
 * ($_SESSION['mfa_pending']). See includes/security.php.
 */
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/functions.php';

$pending = $_SESSION['mfa_pending'] ?? null;
if (!$pending || time() - (int)$pending['at'] > MFA_PENDING_SECONDS) {
    unset($_SESSION['mfa_pending']);
    if ($pending) {
        flash('error', 'The sign-in took too long. Please enter your password again.');
    }
    redirect('/login.php');
}
$stmt = $pdo->prepare('SELECT * FROM users WHERE id = ? AND is_active = 1');
$stmt->execute([(int)$pending['id']]);
$u = $stmt->fetch();
if (!$u || !mfa_enabled($u)) {
    unset($_SESSION['mfa_pending']);
    redirect('/login.php');
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $code = trim((string)($_POST['code'] ?? ''));
    $ok = false;
    $recoveryLeft = null;
    if ($throttled = login_throttle_message($pdo)) {
        $error = $throttled;
    } elseif (preg_match('/^\d{6}$/', preg_replace('/\s/', '', $code))) {
        $step = totp_verify(mfa_secret_of($u), $code, $u['mfa_last_step'] !== null ? (int)$u['mfa_last_step'] : null);
        if ($step !== null) {
            // Only one sign-in per code: the step is stored only if it is newer than the last one used.
            $s = $pdo->prepare('UPDATE users SET mfa_last_step = ? WHERE id = ? AND (mfa_last_step IS NULL OR mfa_last_step < ?)');
            $s->execute([$step, $u['id'], $step]);
            $ok = $s->rowCount() === 1;
        }
    } elseif ($code !== '') {
        $left = mfa_use_recovery_code($code, json_decode((string)$u['mfa_recovery_codes'], true) ?: []);
        if ($left !== null) {
            $pdo->prepare('UPDATE users SET mfa_recovery_codes = ? WHERE id = ?')->execute([json_encode($left), $u['id']]);
            $ok = true;
            $recoveryLeft = count($left);
        }
    }

    if ($ok) {
        $pdo->prepare('UPDATE users SET failed_login_attempts = 0, locked_until = NULL, last_login_at = NOW() WHERE id = ?')->execute([$u['id']]);
        login_attempt_record($pdo, $u['username'], true, $recoveryLeft === null ? 'success_mfa' : 'success_recovery_code');
        login_user($u);
        if ($recoveryLeft !== null) {
            access_audit($pdo, 'mfa_recovery_code_used', (int)$u['id'], "Signed in with a recovery code; $recoveryLeft left");
            flash($recoveryLeft <= 3 ? 'error' : 'info', "You signed in with a recovery code. $recoveryLeft recovery code" . ($recoveryLeft === 1 ? '' : 's')
                . ' left — if you have lost your phone, set up two-step sign-in again under Two-step sign-in.');
        }
        redirect('/index.php');
    }

    if (!$error) {
        login_attempt_record($pdo, $u['username'], false, 'bad_code');
        $_SESSION['mfa_pending']['fails'] = (int)$pending['fails'] + 1;
        // Wrong codes count towards the same account lockout as wrong passwords.
        $attempts = (int)$u['failed_login_attempts'] + 1;
        if ($_SESSION['mfa_pending']['fails'] >= MFA_MAX_FAILURES || $attempts >= 5) {
            $pdo->prepare('UPDATE users SET failed_login_attempts = 0, locked_until = NOW() + INTERVAL 15 MINUTE WHERE id = ?')->execute([$u['id']]);
            unset($_SESSION['mfa_pending']);
            flash('error', 'Too many wrong codes. The account is locked for 15 minutes.');
            redirect('/login.php');
        }
        $pdo->prepare('UPDATE users SET failed_login_attempts = ? WHERE id = ?')->execute([$attempts, $u['id']]);
        $error = 'That code is not right. Check the code in your authenticator app (it changes every 30 seconds) and try again.';
    }
}

$pageTitle = 'Two-step sign-in';
include __DIR__ . '/includes/header.php';
?>
<div class="login-wrap">
    <h1>Two-step sign-in</h1>
    <p class="subtitle">Signing in as <strong><?= e($u['full_name']) ?></strong></p>
    <div class="card">
        <?php if ($error): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>
        <form method="post" action="<?= APP_BASE_URL ?>/mfa_verify.php" autocomplete="off">
            <?= csrf_field() ?>
            <div class="field">
                <label for="code">6-digit code from your authenticator app</label>
                <input type="text" id="code" name="code" inputmode="numeric" autocomplete="one-time-code" required autofocus maxlength="11"
                       style="font-size:22px; letter-spacing:4px; text-align:center;">
                <div class="hint">Lost your phone? Enter one of your recovery codes (e.g. 4F2A9-C71B0) instead.</div>
            </div>
            <button type="submit" class="btn" style="width:100%">Verify</button>
        </form>
        <p class="hint" style="margin-bottom:0;"><a href="<?= APP_BASE_URL ?>/login.php">Cancel and sign in again</a></p>
    </div>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
