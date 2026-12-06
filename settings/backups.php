<?php
/**
 * Admin > Backups (super admin only): whether backups are running and healthy, the backup sets
 * on disk, the backup key's fingerprint, and how to restore. Backups themselves run from the
 * command line / scheduled task (deploy/backup.php) — they need the administrator database
 * account and can take a long time, so they are never started from the web.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/backup.php';
require_super_admin();

$log = $pdo->query('SELECT * FROM backup_log ORDER BY id DESC LIMIT 30')->fetchAll();
$lastOk = $pdo->query("SELECT * FROM backup_log WHERE status = 'success' ORDER BY id DESC LIMIT 1")->fetch() ?: null;
$ageHours = $lastOk ? (time() - strtotime($lastOk['finished_at'])) / 3600 : null;
$fingerprint = backup_key_fingerprint();
$sets = [];
foreach (is_dir(BACKUP_DIR) ? backup_sets(BACKUP_DIR) : [] as $name => $d) {
    $m = is_file("$d/manifest.json") ? json_decode((string)file_get_contents("$d/manifest.json"), true) : null;
    $sets[$name] = $m;
}
$free = is_dir(BACKUP_DIR) ? @disk_free_space(BACKUP_DIR) : null;
$statusBadge = ['success' => ['Success', 'badge-closed'], 'partial' => ['Copy failed', 'badge-progress'], 'failed' => ['Failed', 'badge-overdue'], 'running' => ['Running', 'badge-open']];

$pageTitle = 'Backups';
include __DIR__ . '/../includes/header.php';
?>
<div class="page-header">
    <div>
        <h1>Backups</h1>
        <p class="subtitle">Super admin only — nightly encrypted backups of the database, uploaded files and encryption key</p>
    </div>
</div>

<?php if (!$lastOk): ?>
    <div class="alert alert-error"><strong>No successful backup on record.</strong> Run <code>php deploy/backup.php</code> on the server, then schedule it with
        <code>deploy/install-backup-task.ps1</code>.</div>
<?php elseif ($ageHours > 26): ?>
    <div class="alert alert-error"><strong>The last successful backup was <?= e(format_datetime($lastOk['finished_at'])) ?></strong> (<?= (int)round($ageHours) ?> hours ago).
        Check the scheduled task “MEL System - Nightly backup” and <code>C:\ProgramData\MEL-Sync\backup.log</code> on the server.</div>
<?php endif; ?>
<?php if ($log && in_array($log[0]['status'], ['failed', 'partial'], true)): ?>
    <div class="alert alert-error"><strong>The latest backup run <?= $log[0]['status'] === 'partial' ? 'was made, but its off-server copy failed' : 'failed' ?></strong>
        (<?= e(format_datetime($log[0]['started_at'])) ?>): <?= e((string)$log[0]['message']) ?></div>
<?php endif; ?>

<div class="stats-grid">
    <div class="stat-tile"><div class="stat-num" style="font-size:20px;"><?= $lastOk ? e(format_datetime($lastOk['finished_at'])) : '—' ?></div>
        <div class="stat-label">Last successful backup<?= $lastOk && $lastOk['verified'] ? ' (verified)' : '' ?></div></div>
    <div class="stat-tile"><div class="stat-num"><?= $lastOk ? e(backup_size((float)$lastOk['db_bytes'] + (float)$lastOk['files_bytes'])) : '—' ?></div>
        <div class="stat-label">Size (encrypted)<?= $lastOk ? ' — ' . e(backup_size((float)$lastOk['plain_bytes'])) . ' of data' : '' ?></div></div>
    <div class="stat-tile"><div class="stat-num"><?= count(array_filter($sets)) ?></div><div class="stat-label">Sets kept on this server (keeps <?= (int)BACKUP_KEEP ?>)</div></div>
    <div class="stat-tile"><div class="stat-num"><?= $free !== null && $free !== false ? e(backup_size((float)$free)) : '—' ?></div><div class="stat-label">Free space on the backup disk</div></div>
</div>

<div class="card">
    <h2>Set-up checklist</h2>
    <table>
        <tr><th style="width:32%;">Backup folder</th><td><code><?= e(BACKUP_DIR) ?></code> <?= is_dir(BACKUP_DIR) ? '' : '<span class="badge badge-progress">not created yet</span>' ?>
            <span class="hint">— outside the web root; set <code>BACKUP_DIR</code> in config.local.php to change it.</span></td></tr>
        <tr><th>Off-server copy</th><td><?= BACKUP_COPY_DIR !== '' ? '<code>' . e(BACKUP_COPY_DIR) . '</code>' . ($lastOk && $lastOk['copied_to'] ? ' <span class="badge badge-closed">last copy OK</span>' : '')
            : '<span class="badge badge-overdue">Not set</span> <span class="hint">A backup on the same server is lost with the server (disk failure, ransomware). Set <code>BACKUP_COPY_DIR</code> to a folder on another server, e.g. <code>\\\\fileserver\\mel_backups</code>.</span>' ?></td></tr>
        <tr><th>Backup key</th><td><?= $fingerprint ? 'Fingerprint <code style="font-size:15px;">' . e($fingerprint) . '</code>' : '<span class="badge badge-progress">Not created yet</span> (created by the first backup)' ?>
            <div class="hint">The key (<code>config/backup_key.php</code>) is printed once by the first backup. Keep a copy <strong>off the server</strong> — in a password manager or a sealed envelope.
                Without it, no backup can be restored. Check your copy against this fingerprint: <code>php deploy/restore.php --list</code> shows each set's key fingerprint.</div></td></tr>
        <tr><th>Schedule</th><td><code>deploy\install-backup-task.ps1</code> (run once as Administrator) — daily at 01:30 as SYSTEM, log in <code>C:\ProgramData\MEL-Sync\backup.log</code>.
            Super admins are emailed if a backup fails (Email &amp; Notifications → “Nightly backup failed”).</td></tr>
        <tr><th>Restore drill</th><td>Test a restore at least once a quarter: <code>php deploy/restore.php --verify=latest</code>, then
            <code>php deploy/restore.php --restore=latest --to-database=<?= e(DB_NAME) ?>_restore</code> (and drop that database afterwards).</td></tr>
    </table>
</div>

<div class="card">
    <h2>Backup sets on this server</h2>
    <?php if (!$sets): ?>
        <p class="hint">None in <?= e(BACKUP_DIR) ?><?= is_dir(BACKUP_DIR) ? '' : ' (or the web server can\'t read that folder)' ?>.</p>
    <?php else: ?>
    <div class="table-wrap"><table>
        <thead><tr><th>Set</th><th>Made</th><th class="num">Database</th><th class="num">Files</th><th class="num">Tables / rows</th><th>Key</th></tr></thead>
        <tbody>
        <?php foreach ($sets as $name => $m): ?>
            <tr>
                <td><code><?= e($name) ?></code></td>
                <?php if ($m): ?>
                    <td><?= e(format_datetime(date('Y-m-d H:i:s', strtotime($m['created_at'])))) ?></td>
                    <td class="num"><?= e(backup_size((float)$m['db']['encrypted_bytes'])) ?><div class="hint"><?= e(backup_size((float)$m['db']['plain_bytes'])) ?> SQL</div></td>
                    <td class="num"><?= e(backup_size((float)$m['files']['encrypted_bytes'])) ?><div class="hint"><?= (int)$m['files']['entries'] ?> files</div></td>
                    <td class="num"><?= count($m['tables']) ?> / <?= number_format(array_sum($m['tables'])) ?></td>
                    <td><code><?= e($m['key_fingerprint']) ?></code><?= $fingerprint && $m['key_fingerprint'] !== $fingerprint ? ' <span class="badge badge-overdue">different key</span>' : '' ?></td>
                <?php else: ?>
                    <td colspan="5"><span class="badge badge-overdue">Incomplete</span> <span class="hint">No manifest — a run was interrupted. Safe to delete.</span></td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</div>

<div class="card">
    <h2>Recent backup runs</h2>
    <?php if (!$log): ?>
        <p class="hint">No backup has run yet.</p>
    <?php else: ?>
    <div class="table-wrap"><table>
        <thead><tr><th>Started</th><th>Status</th><th class="num">Took</th><th class="num">Size</th><th>Set</th><th>Details</th></tr></thead>
        <tbody>
        <?php foreach ($log as $r): [$sl, $sb] = $statusBadge[$r['status']] ?? [$r['status'], 'badge-progress']; ?>
            <tr>
                <td><?= e(format_datetime($r['started_at'])) ?><div class="hint"><?= e((string)$r['host']) ?></div></td>
                <td><span class="badge <?= $sb ?>"><?= e($sl) ?></span><?= $r['verified'] ? '<div class="hint">verified</div>' : '' ?></td>
                <td class="num"><?= $r['finished_at'] ? (int)round((strtotime($r['finished_at']) - strtotime($r['started_at'])) / 60) . ' min' : '—' ?></td>
                <td class="num"><?= $r['db_bytes'] ? e(backup_size((float)$r['db_bytes'] + (float)$r['files_bytes'])) : '—' ?></td>
                <td><?= $r['set_name'] ? '<code>' . e($r['set_name']) . '</code>' : '—' ?></td>
                <td style="word-break:break-word;"><?= $r['message'] ? e($r['message']) : ($r['status'] === 'success' ? number_format((int)$r['rows_count']) . ' rows in ' . (int)$r['tables_count'] . ' tables' . ($r['copied_to'] ? ' · copied to ' . e($r['copied_to']) : '') : '') ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
