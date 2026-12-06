<?php
/**
 * Restores or checks MEL System backups made by deploy/backup.php. See includes/backup.php.
 *
 *   php deploy/restore.php --list [--dir=PATH]
 *   php deploy/restore.php --verify=SET [--dir=PATH]
 *       Decrypts and decompresses the whole set and checks it against its manifest. Changes nothing.
 *   php deploy/restore.php --restore=SET --to-database=NAME [--exclude-data=table1,table2] [--dir=PATH]
 *       Loads the database into NAME (created if missing; must be empty) and compares row counts with
 *       the manifest. Use a separate name (e.g. usaasa_mel_restore) for a restore drill.
 *       Restoring over the LIVE database also needs --replace-live-database, and replaces every table in
 *       it. Nothing is kept aside automatically — take a fresh backup of the live database first.
 *   php deploy/restore.php --extract-files=SET --to=FOLDER [--dir=PATH]
 *       Unpacks uploads, branding, config/app_key.php and config.local.php into FOLDER, to copy back.
 *
 * SET is a set name (mel_backup_20261206_013000), "latest", or a path to a set folder.
 * The backup key comes from config/backup_key.php or MEL_BACKUP_KEY (base64) — on a rebuilt
 * server, use the copy you kept off the server.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
set_time_limit(0);
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/db_privileges.php';
require_once __DIR__ . '/../includes/backup.php';

$opt = getopt('', ['list', 'verify::', 'restore::', 'extract-files::', 'to-database::', 'to::', 'exclude-data::', 'dir::', 'replace-live-database']);
$dir = rtrim(str_replace('\\', '/', (string)($opt['dir'] ?? BACKUP_DIR)), '/');
$t0 = microtime(true);
$say = function (string $m) use ($t0) { printf("[%s +%ds] %s\n", date('H:i:s'), (int)(microtime(true) - $t0), $m); };
$fail = function (string $m) { fwrite(STDERR, "ERROR: $m\n"); exit(1); };

$resolve = function (string $set) use ($dir, $fail): array {
    if ($set === 'latest') {
        $sets = array_filter(backup_sets($dir), fn($d) => is_file("$d/manifest.json"));
        $path = reset($sets) ?: $fail("No complete backup sets in $dir");
    } else {
        $path = is_dir($set) ? $set : "$dir/$set";
    }
    if (!is_file("$path/manifest.json")) {
        $fail("$path is not a complete backup set (no manifest.json).");
    }
    return [rtrim(str_replace('\\', '/', $path), '/'), json_decode(file_get_contents("$path/manifest.json"), true)];
};

/** Streams the decrypted, decompressed SQL dump to $sink(string $sql), and checks it against the manifest. */
$streamDump = function (string $path, array $m, string $key, callable $sink) use ($say): void {
    if (!hash_equals($m['db']['encrypted_sha256'], hash_file('sha256', "$path/{$m['db']['file']}"))) {
        throw new RuntimeException('database file checksum does not match the manifest (damaged or replaced).');
    }
    $inf = inflate_init(ZLIB_ENCODING_GZIP);
    $h = hash_init('sha256');
    $bytes = 0;
    $tail = '';
    $next = 1024 ** 3;
    foreach (backup_dec_chunks("$path/{$m['db']['file']}", $key) as $c) {
        $p = inflate_add($inf, $c, ZLIB_SYNC_FLUSH);
        if ($p === false) {
            throw new RuntimeException('the compressed dump is damaged.');
        }
        hash_update($h, $p);
        $bytes += strlen($p);
        $tail = substr($tail . $p, -200);
        $sink($p);
        if ($bytes >= $next) {
            $say('  ' . backup_size($bytes) . ' of ' . backup_size($m['db']['plain_bytes']));
            $next += 1024 ** 3;
        }
    }
    if (!hash_equals($m['db']['plain_sha256'], hash_final($h)) || !str_contains($tail, '-- Dump completed')) {
        throw new RuntimeException('the decrypted dump does not match the manifest.');
    }
};

try {
    if (isset($opt['list'])) {
        $sets = backup_sets($dir);
        if (!$sets) {
            echo "No backup sets in $dir\n";
        }
        foreach ($sets as $name => $d) {
            $m = is_file("$d/manifest.json") ? json_decode(file_get_contents("$d/manifest.json"), true) : null;
            printf("%-30s %s\n", $name, $m ? backup_size($m['db']['encrypted_bytes'] + $m['files']['encrypted_bytes']) . ', ' . count($m['tables']) . ' tables, '
                . number_format(array_sum($m['tables'])) . ' rows, ' . $m['files']['entries'] . ' files, key ' . $m['key_fingerprint'] : 'INCOMPLETE (no manifest)');
        }
        exit(0);
    }

    $key = backup_key();
    foreach (['verify', 'restore', 'extract-files'] as $mode) {
        if (isset($opt[$mode])) {
            [$path, $m] = $resolve((string)$opt[$mode]);
            if ($m['key_fingerprint'] !== backup_key_fingerprint($key)) {
                $fail("This set was encrypted with key {$m['key_fingerprint']}, but the key in use is " . backup_key_fingerprint($key) . '. Use the matching key (MEL_BACKUP_KEY).');
            }
            $say(basename($path) . ': made ' . $m['created_at'] . ' on ' . $m['host'] . ', ' . count($m['tables']) . ' tables, ' . number_format(array_sum($m['tables'])) . ' rows');
            break;
        }
    }

    if (isset($opt['verify'])) {
        $streamDump($path, $m, $key, fn($s) => null);
        $say('Database dump: OK (' . backup_size($m['db']['plain_bytes']) . ', checksum matches)');
        $zipTmp = tempnam(sys_get_temp_dir(), 'melzip');
        $zh = fopen($zipTmp, 'wb');
        foreach (backup_dec_chunks("$path/{$m['files']['file']}", $key) as $c) {
            fwrite($zh, $c);
        }
        fclose($zh);
        $zip = new ZipArchive();
        $ok = hash_equals($m['files']['zip_sha256'], hash_file('sha256', $zipTmp)) && $zip->open($zipTmp, ZipArchive::CHECKCONS) === true && $zip->numFiles === $m['files']['entries'];
        $hasKey = $ok && $zip->locateName('config/app_key.php') !== false;
        if ($ok) {
            $zip->close();
        }
        unlink($zipTmp);
        if (!$ok) {
            throw new RuntimeException('the files archive does not match its manifest.');
        }
        $say("Files archive: OK ({$m['files']['entries']} files" . ($hasKey ? ', includes config/app_key.php' : ', WITHOUT config/app_key.php') . ')');
        $say('VERIFIED: this set can be restored.');
        exit(0);
    }

    if (isset($opt['restore'])) {
        $target = (string)($opt['to-database'] ?? '');
        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $target)) {
            $fail('Give the database to restore into: --to-database=NAME (letters, digits, underscore).');
        }
        if ($target === DB_NAME && !isset($opt['replace-live-database'])) {
            $fail("$target is the live database. For a drill, restore into another name (e.g. --to-database=" . DB_NAME . "_restore). "
                . 'To really replace the live database, take a fresh backup first and add --replace-live-database.');
        }
        $exclude = array_filter(array_map('trim', explode(',', (string)($opt['exclude-data'] ?? ''))));
        $admin = db_admin_connect();
        $admin->exec("CREATE DATABASE IF NOT EXISTS `$target` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $existing = (int)$admin->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ' . $admin->quote($target))->fetchColumn();
        if ($existing && $target !== DB_NAME) {
            $fail("$target already has $existing tables. Restore into an empty database (drop it first if it is an old drill).");
        }
        // The dump is executed here, statement by statement, over PHP's own MySQL driver — not by piping it
        // into the mysql command-line client, so a restore doesn't depend on that program being present
        // and intact (on some XAMPP installs mysql.exe is missing or damaged while mysqldump.exe works).
        [$au, $ap] = db_admin_credentials();
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $db = new mysqli(DB_HOST, $au, $ap, $target, (int)DB_PORT);
        $db->set_charset('utf8mb4');
        $say("Restoring into $target" . ($exclude ? ' (without the data of: ' . implode(', ', $exclude) . ')' : '') . '…');
        $prefixes = array_map(fn($t) => 'INSERT INTO `' . $t . '` ', $exclude);
        $carry = '';       // incomplete last line of the previous chunk
        $stmt = '';        // statement being collected (multi-line: CREATE TABLE, triggers)
        $delim = ';';      // mysqldump switches to ;; around trigger and routine bodies
        $statements = 0;
        $skipped = 0;
        $line = function (string $l) use (&$stmt, &$delim, &$statements, &$skipped, $prefixes, $db): void {
            $l = rtrim($l, "\r");
            if ($stmt === '') {
                if ($l === '' || str_starts_with($l, '-- ') || $l === '--') {
                    return;
                }
                if (preg_match('/^DELIMITER\s+(\S+)\s*$/i', $l, $dm)) {
                    $delim = $dm[1];
                    return;
                }
                foreach ($prefixes as $p) {
                    if (str_starts_with($l, $p)) { // one INSERT statement per line in a mysqldump
                        $skipped++;
                        return;
                    }
                }
            }
            $stmt .= $l . "\n";
            $end = rtrim($l);
            if (str_ends_with($end, $delim)) {
                $sql = substr(rtrim($stmt), 0, -strlen($delim));
                $stmt = '';
                try {
                    $r = $db->query($sql);
                    if ($r instanceof mysqli_result) {
                        $r->free();
                    }
                } catch (mysqli_sql_exception $e) {
                    throw new RuntimeException('statement ' . ($statements + 1) . ' failed: ' . $e->getMessage() . ' — ' . mb_substr(trim($sql), 0, 200));
                }
                $statements++;
            }
        };
        $sink = function (string $sql) use (&$carry, $line): void {
            $lines = explode("\n", $carry . $sql);
            $carry = array_pop($lines);
            foreach ($lines as $l) {
                $line($l);
            }
        };
        $streamDump($path, $m, $key, $sink);
        if ($carry !== '') {
            $line($carry);
        }
        if (trim($stmt) !== '') {
            throw new RuntimeException('the dump ended in the middle of a statement.');
        }
        $db->close();
        $say('Loaded: ' . number_format($statements) . ' statements' . ($skipped ? ', ' . number_format($skipped) . ' excluded INSERT statements skipped' : '') . '. Comparing row counts with the manifest…');
        $diff = 0;
        foreach ($m['tables'] as $t => $n) {
            $got = (int)$admin->query("SELECT COUNT(*) FROM `$target`.`$t`")->fetchColumn();
            $want = in_array($t, $exclude, true) ? 0 : $n;
            if ($got !== $want) {
                $diff++;
                printf("  %-40s manifest %s, restored %s\n", $t, number_format($want), number_format($got));
            }
        }
        $trig = (int)$admin->query('SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ' . $admin->quote($target))->fetchColumn();
        $say(count($m['tables']) . " tables checked, $diff with a different row count; $trig triggers restored.");
        if ($diff) {
            $say('Small differences can come from changes made while the backup ran (the row counts are taken just before the dump).');
        }
        $say("RESTORED into $target.");
        exit(0);
    }

    if (isset($opt['extract-files'])) {
        $to = rtrim((string)($opt['to'] ?? ''), '/\\');
        if ($to === '') {
            $fail('Give a folder to extract into: --to=FOLDER');
        }
        if (!is_dir($to) && !mkdir($to, 0700, true)) {
            $fail("Cannot create $to");
        }
        $zipTmp = tempnam(sys_get_temp_dir(), 'melzip');
        $zh = fopen($zipTmp, 'wb');
        foreach (backup_dec_chunks("$path/{$m['files']['file']}", $key) as $c) {
            fwrite($zh, $c);
        }
        fclose($zh);
        $zip = new ZipArchive();
        if ($zip->open($zipTmp, ZipArchive::CHECKCONS) !== true || !$zip->extractTo($to)) {
            unlink($zipTmp);
            throw new RuntimeException('could not unpack the files archive.');
        }
        $n = $zip->numFiles;
        $zip->close();
        unlink($zipTmp);
        $say("Extracted $n files into $to. Copy storage/, assets/branding/ and config/app_key.php into the application folder; check config.local.php before using it.");
        exit(0);
    }

    fwrite(STDERR, "Nothing to do. Use --list, --verify=SET, --restore=SET --to-database=NAME, or --extract-files=SET --to=FOLDER.\n");
    exit(1);
} catch (Throwable $e) {
    $fail($e->getMessage());
}
