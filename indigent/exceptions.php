<?php
/**
 * Indigent Applications > Exception report — registry-import rows with missing or
 * invalid data. Each row (or all rows in view) can be accepted as it is (imported,
 * with its gaps recorded on the application) or moved to the cleansing queue.
 * Downloadable as CSV with every original column plus an Issues column.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/indigent_registry.php';
require_role(['admin', 'manager']);

$fields = indigent_registry_fields();
$batchId = (int)($_GET['batch'] ?? $_POST['batch'] ?? 0);
$field = (string)($_GET['field'] ?? '');
if (!isset($fields[$field])) {
    $field = '';
}

$where = "r.status = 'exception'";
$params = [];
if ($batchId > 0) {
    $where .= ' AND r.batch_id = ?';
    $params[] = $batchId;
}
if ($field !== '') {
    $where .= ' AND r.issues LIKE ?';
    $params[] = '%"field":"' . $field . '"%';
}
$filterQs = http_build_query(array_filter(['batch' => $batchId ?: null, 'field' => $field ?: null]));

// --- Actions: accept as is / move to cleansing ------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    set_time_limit(0);
    $action = $_POST['action'] ?? '';
    if (!in_array($action, ['accept', 'cleanse'], true)) {
        redirect("/indigent/exceptions.php?$filterQs");
    }
    if (($_POST['scope'] ?? '') === 'all') {
        $stmt = $pdo->prepare("SELECT r.* FROM indigent_import_rows r WHERE $where ORDER BY r.id");
        $stmt->execute($params);
    } else {
        $ids = array_values(array_filter(array_map('intval', (array)($_POST['ids'] ?? []))));
        if (!$ids) {
            flash('error', 'Tick at least one row first.');
            redirect("/indigent/exceptions.php?$filterQs");
        }
        $stmt = $pdo->prepare("SELECT r.* FROM indigent_import_rows r WHERE r.status = 'exception' AND r.id IN (" . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY r.id');
        $stmt->execute($ids);
    }
    $targets = $stmt->fetchAll();
    $userId = (int)current_user()['id'];

    if ($action === 'cleanse') {
        $move = $pdo->prepare("UPDATE indigent_import_rows SET status = 'cleansing', resolution = 'moved_to_cleansing', resolved_by = ?, resolved_at = NOW() WHERE id = ? AND status = 'exception'");
        foreach ($targets as $t) {
            $move->execute([$userId, $t['id']]);
        }
        flash('success', count($targets) . ' row(s) moved to the cleansing queue.');
    } else {
        $ok = 0; $rej = 0; $notes = [];
        $pdo->beginTransaction();
        foreach ($targets as $t) {
            $r = indigent_registry_resolve_row($pdo, $t, 'accepted_as_is', $userId);
            if ($r['status'] === 'imported') {
                $ok++;
            } else {
                $rej++;
                if (count($notes) < 5) {
                    $notes[] = "Row {$t['source_row_no']}: {$r['note']}";
                }
            }
        }
        $pdo->commit();
        flash($rej ? 'warning' : 'success', "$ok row(s) accepted as they are and imported (gaps recorded on each application)."
            . ($rej ? " $rej could not be imported: " . implode(' ', $notes) . ($rej > 5 ? ' …' : '') : ''));
    }
    redirect("/indigent/exceptions.php?$filterQs");
}

// --- CSV download -------------------------------------------------------------
if (($_GET['download'] ?? '') === 'csv') {
    $stmt = $pdo->prepare("SELECT r.*, b.file_name FROM indigent_import_rows r JOIN indigent_import_batches b ON b.id = r.batch_id WHERE $where ORDER BY r.batch_id, r.source_row_no");
    $stmt->execute($params);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="indigent_exception_report_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, array_merge(['Batch', 'File', 'Row', 'Issues'], array_keys($fields)));
    while ($r = $stmt->fetch()) {
        $d = json_decode($r['data'], true) ?: [];
        $line = [$r['batch_id'], $r['file_name'], $r['source_row_no'], indigent_registry_issue_summary(json_decode($r['issues'] ?? '[]', true) ?: [])];
        foreach (array_keys($fields) as $f) {
            $line[] = $d[$f] ?? '';
        }
        fputcsv($out, $line);
    }
    fclose($out);
    exit;
}

// --- Page data ------------------------------------------------------------------
$batches = $pdo->query(
    "SELECT b.id, b.file_name, b.imported_at, b.total_rows, u.full_name,
            SUM(r.status = 'exception') AS exc, SUM(r.status = 'cleansing') AS cln,
            SUM(r.status = 'imported') AS imp, SUM(r.status = 'rejected') AS rej, SUM(r.status = 'discarded') AS dis
     FROM indigent_import_batches b
     JOIN users u ON u.id = b.imported_by
     LEFT JOIN indigent_import_rows r ON r.batch_id = b.id
     GROUP BY b.id ORDER BY b.id DESC LIMIT 15"
)->fetchAll();

// Field-level summary: how many exception rows miss / have invalid data in each column.
$summaryWhere = "status = 'exception'" . ($batchId > 0 ? ' AND batch_id = ' . $batchId : '');
$fieldCounts = [];
foreach ($pdo->query("SELECT issues FROM indigent_import_rows WHERE $summaryWhere") as $r) {
    foreach (json_decode($r['issues'] ?? '[]', true) ?: [] as $i) {
        $fieldCounts[$i['field']][$i['problem']] = ($fieldCounts[$i['field']][$i['problem']] ?? 0) + 1;
    }
}
uksort($fieldCounts, fn($a, $b) => array_sum($fieldCounts[$b]) <=> array_sum($fieldCounts[$a]));

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM indigent_import_rows r WHERE $where");
$countStmt->execute($params);
$total = (int)$countStmt->fetchColumn();
$perPage = 100;
$page = max(1, (int)($_GET['page'] ?? 1));
$pages = max(1, (int)ceil($total / $perPage));
$page = min($page, $pages);
$listStmt = $pdo->prepare("SELECT r.*, b.file_name FROM indigent_import_rows r JOIN indigent_import_batches b ON b.id = r.batch_id WHERE $where ORDER BY r.batch_id DESC, r.source_row_no LIMIT $perPage OFFSET " . (($page - 1) * $perPage));
$listStmt->execute($params);
$rows = $listStmt->fetchAll();
$pending = indigent_registry_pending_counts($pdo);

$pageTitle = 'Import exception report';
include __DIR__ . '/../includes/header.php';
?>
<div class="page-header">
    <div>
        <h1>Import exception report</h1>
        <p class="subtitle">Imported rows with missing or invalid data &mdash; accept them as they are, or move them for cleansing</p>
    </div>
    <div class="actions-row" style="margin:0;">
        <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/indigent/import_registry.php">Import another file</a>
        <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/indigent/cleansing.php">Cleansing queue (<?= $pending['cleansing'] ?>)</a>
        <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/indigent/list.php">Applications</a>
    </div>
</div>

<?php if ($batches): ?>
<div class="card">
    <h2>Import batches</h2>
    <div class="table-wrap">
    <table>
        <thead><tr><th>#</th><th>File</th><th>Imported</th><th>By</th><th>Rows</th><th>Imported</th><th>Rejected</th><th>Awaiting decision</th><th>In cleansing</th><th>Discarded</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($batches as $b): ?>
            <tr<?= $b['id'] == $batchId ? ' style="background:#fff8e8;"' : '' ?>>
                <td><?= (int)$b['id'] ?></td>
                <td><?= e($b['file_name']) ?></td>
                <td><?= format_datetime($b['imported_at']) ?></td>
                <td><?= e($b['full_name']) ?></td>
                <td><?= number_format((int)$b['total_rows']) ?></td>
                <td><?= number_format((int)$b['imp']) ?></td>
                <td><?= number_format((int)$b['rej']) ?></td>
                <td><?= (int)$b['exc'] ? '<span class="badge badge-overdue">' . number_format((int)$b['exc']) . '</span>' : '0' ?></td>
                <td><?= (int)$b['cln'] ? '<span class="badge badge-progress">' . number_format((int)$b['cln']) . '</span>' : '0' ?></td>
                <td><?= number_format((int)$b['dis']) ?></td>
                <td><a href="?batch=<?= (int)$b['id'] ?>">Show</a></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php if ($batchId): ?><p class="hint"><a href="<?= APP_BASE_URL ?>/indigent/exceptions.php">Show exceptions from all batches</a></p><?php endif; ?>
</div>
<?php endif; ?>

<?php if ($fieldCounts): ?>
<div class="card">
    <h2>Fields with missing data<?= $batchId ? ' — batch #' . $batchId : '' ?></h2>
    <p class="hint" style="margin-top:0;">Rows awaiting a decision, by the column causing the exception. Click a field to show only those rows.</p>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Field</th><th>Missing</th><th>Invalid</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($fieldCounts as $f => $c): ?>
            <tr<?= $f === $field ? ' style="background:#fff8e8;"' : '' ?>>
                <td><strong><?= e($f) ?></strong> <span class="hint"><?= e($fields[$f][0] ?? '') ?></span></td>
                <td><?= number_format($c['missing'] ?? 0) ?></td>
                <td><?= number_format($c['invalid'] ?? 0) ?></td>
                <td><a href="?<?= http_build_query(array_filter(['batch' => $batchId ?: null, 'field' => $f])) ?>">Show rows</a></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>
<?php endif; ?>

<div class="card">
    <h2>Rows awaiting a decision (<?= number_format($total) ?>)<?= $field ? ' — ' . e($field) . ' <a class="hint" href="?' . http_build_query(array_filter(['batch' => $batchId ?: null])) . '">clear field filter</a>' : '' ?></h2>
    <?php if (!$total): ?>
        <p>No exceptions waiting. <?= $pending['cleansing'] ? '<a href="' . APP_BASE_URL . '/indigent/cleansing.php">' . $pending['cleansing'] . ' row(s) are in the cleansing queue.</a>' : '' ?></p>
    <?php else: ?>
    <form method="post" id="excForm">
        <?= csrf_field() ?>
        <input type="hidden" name="batch" value="<?= $batchId ?>">
        <input type="hidden" name="scope" id="scope" value="selected">
        <input type="hidden" name="action" id="action" value="">
        <div class="actions-row">
            <button type="button" class="btn" data-act="accept" data-scope="selected">Accept selected as they are</button>
            <button type="button" class="btn btn-secondary" data-act="cleanse" data-scope="selected">Move selected to cleansing</button>
            <span class="hint" style="align-self:center;">or for all <?= number_format($total) ?> in this view:</span>
            <button type="button" class="btn btn-secondary" data-act="accept" data-scope="all">Accept all</button>
            <button type="button" class="btn btn-secondary" data-act="cleanse" data-scope="all">Move all to cleansing</button>
            <a class="btn btn-secondary" href="?<?= $filterQs ? $filterQs . '&' : '' ?>download=csv">Download report (CSV)</a>
        </div>
        <div class="table-wrap">
        <table>
            <thead><tr><th><input type="checkbox" id="selAll" title="Select all on this page"></th><th>Batch / row</th><th>Reference</th><th>Name</th><th>ID number</th><th>Location</th><th>Issues</th></tr></thead>
            <tbody>
            <?php foreach ($rows as $r):
                $d = json_decode($r['data'], true) ?: [];
                $issues = json_decode($r['issues'] ?? '[]', true) ?: []; ?>
                <tr>
                    <td><input type="checkbox" name="ids[]" value="<?= (int)$r['id'] ?>" class="rowcb"></td>
                    <td>#<?= (int)$r['batch_id'] ?> / <?= (int)$r['source_row_no'] ?></td>
                    <td><?= e($d['ReferenceNumber'] ?? '') ?: '<span class="hint">—</span>' ?></td>
                    <td><?= e(trim(($d['FirstName'] ?? '') . ' ' . ($d['LastName'] ?? ''))) ?: '<span class="hint">—</span>' ?></td>
                    <td><?= e($d['IDNumber'] ?? '') ?: '<span class="hint">—</span>' ?></td>
                    <td><?= e(implode(', ', array_filter([$d['Area'] ?? '', $d['Local_Municipality'] ?? '', $d['Province2'] ?: ($d['Province'] ?? '')]))) ?></td>
                    <td>
                        <?php foreach ($issues as $i): ?>
                            <span class="badge <?= $i['problem'] === 'missing' ? 'badge-progress' : 'badge-overdue' ?>" title="<?= e($i['detail']) ?>" style="margin:1px 0;"><?= e($i['problem'] === 'missing' ? $i['field'] : $i['field'] . ' ✗') ?></span>
                        <?php endforeach; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </form>
    <p class="hint"><span class="badge badge-progress">Field</span> = blank &nbsp; <span class="badge badge-overdue">Field ✗</span> = invalid value (hover for detail).
        <strong>Accept as is</strong> imports the row now and records its gaps on the application (flagged “Data gaps” in the list). <strong>Move to cleansing</strong> holds it in the <a href="<?= APP_BASE_URL ?>/indigent/cleansing.php">cleansing queue</a> to be corrected first.</p>
    <?php if ($pages > 1): ?>
        <div class="actions-row">
            <?php for ($p = 1; $p <= $pages; $p++): ?>
                <?php if ($p === $page): ?><strong style="padding:5px 8px;"><?= $p ?></strong>
                <?php elseif ($p <= 3 || $p > $pages - 3 || abs($p - $page) <= 2): ?><a class="btn btn-sm btn-secondary" href="?<?= $filterQs ? $filterQs . '&' : '' ?>page=<?= $p ?>"><?= $p ?></a>
                <?php elseif (abs($p - $page) === 3): ?><span>…</span><?php endif; ?>
            <?php endfor; ?>
        </div>
    <?php endif; ?>
    <?php endif; ?>
</div>

<script>
(function () {
    var form = document.getElementById('excForm');
    if (!form) { return; }
    var selAll = document.getElementById('selAll');
    selAll.addEventListener('change', function () {
        form.querySelectorAll('.rowcb').forEach(function (cb) { cb.checked = selAll.checked; });
    });
    var total = <?= $total ?>;
    form.querySelectorAll('[data-act]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var act = btn.getAttribute('data-act'), scope = btn.getAttribute('data-scope');
            var n = scope === 'all' ? total : form.querySelectorAll('.rowcb:checked').length;
            if (!n) { alert('Tick at least one row first.'); return; }
            var msg = act === 'accept'
                ? 'Import ' + n + ' row(s) as they are, with their missing/invalid data recorded on each application?'
                : 'Move ' + n + ' row(s) to the cleansing queue?';
            if (!confirm(msg)) { return; }
            document.getElementById('action').value = act;
            document.getElementById('scope').value = scope;
            form.submit();
        });
    });
})();
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
