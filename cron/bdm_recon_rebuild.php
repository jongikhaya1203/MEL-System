<?php
// Rebuilds the BDM reconciliation cache (set-top boxes and dishes) when the registers have
// changed since the last build — so Reconciliation opens instantly with current figures.
// Schedule it nightly, e.g. after the backup, with Windows Task Scheduler:
//   C:\xampp\php\php.exe C:\xampp\htdocs\mel_system\cron\bdm_recon_rebuild.php
// Add --force to rebuild even when nothing changed. Exit code 0 = OK, 1 = failed.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}
set_time_limit(0);
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/bdm_reconciliation.php';

$force = in_array('--force', $argv, true);
$rc = 0;
foreach (array_keys(bdm_recon_types()) as $type) {
    try {
        $meta = bdm_recon_meta($pdo, $type);
        if (!$force && $meta['gen'] && $meta['signature'] === bdm_recon_signature($pdo)) {
            echo date('Y-m-d H:i:s') . " $type: up to date (built {$meta['built_at']})." . PHP_EOL;
            continue;
        }
        $secs = bdm_recon_rebuild($pdo, $type);
        echo date('Y-m-d H:i:s') . " $type: rebuilt in {$secs}s." . PHP_EOL;
    } catch (Throwable $e) {
        fwrite(STDERR, date('Y-m-d H:i:s') . " $type: FAILED: " . $e->getMessage() . PHP_EOL);
        $rc = 1;
    }
}
exit($rc);
