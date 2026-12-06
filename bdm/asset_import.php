<?php
/**
 * BDM > Stock on Hand — import assets from CSV or Excel (.xlsx). Columns are matched by
 * header name and are the same as the export, so an exported file re-imports cleanly.
 * Products are matched by SKU (or exact name); province / district / municipality are
 * matched to the municipal reference list ("Thulamela Local Municipality" = "Thulamela",
 * "KZN" = KwaZulu-Natal). A row whose asset tag or serial number already exists is
 * rejected, or updates that asset, depending on the chosen mode.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/assets.php';
require_once __DIR__ . '/../includes/indigent_recommend.php'; // municipality / province name matching
require_role(ASSET_MANAGE_ROLES);

$user = current_user();

if (($_GET['template'] ?? '') === '1') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="bdm_asset_import_template.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, asset_export_columns());
    fputcsv($out, ['', 'DTT Set-Top Box', 'BDM-STB-DTT-STD', 'DTT Set-Top Box — Standard (DVB-T2)', 'SN123456789', '', 'New', 'In stock',
        'Limpopo', 'Vhembe District Municipality', 'Thulamela', '', 'Thohoyandou storeroom', '-22.9456000', '30.4849000', 'Jane Mokoena', date('Y-m-d'), '']);
    fclose($out);
    exit;
}

/** Matches a province / district / municipality triple to the reference list; [province, district, local] or null. */
function asset_import_location(string $prov, string $dist, string $local): ?array
{
    $p = indigent_province_canonical($prov);
    if (!$p) {
        return null;
    }
    foreach (sa_districts_for_province($p) as $d) {
        if (indigent_rec_norm_muni($d['district']) !== indigent_rec_norm_muni($dist)) {
            continue;
        }
        foreach ($d['locals'] as $l) {
            if (indigent_rec_norm_muni($l) === indigent_rec_norm_muni($local)) {
                return [$p, $d['district'], $l];
            }
        }
    }
    // District left blank or misspelt: a municipality name is unique within a province.
    foreach (sa_districts_for_province($p) as $d) {
        foreach ($d['locals'] as $l) {
            if (indigent_rec_norm_muni($l) === indigent_rec_norm_muni($local)) {
                return [$p, $d['district'], $l];
            }
        }
    }
    return null;
}

$results = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    // Large-file safeguards and the progress bar (includes/import_progress.php).
    if ($why = import_begin($pdo, 'bdm_assets', $_FILES['import_file'] ?? null)) {
        flash('error', $why);
        redirect('/bdm/asset_import.php');
    }
    $mode = ($_POST['mode'] ?? '') === 'update' ? 'update' : 'reject_duplicates';
    $file = $_FILES['import_file'] ?? [];
    $err = null;
    // An Excel workbook: every sheet is considered, because the list of assets is often not the first
    // sheet (e.g. a PivotTable summary in front of its source data).
    if (strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION)) === 'xlsx' && ($file['error'] ?? 1) === UPLOAD_ERR_OK) {
        try {
            $sheets = parse_xlsx_all_sheets($file['tmp_name']);
        } catch (Throwable $e) {
            flash('error', 'Could not read that file: ' . $e->getMessage());
            redirect('/bdm/asset_import.php');
        }
    } else {
        $rows = read_import_rows($file, $err, true);
        if ($rows === null) {
            flash('error', $err);
            redirect('/bdm/asset_import.php');
        }
        $sheets = ['' => $rows];
    }
    $normHeader = 'asset_import_norm_header';
    $best = asset_import_pick_sheet($sheets);
    if ($best['score'] < 3) {
        // Nothing that looks like a list of assets. A PivotTable is the usual culprit: say so plainly.
        $pivot = $best['pivot'];
        $first = $sheets[$best['sheet']][0] ?? [];
        $found = array_values(array_filter(array_map(fn($h) => trim((string)$h), $first), fn($h) => $h !== ''));
        $sheetNote = count($sheets) > 1 || array_key_first($sheets) !== '' ? ' Sheets checked: ' . implode(', ', array_map(fn($n) => '"' . $n . '"', array_keys($sheets))) . '.' : '';
        flash('error', $pivot
            ? 'This file is a PivotTable summary (Row Labels / Count of …): it holds totals, not one row per asset, so there is nothing to import from it.'
                . $sheetNote . ' Import the list it was made from instead — in Excel, double-click the Grand Total cell of the pivot to open all its source rows as a new sheet, '
                . 'save that (or the original data sheet) and import it. It needs one row per asset with the columns in the template.'
            : 'No sheet in this file has the asset columns (Product SKU or Product, Serial Number, Condition, Province, District, Municipality, Captured By, Date Captured).'
                . $sheetNote . ($found ? ' The first row has: ' . implode(' | ', array_map(fn($h) => '"' . mb_substr($h, 0, 60) . '"', array_slice($found, 0, 25))) . '.' : '')
                . ' Download the template to see the expected layout.');
        redirect('/bdm/asset_import.php');
    }
    $rows = $sheets[$best['sheet']];
    $headerAt = $best['at'];
    $sheetLabel = $best['sheet'] !== '' && count($sheets) > 1 ? ' (sheet "' . $best['sheet'] . '")' : '';
    $rawHeader = $rows[$headerAt] ?? [];
    $header = $normHeader($rawHeader);
    $rows = array_values(array_slice($rows, $headerAt + 1));
    $col = array_flip(array_filter($header, fn($h) => $h !== ''));
    $need = ['condition', 'province', 'municipality', 'capturedby', 'datecaptured'];
    $missing = array_filter($need, fn($c) => !isset($col[$c]));
    if (!isset($col['productsku']) && !isset($col['product'])) {
        $missing[] = 'product sku (or product)';
    }
    if ($missing) {
        $found = array_values(array_filter(array_map(fn($h) => trim((string)$h), $rawHeader), fn($h) => $h !== ''));
        flash('error', 'The file' . $sheetLabel . ' is missing these columns: ' . implode(', ', $missing) . '. '
            . ($found ? 'Columns found in its header row: ' . implode(' | ', array_map(fn($h) => '"' . mb_substr($h, 0, 60) . '"', array_slice($found, 0, 25))) . '. '
                : 'No column names were found in the first rows. ')
            . 'Download the template to see the expected layout (column names must match its first row).');
        redirect('/bdm/asset_import.php');
    }

    $productsBySku = [];
    $productsByName = [];
    foreach (asset_products($pdo, false) as $p) {
        $productsBySku[strtoupper($p['sku'])] = (int)$p['id'];
        $productsByName[strtolower($p['name'])] = (int)$p['id'];
    }
    $sites = [];
    foreach (asset_locations_list($pdo, false) as $s) {
        $sites[$s['province'] . '|' . $s['district'] . '|' . $s['local_municipality'] . '|' . strtolower($s['name'])] = (int)$s['id'];
    }
    $condMap = ['new' => 'new', 'damaged' => 'damaged', 'damage' => 'damaged', 'forrepair' => 'for_repair', 'repair' => 'for_repair', 'for_repair' => 'for_repair'];
    $statusMap = ['instock' => 'in_stock', 'stock' => 'in_stock', '' => 'in_stock', 'issued' => 'issued', 'installed' => 'issued', 'issuedinstalled' => 'issued', 'writtenoff' => 'written_off', 'writeoff' => 'written_off'];

    $created = 0; $updated = 0; $dupes = 0; $invalid = 0; $details = [];
    $createdIds = []; // tagged with this run's import_log id, so the import can be deleted later
    $pdo->beginTransaction();
    $tickTotal = count($rows);
    foreach ($rows as $i => $r) {
        import_tick($i + 1, $tickTotal);
        $rowNo = $i + $headerAt + 2; // spreadsheet row number, counting any rows above the header
        $get = fn($c) => isset($col[$c]) ? trim((string)($r[$col[$c]] ?? '')) : '';
        if (count(array_filter($r, fn($v) => trim((string)$v) !== '')) === 0) {
            continue;
        }
        $fail = function (string $why) use (&$invalid, &$details, $rowNo) { $invalid++; $details[] = ['row' => "Row $rowNo", 'outcome' => 'invalid', 'reason' => $why]; };

        $productId = $productsBySku[strtoupper($get('productsku'))] ?? $productsByName[strtolower($get('product'))] ?? null;
        if (!$productId) {
            $fail('product "' . ($get('productsku') ?: $get('product')) . '" is not in the catalogue.');
            continue;
        }
        $loc = asset_import_location($get('province'), $get('district'), $get('municipality'));
        if (!$loc) {
            $fail('location "' . implode(' / ', array_filter([$get('province'), $get('district'), $get('municipality')])) . '" does not match the municipal reference list.');
            continue;
        }
        $cond = $condMap[strtolower(preg_replace('/[^a-z_]/i', '', $get('condition')))] ?? null;
        $status = $statusMap[strtolower(preg_replace('/[^a-z]/i', '', $get('status')))] ?? null;
        $siteId = $get('site') !== '' ? ($sites[implode('|', $loc) . '|' . strtolower($get('site'))] ?? null) : null;
        if ($get('site') !== '' && !$siteId) {
            $fail('site "' . $get('site') . '" is not set up for ' . $loc[2] . '.');
            continue;
        }
        $input = [
            'product_id' => $productId, 'serial_number' => $get('serialnumber'), 'serial_capture_method' => 'import',
            'asset_condition' => $cond ?? '', 'status' => $status ?? 'in_stock',
            'province' => $loc[0], 'district' => $loc[1], 'local_municipality' => $loc[2], 'location_id' => $siteId,
            'location_detail' => $get('locationdetail'), 'latitude' => $get('latitude'), 'longitude' => $get('longitude'),
            'notes' => $get('notes'), 'captured_by_name' => $get('capturedby'), 'captured_on' => $get('datecaptured'),
        ];
        if ($status === null && $get('status') !== '') {
            $fail('status "' . $get('status') . '" is not recognised (use In stock, Issued or Written off).');
            continue;
        }

        // Existing asset: same asset tag, or same serial number.
        $existing = null;
        if ($get('assettag') !== '') {
            $s = $pdo->prepare('SELECT id, asset_tag FROM assets WHERE asset_tag = ?');
            $s->execute([$get('assettag')]);
            $existing = $s->fetch() ?: null;
        }
        $serial = asset_clean_serial($get('serialnumber'));
        if (!$existing && $serial !== '') {
            $existing = asset_find_by_serial($pdo, $serial);
        }
        if ($existing && $mode === 'reject_duplicates') {
            $dupes++;
            $details[] = ['row' => "Row $rowNo", 'outcome' => 'duplicate_rejected', 'reason' => "already captured as {$existing['asset_tag']}" . ($serial !== '' ? " (serial $serial)" : '') . '.'];
            continue;
        }
        [$clean, $errors] = asset_validate($pdo, $input, $existing ? (int)$existing['id'] : null);
        if ($errors) {
            $fail(implode(' ', $errors));
            continue;
        }
        if ($existing) {
            asset_update($pdo, (int)$existing['id'], $clean, (int)$user['id']);
            $updated++;
            $details[] = ['row' => "Row $rowNo", 'outcome' => 'updated', 'reason' => "updated {$existing['asset_tag']}."];
        } else {
            $createdIds[] = asset_insert($pdo, $clean, (int)$user['id']);
            $created++;
        }
    }
    $pdo->commit();
    $logId = log_import_run($pdo, 'bdm_assets', $mode, (string)($file['name'] ?? ''), null, null, $created + $updated + $dupes + $invalid,
        $created, $updated, $dupes, $invalid, array_slice($details, 0, 2000), (int)$user['id']);
    foreach (array_chunk($createdIds, 1000) as $ids) {
        $pdo->prepare('UPDATE assets SET import_log_id = ? WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')')
            ->execute([$logId, ...$ids]);
    }
    $results = compact('created', 'updated', 'dupes', 'invalid', 'details', 'mode');
}

$pageTitle = 'Import assets';
include __DIR__ . '/../includes/header.php';
?>
<div class="page-header">
    <div>
        <h1>Import assets</h1>
        <p class="subtitle">Bulk-load BDM stock on hand from a CSV or Excel (.xlsx) file</p>
    </div>
    <div class="actions-row" style="margin:0;"><a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/bdm/assets.php">Stock on Hand</a></div>
</div>

<?php if ($results): ?>
<div class="card">
    <h2>Import results</h2>
    <p><strong><?= number_format($results['created']) ?></strong> created (added to stock on hand),
        <strong><?= number_format($results['updated']) ?></strong> updated,
        <strong><?= number_format($results['dupes']) ?></strong> rejected as already captured,
        <strong><?= number_format($results['invalid']) ?></strong> invalid.</p>
    <?php if ($results['details']): ?>
        <div class="table-wrap" style="max-height:360px; overflow:auto;">
        <table>
            <thead><tr><th>Row</th><th>Outcome</th><th>Detail</th></tr></thead>
            <tbody>
            <?php foreach (array_slice($results['details'], 0, 500) as $d): ?>
                <tr><td><?= e($d['row']) ?></td><td><?= e(str_replace('_', ' ', $d['outcome'])) ?></td><td><?= e($d['reason']) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php if (count($results['details']) > 500): ?><p class="hint">Showing the first 500 of <?= number_format(count($results['details'])) ?>.</p><?php endif; ?>
    <?php endif; ?>
    <a class="btn" href="<?= APP_BASE_URL ?>/bdm/assets.php">View stock on hand</a>
</div>
<?php endif; ?>

<div class="card">
    <h2>Upload a file</h2>
    <p class="hint" style="margin-top:0;">The first row must hold the column names &mdash; the same columns as <strong>Export CSV</strong> on the register, so an exported file round-trips.
        <a href="?template=1">Download a template</a> with an example row.</p>
    <ul class="hint" style="line-height:1.7;">
        <li><strong>Required:</strong> Product SKU (or Product name from the catalogue), Condition (New / Damaged / For repair), Province, District, Municipality, Captured By, Date Captured.</li>
        <li><strong>Optional:</strong> Serial Number, Status (In stock / Issued / Written off &mdash; blank means In stock), Site (must already be set up), Location Detail, Latitude, Longitude, Notes, Asset Tag (to update an existing asset).</li>
        <li>Asset tags are generated for new rows. Location names are matched leniently (e.g. "Thulamela Local Municipality" or "KZN").</li>
        <li>Files up to <?= number_format(upload_limit_bytes() / 1048576) ?> MB per upload; split larger files.</li>
    </ul>
    <form method="post" enctype="multipart/form-data"<?= import_form_attrs() ?>>
        <?= csrf_field() ?>
        <?= import_form_extras('bdm_assets') ?>
        <div class="form-grid">
            <div class="field full">
                <label for="import_file">CSV or Excel (.xlsx) file</label>
                <input type="file" id="import_file" name="import_file" accept=".csv,.xlsx,.xls" required>
            </div>
            <div class="field">
                <label for="mode">If a row's asset tag or serial number is already captured</label>
                <select id="mode" name="mode">
                    <option value="reject_duplicates">Reject it (default)</option>
                    <option value="update">Update the existing asset</option>
                </select>
            </div>
        </div>
        <button type="submit" class="btn">Import</button>
    </form>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
