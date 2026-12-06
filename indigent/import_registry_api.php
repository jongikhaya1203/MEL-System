<?php
/**
 * JSON endpoint behind indigent/import_registry.php for large registry files:
 *   action=start    create a batch (form fields only, no file)        -> {batch, chunk}
 *   action=chunk    append one raw chunk at ?offset= (body = bytes)   -> {received}
 *   action=finish   upload complete, start processing                 -> state
 *   action=process  run one time-boxed processing step                -> state
 *   action=cancel   stop an unfinished batch and delete its file      -> state
 *   action=retry    resume a failed batch whose file is still on disk -> state
 *   action=counts   one step of rebuilding a batch's field summary    -> {built, percent}
 *   action=rec      one step of a cleansing-queue recommendation action (apply / reject a
 *                   suggestion, apply all, drop or keep a requirement, import ready rows)
 *   action=bulk     one step of accept / cleanse / recheck over the
 *                   exception report (batch=0 means every batch)      -> {cursor, done, ...}
 * The file arrives in chunks well under post_max_size, so files of any size work
 * without changing php.ini. CSRF token is sent as X-CSRF-Token (chunks have no form body).
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/indigent_registry.php';
require_role(['admin', 'manager']);
// Registry imports write indigent_applications in bulk; the batch is the record, not the audit trail (includes/audit_trail.php).
$pdo->exec("SET @audit_bulk = 'import:indigent_registry'");

const INDIGENT_IMPORT_CHUNK = 8 * 1024 * 1024; // 8 MB — well below the 40 MB post_max_size

header('Content-Type: application/json');
$token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? '');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !is_string($token) || !hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid or expired form submission. Reload the page and try again.']);
    exit;
}
session_write_close(); // don't block other pages of this user while a long step runs

function api_out(array $data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$user = current_user();
$userId = (int)$user['id'];
$action = $_GET['action'] ?? '';
$batchId = (int)($_GET['batch'] ?? 0);

/** Loads a batch the current user may act on (their own, or any for admins). */
function api_batch(PDO $pdo, int $batchId, array $user): array
{
    $stmt = $pdo->prepare('SELECT * FROM indigent_import_batches WHERE id = ?');
    $stmt->execute([$batchId]);
    $b = $stmt->fetch();
    if (!$b || ((int)$b['imported_by'] !== (int)$user['id'] && $user['role'] !== 'admin')) {
        api_out(['error' => 'Import batch not found.'], 404);
    }
    return $b;
}

if ($action === 'start') {
    $fields = indigent_registry_fields();
    $name = basename((string)($_POST['file_name'] ?? ''));
    $size = (int)($_POST['file_size'] ?? 0);
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (!in_array($ext, ['csv', 'xlsx'], true)) {
        api_out(['error' => 'Only .csv and .xlsx files can be imported. For an old .xls file, open it in Excel and Save As .xlsx or CSV UTF-8.'], 422);
    }
    if ($size <= 0) {
        api_out(['error' => 'The selected file is empty.'], 422);
    }
    if (!is_dir(INDIGENT_IMPORT_DIR) && !mkdir(INDIGENT_IMPORT_DIR, 0750, true) && !is_dir(INDIGENT_IMPORT_DIR)) {
        api_out(['error' => 'The server cannot create its import folder (storage/indigent_imports).'], 500);
    }
    $free = @disk_free_space(INDIGENT_IMPORT_DIR);
    $need = $size * ($ext === 'xlsx' ? 12 : 2); // an .xlsx expands several-fold when converted to CSV
    if ($free !== false && $free < $need) {
        api_out(['error' => sprintf('Not enough disk space on the server: about %.1f GB needed, %.1f GB free.', $need / 1e9, $free / 1e9)], 507);
    }
    $mode = ($_POST['mode'] ?? '') === 'update' ? 'update' : 'reject_duplicates';
    $checked = array_values(array_intersect(array_keys($fields), (array)($_POST['checked'] ?? [])));
    // Identification: the province / district / municipality the file covers, and its phase.
    $area = indigent_import_area(trim((string)($_POST['province'] ?? '')), trim((string)($_POST['district_municipality'] ?? '')),
        trim((string)($_POST['local_municipality'] ?? '')));
    if ($area === null) {
        api_out(['error' => 'The import area is not valid — choose a province, then (optionally) a district in it and a municipality in that district.'], 422);
    }
    $phase = (int)($_POST['phase'] ?? 0);
    $phase = isset(indigent_import_phases()[$phase]) ? $phase : null;
    $pdo->prepare("INSERT INTO indigent_import_batches (file_name, mode, status, checked_fields, file_size, imported_by, area_province, area_district, area_local, phase)
                   VALUES (?, ?, 'uploading', ?, ?, ?, ?, ?, ?, ?)")
        ->execute([mb_substr($name, 0, 255), $mode, json_encode($checked), $size, $userId, $area['province'], $area['district'], $area['local'], $phase]);
    $id = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO indigent_import_count_state (batch_id, built, scan_id) VALUES (?, 1, 0)')->execute([$id]);
    $stored = 'batch' . $id . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
    touch(INDIGENT_IMPORT_DIR . $stored);
    $pdo->prepare('UPDATE indigent_import_batches SET stored_file = ? WHERE id = ?')->execute([$stored, $id]);
    api_out(['batch' => $id, 'chunk' => INDIGENT_IMPORT_CHUNK]);
}

if ($action === 'bulk') {
    // Exception-report bulk actions, optionally across all batches (batch=0).
    set_time_limit(300);
    $op = (string)($_POST['op'] ?? '');
    if (!in_array($op, ['accept', 'cleanse', 'recheck', 'autofix', 'accept_noncritical', 'cleanse_critical'], true)) {
        api_out(['error' => 'Unknown bulk action.'], 400);
    }
    if ($batchId > 0) {
        $bb = api_batch($pdo, $batchId, $user);
        if ($bb['status'] !== 'done' && $op === 'recheck') {
            api_out(['error' => 'Wait for this import to finish before re-checking it.'], 409);
        }
    }
    $fields = indigent_registry_fields();
    $field = (string)($_POST['field'] ?? '');
    if ($field !== '' && !isset($fields[$field])) {
        $field = '';
    }
    $newChecked = $op === 'recheck' ? array_values(array_intersect(array_keys($fields), (array)($_POST['checked'] ?? []))) : null;
    // accept_noncritical: only the fields the recommended plan treats as not needed (recomputed here, never taken from the browser).
    $fieldsList = null;
    if (in_array($op, ['accept_noncritical', 'cleanse_critical'], true)) {
        require_once __DIR__ . '/../includes/indigent_exception_advice.php';
        $fieldsList = indigent_advice_noncritical_fields();
    }
    api_out(indigent_registry_bulk_step($pdo, $op, $batchId, $field, (int)($_POST['cursor'] ?? 0), $userId, $newChecked, 20.0, $fieldsList));
}

if ($action === 'rec') {
    // Cleansing-queue recommendations, queue-wide (batch=0) or for one batch.
    require_once __DIR__ . '/../includes/indigent_recommend.php';
    set_time_limit(300);
    $op = (string)($_POST['op'] ?? '');
    $rule = (string)($_POST['rule'] ?? '');
    if (!in_array($op, ['apply_rule', 'reject_rule', 'apply_all', 'import_ready', 'drop_requirement', 'keep_requirement'], true)
        || (in_array($op, ['apply_rule', 'reject_rule'], true) && !isset(indigent_rec_rules()[$rule]))) {
        api_out(['error' => 'Unknown recommendation action.'], 400);
    }
    if ($batchId > 0) {
        api_batch($pdo, $batchId, $user);
    }
    $cursor = (int)($_POST['cursor'] ?? 0);
    if (in_array($op, ['drop_requirement', 'keep_requirement'], true)) {
        $field = (string)($_POST['field'] ?? '');
        if ($batchId <= 0 || !isset(indigent_registry_fields()[$field])) {
            api_out(['error' => 'Choose a batch and field.'], 400);
        }
        if ($op === 'keep_requirement') {
            indigent_rec_keep_requirement($pdo, $batchId, $field, $userId);
            api_out(['done' => true, 'processed' => 0, 'changed' => 0, 'cursor' => 0]);
        }
        if ($cursor === 0) {
            indigent_rec_drop_requirement($pdo, $batchId, $field, $userId); // first step: change the batch, then re-evaluate its rows
        }
    }
    api_out(indigent_rec_bulk_step($pdo, $op === 'drop_requirement' ? 'drop_requirement' : $op, $rule, $batchId, $cursor, $userId, 20.0));
}

$b = api_batch($pdo, $batchId, $user);

if ($action === 'counts') {
    set_time_limit(300);
    api_out(indigent_registry_counts_rebuild_step($pdo, $batchId, 15.0));
}

if ($action === 'retry') {
    $file = $b['csv_file'] ?: $b['stored_file'];
    if ($b['status'] !== 'failed' || !$file || !is_file(INDIGENT_IMPORT_DIR . basename($file))) {
        api_out(['error' => 'This import cannot be resumed — its file is no longer on the server. Import the file again.'], 409);
    }
    $pdo->prepare("UPDATE indigent_import_batches SET status = 'processing', error = NULL, finished_at = NULL WHERE id = ? AND status = 'failed'")->execute([$batchId]);
    api_out(indigent_registry_batch_state($pdo, $batchId));
}

if ($action === 'chunk') {
    if ($b['status'] !== 'uploading') {
        api_out(['error' => 'This import is no longer accepting data.'], 409);
    }
    $offset = (int)($_GET['offset'] ?? -1);
    $have = (int)$b['bytes_received'];
    if ($offset < $have) {
        api_out(['received' => $have]); // a retried chunk that already arrived
    }
    if ($offset > $have) {
        api_out(['error' => "Chunk out of order (server has $have bytes).", 'received' => $have], 409);
    }
    $in = fopen('php://input', 'rb');
    $out = fopen(INDIGENT_IMPORT_DIR . $b['stored_file'], 'ab');
    $written = stream_copy_to_stream($in, $out, INDIGENT_IMPORT_CHUNK + 1);
    fclose($in);
    fclose($out);
    if ($written === false || $written === 0 || $written > INDIGENT_IMPORT_CHUNK || $have + $written > (int)$b['file_size']) {
        // Roll the file back to what we had so a retry starts clean.
        $fh = fopen(INDIGENT_IMPORT_DIR . $b['stored_file'], 'r+b');
        ftruncate($fh, $have);
        fclose($fh);
        api_out(['error' => 'Chunk could not be stored.', 'received' => $have], 422);
    }
    $pdo->prepare('UPDATE indigent_import_batches SET bytes_received = ? WHERE id = ? AND bytes_received = ?')
        ->execute([$have + $written, $batchId, $have]);
    api_out(['received' => $have + $written]);
}

if ($action === 'finish') {
    if ($b['status'] === 'uploading') {
        clearstatcache();
        $onDisk = (int)@filesize(INDIGENT_IMPORT_DIR . $b['stored_file']);
        if ((int)$b['bytes_received'] !== (int)$b['file_size'] || $onDisk !== (int)$b['file_size']) {
            api_out(['error' => "Upload incomplete: {$b['bytes_received']} of {$b['file_size']} bytes received."], 409);
        }
        $pdo->prepare("UPDATE indigent_import_batches SET status = 'processing' WHERE id = ?")->execute([$batchId]);
    }
    api_out(indigent_registry_batch_state($pdo, $batchId));
}

if ($action === 'process') {
    set_time_limit(300);
    api_out(indigent_registry_process_step($pdo, $batchId, $userId, 20.0));
}

if ($action === 'cancel') {
    if (in_array($b['status'], ['uploading', 'processing', 'failed'], true)) {
        foreach (array_filter([$b['stored_file'], $b['csv_file']]) as $f) {
            @unlink(INDIGENT_IMPORT_DIR . basename($f));
        }
        $pdo->prepare("UPDATE indigent_import_batches SET status = 'cancelled', finished_at = NOW() WHERE id = ? AND status <> 'done'")->execute([$batchId]);
    }
    api_out(indigent_registry_batch_state($pdo, $batchId));
}

api_out(['error' => 'Unknown action.'], 400);
