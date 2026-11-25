<?php
/**
 * Indigent Applications — registry-format import engine.
 *
 * Reads the 57-column external registry layout (SACitizen, IDNumber, FirstName
 * ... Province2, Area), matched by header name in any order and any case, so a
 * file with extra or re-ordered columns still imports. Each row is checked for
 * missing data (in the columns the importer chose to check) and for invalid
 * values (ID checksum, province, numbers, dates, email). Clean rows import
 * straight away; rows with issues wait on the exception report, where they are
 * either accepted as they are or moved to the cleansing queue for correction.
 *
 * Used by indigent/import_registry.php, exceptions.php, cleansing.php, cleanse.php.
 */

/**
 * Source column => [label, target column in indigent_applications (null = composed/used
 * elsewhere), type, max length]. Order is the file layout and the order fields are shown in.
 */
function indigent_registry_fields(): array
{
    return [
        'SACitizen'                     => ['SA citizen', 'sa_citizen', 'text', 20],
        'IDNumber'                      => ['ID number', 'id_number', 'id', 13],
        'FirstName'                     => ['First name', 'first_name', 'text', 100],
        'LastName'                      => ['Last name', 'surname', 'text', 100],
        'Initials'                      => ['Initials', 'initials', 'text', 20],
        'Title'                         => ['Title', 'title', 'text', 20],
        'CellPhoneNumber'               => ['Cell phone', 'cell_phone', 'phone', 30],
        'AlternativeNumber'             => ['Alternative number', 'alt_phone', 'phone', 30],
        'EmailAddress'                  => ['Email address', 'email', 'email', 150],
        'Race'                          => ['Race', 'race', 'text', 50],
        'Disability'                    => ['Disability', 'disability', 'text', 100],
        'Employmentstatus'              => ['Employment status', 'employment_status', 'text', 50],
        'EmploymentName'                => ['Employer name', 'employer_name', 'text', 150],
        'Phonenumberwork'               => ['Work phone', 'work_phone', 'phone', 30],
        'ApplicantIncome'               => ['Applicant income', 'monthly_income', 'money', 0],
        'PostalCode'                    => ['Postal code', 'postal_code', 'text', 10],
        'FlatOrBldOrFarmnumber'         => ['Flat / building / farm no.', 'addr_unit_number', 'text', 50],
        'FlatOrBldOrFarmName'           => ['Flat / building / farm name', 'addr_building_name', 'text', 150],
        'StreetnumberOrWardnumber'      => ['Street / ward no.', 'addr_street_number', 'text', 50],
        'StreetnameOrLocalmunicipality' => ['Street name / local municipality', 'addr_street_name', 'text', 150],
        'SuburbOrDistrictmunicipality'  => ['Suburb / district municipality', 'addr_suburb', 'text', 150],
        'TownOrCity'                    => ['Town or city', 'addr_town', 'text', 150],
        'Province'                      => ['Province (address)', 'addr_province', 'province', 50],
        'PostalCode2'                   => ['Postal code 2', 'postal_code2', 'text', 10],
        'Affidavit'                     => ['Affidavit', 'affidavit', 'text', 20],
        'AffidavitPath'                 => ['Affidavit path', 'affidavit_path', 'text', 500],
        'Payslip'                       => ['Payslip', 'payslip', 'text', 20],
        'PayslipPath'                   => ['Payslip path', 'payslip_path', 'text', 500],
        'Profofaddress'                 => ['Proof of address', 'proof_of_address', 'text', 20],
        'ProfofaddressPath'             => ['Proof of address path', 'proof_of_address_path', 'text', 500],
        'ReferenceNumber'               => ['Reference number', 'reference_code', 'text', 50],
        'DateSubmitted'                 => ['Date submitted', 'date_submitted', 'date', 0],
        'TvLicense'                     => ['TV licence', 'tv_license', 'text', 50],
        'TvLicensePath'                 => ['TV licence path', 'tv_license_path', 'text', 500],
        'Declaration'                   => ['Declaration', 'declaration', 'text', 50],
        'Grantdescription'              => ['Grant description', 'grant_description', 'text', 255],
        'GrantValue'                    => ['Grant value', 'grant_value', 'money', 0],
        'GrantType'                     => ['Grant type', 'grant_type', 'text', 100],
        'GrantStatus'                   => ['Grant status', 'grant_status', 'text', 50],
        'GrantDate'                     => ['Grant date', 'grant_date', 'date', 0],
        'CapturedBy'                    => ['Captured by (source)', 'source_captured_by', 'text', 150],
        'DOD'                           => ['Date of death', 'date_of_death', 'date', 0],
        'isDHAVerified'                 => ['DHA verified', 'dha_verified', 'text', 10],
        'DHADateVerified'               => ['DHA date verified', 'dha_verified_date', 'date', 0],
        'DeathStatus'                   => ['Death status', 'death_status', 'text', 50],
        'serial_number'                 => ['STB serial number', 'stb_serial_number', 'text', 100],
        'antenna_dish_serial'           => ['Antenna / dish serial', 'antenna_dish_serial', 'text', 100],
        'installer_name'                => ['Installer name', 'installer_name', 'text', 150],
        'box_type'                      => ['Box type', 'box_type', 'text', 50],
        'installationTaskID'            => ['Installation task ID', 'installation_task_id', 'text', 50],
        'Id'                            => ['Source record ID', 'source_record_id', 'text', 50],
        'District_Municipality'         => ['District municipality', 'district_municipality', 'text', 150],
        'Local_Municipality'            => ['Local municipality', 'local_municipality', 'text', 150],
        'Town'                          => ['Town', 'town', 'text', 150],
        'Province2'                     => ['Province', 'province', 'province', 50],
        'Area'                          => ['Area / village', 'village_name', 'text', 150],
    ];
}

/** Columns checked for missing data unless the importer changes the selection. */
function indigent_registry_default_checked(): array
{
    return [
        'SACitizen', 'IDNumber', 'FirstName', 'LastName', 'CellPhoneNumber', 'ApplicantIncome',
        'ReferenceNumber', 'DateSubmitted', 'Declaration',
        'District_Municipality', 'Local_Municipality', 'Province2', 'Area',
    ];
}

/** Field groups for the cleansing form. */
function indigent_registry_groups(): array
{
    return [
        'Applicant' => ['ReferenceNumber', 'Id', 'SACitizen', 'IDNumber', 'Title', 'Initials', 'FirstName', 'LastName', 'Race', 'Disability', 'isDHAVerified', 'DHADateVerified', 'DOD', 'DeathStatus'],
        'Contact & employment' => ['CellPhoneNumber', 'AlternativeNumber', 'EmailAddress', 'Employmentstatus', 'EmploymentName', 'Phonenumberwork', 'ApplicantIncome'],
        'Address' => ['FlatOrBldOrFarmnumber', 'FlatOrBldOrFarmName', 'StreetnumberOrWardnumber', 'StreetnameOrLocalmunicipality', 'SuburbOrDistrictmunicipality', 'TownOrCity', 'Province', 'PostalCode', 'PostalCode2'],
        'Location' => ['Province2', 'District_Municipality', 'Local_Municipality', 'Town', 'Area'],
        'Documents & declaration' => ['Affidavit', 'AffidavitPath', 'Payslip', 'PayslipPath', 'Profofaddress', 'ProfofaddressPath', 'TvLicense', 'TvLicensePath', 'Declaration', 'DateSubmitted', 'CapturedBy'],
        'Grant' => ['Grantdescription', 'GrantValue', 'GrantType', 'GrantStatus', 'GrantDate'],
        'Installation' => ['serial_number', 'antenna_dish_serial', 'installer_name', 'box_type', 'installationTaskID'],
    ];
}

function indigent_registry_norm_header(string $h): string
{
    $h = preg_replace('/^\xEF\xBB\xBF/', '', $h);
    return strtolower(preg_replace('/[^a-z0-9]/i', '', $h));
}

/** Maps a province name or common abbreviation to its canonical name, or null. */
function indigent_province_canonical(string $raw): ?string
{
    $k = strtolower(preg_replace('/[^a-z]/i', '', $raw));
    if ($k === '') {
        return null;
    }
    $aliases = [
        'ec' => 'Eastern Cape', 'fs' => 'Free State', 'ofs' => 'Free State', 'gp' => 'Gauteng', 'gt' => 'Gauteng',
        'kzn' => 'KwaZulu-Natal', 'nl' => 'KwaZulu-Natal', 'natal' => 'KwaZulu-Natal', 'lp' => 'Limpopo', 'lim' => 'Limpopo',
        'mp' => 'Mpumalanga', 'nc' => 'Northern Cape', 'nw' => 'North West', 'wc' => 'Western Cape',
    ];
    if (isset($aliases[$k])) {
        return $aliases[$k];
    }
    foreach (sa_provinces() as $p) {
        if (strtolower(preg_replace('/[^a-z]/i', '', $p)) === $k) {
            return $p;
        }
    }
    return null;
}

/**
 * Turns the raw sheet (header row first) into [source row number => [SourceColumn => value]].
 * Returns null and sets $error if the header row isn't recognised. $unknown receives
 * file headers that aren't registry columns; $absent the registry columns not in the file.
 */
function indigent_registry_map_rows(array $allRows, ?string &$error, array &$unknown, array &$absent): ?array
{
    $fields = indigent_registry_fields();
    $lookup = [];
    foreach (array_keys($fields) as $name) {
        $lookup[indigent_registry_norm_header($name)] = $name;
    }
    $header = array_shift($allRows) ?? [];
    $colMap = [];
    $unknown = [];
    foreach ($header as $i => $h) {
        $n = indigent_registry_norm_header((string)$h);
        if ($n === '') {
            continue;
        }
        if (isset($lookup[$n]) && !in_array($lookup[$n], $colMap, true)) {
            $colMap[$i] = $lookup[$n];
        } else {
            $unknown[] = (string)$h;
        }
    }
    if (count($colMap) < 3 || !in_array('IDNumber', $colMap, true) && !in_array('FirstName', $colMap, true)) {
        $error = 'The first row of the file must hold the column names (SACitizen, IDNumber, FirstName, LastName, ...). '
            . 'Only ' . count($colMap) . ' recognised column name(s) were found.';
        return null;
    }
    $absent = array_values(array_diff(array_keys($fields), $colMap));

    $rows = [];
    foreach ($allRows as $idx => $row) {
        if (count(array_filter($row, fn($v) => trim((string)$v) !== '')) === 0) {
            continue;
        }
        $data = array_fill_keys(array_keys($fields), '');
        foreach ($colMap as $i => $name) {
            $data[$name] = trim((string)($row[$i] ?? ''));
        }
        $rows[$idx + 2] = indigent_registry_normalise($data); // +2: 1-based plus the header row
    }
    return $rows;
}

/** Light, lossless clean-ups: restore leading zeros Excel strips from IDs/phones, canonical province names. */
function indigent_registry_normalise(array $data): array
{
    foreach (indigent_registry_fields() as $name => [, , $type]) {
        $v = trim((string)($data[$name] ?? ''));
        if (in_array(strtoupper($v), ['NULL', 'N/A', '#N/A'], true)) {
            $v = '';
        }
        if ($type === 'id' && $v !== '') {
            if (preg_match('/^\d+(\.0+)?$/', $v)) {
                $v = preg_replace('/\.0+$/', '', $v);
            } elseif (preg_match('/^\d(\.\d+)?E\+?1[12]$/i', $v)) {
                $v = sprintf('%.0f', (float)$v); // Excel scientific notation, e.g. 8.00101500908E+12
            }
            $digits = preg_replace('/\D/', '', $v);
            if (strlen($digits) === 12 && $digits === preg_replace('/\s/', '', $v)) {
                $digits = '0' . $digits; // Excel drops the leading 0 of IDs born 2000-2009
            }
            if (strlen($digits) === 13) {
                $v = $digits;
            }
        } elseif ($type === 'phone' && $v !== '') {
            $digits = preg_replace('/\D/', '', $v);
            if (strlen($digits) === 9 && $digits[0] !== '0') {
                $v = '0' . $digits; // Excel drops the leading 0 of cell numbers
            }
        } elseif ($type === 'province' && $v !== '') {
            $v = indigent_province_canonical($v) ?? $v;
        }
        $data[$name] = $v;
    }
    return $data;
}

/** Parses a money cell ("R 1 250,50", "1250.5") into a float, or null. */
function indigent_registry_money(string $raw): ?float
{
    $v = str_replace([' ', "\u{00A0}", 'R', 'r'], '', trim($raw));
    if (preg_match('/^\d+,\d{1,2}$/', $v)) {
        $v = str_replace(',', '.', $v);
    }
    $v = str_replace(',', '', $v);
    return is_numeric($v) ? (float)$v : null;
}

/**
 * Data-quality issues for a row: [['field' => SourceColumn, 'problem' => 'missing'|'invalid', 'detail' => string]].
 * Missing is only reported for the $checked columns; invalid is reported for any non-blank value.
 */
function indigent_registry_issues(array $data, array $checked): array
{
    $issues = [];
    foreach (indigent_registry_fields() as $name => [$label, , $type, $max]) {
        $v = trim((string)($data[$name] ?? ''));
        if ($v === '') {
            if (in_array($name, $checked, true)) {
                $issues[] = ['field' => $name, 'problem' => 'missing', 'detail' => "$label is blank"];
            }
            continue;
        }
        $bad = null;
        switch ($type) {
            case 'id':
                $chk = validate_sa_id_number($v);
                if (!$chk['valid']) {
                    $bad = strlen(preg_replace('/\D/', '', $v)) === 13 ? 'ID checksum fails' : 'ID must be 13 digits';
                }
                break;
            case 'province':
                if (!in_array($v, sa_provinces(), true)) {
                    $bad = "\"$v\" is not a recognised province";
                }
                break;
            case 'money':
                if (indigent_registry_money($v) === null) {
                    $bad = "\"$v\" is not a number";
                }
                break;
            case 'date':
                if (parse_import_date_or_serial($v) === null) {
                    $bad = "\"$v\" is not a recognisable date";
                }
                break;
            case 'email':
                if (!filter_var($v, FILTER_VALIDATE_EMAIL)) {
                    $bad = "\"$v\" is not a valid email address";
                }
                break;
        }
        if ($bad === null && $max > 0 && mb_strlen($v) > $max) {
            $bad = "longer than $max characters";
        }
        if ($bad !== null) {
            $issues[] = ['field' => $name, 'problem' => 'invalid', 'detail' => "$label: $bad"];
        }
    }
    return $issues;
}

/** One-line human summary of issues, e.g. "Missing: Cell phone, Area; Invalid: ID number: ID checksum fails". */
function indigent_registry_issue_summary(array $issues): string
{
    $fields = indigent_registry_fields();
    $missing = [];
    $invalid = [];
    foreach ($issues as $i) {
        if ($i['problem'] === 'missing') {
            $missing[] = $fields[$i['field']][0] ?? $i['field'];
        } else {
            $invalid[] = $i['detail'];
        }
    }
    $parts = [];
    if ($missing) {
        $parts[] = 'Missing: ' . implode(', ', $missing);
    }
    if ($invalid) {
        $parts[] = 'Invalid: ' . implode('; ', $invalid);
    }
    return implode(' | ', $parts);
}

/** Builds the indigent_applications column => value set for a registry row. */
function indigent_registry_columns(array $d): array
{
    $cols = [];
    foreach (indigent_registry_fields() as $name => [, $col, $type, $max]) {
        $v = trim((string)($d[$name] ?? ''));
        if (in_array($type, ['money', 'date', 'id'], true)) {
            continue; // handled below
        }
        $cols[$col] = $v === '' ? null : ($max > 0 ? mb_substr($v, 0, $max) : $v);
    }

    $idDigits = preg_replace('/\D/', '', $d['IDNumber'] ?? '');
    $cols['id_number'] = strlen($idDigits) === 13 ? $idDigits : null;

    $income = indigent_registry_money($d['ApplicantIncome'] ?? '');
    $cols['monthly_income'] = $income ?? 0;
    $cols['grant_value'] = indigent_registry_money($d['GrantValue'] ?? '');
    foreach (['DateSubmitted' => 'date_submitted', 'GrantDate' => 'grant_date', 'DOD' => 'date_of_death', 'DHADateVerified' => 'dha_verified_date'] as $src => $col) {
        $cols[$col] = ($d[$src] ?? '') !== '' ? parse_import_date_or_serial($d[$src]) : null;
    }

    // Required (NOT NULL) application columns — blank rather than NULL when accepted with gaps.
    $location = indigent_province_canonical($d['Province2'] ?? '') ?? indigent_province_canonical($d['Province'] ?? '');
    $cols['province'] = mb_substr($location ?? (($d['Province2'] ?? '') !== '' ? $d['Province2'] : ($d['Province'] ?? '')), 0, 50);
    $cols['first_name'] = (string)($cols['first_name'] ?? '');
    $cols['surname'] = (string)($cols['surname'] ?? '');
    $cols['district_municipality'] = mb_substr(($d['District_Municipality'] ?? '') !== '' ? $d['District_Municipality'] : ($d['SuburbOrDistrictmunicipality'] ?? ''), 0, 150);
    $cols['local_municipality'] = (string)($cols['local_municipality'] ?? '');
    $village = '';
    foreach (['Area', 'Town', 'TownOrCity'] as $src) {
        if (($d[$src] ?? '') !== '') {
            $village = $d[$src];
            break;
        }
    }
    $cols['village_name'] = mb_substr($village, 0, 150);

    $addr = array_filter([
        trim(($d['FlatOrBldOrFarmnumber'] ?? '') . ' ' . ($d['FlatOrBldOrFarmName'] ?? '')),
        trim(($d['StreetnumberOrWardnumber'] ?? '') . ' ' . ($d['StreetnameOrLocalmunicipality'] ?? '')),
        $d['SuburbOrDistrictmunicipality'] ?? '', $d['TownOrCity'] ?? '', $d['Province'] ?? '', $d['PostalCode'] ?? '',
    ], fn($v) => trim((string)$v) !== '');
    $cols['physical_address'] = $addr ? implode(', ', $addr) : null;

    $cols['declares_south_african'] = yn_to_bool($d['SACitizen'] ?? '');
    $cols['has_functional_tv'] = yn_to_bool($d['TvLicense'] ?? ''); // a TV licence implies a television
    $cols['id_capture_method'] = 'manual';
    unset($cols['reference_code'], $cols['addr_province']);
    $cols['addr_province'] = ($d['Province'] ?? '') !== '' ? mb_substr($d['Province'], 0, 50) : null;
    return $cols;
}

/**
 * Writes one registry row to indigent_applications, honouring the batch's duplicate mode.
 * Returns ['status' => 'imported'|'rejected', 'note' => string, 'application_id' => ?int].
 */
function indigent_registry_import_row(PDO $pdo, array $data, array $issues, string $mode, int $userId, int $batchId): array
{
    $cols = indigent_registry_columns($data);
    $cols['data_issues'] = $issues ? mb_substr(indigent_registry_issue_summary($issues), 0, 65000) : null;
    $cols['import_batch_id'] = $batchId;
    $cols['source_row'] = json_encode($data, JSON_UNESCAPED_UNICODE);

    $ref = mb_substr(trim((string)($data['ReferenceNumber'] ?? '')), 0, 50);
    if ($ref !== '') {
        $dupStmt = $pdo->prepare('SELECT id FROM indigent_applications WHERE reference_code = ? OR (id_number IS NOT NULL AND id_number = ?) LIMIT 1');
        $dupStmt->execute([$ref, $cols['id_number'] ?? '']);
    } else {
        $dupStmt = $pdo->prepare('SELECT id FROM indigent_applications WHERE id_number IS NOT NULL AND id_number = ? LIMIT 1');
        $dupStmt->execute([$cols['id_number'] ?? '']);
    }
    $existingId = $dupStmt->fetchColumn();
    $who = $ref !== '' ? "reference \"$ref\"" : 'this row';
    if ($cols['id_number']) {
        $who .= " / ID {$cols['id_number']}";
    }

    try {
        if ($existingId) {
            if ($mode !== 'update') {
                return ['status' => 'rejected', 'note' => "Duplicate: $who already exists (application #$existingId) — not imported.", 'application_id' => (int)$existingId];
            }
            $set = implode(', ', array_map(fn($c) => "`$c` = ?", array_keys($cols)));
            $pdo->prepare("UPDATE indigent_applications SET $set WHERE id = ?")->execute([...array_values($cols), $existingId]);
            return ['status' => 'imported', 'note' => "Updated existing application #$existingId.", 'application_id' => (int)$existingId];
        }

        $cols['reference_code'] = $ref !== '' ? $ref : next_application_reference_code($pdo);
        $cols['captured_by'] = $userId;
        $names = implode(', ', array_map(fn($c) => "`$c`", array_keys($cols)));
        $marks = implode(', ', array_fill(0, count($cols), '?'));
        $pdo->prepare("INSERT INTO indigent_applications ($names) VALUES ($marks)")->execute(array_values($cols));
        $newId = (int)$pdo->lastInsertId();
        return ['status' => 'imported', 'note' => "Created application {$cols['reference_code']}.", 'application_id' => $newId];
    } catch (PDOException $e) {
        return ['status' => 'rejected', 'note' => $e->getCode() === '23000'
            ? "Clashes with an existing reference or ID number ($who)."
            : 'Database error: ' . mb_substr($e->getMessage(), 0, 300), 'application_id' => null];
    }
}

/** Imports one staged row (exception or cleansing) and records the outcome on it. */
function indigent_registry_resolve_row(PDO $pdo, array $stagedRow, string $resolution, int $userId): array
{
    $batch = $pdo->prepare('SELECT mode, checked_fields FROM indigent_import_batches WHERE id = ?');
    $batch->execute([$stagedRow['batch_id']]);
    $b = $batch->fetch();
    $data = json_decode($stagedRow['data'], true) ?: [];
    $checked = json_decode($b['checked_fields'] ?? '[]', true) ?: [];
    $issues = indigent_registry_issues($data, $checked);
    $result = indigent_registry_import_row($pdo, $data, $issues, $b['mode'] ?? 'reject_duplicates', $userId, (int)$stagedRow['batch_id']);
    $pdo->prepare(
        'UPDATE indigent_import_rows SET status = ?, resolution = ?, outcome_note = ?, application_id = ?, issues = ?, resolved_by = ?, resolved_at = NOW() WHERE id = ?'
    )->execute([$result['status'], $resolution, mb_substr($result['note'], 0, 500), $result['application_id'], json_encode($issues), $userId, $stagedRow['id']]);
    return $result;
}

/** Pending counts for the list page buttons. */
function indigent_registry_pending_counts(PDO $pdo): array
{
    try {
        $rows = $pdo->query("SELECT status, COUNT(*) c FROM indigent_import_rows WHERE status IN ('exception','cleansing') GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);
    } catch (PDOException $e) {
        $rows = []; // tables not created yet (schema not applied)
    }
    return ['exception' => (int)($rows['exception'] ?? 0), 'cleansing' => (int)($rows['cleansing'] ?? 0)];
}
