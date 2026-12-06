<?php
// USAASA MEL System - application configuration

// Per-server overrides (database, URL path) live in config/config.local.php,
// which is git-ignored so a deployment pull never overwrites them. Copy
// config/config.local.example.php to create it. Anything it defines wins.
if (is_file(__DIR__ . '/config.local.php')) {
    require __DIR__ . '/config.local.php';
}

defined('DB_HOST') || define('DB_HOST', 'localhost');
defined('DB_PORT') || define('DB_PORT', '3311'); // this XAMPP install's MySQL runs on a custom port — check mysql/bin/my.ini's [mysqld] "port" if this ever changes
defined('DB_NAME') || define('DB_NAME', 'usaasa_mel');
defined('DB_USER') || define('DB_USER', 'root');
defined('DB_PASS') || define('DB_PASS', '');

define('APP_NAME', 'USAASA MEL System');
defined('APP_BASE_URL') || define('APP_BASE_URL', '/mel_system');

// Proof-of-evidence (POE) file uploads for the site completion & payment
// approval module. Stored outside any directly browsable path — see
// storage/poe_uploads/.htaccess — and only ever served through
// sites/download_poe.php, which checks the user is logged in first.
define('POE_STORAGE_DIR', __DIR__ . '/../storage/poe_uploads/');
define('POE_MAX_BYTES', 10 * 1024 * 1024);

// Site logo, shown top-left in the header. Stored as a plain public static
// file (like assets/css/style.css) since a logo isn't sensitive — served
// directly via <img>, not gated behind a download script.
define('LOGO_STORAGE_DIR', __DIR__ . '/../assets/branding/');
define('LOGO_PUBLIC_PATH', APP_BASE_URL . '/assets/branding/');
define('LOGO_MAX_BYTES', 2 * 1024 * 1024);

// Indigent application household photos + signatures — personal/financial
// data tied to an ID number, more sensitive than a POE photo, so it gets
// the same locked-down treatment: random filenames, deny-all .htaccess,
// served only through an authenticated view script.
define('INDIGENT_STORAGE_DIR', __DIR__ . '/../storage/indigent_uploads/');
define('INDIGENT_PHOTO_MAX_BYTES', 5 * 1024 * 1024);

// Broadband Infrastructure Acceptance Form signatures (site + USAASA
// representative). Same locked-down treatment: deny-all .htaccess, served
// only through sites/acceptance_signature.php.
define('ACCEPTANCE_STORAGE_DIR', __DIR__ . '/../storage/acceptance_signatures/');
// Proof images (backup power, connection speed test) attached to the form.
// The same folder also holds Broadband pre-assessment site photos and signatures.
define('ACCEPTANCE_PROOF_MAX_BYTES', 8 * 1024 * 1024);

// Digital Transformation programme — deliverable documents (POE) submitted
// for governance sign-off, plus the drawn signatures captured at each
// sign-off. Deny-all .htaccess; served only through digital/download.php
// and digital/signature.php, which check the requester is logged in.
define('DT_STORAGE_DIR', __DIR__ . '/../storage/dt_documents/');
define('DT_DOC_MAX_BYTES', 25 * 1024 * 1024);

date_default_timezone_set('Africa/Johannesburg');

// Session limits (includes/security.php): signed out after this long without a page
// request, and after this long regardless. Override per server in config.local.php.
defined('SESSION_IDLE_MINUTES') || define('SESSION_IDLE_MINUTES', 30);
defined('SESSION_MAX_HOURS') || define('SESSION_MAX_HOURS', 12);

if (session_status() === PHP_SESSION_NONE) {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443;
    session_start([
        'cookie_httponly' => true,
        'cookie_samesite' => 'Lax',
        'cookie_secure' => $https,      // only sent over HTTPS when the site is served over HTTPS
        'use_strict_mode' => true,      // never accept a session ID the server didn't issue
        'gc_maxlifetime' => (SESSION_IDLE_MINUTES + 5) * 60, // PHP's default (24 min) would end sessions before the idle limit
    ]);
}

error_reporting(E_ALL);
ini_set('display_errors', '0'); // set to '1' temporarily when debugging locally
