<?php
/**
 * Nightly backup of the MEL System: database + uploaded files + encryption key, encrypted,
 * verified, optionally copied off the server, old sets pruned. See includes/backup.php.
 *
 *   php deploy/backup.php [--dir=PATH] [--keep=N] [--copy-to=PATH] [--no-verify]
 *
 * Scheduled by deploy/install-backup-task.ps1 (daily, as SYSTEM). Uses the administrator
 * database account (MEL_DB_ADMIN_USER / C:\ProgramData\MEL-Sync\db-admin.ini / config).
 * Exit code 0 = success; 1 = failed (logged in backup_log, shown on Admin > Backups, and
 * emailed to super admins if email notifications are set up).
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
set_time_limit(0);
ini_set('memory_limit', '512M');
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/db_privileges.php';
require_once __DIR__ . '/../includes/backup.php';

$opt = getopt('', ['dir::', 'keep::', 'copy-to::', 'no-verify']);
$dir = rtrim(str_replace('\\', '/', (string)($opt['dir'] ?? BACKUP_DIR)), '/');
$keep = max(1, (int)($opt['keep'] ?? BACKUP_KEEP));
$copyTo = rtrim(str_replace('\\', '/', (string)($opt['copy-to'] ?? BACKUP_COPY_DIR)), '/');
$verify = !isset($opt['no-verify']);
$appRoot = realpath(__DIR__ . '/..');
$t0 = microtime(true);
$say = function (string $m) use ($t0) { printf("[%s +%ds] %s\n", date('H:i:s'), (int)(microtime(true) - $t0), $m); };

$admin = db_admin_connect();
if ((int)$admin->query("SELECT GET_LOCK('mel_backup', 0)")->fetchColumn() !== 1) {
    fwrite(STDERR, "Another backup is already running.\n");
    exit(1);
}
$logId = null;
$setDir = null;
$cnf = null;
try {
    $admin->prepare("INSERT INTO backup_log (status, host, started_at) VALUES ('running', ?, NOW())")->execute([gethostname()]);
    $logId = (int)$admin->lastInsertId();

    // --- Preconditions ------------------------------------------------------------------------
    // Never inside the web server's document root (e.g. C:/xampp/htdocs), where it could be downloaded.
    $webRoot = strtolower(str_replace('\\', '/', dirname($appRoot))) . '/';
    if (str_starts_with(strtolower($dir) . '/', $webRoot)) {
        throw new RuntimeException("The backup folder $dir is inside the web root ($webRoot) — choose a folder outside it (BACKUP_DIR in config.local.php).");
    }
    if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
        throw new RuntimeException("Cannot create the backup folder $dir");
    }
    $keyNote = null;
    $key = backup_key(true, $keyNote);
    if ($keyNote) {
        $say('NEW BACKUP KEY created in config/backup_key.php. Store this copy OFF the server now (password manager / sealed envelope):');
        echo "\n    $keyNote\n\n";
        $say('Without it no backup can be restored. Fingerprint: ' . backup_key_fingerprint($key));
    }
    $prev = $admin->query("SELECT db_bytes + files_bytes FROM backup_log WHERE status = 'success' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $dataBytes = (float)$admin->query('SELECT SUM(data_length) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->fetchColumn();
    $need = ($prev ? $prev * 1.3 : $dataBytes * 0.4) + 1024 ** 3;
    $free = (float)disk_free_space($dir);
    if ($free < $need) {
        throw new RuntimeException('Not enough free disk space for a backup in ' . $dir . ': ' . backup_size($free) . ' free, about ' . backup_size($need)
            . ' needed. Free up space, lower BACKUP_KEEP, or point BACKUP_DIR at a larger disk.');
    }

    $setName = BACKUP_SET_PREFIX . date('Ymd_His');
    $setDir = "$dir/$setName";
    mkdir($setDir, 0700);
    $admin->prepare('UPDATE backup_log SET set_name = ? WHERE id = ?')->execute([$setName, $logId]);
    $say("Backing up " . DB_NAME . " to $setDir");

    // --- Row counts (for the restore check) -----------------------------------------------------
    $tables = $admin->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN);
    $admin->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
    $counts = [];
    foreach ($tables as $t) {
        $counts[$t] = (int)$admin->query("SELECT COUNT(*) FROM `$t`")->fetchColumn();
    }
    $admin->exec('COMMIT');
    $say(count($tables) . ' tables, ' . number_format(array_sum($counts)) . ' rows');

    // --- Database: mysqldump -> gzip -> encrypt, streamed ---------------------------------------
    $cnf = backup_client_cnf();
    $errFile = tempnam(sys_get_temp_dir(), 'meldumperr');
    $cmd = [BACKUP_MYSQL_BIN . '/mysqldump.exe', "--defaults-extra-file=$cnf", '--single-transaction', '--quick', '--routines', '--triggers', '--events',
        '--hex-blob', '--default-character-set=utf8mb4', '--max-allowed-packet=512M', DB_NAME];
    if (!is_file($cmd[0])) {
        $cmd[0] = BACKUP_MYSQL_BIN . '/mysqldump';
    }
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']], $pipes, null, null, ['bypass_shell' => true]);
    if (!is_resource($proc)) {
        throw new RuntimeException('Could not start mysqldump.');
    }
    $w = new BackupEncWriter("$setDir/database.sql.gz.enc", $key);
    $gz = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 6]);
    $plainHash = hash_init('sha256');
    $plainBytes = 0;
    $tail = '';
    $nextReport = 512 * 1024 ** 2;
    while (!feof($pipes[1])) {
        $data = fread($pipes[1], 1048576);
        if ($data === '' || $data === false) {
            continue;
        }
        $plainBytes += strlen($data);
        hash_update($plainHash, $data);
        $tail = substr($tail . $data, -200);
        $w->write(deflate_add($gz, $data, ZLIB_NO_FLUSH));
        if ($plainBytes >= $nextReport) {
            $say('  dumped ' . backup_size($plainBytes));
            $nextReport += 512 * 1024 ** 2;
        }
    }
    fclose($pipes[1]);
    $rc = proc_close($proc);
    $w->write(deflate_add($gz, '', ZLIB_FINISH));
    $compressed = $w->plainBytes;
    $dbEncSha = $w->close();
    $dumpErr = trim((string)file_get_contents($errFile));
    unlink($errFile);
    unlink($cnf);
    $cnf = null;
    if ($rc !== 0 || !str_contains($tail, '-- Dump completed')) {
        throw new RuntimeException("mysqldump failed (exit $rc): " . ($dumpErr ?: 'the dump did not complete'));
    }
    $plainSha = hash_final($plainHash);
    $dbEncBytes = filesize("$setDir/database.sql.gz.enc");
    $say('Database: ' . backup_size($plainBytes) . ' dumped, ' . backup_size($dbEncBytes) . ' encrypted');

    // --- Files: uploads, branding, encryption key, server config --------------------------------
    $zipTmp = tempnam(sys_get_temp_dir(), 'melzip');
    $zip = new ZipArchive();
    $zip->open($zipTmp, ZipArchive::OVERWRITE);
    $entries = 0;
    $add = function (string $abs) use ($zip, $appRoot, &$entries) {
        $rel = str_replace('\\', '/', substr($abs, strlen($appRoot) + 1));
        $zip->addFile($abs, $rel);
        $entries++;
    };
    foreach (['storage', 'assets/branding'] as $sub) {
        if (is_dir("$appRoot/$sub")) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$appRoot/$sub", FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->isFile()) {
                    $add($f->getPathname());
                }
            }
        }
    }
    foreach (['config/app_key.php', 'config/config.local.php'] as $f) {
        if (is_file("$appRoot/$f")) {
            $add("$appRoot/$f");
        }
    }
    $zip->close();
    $zipBytes = filesize($zipTmp);
    $w = new BackupEncWriter("$setDir/files.zip.enc", $key);
    $zh = fopen($zipTmp, 'rb');
    while (!feof($zh)) {
        $w->write((string)fread($zh, 1048576));
    }
    fclose($zh);
    $filesEncSha = $w->close();
    $zipSha = hash_file('sha256', $zipTmp);
    unlink($zipTmp);
    $filesEncBytes = filesize("$setDir/files.zip.enc");
    $say("Files: $entries files, " . backup_size($filesEncBytes) . ' encrypted');

    // --- Manifest ----------------------------------------------------------------------------
    $head = @file_get_contents("$appRoot/.git/HEAD");
    $commit = $head && preg_match('#ref: (\S+)#', $head, $m) ? trim((string)@file_get_contents("$appRoot/.git/" . $m[1])) : trim((string)$head);
    $manifest = [
        'format' => 'mel-backup-1', 'created_at' => date('c'), 'host' => gethostname(), 'database' => DB_NAME,
        'server_version' => $admin->query('SELECT VERSION()')->fetchColumn(), 'php' => PHP_VERSION, 'app_commit' => substr($commit, 0, 40),
        'key_fingerprint' => backup_key_fingerprint($key),
        'db' => ['file' => 'database.sql.gz.enc', 'encrypted_bytes' => $dbEncBytes, 'encrypted_sha256' => $dbEncSha,
            'compressed_bytes' => $compressed, 'plain_bytes' => $plainBytes, 'plain_sha256' => $plainSha],
        'files' => ['file' => 'files.zip.enc', 'encrypted_bytes' => $filesEncBytes, 'encrypted_sha256' => $filesEncSha, 'zip_sha256' => $zipSha,
            'zip_bytes' => $zipBytes, 'entries' => $entries],
        'tables' => $counts,
    ];
    file_put_contents("$setDir/manifest.json", json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    // --- Verify: decrypt and decompress everything, compare hashes -----------------------------
    if ($verify) {
        $say('Verifying (decrypting and decompressing the whole set)…');
        $inf = inflate_init(ZLIB_ENCODING_GZIP);
        $h = hash_init('sha256');
        $tailV = '';
        foreach (backup_dec_chunks("$setDir/database.sql.gz.enc", $key) as $c) {
            $p = inflate_add($inf, $c, ZLIB_SYNC_FLUSH);
            if ($p === false) {
                throw new RuntimeException('Verify: the compressed dump is damaged.');
            }
            hash_update($h, $p);
            $tailV = substr($tailV . $p, -200);
        }
        if (!hash_equals($plainSha, hash_final($h)) || !str_contains($tailV, '-- Dump completed')) {
            throw new RuntimeException('Verify: the decrypted dump does not match what was dumped.');
        }
        $zh = hash_init('sha256');
        foreach (backup_dec_chunks("$setDir/files.zip.enc", $key) as $c) {
            hash_update($zh, $c);
        }
        if (!hash_equals($zipSha, hash_final($zh))) {
            throw new RuntimeException('Verify: the decrypted files archive does not match.');
        }
        $say('Verified.');
    }

    // --- Off-server copy ----------------------------------------------------------------------
    $copied = null;
    if ($copyTo !== '') {
        try {
            if (!is_dir($copyTo) && !mkdir($copyTo, 0700, true)) {
                throw new RuntimeException("cannot create $copyTo");
            }
            mkdir("$copyTo/$setName.partial", 0700);
            foreach (['database.sql.gz.enc', 'files.zip.enc', 'manifest.json'] as $f) {
                if (!copy("$setDir/$f", "$copyTo/$setName.partial/$f")) {
                    throw new RuntimeException("copying $f failed");
                }
            }
            foreach (['db' => 'database.sql.gz.enc', 'files' => 'files.zip.enc'] as $k => $f) {
                if (!hash_equals($manifest[$k]['encrypted_sha256'], hash_file('sha256', "$copyTo/$setName.partial/$f"))) {
                    throw new RuntimeException("the copy of $f does not match");
                }
            }
            rename("$copyTo/$setName.partial", "$copyTo/$setName");
            $copied = $copyTo;
            $removed = backup_prune($copyTo, BACKUP_COPY_KEEP);
            $say("Copied to $copyTo" . ($removed ? ' (removed ' . count($removed) . ' old set(s) there)' : ''));
        } catch (Throwable $e) {
            throw new RuntimeException('The backup was made, but the off-server copy failed: ' . $e->getMessage());
        }
    }

    $removed = backup_prune($dir, $keep);
    if ($removed) {
        $say('Removed ' . count($removed) . " old set(s), keeping the newest $keep.");
    }
    $admin->prepare("UPDATE backup_log SET status = 'success', finished_at = NOW(), db_bytes = ?, files_bytes = ?, plain_bytes = ?, plain_sha256 = ?,
                     tables_count = ?, rows_count = ?, verified = ?, copied_to = ?, message = NULL WHERE id = ?")
        ->execute([$dbEncBytes, $filesEncBytes, $plainBytes, $plainSha, count($tables), array_sum($counts), $verify ? 1 : 0, $copied, $logId]);
    $say("Backup complete: $setName (" . backup_size($dbEncBytes + $filesEncBytes) . ').');
    exit(0);
} catch (Throwable $e) {
    $msg = $e->getMessage();
    fwrite(STDERR, "BACKUP FAILED: $msg\n");
    if ($cnf && is_file($cnf)) {
        unlink($cnf);
    }
    // Remove an incomplete set — unless only the off-server copy failed (the local set is good).
    $localOk = str_starts_with($msg, 'The backup was made');
    if ($setDir && is_dir($setDir) && !$localOk) {
        array_map('unlink', glob("$setDir/*") ?: []);
        @rmdir($setDir);
    }
    if ($logId) {
        $admin->prepare("UPDATE backup_log SET status = ?, finished_at = NOW(), message = ? WHERE id = ?")->execute([$localOk ? 'partial' : 'failed', mb_substr($msg, 0, 2000), $logId]);
    }
    // Tell the super admins (if email notifications are set up). Never let this hide the real failure.
    try {
        require_once __DIR__ . '/../includes/functions.php';
        $GLOBALS['pdo'] = $admin;
        $to = array_map(fn($r) => ['email' => $r['email'], 'name' => $r['full_name']],
            $admin->query("SELECT email, full_name FROM users WHERE is_super_admin = 1 AND is_active = 1")->fetchAll());
        send_notification($admin, 'backup_failed', $to, 'MEL System backup ' . ($localOk ? 'partly failed' : 'FAILED') . ' on ' . gethostname(),
            "The nightly backup on " . gethostname() . ' at ' . date('Y-m-d H:i') . ($localOk ? ' was made, but its off-server copy failed' : ' failed') . ":\n\n$msg\n\n"
            . "See Admin > Backups, or run: php deploy/backup.php");
    } catch (Throwable $mailErr) {
        fwrite(STDERR, 'Could not send the failure email: ' . $mailErr->getMessage() . "\n");
    }
    exit(1);
}
