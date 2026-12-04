<?php
function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token()) . '">';
}

/** A PHP size setting ("40M", "1G", "512K") in bytes. */
function ini_size_bytes(string $v): int
{
    $v = trim($v);
    $n = (int)$v;
    return match (strtoupper(substr($v, -1))) {
        'G' => $n * 1073741824,
        'M' => $n * 1048576,
        'K' => $n * 1024,
        default => $n,
    };
}

/** The largest file this page can receive, in bytes (the smaller of the upload and POST limits). */
function upload_limit_bytes(): int
{
    return min(ini_size_bytes((string)ini_get('upload_max_filesize')), ini_size_bytes((string)ini_get('post_max_size')));
}

function csrf_verify(): void
{
    // An upload bigger than post_max_size arrives with an empty form (no token), which would
    // otherwise look like a CSRF failure. Say what actually happened.
    $length = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    $limit = ini_size_bytes((string)ini_get('post_max_size'));
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$_POST && !$_FILES && $limit > 0 && $length > $limit) {
        http_response_code(413);
        die('<!doctype html><meta charset="utf-8"><title>File too large</title><div style="font-family:sans-serif;max-width:640px;margin:40px auto;padding:20px;border:1px solid #e6b8b8;border-radius:8px;background:#fdf3f3;">'
            . '<h2 style="margin-top:0;">The file is too large to upload</h2><p>The upload was <strong>' . number_format($length / 1048576, 1) . ' MB</strong>; this page accepts up to <strong>'
            . number_format($limit / 1048576, 0) . ' MB</strong>. Nothing was imported.</p><p>Split the file into smaller files, or save it as CSV (usually much smaller than Excel), then '
            . '<a href="javascript:history.back()">go back</a> and try again.</p></div>');
    }
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
        http_response_code(400);
        die('Invalid or expired form submission (CSRF check failed). Please go back and try again.');
    }
}
