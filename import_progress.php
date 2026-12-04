<?php
/**
 * Progress of the signed-in user's running import, as JSON, polled by the
 * progress bar on every import page (includes/footer.php). See
 * includes/import_progress.php.
 */
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_login();
session_write_close();

header('Content-Type: application/json');
header('Cache-Control: no-store');
$token = import_progress_token();
$data = $token && is_file(import_progress_path($token)) ? json_decode((string)@file_get_contents(import_progress_path($token)), true) : null;
if (!is_array($data) || (int)($data['user'] ?? 0) !== (int)(current_user()['id'] ?? -1)) {
    echo json_encode(['stage' => null]);
    exit;
}
unset($data['user']);
echo json_encode($data);
