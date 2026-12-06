<?php
/**
 * Admin > Audit Trail (super admin only) — every create, change and delete on
 * the audited tables: who, when, from which page and IP, and old -> new values.
 * Filled by database triggers (includes/audit_trail.php). Super admin only
 * because the log holds the personal data that was changed (ID numbers,
 * addresses) — viewing it is as sensitive as viewing the records.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/audit_trail.php';
require_super_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'install') {
    csrf_verify();
    try {
        $n = audit_install_triggers($pdo);
        access_audit($pdo, 'audit_triggers_installed', null, "$n audit triggers installed or rebuilt");
        flash('success', "$n audit triggers installed. Every change to the audited tables is now recorded.");
    } catch (PDOException $ex) {
        flash('error', 'Could not install the audit triggers: ' . $ex->getMessage() . ' — the database user needs the TRIGGER privilege.');
    }
    redirect('/reports/audit_trail.php');
}

// --- Filters ---------------------------------------------------------------------------
$tables = audit_tables();
$table = isset($tables[$_GET['table'] ?? '']) ? $_GET['table'] : '';
$record = mb_substr(trim((string)($_GET['record'] ?? '')), 0, 100);
$action = in_array($_GET['action'] ?? '', ['insert', 'update', 'delete'], true) ? $_GET['action'] : '';
$userId = (int)($_GET['user'] ?? 0);
$from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from'] ?? '') ? $_GET['from'] : '';
$to = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to'] ?? '') ? $_GET['to'] : '';
$qs = fn(array $extra = []) => '?' . http_build_query(array_filter(array_merge(['table' => $table ?: null, 'record' => $record !== '' ? $record : null,
    'action' => $action ?: null, 'user' => $userId ?: null, 'from' => $from ?: null, 'to' => $to ?: null], $extra), fn($v) => $v !== null && $v !== ''));

$where = [];
$params = [];
if ($table) {
    $where[] = 'a.table_name = ?';
    $params[] = $table;
}
if ($record !== '') {
    $where[] = 'a.record_id = ?';
    $params[] = $record;
}
if ($action) {
    $where[] = 'a.action = ?';
    $params[] = $action;
}
if ($userId) {
    $where[] = 'a.user_id = ?';
    $params[] = $userId;
}
if ($from) {
    $where[] = 'a.created_at >= ?';
    $params[] = "$from 00:00:00";
}
if ($to) {
    $where[] = 'a.created_at <= ?';
    $params[] = "$to 23:59:59";
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
$select = "SELECT a.*, u.full_name, u.username FROM data_audit_log a LEFT JOIN users u ON u.id = a.user_id $whereSql";

// --- CSV export --------------------------------------------------------------------------
if (isset($_GET['export'])) {
    access_audit($pdo, 'audit_trail_exported', null, 'Audit trail CSV export' . ($whereSql ? ' · ' . http_build_query(array_filter($_GET)) : ''));
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="audit_trail_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['When', 'User', 'Table', 'Record', 'Action', 'Field', 'Old value', 'New value', 'Page', 'IP address']);
    $s = $pdo->prepare("$select ORDER BY a.id DESC");
    $s->execute($params);
    while ($r = $s->fetch()) {
        $base = [$r['created_at'], $r['full_name'] ?? ($r['user_id'] ? "User #{$r['user_id']}" : 'System'), audit_table_label($r['table_name']), $r['record_id'], $r['action']];
        foreach (audit_changes($r['changes']) as $field => $v) {
            [$old, $new] = $r['action'] === 'update' ? $v : ($r['action'] === 'delete' ? [$v, null] : [null, $v]);
            if ($r['action'] !== 'update' && $v === null) {
                continue;
            }
            fputcsv($out, array_merge($base, [$field, is_scalar($old) || $old === null ? $old : json_encode($old), is_scalar($new) || $new === null ? $new : json_encode($new), $r['request'], $r['ip_address']]));
        }
    }
    exit;
}

// --- Page data ------------------------------------------------------------------------------
$status = audit_trigger_status($pdo);
$perPage = 50;
$c = $pdo->prepare("SELECT COUNT(*) FROM data_audit_log a $whereSql");
$c->execute($params);
$total = (int)$c->fetchColumn();
$pages = max(1, (int)ceil($total / $perPage));
$page = min($pages, max(1, (int)($_GET['page'] ?? 1)));
$s = $pdo->prepare("$select ORDER BY a.id DESC LIMIT $perPage OFFSET " . (($page - 1) * $perPage));
$s->execute($params);
$rows = $s->fetchAll();
$users = $pdo->query('SELECT id, full_name FROM users ORDER BY full_name')->fetchAll(PDO::FETCH_KEY_PAIR);
$fmt = function ($v): string {
    if ($v === null) {
        return '<span class="hint">empty</span>';
    }
    $v = is_scalar($v) ? (string)$v : json_encode($v);
    return e(mb_strlen($v) > 300 ? mb_substr($v, 0, 300) . '…' : $v);
};
$actionBadge = ['insert' => ['Created', 'badge-closed'], 'update' => ['Changed', 'badge-progress'], 'delete' => ['Deleted', 'badge-overdue']];

$pageTitle = 'Audit Trail';
include __DIR__ . '/../includes/header.php';
?>
<style>
.at-filter { display: flex; flex-wrap: wrap; gap: 10px; align-items: flex-end; margin-bottom: 12px; }
.at-filter .field { margin: 0; min-width: 150px; }
.at-changes { width: 100%; font-size: 13px; }
.at-changes td, .at-changes th { padding: 3px 6px; vertical-align: top; word-break: break-word; }
.at-changes th { width: 26%; font-weight: 600; text-align: left; }
.at-old { color: #9b2c2c; text-decoration: line-through; }
.at-new { color: #22663a; }
</style>

<div class="page-header">
    <div>
        <h1>Audit Trail</h1>
        <p class="subtitle">Super admin only — every create, change and delete: who, when, from where, and the old and new values</p>
    </div>
    <a class="btn btn-secondary" href="<?= e($qs(['export' => 1])) ?>">Export (CSV)</a>
</div>

<?php if (!$status['ok']): ?>
<div class="alert alert-error">
    <strong>Recording is <?= count($status['missing']) === $status['expected'] ? 'switched off' : 'incomplete' ?>.</strong>
    <?= count($status['missing']) ?> of <?= $status['expected'] ?> audit triggers are missing<?= $status['stale'] ? ' and ' . count($status['stale']) . ' are out of date (a table gained columns)' : '' ?>,
    so some changes are not being recorded.
    <form method="post" style="display:inline; margin-left:8px;">
        <?= csrf_field() ?><input type="hidden" name="action" value="install">
        <button type="submit" class="btn btn-sm">Install / update audit triggers</button>
    </form>
</div>
<?php else: ?>
<p class="hint">Recording is on for <?= count($tables) ?> tables (<?= $status['expected'] ?> triggers, all current). Passwords are recorded only as “[redacted]”.
    Bulk imports and purges of indigent applications and assets are recorded in the import log rather than row by row. The log can't be edited or deleted from the application.</p>
<?php endif; ?>

<div class="card">
    <form method="get" class="at-filter">
        <div class="field">
            <label for="table">Record type</label>
            <select id="table" name="table">
                <option value="">All</option>
                <?php foreach (array_keys($tables) as $t): ?><option value="<?= e($t) ?>" <?= $table === $t ? 'selected' : '' ?>><?= e(audit_table_label($t)) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="field"><label for="record">Record ID</label><input type="text" id="record" name="record" value="<?= e($record) ?>" style="max-width:120px;"></div>
        <div class="field">
            <label for="action">Action</label>
            <select id="action" name="action">
                <option value="">All</option>
                <?php foreach ($actionBadge as $k => [$l]): ?><option value="<?= $k ?>" <?= $action === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="user">User</label>
            <select id="user" name="user">
                <option value="">Anyone</option>
                <?php foreach ($users as $id => $name): ?><option value="<?= (int)$id ?>" <?= $userId === (int)$id ? 'selected' : '' ?>><?= e($name) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="field"><label for="from">From</label><input type="date" id="from" name="from" value="<?= e($from) ?>"></div>
        <div class="field"><label for="to">To</label><input type="date" id="to" name="to" value="<?= e($to) ?>"></div>
        <button type="submit" class="btn btn-secondary btn-sm">Filter</button>
        <?php if ($where): ?><a class="btn btn-secondary btn-sm" href="<?= APP_BASE_URL ?>/reports/audit_trail.php">Clear</a><?php endif; ?>
    </form>

    <?php if (!$rows): ?>
        <p class="hint">No recorded changes match these filters.</p>
    <?php else: ?>
    <div class="table-wrap">
    <table>
        <thead><tr><th style="width:150px;">When</th><th>Who</th><th>Record</th><th>Action</th><th style="width:48%;">What changed</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): [$al, $ab] = $actionBadge[$r['action']]; $ch = audit_changes($r['changes']); ?>
            <tr>
                <td><?= e(format_datetime($r['created_at'])) ?></td>
                <td><?= $r['user_id'] ? e($r['full_name'] ?? "User #{$r['user_id']}") : '<span class="hint">System / not signed in</span>' ?>
                    <div class="hint"><?= e((string)$r['request']) ?><?= $r['ip_address'] ? ' · ' . e($r['ip_address']) : '' ?></div></td>
                <td><a href="<?= e($qs(['table' => $r['table_name'], 'record' => $r['record_id'], 'page' => null])) ?>"><?= e(audit_table_label($r['table_name'])) ?> #<?= e((string)$r['record_id']) ?></a></td>
                <td><span class="badge <?= $ab ?>"><?= e($al) ?></span></td>
                <td>
                    <?php if ($r['action'] === 'update'): ?>
                        <table class="at-changes">
                            <?php foreach ($ch as $field => [$old, $new]): ?>
                                <tr><th><?= e($field) ?></th><td><span class="at-old"><?= $fmt($old) ?></span> → <span class="at-new"><?= $fmt($new) ?></span></td></tr>
                            <?php endforeach; ?>
                        </table>
                    <?php else: $filled = array_filter($ch, fn($v) => $v !== null && $v !== ''); ?>
                        <details><summary><?= count($filled) ?> field(s) <?= $r['action'] === 'delete' ? 'at deletion' : 'recorded' ?></summary>
                            <table class="at-changes">
                                <?php foreach ($filled as $field => $v): ?><tr><th><?= e($field) ?></th><td><?= $fmt($v) ?></td></tr><?php endforeach; ?>
                            </table>
                        </details>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php if ($pages > 1): ?>
        <div style="display:flex; gap:8px; align-items:center; margin-top:10px;">
            <?php if ($page > 1): ?><a class="btn btn-secondary btn-sm" href="<?= e($qs(['page' => $page - 1])) ?>">&larr; Previous</a><?php endif; ?>
            <span class="hint">Page <?= $page ?> of <?= $pages ?> (<?= number_format($total) ?> changes)</span>
            <?php if ($page < $pages): ?><a class="btn btn-secondary btn-sm" href="<?= e($qs(['page' => $page + 1])) ?>">Next &rarr;</a><?php endif; ?>
        </div>
    <?php endif; ?>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
