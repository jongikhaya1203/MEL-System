<?php
/**
 * Sign-in security: session timeouts, login throttling per network address,
 * and two-step sign-in (TOTP) requirements. Used by includes/auth.php,
 * login.php, mfa_verify.php and account/mfa.php.
 *
 * Session lifetimes (SESSION_IDLE_MINUTES, SESSION_MAX_HOURS) are defined in
 * config/config.php so a server can override them in config.local.php.
 */
require_once __DIR__ . '/totp.php';
require_once __DIR__ . '/secrets.php';

/** Base roles that must use two-step sign-in (portal roles act as their base role). Everyone else may opt in. */
const MFA_REQUIRED_ROLES = ['admin', 'manager', 'approver'];

/** Failed sign-ins from one network address within the window before it is refused for the window. */
const LOGIN_IP_MAX_FAILURES = 20;
const LOGIN_IP_WINDOW_MINUTES = 15;

/** Wrong two-step codes allowed before the sign-in is cancelled and the account locked like a wrong password. */
const MFA_MAX_FAILURES = 5;

/** How long a password-verified sign-in waits for its two-step code. */
const MFA_PENDING_SECONDS = 300;

function client_ip(): string
{
    return (string)($_SERVER['REMOTE_ADDR'] ?? 'cli');
}

/** Whether this account's role requires two-step sign-in. */
function mfa_required_for_role(string $role): bool
{
    return in_array(portal_base_role($role), MFA_REQUIRED_ROLES, true);
}

function mfa_enabled(array $userRow): bool
{
    return !empty($userRow['mfa_enabled_at']) && !empty($userRow['mfa_secret']);
}

/** The decrypted TOTP secret of a user row. */
function mfa_secret_of(array $userRow): string
{
    return decrypt_secret($userRow['mfa_secret'] ?? null);
}

/** Records one sign-in attempt. $outcome: success, bad_password, bad_code, locked, throttled, wrong_portal, ... */
function login_attempt_record(PDO $pdo, string $username, bool $success, string $outcome): void
{
    try {
        $pdo->prepare('INSERT INTO login_attempts (ip_address, username, success, outcome) VALUES (?, ?, ?, ?)')
            ->execute([client_ip(), mb_substr($username, 0, 150), $success ? 1 : 0, $outcome]);
        if (random_int(1, 200) === 1) {
            $pdo->exec('DELETE FROM login_attempts WHERE attempted_at < NOW() - INTERVAL 180 DAY');
        }
    } catch (Throwable $e) {
        error_log('login_attempt_record failed: ' . $e->getMessage());
    }
}

/**
 * Null when this network address may try to sign in; otherwise the message to show.
 * Guards against password guessing across many usernames (the per-account lockout
 * only protects one account at a time).
 */
function login_throttle_message(PDO $pdo): ?string
{
    try {
        $s = $pdo->prepare('SELECT COUNT(*), MIN(attempted_at) FROM login_attempts WHERE ip_address = ? AND success = 0 AND attempted_at > NOW() - INTERVAL ' . LOGIN_IP_WINDOW_MINUTES . ' MINUTE');
        $s->execute([client_ip()]);
        [$n, $first] = $s->fetch(PDO::FETCH_NUM);
    } catch (Throwable $e) {
        return null;
    }
    if ((int)$n < LOGIN_IP_MAX_FAILURES) {
        return null;
    }
    $wait = max(1, (int)ceil((strtotime($first) + LOGIN_IP_WINDOW_MINUTES * 60 - time()) / 60));
    return "Too many failed sign-ins from this network address. Try again in $wait minute" . ($wait === 1 ? '' : 's') . ', or contact the system administrator.';
}

/**
 * Applies the idle and absolute session limits; called by require_login().
 * Returns false (after ending the session) when the session has expired.
 */
function session_still_valid(): bool
{
    $now = time();
    $last = (int)($_SESSION['last_activity'] ?? $now);
    $start = (int)($_SESSION['login_at'] ?? $now);
    if ($now - $last > SESSION_IDLE_MINUTES * 60 || $now - $start > SESSION_MAX_HOURS * 3600) {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        if (!headers_sent()) {
            session_start();
            session_regenerate_id(true);
        }
        return false;
    }
    $_SESSION['last_activity'] = $now;
    $_SESSION['login_at'] = $start;
    return true;
}
