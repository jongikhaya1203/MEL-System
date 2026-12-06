<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/functions.php';

if (is_logged_in()) {
    redirect('/index.php');
}

$error = '';

const MAX_LOGIN_ATTEMPTS = 5;
const LOCKOUT_MINUTES = 15;

// Step 1: the user picks how they are signing in (BDM / Broadband portal or
// MEL staff); step 2 asks for the credentials. See includes/portal_roles.php.
$portals = login_portals();
$portalKey = (string)($_POST['portal'] ?? $_GET['portal'] ?? '');
$portal = $portals[$portalKey] ?? null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $portal) {
    csrf_verify();
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    $stmt = $pdo->prepare('SELECT * FROM users WHERE username = ? AND is_active = 1');
    $stmt->execute([$username]);
    $user = $stmt->fetch();
    $adOn = ad_is_enabled($pdo);
    $isLocked = fn($u) => $u && $u['locked_until'] && strtotime($u['locked_until']) > time();
    $lockedMessage = function ($u) {
        $minutesLeft = (int)ceil((strtotime($u['locked_until']) - time()) / 60);
        return "This account is temporarily locked after repeated failed attempts. Try again in $minutesLeft minute" . ($minutesLeft === 1 ? '' : 's') . ', or ask an admin to unlock it.';
    };
    $signIn = function (array $u) use ($pdo, $portal, $portals, &$error) {
        // The account must belong to the sign-in option that was chosen.
        if (!in_array($u['role'], $portal['roles'], true)) {
            $right = null;
            foreach ($portals as $p) {
                if (in_array($u['role'], $p['roles'], true)) {
                    $right = $p['label'];
                }
            }
            $error = "This isn't a {$portal['label']} account." . ($right ? " Go back and choose \u{201C}$right\u{201D} to sign in." : '');
            login_attempt_record($pdo, $u['username'], true, 'wrong_portal');
            return;
        }
        // Two-step sign-in: the password is right, now the authenticator code (mfa_verify.php).
        // The lockout counter is reset only once the code is right too.
        if (mfa_enabled($u)) {
            session_regenerate_id(true);
            $_SESSION['mfa_pending'] = ['id' => (int)$u['id'], 'at' => time(), 'fails' => 0];
            login_attempt_record($pdo, $u['username'], true, 'password_ok');
            redirect('/mfa_verify.php');
        }
        $pdo->prepare('UPDATE users SET failed_login_attempts = 0, locked_until = NULL, last_login_at = NOW() WHERE id = ?')->execute([$u['id']]);
        login_attempt_record($pdo, $u['username'], true, 'success');
        login_user($u);
        redirect('/index.php');
    };

    // Active Directory sign-in: an AD-linked account, or a directory login
    // (DOMAIN\user, UPN, email) that doesn't match a local username.
    $adUser = null;
    $adError = null;
    $tryAd = ($user && $user['auth_source'] === 'ad') || (!$user && $adOn && $username !== '');
    if ($user && $user['auth_source'] === 'ad' && !$adOn) {
        $tryAd = false;
        $adError = 'Directory sign-in is currently switched off. Contact the system administrator.';
    }

    $throttled = login_throttle_message($pdo);
    if ($throttled) {
        $error = $throttled;
        login_attempt_record($pdo, $username, false, 'throttled');
    } elseif ($isLocked($user)) {
        $error = $lockedMessage($user);
        login_attempt_record($pdo, $username, false, 'locked');
    } elseif ($tryAd && ($adUser = ad_login($pdo, $username, $password, $user ?: null, $adError))) {
        if ($isLocked($adUser)) {
            $error = $lockedMessage($adUser);
        } else {
            $signIn($adUser);
        }
    } elseif ($user && $user['auth_source'] !== 'ad' && password_verify($password, $user['password_hash'])) {
        $signIn($user);
    } elseif (!$user && $adError) {
        $error = $adError;
    } else {
        // A specific directory message (service down, account disabled, no access) is shown as-is;
        // only a genuine wrong-password counts towards the lockout.
        $specificAdError = $adError && $adError !== 'Invalid username or password.';
        $error = $specificAdError ? $adError : 'Invalid username or password.';
        login_attempt_record($pdo, $username, false, $specificAdError ? 'directory_error' : ($user ? 'bad_password' : 'unknown_user'));
        if ($user && !$specificAdError) {
            $attempts = (int)$user['failed_login_attempts'] + 1;
            if ($attempts >= MAX_LOGIN_ATTEMPTS) {
                $lockedUntil = date('Y-m-d H:i:s', strtotime('+' . LOCKOUT_MINUTES . ' minutes'));
                $pdo->prepare('UPDATE users SET failed_login_attempts = 0, locked_until = ? WHERE id = ?')->execute([$lockedUntil, $user['id']]);
                $error = "This account has been locked for " . LOCKOUT_MINUTES . " minutes after $attempts failed attempts.";
            } else {
                $pdo->prepare('UPDATE users SET failed_login_attempts = ? WHERE id = ?')->execute([$attempts, $user['id']]);
            }
        }
    }
}

$pageTitle = 'Log in';
include __DIR__ . '/includes/header.php';
?>
<?php $settings = get_site_settings($pdo); ?>
<?php if (!$portal): ?>
<div class="login-wrap is-portals">
    <h1><?= e($settings['site_name']) ?></h1>
    <p class="subtitle">How are you signing in? Choose your access, then enter your username and password.</p>
    <?php
    $groups = [];
    foreach ($portals as $key => $p) {
        $groups[$p['programme']][$key] = $p;
    }
    $groupTitles = ['BDM' => 'BDM — Broadcasting Digital Migration', 'Broadband' => 'Broadband Connectivity', 'USAASA MEL' => 'USAASA MEL System'];
    ?>
    <?php foreach ($groups as $programme => $items): ?>
        <div class="portal-group">
            <h2><?= e($groupTitles[$programme] ?? $programme) ?></h2>
            <div class="portal-grid">
                <?php foreach ($items as $key => $p): ?>
                    <a class="portal-tile" href="?portal=<?= e($key) ?>">
                        <strong><?= e($p['label']) ?></strong>
                        <span><?= e($p['summary']) ?></span>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endforeach; ?>
</div>
<?php else: ?>
<div class="login-wrap">
    <h1><?= e($settings['site_name']) ?></h1>
    <p class="subtitle"><?= e($settings['tagline'] ?? 'Monitoring, Evaluation & Learning') ?></p>
    <div class="card">
        <div class="portal-chosen">
            <span>Signing in as <strong><?= e($portal['label']) ?></strong></span>
            <a href="<?= APP_BASE_URL ?>/login.php">Change</a>
        </div>
        <?php if ($error): ?>
            <div class="alert alert-error"><?= e($error) ?></div>
        <?php endif; ?>
        <form method="post" action="<?= APP_BASE_URL ?>/login.php" novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="portal" value="<?= e($portalKey) ?>">
            <div class="field">
                <label for="username">Username</label>
                <input type="text" id="username" name="username" required autofocus autocomplete="username">
                <?php if (ad_is_enabled($pdo)): ?><div class="hint">Use your network (Active Directory) username and password, e.g. jsmith or jsmith@<?= e(ltrim((string)(ad_settings($pdo)['upn_suffix'] ?: 'usaasa.org.za'), '@')) ?>.</div><?php endif; ?>
            </div>
            <div class="field">
                <label for="password">Password</label>
                <input type="password" id="password" name="password" required>
            </div>
            <button type="submit" class="btn" style="width:100%">Log in</button>
        </form>
    </div>
</div>
<?php endif; ?>
<?php include __DIR__ . '/includes/footer.php'; ?>
