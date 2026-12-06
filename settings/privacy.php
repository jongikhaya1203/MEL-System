<?php
/**
 * Admin > Privacy (POPIA) — super admin only. Retention period for beneficiary
 * personal information, consent coverage, anonymising applications past the
 * retention period, and a summary of personal-information access.
 * See includes/privacy.php.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/privacy.php';
require_super_admin();

$uid = (int)current_user()['id'];
$months = pii_retention_months($pdo);
$dueSql = 'anonymised_at IS NULL AND captured_at < NOW() - INTERVAL ' . $months . ' MONTH';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'retention') {
        $m = (int)($_POST['months'] ?? 0);
        if ($m < 12 || $m > 240) {
            flash('error', 'The retention period must be between 12 and 240 months.');
            redirect('/settings/privacy.php');
        }
        $pdo->prepare('UPDATE site_settings SET pii_retention_months = ?, updated_by = ? WHERE id = 1')->execute([$m, $uid]);
        access_audit($pdo, 'pii_retention_changed', null, "Beneficiary retention period: $months -> $m months");
        flash('success', "Retention period set to $m months.");
        redirect('/settings/privacy.php');
    }
    if ($action === 'anonymise_due') {
        $ids = $pdo->query("SELECT id FROM indigent_applications WHERE $dueSql")->fetchAll(PDO::FETCH_COLUMN);
        $typed = (int)preg_replace('/\D/', '', (string)($_POST['confirm_count'] ?? ''));
        if (!$ids) {
            flash('error', 'No applications are past the retention period.');
        } elseif ($typed !== count($ids)) {
            flash('error', 'The number typed doesn\'t match the ' . number_format(count($ids)) . ' applications past the retention period. Nothing was erased.');
        } else {
            set_time_limit(0);
            $n = 0;
            foreach (array_chunk($ids, 1000) as $chunk) {
                $n += indigent_anonymise($pdo, $chunk, "Retention period ($months months) ended", $uid);
            }
            flash('success', number_format($n) . ' application(s) anonymised.');
        }
        redirect('/settings/privacy.php');
    }
    redirect('/settings/privacy.php');
}

$stats = $pdo->query("SELECT COUNT(*) total,
                             SUM(anonymised_at IS NOT NULL) anonymised,
                             SUM(anonymised_at IS NULL AND popia_consent_at IS NOT NULL) consented,
                             SUM(anonymised_at IS NULL AND popia_consent_at IS NULL AND (import_batch_id IS NOT NULL OR import_log_id IS NOT NULL)) imported_no_consent,
                             SUM(anonymised_at IS NULL AND popia_consent_at IS NULL AND import_batch_id IS NULL AND import_log_id IS NULL) captured_no_consent,
                             SUM($dueSql) due,
                             MIN(CASE WHEN anonymised_at IS NULL THEN captured_at END) oldest
                      FROM indigent_applications")->fetch();
$access = $pdo->query("SELECT action, COUNT(*) n, COALESCE(SUM(record_count), 0) recs FROM pii_access_log WHERE created_at >= NOW() - INTERVAL 30 DAY GROUP BY action")->fetchAll(PDO::FETCH_UNIQUE);
$erasures = $pdo->query("SELECT l.*, u.full_name FROM pii_access_log l LEFT JOIN users u ON u.id = l.user_id WHERE l.action = 'erase' ORDER BY l.id DESC LIMIT 10")->fetchAll();
$bdmPii = (int)$pdo->query("SELECT COUNT(*) FROM bdm_installations WHERE id_number IS NOT NULL")->fetchColumn();
$actionLabels = ['view' => 'Full records viewed', 'print' => 'Printed', 'file' => 'Photos / signatures opened', 'reveal' => 'Lists unmasked', 'export' => 'Exports', 'erase' => 'Erasures'];

$pageTitle = 'Privacy (POPIA)';
include __DIR__ . '/../includes/header.php';
?>
<div class="page-header">
    <div>
        <h1>Privacy (POPIA)</h1>
        <p class="subtitle">Super admin only — retention, consent and erasure of beneficiary personal information</p>
    </div>
    <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/reports/audit_trail.php?log=pii">Personal-information access log</a>
</div>

<div class="stats-grid">
    <div class="stat-tile"><div class="stat-num"><?= number_format((int)$stats['total'] - (int)$stats['anonymised']) ?></div><div class="stat-label">Applications holding personal information</div></div>
    <div class="stat-tile"><div class="stat-num"><?= number_format((int)$stats['consented']) ?></div><div class="stat-label">With consent recorded on capture</div></div>
    <div class="stat-tile"><div class="stat-num"><?= number_format((int)$stats['imported_no_consent']) ?></div><div class="stat-label">Imported — consent held by the source system</div></div>
    <div class="stat-tile"><div class="stat-num"><?= number_format((int)$stats['captured_no_consent']) ?></div><div class="stat-label">Captured here before consent was recorded</div></div>
    <div class="stat-tile"><div class="stat-num"><?= number_format((int)$stats['anonymised']) ?></div><div class="stat-label">Anonymised</div></div>
</div>

<div class="card">
    <h2>Retention period</h2>
    <p class="hint" style="margin-top:0;">Beneficiary applications are kept with personal information for this long after capture, then anonymised: the name, ID number, contact details,
        address, GPS, photo and signature are erased (including their earlier values in the audit trail); household, area and programme figures stay for reporting.
        Set it in line with USAASA's records-retention schedule (National Archives) and the programme's audit requirements.</p>
    <form method="post" style="display:flex; gap:10px; align-items:flex-end; flex-wrap:wrap;">
        <?= csrf_field() ?><input type="hidden" name="action" value="retention">
        <div class="field" style="margin:0;"><label for="months">Months after capture</label><input type="number" id="months" name="months" min="12" max="240" value="<?= $months ?>" style="max-width:140px;"></div>
        <button type="submit" class="btn btn-secondary">Save</button>
        <span class="hint">Currently <?= $months ?> months (<?= round($months / 12, 1) ?> years).</span>
    </form>
</div>

<div class="card">
    <h2>Past the retention period</h2>
    <?php if (!(int)$stats['due']): ?>
        <p class="hint" style="margin:0;">No applications are past the retention period.
            <?= $stats['oldest'] ? 'The oldest was captured ' . e(format_date($stats['oldest'])) . ' and is due on ' . e(format_date(date('Y-m-d', strtotime($stats['oldest'] . " +$months months")))) . '.' : '' ?></p>
    <?php else: ?>
        <p><strong><?= number_format((int)$stats['due']) ?></strong> application(s) were captured more than <?= $months ?> months ago and still hold personal information.</p>
        <form method="post" onsubmit="return confirm('Anonymise these applications permanently? This cannot be undone.');" style="display:flex; gap:10px; align-items:flex-end; flex-wrap:wrap;">
            <?= csrf_field() ?><input type="hidden" name="action" value="anonymise_due">
            <div class="field" style="margin:0;"><label for="confirm_count">Type <?= number_format((int)$stats['due']) ?> to confirm</label>
                <input type="text" id="confirm_count" name="confirm_count" inputmode="numeric" autocomplete="off" required style="max-width:160px;"></div>
            <button type="submit" class="btn btn-danger">Anonymise <?= number_format((int)$stats['due']) ?> application(s)</button>
        </form>
    <?php endif; ?>
    <p class="hint" style="margin-bottom:0;">To erase one person's information on request, open their application and use <em>Erase personal information</em>.</p>
</div>

<div class="card">
    <h2>Personal-information access — last 30 days</h2>
    <div class="table-wrap"><table>
        <thead><tr><th>What</th><th class="num">Times</th><th class="num">Records</th></tr></thead>
        <tbody>
        <?php foreach ($actionLabels as $k => $label): ?>
            <tr><td><a href="<?= APP_BASE_URL ?>/reports/audit_trail.php?log=pii&amp;pii_action=<?= $k ?>"><?= e($label) ?></a></td>
                <td class="num"><?= number_format((int)($access[$k]['n'] ?? 0)) ?></td><td class="num"><?= number_format((int)($access[$k]['recs'] ?? 0)) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php if ($erasures): ?>
        <h3>Recent erasures</h3>
        <ul class="hint">
            <?php foreach ($erasures as $er): ?>
                <li><?= e(format_datetime($er['created_at'])) ?> — <?= e($er['full_name'] ?? 'Unknown') ?>: <?= number_format((int)$er['record_count']) ?> application(s)<?= $er['record_id'] ? ' (#' . (int)$er['record_id'] . ')' : '' ?> — <?= e((string)$er['detail']) ?></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</div>

<div class="card">
    <h2>Not yet covered</h2>
    <p class="hint" style="margin:0;">Retention and erasure apply to beneficiary applications. The BDM installation, approvals and issued-stock registers also hold
        ID numbers (<?= number_format($bdmPii) ?> installations) — they are masked in lists and every export is logged, but they are kept until the
        programme's audit is closed and the imported data is deleted under <a href="<?= APP_BASE_URL ?>/bdm/imported_data.php">Delete imported data</a>.</p>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
