<?php
/**
 * Recommended plan for the registry-import exception report (indigent/exceptions.php).
 *
 * For every field causing exceptions it recommends ONE of four treatments, from what the field is
 * for and from evidence in the data itself:
 *   fix    — the value can be derived from the same record (indigent_recommend.php rules: district
 *            from the local municipality, title and citizenship from the ID number, …) for most rows
 *   drop   — stop requiring it for this batch: the source system doesn't capture it (blank in nearly
 *            every row), or blank is normal at this stage (installation details before installation,
 *            flat / farm numbers in rural addresses)
 *   accept — import with the gap recorded: not needed to decide eligibility or to install
 *   hold   — send for correction: identity, eligibility or location can't be inferred, and a guessed
 *            value could pay for, or duplicate, the wrong person
 * It then simulates the plan on a sample of rows (in the order drop -> fix -> accept -> hold) to
 * estimate how many rows each step would clear. Nothing changes until a step's button is used.
 */
require_once __DIR__ . '/indigent_recommend.php';

/** What each registry field is for: field => role. Fields not listed are treated as 'profile'. */
function indigent_advice_roles(): array
{
    $roles = [
        'identity' => ['IDNumber', 'FirstName', 'LastName', 'ReferenceNumber'],
        'eligibility' => ['SACitizen', 'ApplicantIncome'],
        'location' => ['Province2', 'District_Municipality', 'Local_Municipality', 'Area', 'Town'],
        'documents' => ['Affidavit', 'AffidavitPath', 'Payslip', 'PayslipPath', 'Profofaddress', 'ProfofaddressPath', 'TvLicense', 'TvLicensePath', 'Declaration'],
        'installation' => ['serial_number', 'antenna_dish_serial', 'installer_name', 'box_type', 'installationTaskID'],
        'address' => ['FlatOrBldOrFarmnumber', 'FlatOrBldOrFarmName', 'StreetnumberOrWardnumber', 'StreetnameOrLocalmunicipality',
            'SuburbOrDistrictmunicipality', 'TownOrCity', 'Province', 'PostalCode', 'PostalCode2'],
        'contact' => ['CellPhoneNumber'],
        'admin' => ['CapturedBy', 'DateSubmitted', 'Id'],
    ];
    $out = [];
    foreach ($roles as $role => $fields) {
        foreach ($fields as $f) {
            $out[$f] = $role;
        }
    }
    return $out;
}

/** Role => [label, why it matters (shown with the recommendation)]. */
function indigent_advice_role_info(): array
{
    return [
        'identity' => ['Identity', 'identifies the beneficiary — a guessed or wrong value could pay for, or duplicate, the wrong person'],
        'eligibility' => ['Eligibility', 'decides whether the household qualifies for the subsidy'],
        'location' => ['Location', 'decides the rollout area and installer, and the area must match the import'],
        'documents' => ['Supporting documents', 'evidence for the application'],
        'installation' => ['Installation', 'filled in only once the box is installed; installations are tracked in the BDM installation and approvals files'],
        'address' => ['Address detail', 'street-level address; the location fields already place the household'],
        'contact' => ['Contact', 'lets the installer reach the household, but isn\'t needed to decide the application'],
        'admin' => ['Administrative', 'record-keeping only'],
        'profile' => ['Profile', 'demographic or profile detail, not needed to decide or install'],
    ];
}

/** Fields whose gaps the plan accepts (imported with the gap recorded). Used server-side by the accept step. */
function indigent_advice_noncritical_fields(): array
{
    $roles = indigent_advice_roles();
    return array_values(array_filter(array_keys(indigent_registry_fields()), fn($f) => in_array($roles[$f] ?? 'profile', ['address', 'contact', 'admin', 'profile', 'installation'], true)));
}

/**
 * Up to $size exception rows spread evenly across the scope (20 slices by id), so the sample
 * represents the whole batch, not just its first rows — and stays fast on millions of rows.
 */
function indigent_advice_sample(PDO $pdo, int $batchId, int $size = 2000): array
{
    $scope = "status = 'exception'" . ($batchId > 0 ? ' AND batch_id = ' . $batchId : '');
    [$lo, $hi] = $pdo->query("SELECT MIN(id), MAX(id) FROM indigent_import_rows WHERE $scope")->fetch(PDO::FETCH_NUM);
    if ($lo === null) {
        return [];
    }
    $slices = 20;
    $per = (int)ceil($size / $slices);
    $rows = [];
    $s = $pdo->prepare("SELECT id, batch_id, data, issues FROM indigent_import_rows WHERE $scope AND id >= ? ORDER BY id LIMIT $per");
    for ($i = 0; $i < $slices; $i++) {
        $s->execute([(int)$lo + (int)floor(((int)$hi - (int)$lo) * $i / $slices)]);
        foreach ($s->fetchAll() as $r) {
            $rows[$r['id']] = $r;
        }
    }
    return array_values($rows);
}

/**
 * The recommended plan for one batch (or all batches when $batchId = 0).
 * Returns ['total', 'sample', 'fields' => [field => [...]], 'steps' => [...], 'outcome' => [...], 'checked' => [...]].
 */
function indigent_exception_plan(PDO $pdo, int $batchId): array
{
    $fields = indigent_registry_fields();
    $roles = indigent_advice_roles();
    $info = indigent_advice_role_info();
    $rules = indigent_rec_rules();

    $scope = "status = 'exception'" . ($batchId > 0 ? ' AND batch_id = ' . $batchId : '');
    $total = (int)$pdo->query("SELECT COUNT(*) FROM indigent_import_rows WHERE $scope")->fetchColumn();
    $batchRows = (int)$pdo->query('SELECT COALESCE(SUM(total_rows), 0) FROM indigent_import_batches' . ($batchId > 0 ? ' WHERE id = ' . $batchId : " WHERE status <> 'cancelled'"))->fetchColumn();
    $checked = $batchId > 0 ? indigent_rec_batch_checked($pdo, $batchId) : [];
    $counts = [];
    foreach ($pdo->query('SELECT field, problem, SUM(pending) n FROM indigent_import_issue_counts' . ($batchId > 0 ? ' WHERE batch_id = ' . $batchId : '') . ' GROUP BY field, problem HAVING n > 0') as $r) {
        $counts[$r['field']][$r['problem']] = (int)$r['n'];
    }
    if (!$total || !$counts) {
        return ['total' => $total, 'sample' => 0, 'fields' => [], 'steps' => [], 'outcome' => [], 'checked' => $checked];
    }

    // Evidence from the sample: which flagged fields the same record can fill, and with which rule.
    $sample = indigent_advice_sample($pdo, $batchId);
    $flagged = $fixed = $byRule = [];
    $sampleRecs = [];
    foreach ($sample as $k => $r) {
        $issues = json_decode($r['issues'] ?? '[]', true) ?: [];
        $recs = indigent_recommendations_for_row(json_decode($r['data'], true) ?: [], $issues);
        $sampleRecs[$k] = [$issues, array_column($recs, 'field')];
        foreach ($issues as $i) {
            $flagged[$i['field']] = ($flagged[$i['field']] ?? 0) + 1;
        }
        foreach ($recs as $rec) {
            $fixed[$rec['field']] = ($fixed[$rec['field']] ?? 0) + 1;
            $byRule[$rec['field']][$rec['rule']] = ($byRule[$rec['field']][$rec['rule']] ?? 0) + 1;
        }
    }

    // One recommendation per field.
    $plan = [];
    foreach ($counts as $f => $c) {
        $role = $roles[$f] ?? 'profile';
        $missing = $c['missing'] ?? 0;
        $invalid = $c['invalid'] ?? 0;
        $blankShare = $batchRows ? $missing / $batchRows : 0;
        $fixShare = ($flagged[$f] ?? 0) ? ($fixed[$f] ?? 0) / $flagged[$f] : 0;
        $required = $batchId === 0 || in_array($f, $checked, true);
        $why = $info[$role][1];
        if ($fixShare >= 0.5) {
            arsort($byRule[$f]);
            $rule = array_key_first($byRule[$f]);
            [$action, $reason] = ['fix', round($fixShare * 100) . '% of these rows can be filled from the same record: ' . lcfirst($rules[$rule][0])
                . ' (' . $rules[$rule][1] . ' confidence).'];
        } elseif ($f === 'IDNumber' || ($invalid > 0 && $missing === 0 && in_array($role, ['identity', 'eligibility', 'location'], true))) {
            [$action, $reason] = ['hold', 'The system can\'t correct an invalid value here: this field ' . $why . '. Check it against the source record or Home Affairs.'];
        } elseif ($role === 'installation' && $missing > 0 && $required) {
            [$action, $reason] = ['drop', 'Blank in ' . round($blankShare * 100) . '% of the batch: normal for applications not yet installed. These details come with the installation, not the application.'];
        } elseif ($role === 'documents' && $missing > 0 && $required && $blankShare >= 0.9) {
            [$action, $reason] = ['drop', 'Blank in ' . round($blankShare * 100) . '% of the batch, so the source system doesn\'t capture it in this file. Stop requiring it here and verify the document at installation.'];
        } elseif ($role === 'address' && $missing > 0 && $required && $blankShare >= 0.25) {
            [$action, $reason] = ['drop', 'Blank in ' . round($blankShare * 100) . '% of the batch — most addresses in the area don\'t have one. The location fields already place the household.'];
        } elseif ($missing > 0 && $required && $blankShare >= 0.9) {
            [$action, $reason] = ['drop', 'Blank in ' . round($blankShare * 100) . '% of the batch: the source system doesn\'t capture it.'];
        } elseif (in_array($role, ['identity', 'eligibility', 'location', 'documents'], true)) {
            [$action, $reason] = ['hold', 'Can\'t be filled from the record, and this field ' . $why . '. Correct it in the cleansing queue (or at source) before importing.'];
        } else {
            [$action, $reason] = ['accept', 'Not needed to decide the application or install: import with the gap recorded on the application (flagged “Data gaps”).'
                . ($role === 'contact' ? ' Flag these households to the installer for contact details.' : '')];
        }
        $plan[$f] = ['field' => $f, 'label' => $fields[$f][0] ?? $f, 'role' => $role, 'role_label' => $info[$role][0], 'missing' => $missing, 'invalid' => $invalid,
            'action' => $action, 'reason' => $reason, 'fix_share' => round($fixShare * 100)];
    }

    // Simulate the plan on the sample, in the order the steps are meant to be run.
    $dropSet = array_flip(array_keys(array_filter($plan, fn($p) => $p['action'] === 'drop')));
    $acceptSet = array_flip(indigent_advice_noncritical_fields());
    $outcome = ['clean_after_drop' => 0, 'clean_after_fix' => 0, 'accepted' => 0, 'held' => 0];
    foreach ($sampleRecs as [$issues, $fixable]) {
        $left = array_filter($issues, fn($i) => !($i['problem'] === 'missing' && isset($dropSet[$i['field']])));
        if (!$left) {
            $outcome['clean_after_drop']++;
            continue;
        }
        $fixableSet = array_flip($fixable);
        $left = array_filter($left, fn($i) => !isset($fixableSet[$i['field']]));
        if (!$left) {
            $outcome['clean_after_fix']++;
        } elseif (!array_filter($left, fn($i) => !isset($acceptSet[$i['field']]))) {
            $outcome['accepted']++;
        } else {
            $outcome['held']++;
        }
    }
    $n = max(1, count($sampleRecs));
    $est = fn(int $k) => (int)round($k / $n * $total);
    // Rows needing correction are usually too rare for a sample: use the exact counts instead —
    // at least the largest single field, at most every flagged row of those fields together.
    $holdCounts = array_map(fn($p) => $p['missing'] + $p['invalid'], array_filter($plan, fn($p) => $p['action'] === 'hold'));
    $holdRange = $holdCounts ? [max($holdCounts), min($total, array_sum($holdCounts))] : [0, 0];

    $by = fn(string $a) => array_values(array_filter($plan, fn($p) => $p['action'] === $a));
    $steps = [
        ['key' => 'drop', 'title' => 'Stop requiring what the source doesn\'t hold', 'fields' => $by('drop'), 'rows' => $est($outcome['clean_after_drop']),
            'what' => 'Re-checks the batch without these fields. Rows whose only problems were these blanks import straight away.', 'needs_batch' => true],
        ['key' => 'fix', 'title' => 'Fill blanks from the same record', 'fields' => $by('fix'), 'rows' => $est($outcome['clean_after_fix']),
            'what' => 'Applies the derivations shown (each change is logged with its old and new value) and imports the rows that are then complete.', 'needs_batch' => false],
        ['key' => 'accept', 'title' => 'Accept rows whose remaining gaps don\'t matter', 'fields' => $by('accept'), 'rows' => $est($outcome['accepted']),
            'what' => 'Imports rows whose only remaining gaps are in contact, address-detail, profile or administrative fields; the gaps are recorded on each application.', 'needs_batch' => false],
        ['key' => 'hold', 'title' => 'Send the rest for correction', 'fields' => $by('hold'), 'rows' => $holdRange[1], 'range' => $holdRange,
            'what' => 'Moves the rows that still have an identity, eligibility, location or document problem to the cleansing queue, where they are corrected (or discarded) before import. Rows with only minor gaps are left alone.', 'needs_batch' => false],
    ];
    return ['total' => $total, 'sample' => count($sampleRecs), 'fields' => $plan, 'steps' => $steps, 'outcome' => $outcome, 'checked' => $checked,
        'drop_fields' => array_keys($dropSet), 'hold_range' => $holdRange];
}
