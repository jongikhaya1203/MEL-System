<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/portal_roles.php';
require_once __DIR__ . '/security.php';

function current_user(): ?array
{
    return $_SESSION['user'] ?? null;
}

function is_logged_in(): bool
{
    return current_user() !== null;
}

function require_login(): void
{
    if (!is_logged_in()) {
        header('Location: ' . APP_BASE_URL . '/login.php');
        exit;
    }
    // Idle / absolute session limits (includes/security.php).
    if (!session_still_valid()) {
        $_SESSION['flash'][] = ['type' => 'info', 'message' => 'You were signed out after ' . SESSION_IDLE_MINUTES . ' minutes without activity (or ' . SESSION_MAX_HOURS . ' hours in total). Please sign in again.'];
        header('Location: ' . APP_BASE_URL . '/login.php');
        exit;
    }
    $user = current_user();
    $current = basename($_SERVER['SCRIPT_NAME']);
    $relPath = substr($_SERVER['SCRIPT_NAME'], strlen(APP_BASE_URL));
    if (!empty($user['must_change_password']) && $current !== 'change_password.php' && $current !== 'logout.php') {
        header('Location: ' . APP_BASE_URL . '/change_password.php');
        exit;
    }
    // An account whose role requires two-step sign-in sets it up before anything else.
    if (!empty($user['mfa_enroll_required']) && !in_array($relPath, ['/account/mfa.php', '/logout.php', '/change_password.php'], true)) {
        header('Location: ' . APP_BASE_URL . '/account/mfa.php');
        exit;
    }

    // Programme portal accounts (BDM / Broadband — includes/portal_roles.php)
    // only reach their own pages; the dashboard sends them to their home page.
    $portal = $user['portal_role'] ?? null;
    if ($portal && !portal_path_allowed($portal, $relPath)) {
        $home = portal_roles()[$portal]['home'];
        if ($relPath === '/index.php') {
            header('Location: ' . APP_BASE_URL . $home);
            exit;
        }
        http_response_code(403);
        $label = htmlspecialchars(portal_roles()[$portal]['label'], ENT_QUOTES, 'UTF-8');
        die('<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>No access</title>'
            . '<link rel="stylesheet" href="' . APP_BASE_URL . '/assets/css/style.css"></head><body><main class="container"><div class="card" style="max-width:560px;margin:60px auto;">'
            . '<h1>No access</h1><p>A ' . $label . ' account can\'t open this page.</p>'
            . '<a class="btn" href="' . APP_BASE_URL . $home . '">Go to my home page</a></div></main></body></html>');
    }

    // Per-user module denial override — enforced here so every existing
    // require_role() call (which always calls require_login() first) is
    // protected automatically, with no per-file sweep. $GLOBALS is used
    // rather than adding a $pdo parameter, so require_login()'s signature
    // (called with no arguments from ~50 existing pages) never changes.
    // See includes/access_matrix.php for module_key_for_path()/is_module_denied().
    $pdo = $GLOBALS['pdo'] ?? null;
    if ($pdo instanceof PDO) {
        // Every change this request makes is attributed to this user in the audit trail.
        $pdo->exec('SET @audit_user_id = ' . (int)$user['id']);
        $moduleKey = module_key_for_path($relPath);
        if ($moduleKey !== null && is_module_denied($pdo, $user['id'], $moduleKey)) {
            http_response_code(403);
            die('Your access to this module has been restricted by an administrator. Contact a super admin if you believe this is a mistake.');
        }
    }
}

/**
 * @param string[] $roles
 */
function require_role(array $roles): void
{
    require_login();
    $user = current_user();
    if (!in_array($user['role'], $roles, true)) {
        http_response_code(403);
        die('You do not have permission to access this page.');
    }
}

/** True only for role='admin' AND the is_super_admin flag — see schema.sql's note on users.is_super_admin. */
function is_super_admin(): bool
{
    $user = current_user();
    return $user !== null && $user['role'] === 'admin' && !empty($user['is_super_admin']);
}

/**
 * For the handful of actions MORE restrictive than regular admin: managing
 * other admin-tier accounts, system configuration, irreversible deletes.
 */
function require_super_admin(): void
{
    require_login();
    if (!is_super_admin()) {
        http_response_code(403);
        die('This action is restricted to a super admin account.');
    }
}

function login_user(array $user): void
{
    session_regenerate_id(true);
    $_SESSION['user'] = [
        'id' => (int)$user['id'],
        'username' => $user['username'],
        'full_name' => $user['full_name'],
        // A portal role (bdm_auditor, broadband_installer, ...) acts with its base
        // role's permissions; 'portal_role' limits which pages it can reach.
        'role' => portal_base_role($user['role']),
        'portal_role' => is_portal_role($user['role']) ? $user['role'] : null,
        'is_super_admin' => (bool)($user['is_super_admin'] ?? false),
        'auth_source' => $user['auth_source'] ?? 'local',
        'must_change_password' => (bool)($user['must_change_password'] ?? false),
        // Role requires two-step sign-in but it isn't set up yet: require_login() sends them to account/mfa.php.
        'mfa_enroll_required' => mfa_required_for_role($user['role']) && !mfa_enabled($user),
        'mfa_verified' => mfa_enabled($user),
    ];
    $_SESSION['login_at'] = $_SESSION['last_activity'] = time();
    unset($_SESSION['mfa_pending']);
}

function logout_user(): void
{
    $_SESSION = [];
    session_destroy();
}
