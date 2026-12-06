<?php
/**
 * Import kit — what every file import in the system uses for large files:
 *
 *  - import_begin()        right after csrf_verify(): no time limit, releases the
 *                          session (so the user's other pages aren't blocked),
 *                          one import of a kind at a time, and a warning when the
 *                          very same file was already imported (log_import_run()
 *                          stores each file's SHA-1 in import_log.file_hash);
 *  - import_tick()         in the row loop: feeds the progress bar;
 *  - import_form_attrs()   on the upload <form>: progress bar, size check in the
 *                          browser and the "processing" panel (includes/footer.php);
 *  - import_form_extras()  inside the form: the "import it again anyway" tick box
 *                          when the last attempt was refused as the same file.
 *
 * Progress: the browser sends a random progress_token with the upload; the
 * import writes its progress to a small JSON file in the temp folder under that
 * token, and the page polls /import_progress.php for it. Each file records the
 * user it belongs to, so nobody can read another user's progress.
 * Upload size limits for the import pages are set in the root .htaccess.
 */

/**
 * Starts an import of $kind (the import_log module, e.g. 'sites'). Returns
 * null to go ahead, or a message saying why not (another import of this kind is
 * running, or this exact file was imported before and the user didn't tick
 * "import it again anyway"). The lock is held until the request ends.
 */
function import_begin(PDO $pdo, string $kind, ?array $file): ?string
{
    set_time_limit(0);
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close(); // reopened automatically by flash()
    }
    import_progress(import_progress_token(), 'Starting the import', null, null, true);
    $GLOBALS['import_kit'] = ['kind' => $kind, 'hash' => null];
    $lock = $pdo->quote('mel_import_' . $kind);
    if ((int)$pdo->query("SELECT GET_LOCK($lock, 1)")->fetchColumn() !== 1) {
        return 'Another import of this kind is still being processed, so this one was not started. Wait for it to finish (a large file can take a few minutes), '
            . 'then check the results before importing again.';
    }
    $tmp = (string)($file['tmp_name'] ?? '');
    $hash = $tmp !== '' && is_uploaded_file($tmp) ? sha1_file($tmp) : null;
    $GLOBALS['import_kit']['hash'] = $hash;
    if ($hash && empty($_POST['confirm_reimport'])) {
        $s = $pdo->prepare('SELECT id, file_name, imported_at, total_rows FROM import_log WHERE module = ? AND file_hash = ? ORDER BY id DESC LIMIT 1');
        $s->execute([$kind, $hash]);
        if ($prev = $s->fetch()) {
            if (session_status() !== PHP_SESSION_ACTIVE) {
                session_start();
            }
            $_SESSION['import_reimport_offer'] = $kind;  // shows the tick box after a redirect...
            $GLOBALS['import_kit_offer'] = true;         // ...or on this same page
            return 'This exact file (' . $prev['file_name'] . ') was already imported on ' . format_datetime($prev['imported_at'])
                . ' (' . number_format((int)$prev['total_rows']) . ' rows), so it was not imported again. If you really mean to import it again, '
                . 'tick "Import it again anyway" and choose the file again.';
        }
    }
    // High-volume tables aren't audited row by row during an import; import_log records it (includes/audit_trail.php).
    $pdo->exec('SET @audit_bulk = ' . $pdo->quote('import:' . $kind));
    return null;
}

/** The SHA-1 of the file being imported (for import_log.file_hash), or null. */
function import_file_hash(): ?string
{
    return $GLOBALS['import_kit']['hash'] ?? null;
}

/** Progress of the row loop: $done rows of $total (null = unknown). */
function import_tick(int $done, ?int $total, string $stage = 'Importing rows'): void
{
    import_progress(import_progress_token(), $stage, $done, $total);
}

/** Attributes for an import <form>: processing panel, progress bar and size check. */
function import_form_attrs(string $busy = 'Every row is read, checked and saved. Large files take a few minutes.'): string
{
    return ' data-max-bytes="' . upload_limit_bytes() . '" data-progress="' . APP_BASE_URL . '/import_progress.php" data-busy="' . htmlspecialchars($busy) . '"';
}

/** Inside an import <form>: the "import it again anyway" tick box, after a same-file refusal. */
function import_form_extras(string $kind): string
{
    $offered = ($_SESSION['import_reimport_offer'] ?? '') === $kind;
    if (!$offered && empty($GLOBALS['import_kit_offer'])) {
        return '';
    }
    if ($offered && session_status() === PHP_SESSION_ACTIVE) {
        unset($_SESSION['import_reimport_offer']); // offered once, on the page right after the refusal
    }
    return '<div class="field full"><label style="display:flex; gap:6px; align-items:center; font-weight:600;">'
        . '<input type="checkbox" name="confirm_reimport" value="1" style="width:auto;"> Import it again anyway (this exact file was imported before)</label></div>';
}

/** The token sent with this upload (32 hex characters), or null. */
function import_progress_token(): ?string
{
    $t = (string)($_POST['progress_token'] ?? $_GET['token'] ?? '');
    return preg_match('/^[a-f0-9]{32}$/', $t) ? $t : null;
}

function import_progress_path(string $token): string
{
    return rtrim(sys_get_temp_dir(), '\\/') . DIRECTORY_SEPARATOR . 'mel_import_progress_' . $token . '.json';
}

/**
 * Records progress: $stage is a short sentence ("Reading and checking rows"),
 * $done / $total the rows so far (total null when unknown). Writes at most
 * about twice a second unless $force (stage changes always write).
 */
function import_progress(?string $token, string $stage, ?int $done = null, ?int $total = null, bool $force = false): void
{
    static $last = 0.0, $lastStage = '';
    if (!$token) {
        return;
    }
    $now = microtime(true);
    if (!$force && $stage === $lastStage && $now - $last < 0.5) {
        return;
    }
    $last = $now;
    $lastStage = $stage;
    @file_put_contents(import_progress_path($token), json_encode([
        'user' => (int)(current_user()['id'] ?? 0), 'stage' => $stage, 'done' => $done, 'total' => $total, 'at' => time(),
    ]), LOCK_EX);
}

/** Removes the progress file once the import has finished. */
function import_progress_clear(?string $token): void
{
    if ($token) {
        @unlink(import_progress_path($token));
    }
}

/**
 * Roughly how many data rows a file has, to show "row X of Y": an .xlsx
 * states its used range (<dimension ref="A1:K950001"/>) at the top of the
 * sheet; a CSV's lines are counted. Null if it can't be told quickly.
 */
function import_row_estimate(array $file): ?int
{
    $path = (string)($file['tmp_name'] ?? '');
    if ($path === '' || !is_file($path)) {
        return null;
    }
    $ext = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
    if ($ext === 'xlsx') {
        $fh = @fopen('zip://' . str_replace('\\', '/', $path) . '#xl/worksheets/sheet1.xml', 'r');
        if (!$fh) {
            return null;
        }
        $head = (string)fread($fh, 4096);
        fclose($fh);
        return preg_match('/<dimension ref="[A-Z]+\d+:[A-Z]+(\d+)"/', $head, $m) ? max(0, (int)$m[1] - 1) : null;
    }
    if ($ext === 'csv' || $ext === 'txt') {
        $lines = 0;
        $fh = fopen($path, 'r');
        while (!feof($fh)) {
            $lines += substr_count((string)fread($fh, 1048576), "\n");
        }
        fclose($fh);
        return max(0, $lines - 1);
    }
    return null;
}
