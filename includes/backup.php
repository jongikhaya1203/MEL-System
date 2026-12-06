<?php
/**
 * Backups (deploy/backup.php, deploy/restore.php, Admin > Backups).
 *
 * A backup set is a folder mel_backup_YYYYMMDD_HHMMSS in BACKUP_DIR (outside the web root):
 *   database.sql.gz.enc  mysqldump of the whole database (consistent snapshot, with triggers),
 *                        gzip-compressed and encrypted while it streams — no plain copy ever
 *                        touches the disk
 *   files.zip.enc        uploads (storage/), branding, config/app_key.php (needed to decrypt
 *                        stored SMTP/AD passwords and two-step secrets) and config.local.php
 *   manifest.json        what is in the set: sizes, SHA-256 of the plain dump and of each
 *                        encrypted file, table row counts at backup time, versions. No secrets.
 *
 * Encryption: AES-256-GCM in 1 MB chunks (format "MELENC1"). Each chunk's nonce is the file's
 * random 8-byte prefix plus the chunk number, and the chunk number and a last-chunk flag are
 * authenticated, so a reordered, altered or truncated file is detected on restore.
 *
 * The key is config/backup_key.php (generated on the first backup, git-ignored, never inside a
 * backup). Keep a copy of it OFF the server (password manager / sealed envelope): without it no
 * backup can be restored. Admin > Backups shows its fingerprint so you can check the copy matches.
 */

const BACKUP_MAGIC = "MELENC1\n";
const BACKUP_CHUNK = 1048576;
const BACKUP_SET_PREFIX = 'mel_backup_';

defined('BACKUP_DIR') || define('BACKUP_DIR', 'C:/xampp/mel_backups');   // override in config.local.php
defined('BACKUP_KEEP') || define('BACKUP_KEEP', 7);                     // backup sets kept in BACKUP_DIR
defined('BACKUP_COPY_DIR') || define('BACKUP_COPY_DIR', '');            // optional second, off-server copy (e.g. \\fileserver\mel_backups)
defined('BACKUP_COPY_KEEP') || define('BACKUP_COPY_KEEP', 30);
defined('BACKUP_MYSQL_BIN') || define('BACKUP_MYSQL_BIN', 'C:/xampp/mysql/bin');

function backup_key_file(): string
{
    return __DIR__ . '/../config/backup_key.php';
}

/** The 32-byte backup key. $create: generate it if it doesn't exist (first backup). */
function backup_key(bool $create = false, ?string &$createdNote = null): string
{
    $env = getenv('MEL_BACKUP_KEY');
    if ($env) {
        $k = base64_decode($env, true);
        if ($k === false || strlen($k) !== 32) {
            throw new RuntimeException('MEL_BACKUP_KEY is not a valid base64 32-byte key.');
        }
        return $k;
    }
    $file = backup_key_file();
    if (!is_file($file)) {
        if (!$create) {
            throw new RuntimeException('No backup key: config/backup_key.php is missing. Restore it from your off-server copy, or pass it as MEL_BACKUP_KEY.');
        }
        $b64 = base64_encode(random_bytes(32));
        file_put_contents($file, "<?php\n// Backup encryption key (includes/backup.php). Keep a copy OFF this server — without it backups can't be restored.\n"
            . "// Never commit it; it is not included in the backups themselves.\nreturn '$b64';\n", LOCK_EX);
        $createdNote = $b64;
    }
    $k = base64_decode((string)(require $file), true);
    if ($k === false || strlen($k) !== 32) {
        throw new RuntimeException('config/backup_key.php does not contain a valid key.');
    }
    return $k;
}

/** Short fingerprint of the key, to check an off-server copy is the right one (not secret). */
function backup_key_fingerprint(?string $key = null): ?string
{
    try {
        $key = $key ?? backup_key();
    } catch (Throwable $e) {
        return null;
    }
    return strtoupper(implode('-', str_split(substr(hash('sha256', 'mel-backup-key' . $key), 0, 16), 4)));
}

/** Streaming encryptor: $w = backup_enc_open($path, $key); $w->write($data)...; $w->close() -> sha256 of the encrypted file. */
final class BackupEncWriter
{
    private $fh;
    private string $buf = '';
    private int $n = 0;
    private string $prefix;
    private $hash;
    public int $plainBytes = 0;

    public function __construct(string $path, private string $key)
    {
        $this->fh = fopen($path, 'xb');
        if (!$this->fh) {
            throw new RuntimeException("Cannot create $path");
        }
        $this->prefix = random_bytes(8);
        $this->hash = hash_init('sha256');
        $this->out(BACKUP_MAGIC . $this->prefix);
    }

    private function out(string $bytes): void
    {
        if (fwrite($this->fh, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Write failed (disk full?)');
        }
        hash_update($this->hash, $bytes);
    }

    private function chunk(string $plain, bool $last): void
    {
        $iv = $this->prefix . pack('N', $this->n);
        $aad = pack('NC', $this->n, $last ? 1 : 0);
        $tag = '';
        $ct = openssl_encrypt($plain, 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, $iv, $tag, $aad, 16);
        if ($ct === false) {
            throw new RuntimeException('Encryption failed');
        }
        $this->out(pack('NC', strlen($ct), $last ? 1 : 0) . $tag . $ct);
        $this->n++;
    }

    public function write(string $data): void
    {
        $this->plainBytes += strlen($data);
        $this->buf .= $data;
        while (strlen($this->buf) > BACKUP_CHUNK) {
            $this->chunk(substr($this->buf, 0, BACKUP_CHUNK), false);
            $this->buf = substr($this->buf, BACKUP_CHUNK);
        }
    }

    public function close(): string
    {
        $this->chunk($this->buf, true);
        $this->buf = '';
        fclose($this->fh);
        return hash_final($this->hash);
    }
}

/**
 * Decrypts a MELENC1 file chunk by chunk (generator of plaintext chunks). Throws on a wrong key,
 * altered data, reordered chunks, or a file cut short.
 */
function backup_dec_chunks(string $path, string $key): Generator
{
    $fh = fopen($path, 'rb');
    if (!$fh) {
        throw new RuntimeException("Cannot open $path");
    }
    try {
        if (fread($fh, strlen(BACKUP_MAGIC)) !== BACKUP_MAGIC) {
            throw new RuntimeException(basename($path) . ' is not a MEL backup file.');
        }
        $prefix = fread($fh, 8);
        $n = 0;
        while (true) {
            $head = fread($fh, 5);
            if ($head === '' || $head === false) {
                throw new RuntimeException(basename($path) . ' is incomplete (cut short before its last chunk).');
            }
            ['len' => $len, 'last' => $last] = unpack('Nlen/Clast', $head);
            $tag = fread($fh, 16);
            $ct = $len > 0 ? stream_get_contents($fh, $len) : '';
            if (strlen($tag) !== 16 || strlen($ct) !== $len) {
                throw new RuntimeException(basename($path) . ' is incomplete.');
            }
            $plain = openssl_decrypt($ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $prefix . pack('N', $n), $tag, pack('NC', $n, $last));
            if ($plain === false) {
                throw new RuntimeException(basename($path) . ": chunk $n failed authentication — wrong backup key, or the file was altered or damaged.");
            }
            yield $plain;
            $n++;
            if ($last) {
                if (fread($fh, 1) !== '') {
                    throw new RuntimeException(basename($path) . ' has data after its last chunk.');
                }
                return;
            }
        }
    } finally {
        fclose($fh);
    }
}

/** Temporary MySQL client option file with the administrator credentials (deleted by the caller). */
function backup_client_cnf(): string
{
    [$user, $pass] = db_admin_credentials();
    $cnf = tempnam(sys_get_temp_dir(), 'melcnf');
    file_put_contents($cnf, "[client]\nuser=\"" . addcslashes($user, '"\\') . "\"\npassword=\"" . addcslashes($pass, '"\\') . "\"\nhost=" . DB_HOST . "\nport=" . (int)DB_PORT . "\n");
    if (PHP_OS_FAMILY === 'Windows') {
        exec('icacls ' . escapeshellarg($cnf) . ' /inheritance:r /grant:r *S-1-5-18:F *S-1-5-32-544:F ' . escapeshellarg(getenv('USERNAME') ?: 'SYSTEM') . ':F 2>NUL');
    }
    return $cnf;
}

/** Backup sets in a folder, newest first: [name => full path]. */
function backup_sets(string $dir): array
{
    $sets = [];
    foreach (glob(rtrim($dir, '/\\') . '/' . BACKUP_SET_PREFIX . '*', GLOB_ONLYDIR) ?: [] as $d) {
        if (preg_match('/^' . BACKUP_SET_PREFIX . '\d{8}_\d{6}$/', basename($d))) {
            $sets[basename($d)] = $d;
        }
    }
    krsort($sets);
    return $sets;
}

/** Deletes all but the newest $keep complete sets (only folders this tool created). Returns the names removed. */
function backup_prune(string $dir, int $keep): array
{
    $removed = [];
    $complete = array_filter(backup_sets($dir), fn($d) => is_file("$d/manifest.json"));
    foreach (array_slice($complete, max(1, $keep), null, true) as $name => $d) {
        foreach (glob("$d/*") ?: [] as $f) {
            unlink($f);
        }
        rmdir($d);
        $removed[] = $name;
    }
    return $removed;
}

/** Human-readable size. */
function backup_size(float $bytes): string
{
    foreach (['B', 'KB', 'MB', 'GB', 'TB'] as $u) {
        if ($bytes < 1024 || $u === 'TB') {
            return ($u === 'B' ? (int)$bytes : number_format($bytes, 1)) . " $u";
        }
        $bytes /= 1024;
    }
    return '';
}
