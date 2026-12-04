<?php
/**
 * BDM > Progress Report > Import installations — loads beneficiary
 * installations for Phase 1, 2, 3 or 4 from a CSV or Excel file into
 * bdm_installations. Rows are never rejected as duplicates: duplicates are
 * what the Progress Report's checks are for. See includes/bdm_progress.php.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/bdm_progress.php';
require_role(['admin', 'manager']);

$user = current_user();

if (isset($_GET['template'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="bdm_installations_template.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    $cols = array_filter(bdm_install_columns(), fn($k) => !str_starts_with($k, 'addr_'), ARRAY_FILTER_USE_KEY);
    fputcsv($out, array_column($cols, 0));
    $example = ['reference_number' => 'REF-000123', 'first_name' => 'Thandi', 'surname' => 'Mokoena', 'full_name' => '',
        'id_number' => '8001015009087', 'contact_number' => '0821234567', 'address' => '12 Main Road, Ga-Mphahlele',
        'town' => 'Lebowakgomo', 'province' => 'Limpopo', 'district' => 'Capricorn District Municipality', 'local_municipality' => 'Lepelle-Nkumpi',
        'serial_number' => 'STB123456789', 'dish_serial' => 'DSH987654', 'box_type' => 'DTT', 'installer_name' => 'S. Nkosi',
        'installation_company' => 'Inako IT Services', 'task_id' => 'TASK-5521', 'installed_on' => date('Y-m-d'), 'status' => 'Installed',
        'invoice_number' => 'INV-2026-0001', 'invoice_amount' => '850.00', 'invoice_date' => date('Y-m-d')];
    fputcsv($out, array_map(fn($k) => $example[$k] ?? '', array_keys($cols)));
    exit;
}

$results = null;
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    // Large-file safeguards and the progress bar (includes/import_progress.php).
    $beginError = import_begin($pdo, 'bdm_installations', $_FILES['import_file'] ?? null);
    $phase = (int)($_POST['phase'] ?? 0);
    $mode = ($_POST['mode'] ?? '') === 'replace' ? 'replace' : 'add';
    $area = indigent_import_area(trim((string)($_POST['province'] ?? '')), trim((string)($_POST['district_municipality'] ?? '')), trim((string)($_POST['local_municipality'] ?? '')));
    $file = $_FILES['import_file'] ?? [];
    $readError = null;
    $rows = !$beginError && isset(BDM_PHASES[$phase]) && $area ? bdm_progress_read_rows($file, $readError) : null;
    $estimate = $rows !== null ? import_row_estimate($file) : null;

    if ($beginError) {
        $error = $beginError;
    } elseif (!isset(BDM_PHASES[$phase])) {
        $error = 'Choose the phase these installations belong to.';
    } elseif (!$area) {
        $error = 'The district must be in the chosen province, and the local municipality in the chosen district.';
    } elseif ($mode === 'replace' && empty($_POST['confirm_replace'])) {
        $error = 'Tick the box to confirm that ' . BDM_PHASES[$phase] . ($area['province'] ? ' installations in ' . bdm_area_label($area) : "'s current installations") . ' will be replaced.';
    } elseif ($rows === null) {
        $error = $readError;
    } else {
        $map = null;
        $rowNo = 0;
        $imported = $skipped = $outside = 0;
        $areaCounts = [];
        $details = [];
        $warnings = [];
        $batch = [];
        $logId = null;
        $replaced = 0;
        $cols = null;
        $flush = function () use (&$batch, &$cols, $pdo) {
            if (!$batch) {
                return;
            }
            $one = '(' . implode(',', array_fill(0, count($cols), '?')) . ')';
            $pdo->prepare('INSERT INTO bdm_installations (`' . implode('`,`', $cols) . '`) VALUES ' . implode(',', array_fill(0, count($batch), $one)))
                ->execute(array_merge(...$batch));
            $batch = [];
        };

        $pdo->beginTransaction();
        try {
            // The import run is logged first so every row can carry its id.
            $logId = log_import_run($pdo, 'bdm_installations', $mode, (string)($file['name'] ?? ''), null, null, 0, 0, 0, 0, 0, [], (int)$user['id']);
            $pdo->prepare('UPDATE import_log SET area_province = ?, area_district = ?, area_local = ? WHERE id = ?')
                ->execute([$area['province'], $area['district'], $area['local'], $logId]);
            foreach ($rows as $r) {
                $rowNo++;
                if ($map === null) {
                    $map = bdm_install_map_header($r);
                    if (!array_intersect(['full_name', 'first_name', 'surname', 'id_number', 'serial_number'], array_keys($map))) {
                        throw new RuntimeException('No beneficiary columns were recognised in the first row. It needs at least one of: BeneficiaryName, FirstName, LastName, IDNumber or serial_number. Download the template to see the expected layout.');
                    }
                    if ($mode === 'replace') {
                        $replaced = bdm_install_delete_area($pdo, $phase, $area); // only this phase, inside the chosen area
                    }
                    continue;
                }
                if (count(array_filter($r, fn($v) => trim((string)$v) !== '')) === 0) {
                    continue;
                }
                [$rec, $why, $warn] = bdm_install_row($r, $map);
                if ($rec) {
                    [$rec, $why] = bdm_install_apply_area($rec, $area);
                    if (!$rec) {
                        $outside++;
                    }
                }
                if (!$rec) {
                    $skipped++;
                    if (count($details) < 2000) {
                        $details[] = ['row' => "Row $rowNo", 'outcome' => 'skipped', 'reason' => $why];
                    }
                    continue;
                }
                foreach ($warn as $w) {
                    $warnings[$w] = ($warnings[$w] ?? 0) + 1;
                    if (count($details) < 2000) {
                        $details[] = ['row' => "Row $rowNo", 'outcome' => 'imported with a warning', 'reason' => $w];
                    }
                }
                $rec += ['phase' => $phase, 'source_row' => $rowNo, 'import_log_id' => $logId, 'imported_by' => (int)$user['id']];
                $place = implode(' › ', [$rec['province'] ?? 'No province', $rec['district'] ?? 'No district', $rec['local_municipality'] ?? 'No local municipality']);
                $areaCounts[$place] = ($areaCounts[$place] ?? 0) + 1;
                $cols = $cols ?? array_keys($rec);
                $batch[] = array_values($rec);
                $imported++;
                if (count($batch) >= 500) {
                    $flush();
                    import_tick($rowNo - 1, $estimate, 'Reading and importing rows');
                }
            }
            $flush();
            if ($map === null) {
                throw new RuntimeException('The file is empty.');
            }
            import_progress(import_progress_token(), 'Linking installations to beneficiary applications', $rowNo - 1, $rowNo - 1, true);
            // Link each installation to its beneficiary application (ID number first, then reference).
            $pdo->exec("UPDATE bdm_installations i JOIN indigent_applications a ON a.id_number = i.id_number
                        SET i.application_id = a.id WHERE i.import_log_id = $logId AND i.id_number IS NOT NULL");
            $pdo->exec("UPDATE bdm_installations i JOIN indigent_applications a ON a.reference_code = i.reference_number
                        SET i.application_id = a.id WHERE i.import_log_id = $logId AND i.application_id IS NULL AND i.reference_number IS NOT NULL");
            $pdo->prepare('UPDATE import_log SET total_rows = ?, created_count = ?, invalid_count = ?, details = ? WHERE id = ?')
                ->execute([$imported + $skipped, $imported, $skipped, json_encode(array_slice($details, 0, 2000)), $logId]);
            $pdo->commit();

            $linked = (int)$pdo->query("SELECT COUNT(*) FROM bdm_installations WHERE import_log_id = $logId AND application_id IS NOT NULL")->fetchColumn();
            $dups = [];
            foreach (bdm_dup_checks() as $key => $c) {
                $dups[$key] = (int)$pdo->query('SELECT COUNT(*) FROM bdm_installations i WHERE i.import_log_id = ' . $logId . ' AND ' . bdm_dup_condition($key))->fetchColumn();
            }
            arsort($areaCounts);
            $results = compact('phase', 'mode', 'imported', 'skipped', 'outside', 'replaced', 'warnings', 'details', 'linked', 'dups', 'map', 'area', 'areaCounts');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $e instanceof RuntimeException ? $e->getMessage() : 'The import failed and nothing was saved: ' . $e->getMessage();
        }
    }
}

$phaseCounts = $pdo->query('SELECT phase, COUNT(*) n FROM bdm_installations GROUP BY phase')->fetchAll(PDO::FETCH_KEY_PAIR);
$recent = $pdo->query("SELECT l.*, u.full_name FROM import_log l LEFT JOIN users u ON u.id = l.imported_by
                       WHERE l.module = 'bdm_installations' ORDER BY l.imported_at DESC LIMIT 10")->fetchAll();
$recentPhase = $pdo->query('SELECT import_log_id, MIN(phase) FROM bdm_installations WHERE import_log_id IS NOT NULL GROUP BY import_log_id')->fetchAll(PDO::FETCH_KEY_PAIR);
$selPhase = (int)($_POST['phase'] ?? $_GET['phase'] ?? 0);

$pageTitle = 'Import installations';
include __DIR__ . '/../includes/header.php';
?>
<div class="page-header">
    <div>
        <h1>Import beneficiary installations</h1>
        <p class="subtitle">BDM Progress Report — load installations for Phase 1, 2, 3 or 4 from a CSV or Excel (.xlsx) file</p>
    </div>
    <div class="actions-row" style="margin:0;"><a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/bdm/progress.php">Progress Report</a></div>
</div>

<?php if ($error): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>

<?php if ($results): $dupTotal = array_sum($results['dups']); ?>
<div class="card">
    <h2>Import results — <?= e(BDM_PHASES[$results['phase']]) ?><?= $results['area']['province'] ? ' · ' . e(bdm_area_label($results['area'])) : '' ?></h2>
    <p>
        <strong><?= number_format($results['imported']) ?></strong> installation(s) imported,
        <strong><?= number_format($results['skipped']) ?></strong> row(s) skipped<?= $results['outside'] ? ' (' . number_format($results['outside']) . ' outside the import area)' : '' ?><?= $results['mode'] === 'replace' ? ', <strong>' . number_format($results['replaced']) . '</strong> earlier installation(s) of this phase' . ($results['area']['province'] ? ' in this area' : '') . ' replaced' : '' ?>.
        <strong><?= number_format($results['linked']) ?></strong> matched to a beneficiary application by ID number or reference.
    </p>
    <?php if ($results['warnings']): ?>
        <p class="hint">Imported with warnings: <?= e(implode('; ', array_map(fn($w, $n) => number_format($n) . ' × ' . $w, array_keys($results['warnings']), $results['warnings']))) ?>.</p>
    <?php endif; ?>
    <p>
        <?php if ($dupTotal): ?>
            <span class="badge badge-overdue">&#9888; Possible duplicates</span>
            Rows from this file that share a value with another installation:
            <?php foreach (bdm_dup_checks() as $key => $c): if (!$results['dups'][$key]) continue; ?>
                <a href="<?= APP_BASE_URL ?>/bdm/progress.php?phase=<?= (int)$results['phase'] ?>&amp;dup=<?= $key ?>#dup-detail"><?= e($c['label']) ?>: <?= number_format($results['dups'][$key]) ?></a>&nbsp;
            <?php endforeach; ?>
        <?php else: ?>
            <span class="badge badge-closed">&#10003; No duplicates</span> found for the rows in this file.
        <?php endif; ?>
    </p>
    <p class="hint">Columns recognised: <?= e(implode(', ', array_map(fn($f) => bdm_install_columns()[$f][0], array_keys($results['map'])))) ?>.</p>
    <?php if ($results['areaCounts']): ?>
        <details style="margin-bottom:12px;" <?= count($results['areaCounts']) <= 8 ? 'open' : '' ?>>
            <summary><strong>Imported by area</strong> (<?= count($results['areaCounts']) ?>)</summary>
            <div class="table-wrap" style="max-height:260px; overflow:auto; margin-top:6px;">
            <table>
                <thead><tr><th>Province › District › Local municipality</th><th style="text-align:right;">Installations</th></tr></thead>
                <tbody>
                <?php foreach (array_slice($results['areaCounts'], 0, 300, true) as $place => $n): ?>
                    <tr><td><?= e($place) ?></td><td style="text-align:right;"><?= number_format($n) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </details>
    <?php endif; ?>
    <?php if ($results['details']): ?>
        <div class="table-wrap" style="max-height:320px; overflow:auto;">
        <table>
            <thead><tr><th>Row</th><th>Outcome</th><th>Detail</th></tr></thead>
            <tbody>
            <?php foreach (array_slice($results['details'], 0, 500) as $d): ?>
                <tr><td><?= e($d['row']) ?></td><td><?= e($d['outcome']) ?></td><td><?= e($d['reason']) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php endif; ?>
    <p style="margin-top:12px;"><a class="btn" href="<?= APP_BASE_URL ?>/bdm/progress.php?phase=<?= (int)$results['phase'] ?>">View <?= e(BDM_PHASES[$results['phase']]) ?> progress</a></p>
</div>
<?php endif; ?>

<div class="card">
    <h2>Upload a file</h2>
    <p class="hint" style="margin-top:0;">The first row must hold the column names. <a href="?template=1">Download a template</a> with an example row.
        Column names are matched leniently, and the beneficiary registry layout (SACitizen &hellip; Area) is accepted as it is.</p>
    <ul class="hint" style="line-height:1.7;">
        <li><strong>Each row needs</strong> a beneficiary name (BeneficiaryName, or FirstName and LastName), an IDNumber or a serial_number.</li>
        <li><strong>Also read:</strong> ReferenceNumber, CellPhoneNumber, Address (or the registry address columns), Town, Province, District_Municipality,
            Local_Municipality, antenna_dish_serial, box_type, installer_name, InstallationCompany, installationTaskID, InstallationDate,
            InstallationStatus, InvoiceNumber, InvoiceAmount, InvoiceDate.</li>
        <li>Rows are never rejected as duplicates. The Progress Report flags shared serial numbers, ID numbers, beneficiary names, addresses and invoices instead.</li>
        <li>Files up to <?= number_format(upload_limit_bytes() / 1048576) ?> MB per upload; split larger files.</li>
    </ul>
    <form method="post" enctype="multipart/form-data"<?= import_form_attrs() ?>>
        <?= csrf_field() ?>
        <?= import_form_extras('bdm_installations') ?>
        <div class="form-grid">
            <div class="field">
                <label for="phase">Phase</label>
                <select id="phase" name="phase" required>
                    <option value="">Choose a phase&hellip;</option>
                    <?php foreach (BDM_PHASES as $n => $label): ?>
                        <option value="<?= $n ?>" <?= $selPhase === $n ? 'selected' : '' ?>><?= e($label) ?> (<?= number_format($phaseCounts[$n] ?? 0) ?> installed so far)</option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field full">
                <p class="hint" style="margin:0;"><strong>Area this file covers (optional).</strong> Rows with a blank province, district or
                    local municipality are filled in from the area chosen here; rows whose location lies <strong>outside</strong> it are skipped
                    and listed below the results. With <em>Replace</em>, only this phase's installations inside the area are replaced.
                    Leave the area blank to take each row's own location.</p>
            </div>
            <div class="field">
                <label for="province">Province</label>
                <select id="province" name="province">
                    <option value="">All provinces (from each row)</option>
                    <?php foreach (sa_provinces() as $p): ?>
                        <option value="<?= e($p) ?>" <?= ($_POST['province'] ?? '') === $p ? 'selected' : '' ?>><?= e($p) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="district_municipality">District municipality</label>
                <select id="district_municipality" name="district_municipality"></select>
            </div>
            <div class="field">
                <label for="local_municipality">Local municipality</label>
                <select id="local_municipality" name="local_municipality"></select>
            </div>
            <div class="field">
                <label for="import_file">CSV or Excel (.xlsx) file</label>
                <input type="file" id="import_file" name="import_file" accept=".csv,.txt,.xlsx" required>
            </div>
            <div class="field">
                <label for="mode">This phase's existing installations</label>
                <select id="mode" name="mode">
                    <option value="add" <?= ($_POST['mode'] ?? '') !== 'replace' ? 'selected' : '' ?>>Keep them and add these rows</option>
                    <option value="replace" <?= ($_POST['mode'] ?? '') === 'replace' ? 'selected' : '' ?>>Replace them with this file</option>
                </select>
            </div>
            <div class="field full" id="replaceBox" style="<?= ($_POST['mode'] ?? '') === 'replace' ? '' : 'display:none;' ?>">
                <label style="display:flex; gap:6px; align-items:center;">
                    <input type="checkbox" name="confirm_replace" value="1" style="width:auto;">
                    I understand the phase's current installations (only those inside the chosen area, if one is chosen) will be deleted and replaced by this file.
                </label>
            </div>
        </div>
        <button type="submit" class="btn">Import</button>
    </form>
    <script src="<?= APP_BASE_URL ?>/assets/js/broadband_forms.js"></script>
    <script>
    BroadbandForms.municipalities(<?= json_encode(sa_municipal_structure(), JSON_UNESCAPED_UNICODE) ?>,
        <?= json_encode(['province' => (string)($_POST['province'] ?? ''), 'district' => (string)($_POST['district_municipality'] ?? ''), 'local' => (string)($_POST['local_municipality'] ?? '')], JSON_UNESCAPED_UNICODE) ?>);
    document.getElementById('mode').addEventListener('change', function () {
        document.getElementById('replaceBox').style.display = this.value === 'replace' ? '' : 'none';
    });
    </script>
</div>

<?php if ($recent): ?>
<div class="card">
    <h2>Recent installation imports</h2>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Imported</th><th>File</th><th>Phase</th><th>Area</th><th>Mode</th><th style="text-align:right;">Imported</th><th style="text-align:right;">Skipped</th><th>By</th></tr></thead>
        <tbody>
        <?php foreach ($recent as $l): $p = $recentPhase[$l['id']] ?? null; ?>
            <tr>
                <td><?= e(format_datetime($l['imported_at'])) ?></td>
                <td><?= e($l['file_name']) ?></td>
                <td><?= $p ? e(BDM_PHASES[$p] ?? '') : '<span class="hint">replaced or deleted</span>' ?></td>
                <td><?= $l['area_province'] ? e(bdm_area_label(['province' => $l['area_province'], 'district' => $l['area_district'], 'local' => $l['area_local']])) : '<span class="hint">From each row</span>' ?></td>
                <td><?= $l['mode'] === 'replace' ? 'Replaced phase' : 'Added' ?></td>
                <td style="text-align:right;"><?= number_format($l['created_count']) ?></td>
                <td style="text-align:right;"><?= number_format($l['invalid_count']) ?></td>
                <td><?= e($l['full_name'] ?? '') ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>
<?php endif; ?>

<?php include __DIR__ . '/../includes/footer.php'; ?>
