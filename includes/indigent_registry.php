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
        'Affidavit'                     => ['Affidavit', 'affidavit', 'text', 255],
        'AffidavitPath'                 => ['Affidavit path', 'affidavit_path', 'text', 500],
        'Payslip'                       => ['Payslip', 'payslip', 'text', 255],
        'PayslipPath'                   => ['Payslip path', 'payslip_path', 'text', 500],
        'Profofaddress'                 => ['Proof of address', 'proof_of_address', 'text', 255],
        'ProfofaddressPath'             => ['Proof of address path', 'proof_of_address_path', 'text', 500],
        'ReferenceNumber'               => ['Reference number', 'reference_code', 'text', 50],
        'DateSubmitted'                 => ['Date submitted', 'date_submitted', 'date', 0],
        'TvLicense'                     => ['TV licence', 'tv_license', 'text', 255],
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
        'SACitizen', 'IDNumber', 'LastName', 'Initials', 'Title', 'Race', 'Disability',
        'PostalCode', 'FlatOrBldOrFarmnumber', 'FlatOrBldOrFarmName', 'StreetnumberOrWardnumber',
        'StreetnameOrLocalmunicipality', 'SuburbOrDistrictmunicipality', 'TownOrCity', 'Province', 'PostalCode2',
        'ReferenceNumber', 'DateSubmitted', 'Declaration', 'CapturedBy',
        'serial_number', 'antenna_dish_serial', 'installer_name', 'box_type', 'installationTaskID', 'Id',
        'District_Municipality', 'Local_Municipality', 'Town', 'Province2', 'Area',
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
 * Maps a header row to [file column index => SourceColumn]. Returns null and sets $error if the
 * header isn't recognised. $unknown receives file headers that aren't registry columns; $absent
 * the registry columns not in the file.
 */
function indigent_registry_header_map(array $header, ?string &$error, array &$unknown, array &$absent): ?array
{
    $fields = indigent_registry_fields();
    $lookup = [];
    foreach (array_keys($fields) as $name) {
        $lookup[indigent_registry_norm_header($name)] = $name;
    }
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
    return $colMap;
}

/** One file row => normalised [SourceColumn => value], or null for a fully blank row. */
function indigent_registry_row_data(array $row, array $colMap): ?array
{
    $data = array_fill_keys(array_keys(indigent_registry_fields()), '');
    $any = false;
    foreach ($colMap as $i => $name) {
        $v = trim((string)($row[$i] ?? ''));
        if ($v !== '' && !mb_check_encoding($v, 'UTF-8')) {
            $v = mb_convert_encoding($v, 'UTF-8', 'Windows-1252'); // CSVs saved by Excel as "ANSI"
        }
        $data[$name] = $v;
        $any = $any || $v !== '';
    }
    return $any ? indigent_registry_normalise($data) : null;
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
        } elseif ($type === 'date' && $v !== '' && indigent_registry_is_null_date($v)) {
            $v = ''; // "0" / 0000-00-00 = no date in the source system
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
        if ($type === 'date' && $v !== '' && indigent_registry_is_null_date($v)) {
            $v = ''; // rows staged before "0 = no date" was recognised
        }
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

/** Registry import phases a batch can be tagged with. */
function indigent_import_phases(): array
{
    return [1 => 'Phase 1', 2 => 'Phase 2', 3 => 'Phase 3', 4 => 'Phase 4'];
}

/**
 * Validates an import area chosen on the import page. Each level is optional, but a district must sit
 * in the province and a municipality in the district. Returns ['province','district','local'] or null.
 */
function indigent_import_area(string $province, string $district, string $local): ?array
{
    $area = ['province' => null, 'district' => null, 'local' => null];
    if ($province === '') {
        return ($district === '' && $local === '') ? $area : null;
    }
    if (!in_array($province, sa_provinces(), true)) {
        return null;
    }
    $area['province'] = $province;
    if ($district === '') {
        return $local === '' ? $area : null;
    }
    foreach (sa_municipal_structure()[$province] ?? [] as $row) {
        if ($row['district'] === $district) {
            $area['district'] = $district;
            if ($local === '') {
                return $area;
            }
            if (in_array($local, $row['locals'], true)) {
                $area['local'] = $local;
                return $area;
            }
        }
    }
    return null;
}

/** A batch's import area and phase (cached per request): ['province','district','local','phase']. */
function indigent_registry_batch_meta(PDO $pdo, int $batchId): array
{
    static $cache = [];
    if (!isset($cache[$batchId])) {
        $s = $pdo->prepare('SELECT area_province AS province, area_district AS district, area_local AS local, phase FROM indigent_import_batches WHERE id = ?');
        $s->execute([$batchId]);
        $cache[$batchId] = $s->fetch(PDO::FETCH_ASSOC) ?: ['province' => null, 'district' => null, 'local' => null, 'phase' => null];
    }
    return $cache[$batchId];
}

/** Fills a row's blank location (Province2 / District_Municipality / Local_Municipality) from the batch's import area. */
function indigent_registry_apply_area(array $data, array $area): array
{
    if (!$area['province']) {
        return $data;
    }
    $rowProv = ($data['Province2'] ?? '') !== '' ? (indigent_province_canonical($data['Province2']) ?? $data['Province2']) : '';
    if ($rowProv === '') {
        $data['Province2'] = $area['province'];
        $rowProv = $area['province'];
    }
    if ($rowProv !== $area['province']) {
        return $data; // outside the area: reported as an issue, not overwritten
    }
    if ($area['district'] && ($data['District_Municipality'] ?? '') === '') {
        $data['District_Municipality'] = $area['district'];
    }
    if ($area['local'] && ($data['Local_Municipality'] ?? '') === ''
        && sa_municipality_key((string)$data['District_Municipality']) === sa_municipality_key($area['district'])) {
        $data['Local_Municipality'] = $area['local'];
    }
    return $data;
}

/** Issues for a row whose location lies outside the batch's import area. */
function indigent_registry_area_issues(array $data, array $area): array
{
    if (!$area['province']) {
        return [];
    }
    $label = implode(' › ', array_filter([$area['province'], $area['district'], $area['local']]));
    $prov = ($data['Province2'] ?? '') !== '' ? (indigent_province_canonical($data['Province2']) ?? $data['Province2']) : '';
    if ($prov !== '' && $prov !== $area['province']) {
        return [['field' => 'Province2', 'problem' => 'invalid', 'detail' => "Province: \"$prov\" is outside the import area ($label)"]];
    }
    $dist = (string)($data['District_Municipality'] ?? '');
    if ($area['district'] && $dist !== '' && sa_municipality_key($dist) !== sa_municipality_key($area['district'])) {
        return [['field' => 'District_Municipality', 'problem' => 'invalid', 'detail' => "District municipality: \"$dist\" is outside the import area ($label)"]];
    }
    $loc = (string)($data['Local_Municipality'] ?? '');
    if ($area['local'] && $loc !== '' && sa_municipality_key($loc) !== sa_municipality_key($area['local'])) {
        return [['field' => 'Local_Municipality', 'problem' => 'invalid', 'detail' => "Local municipality: \"$loc\" is outside the import area ($label)"]];
    }
    return [];
}

/** All issues for a staged row of a batch: missing / invalid values plus "outside the import area". */
function indigent_registry_row_issues(PDO $pdo, int $batchId, array $data, array $checked): array
{
    return array_merge(indigent_registry_issues($data, $checked), indigent_registry_area_issues($data, indigent_registry_batch_meta($pdo, $batchId)));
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
        $cols[$col] = ($d[$src] ?? '') !== '' && !indigent_registry_is_null_date($d[$src]) ? parse_import_date_or_serial($d[$src]) : null;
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
    $phase = indigent_registry_batch_meta($pdo, $batchId)['phase'];
    if ($phase !== null) {
        $cols['import_phase'] = (int)$phase;
    }

    $ref = mb_substr(trim((string)($data['ReferenceNumber'] ?? '')), 0, 50);
    if ($ref !== '') {
        $dupStmt = $pdo->prepare('SELECT id, import_batch_id, import_log_id FROM indigent_applications WHERE reference_code = ? OR (id_number IS NOT NULL AND id_number = ?) LIMIT 1');
        $dupStmt->execute([$ref, $cols['id_number'] ?? '']);
    } else {
        $dupStmt = $pdo->prepare('SELECT id, import_batch_id, import_log_id FROM indigent_applications WHERE id_number IS NOT NULL AND id_number = ? LIMIT 1');
        $dupStmt->execute([$cols['id_number'] ?? '']);
    }
    $existing = $dupStmt->fetch() ?: null;
    $existingId = $existing['id'] ?? false;
    // Updating a record this import didn't create (hand-captured, or from the older
    // import) keeps its own origin, so deleting this batch later never removes it.
    if ($existing && ($existing['import_batch_id'] === null || $existing['import_log_id'] !== null)) {
        unset($cols['import_batch_id'], $cols['import_phase']);
    }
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
    $issues = indigent_registry_row_issues($pdo, (int)$stagedRow['batch_id'], $data, $checked);
    $result = indigent_registry_import_row($pdo, $data, $issues, $b['mode'] ?? 'reject_duplicates', $userId, (int)$stagedRow['batch_id']);
    $pdo->prepare(
        'UPDATE indigent_import_rows SET status = ?, resolution = ?, outcome_note = ?, application_id = ?, issues = ?, resolved_by = ?, resolved_at = NOW() WHERE id = ?'
    )->execute([$result['status'], $resolution, mb_substr($result['note'], 0, 500), $result['application_id'], json_encode($issues), $userId, $stagedRow['id']]);
    if (($stagedRow['status'] ?? '') === 'exception') {
        // The row has left the exception report: take its (stored) issues out of the field summary.
        indigent_registry_counts_row($pdo, (int)$stagedRow['batch_id'], (int)$stagedRow['id'], json_decode($stagedRow['issues'] ?? '[]', true) ?: [], -1);
    }
    return $result;
}

// ---------------------------------------------------------------------------
// Large-file pipeline: chunked upload (import_registry_api.php) -> optional
// streaming .xlsx -> .csv conversion -> resumable, time-boxed processing steps.
// Nothing ever holds the whole file in memory.
// ---------------------------------------------------------------------------

defined('INDIGENT_IMPORT_DIR') || define('INDIGENT_IMPORT_DIR', __DIR__ . '/../storage/indigent_imports/');

/** Streams the first worksheet of an .xlsx to a CSV file, row by row (XMLReader). */
function indigent_xlsx_to_csv(string $xlsxPath, string $csvPath): void
{
    $zip = new ZipArchive();
    if ($zip->open($xlsxPath) !== true) {
        throw new RuntimeException('Could not open the uploaded file as an Excel workbook.');
    }
    $sheetPath = 'xl/worksheets/sheet1.xml';
    $workbook = $zip->getFromName('xl/workbook.xml');
    $rels = $zip->getFromName('xl/_rels/workbook.xml.rels');
    if ($workbook !== false && $rels !== false) {
        $targets = [];
        foreach ((new SimpleXMLElement($rels))->Relationship as $rel) {
            $targets[(string)$rel['Id']] = ltrim(preg_replace('#^/?xl/#', '', (string)$rel['Target']), '/');
        }
        foreach ((new SimpleXMLElement($workbook))->sheets->sheet as $s) {
            $rid = (string)$s->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
            if (isset($targets[$rid])) {
                $sheetPath = 'xl/' . $targets[$rid];
            }
            break; // first sheet only
        }
    }
    $hasShared = $zip->locateName('xl/sharedStrings.xml') !== false;
    if ($zip->locateName($sheetPath) === false) {
        $zip->close();
        throw new RuntimeException('Could not find a worksheet in the uploaded file.');
    }
    $zip->close();

    $base = 'zip://' . str_replace('\\', '/', realpath($xlsxPath)) . '#';
    $shared = [];
    if ($hasShared) {
        $r = new XMLReader();
        $r->open($base . 'xl/sharedStrings.xml', null, LIBXML_NONET | LIBXML_COMPACT);
        // Walk sibling <si> elements: next() after expand() already lands on the following <si>.
        while ($r->read() && !($r->nodeType === XMLReader::ELEMENT && $r->localName === 'si')) {
        }
        while ($r->nodeType === XMLReader::ELEMENT && $r->localName === 'si') {
            $text = '';
            foreach ($r->expand()->getElementsByTagName('t') as $t) {
                if ($t->parentNode->localName !== 'rPh') { // skip phonetic hints
                    $text .= $t->textContent;
                }
            }
            $shared[] = $text;
            if (!$r->next('si')) {
                break;
            }
        }
        $r->close();
    }

    $out = fopen($csvPath, 'w');
    $r = new XMLReader();
    $r->open($base . $sheetPath, null, LIBXML_NONET | LIBXML_COMPACT);
    while ($r->read() && !($r->nodeType === XMLReader::ELEMENT && $r->localName === 'row')) {
    }
    while ($r->nodeType === XMLReader::ELEMENT && $r->localName === 'row') {
        $rowEl = $r->expand();
        $cells = [];
        $next = 0;
        foreach ($rowEl->childNodes as $c) {
            if (!$c instanceof DOMElement || $c->localName !== 'c') {
                continue;
            }
            $ref = $c->getAttribute('r');
            $idx = $ref !== '' ? xlsx_col_to_index($ref) : $next;
            $next = $idx + 1;
            $type = $c->getAttribute('t');
            $v = '';
            if ($type === 'inlineStr') {
                $v = $c->textContent;
            } else {
                foreach ($c->childNodes as $ch) {
                    if ($ch instanceof DOMElement && $ch->localName === 'v') {
                        $v = $ch->textContent;
                    }
                }
                if ($type === 's') {
                    $v = $shared[(int)$v] ?? '';
                }
            }
            $cells[$idx] = $v;
        }
        $line = [];
        $max = $cells ? max(array_keys($cells)) : -1;
        for ($i = 0; $i <= $max; $i++) {
            $line[] = $cells[$i] ?? '';
        }
        fputcsv($out, $line, ',', '"', '');
        if (!$r->next('row')) {
            break;
        }
    }
    $r->close();
    fclose($out);
}

/** Guesses the CSV delimiter from the header line. */
function indigent_detect_delimiter(string $line): string
{
    $best = ',';
    $bestCount = 0;
    foreach ([',', ';', "\t", '|'] as $d) {
        $n = substr_count($line, $d);
        if ($n > $bestCount) {
            $best = $d;
            $bestCount = $n;
        }
    }
    return $best;
}

/** Public progress snapshot of a batch. */
function indigent_registry_batch_state(PDO $pdo, int $batchId): array
{
    $stmt = $pdo->prepare('SELECT id, file_name, status, file_size, bytes_received, csv_size, csv_offset, total_rows, created_count, updated_count, rejected_count, exception_rows, error, header_notes FROM indigent_import_batches WHERE id = ?');
    $stmt->execute([$batchId]);
    $b = $stmt->fetch() ?: [];
    if ($b) {
        $b['percent'] = $b['status'] === 'done' ? 100 : ((int)$b['csv_size'] > 0 ? round((int)$b['csv_offset'] / (int)$b['csv_size'] * 100, 1) : 0);
    }
    return $b;
}

function indigent_registry_fail_batch(PDO $pdo, int $batchId, string $error): void
{
    $pdo->prepare("UPDATE indigent_import_batches SET status = 'failed', error = ?, finished_at = NOW() WHERE id = ?")
        ->execute([mb_substr($error, 0, 2000), $batchId]);
}

/**
 * Runs one time-boxed processing step on a batch (status 'processing'): converts an .xlsx
 * on the first step, reads the header on the next, then imports rows from csv_offset until
 * $budget seconds have passed. Each step commits its rows together with the new offset, so
 * an interrupted import resumes exactly where it stopped. Returns the batch state.
 */
function indigent_registry_process_step(PDO $pdo, int $batchId, int $userId, float $budget = 20.0): array
{
    $started = microtime(true);
    $lock = 'indigent_import_' . $batchId;
    if ((int)$pdo->query('SELECT GET_LOCK(' . $pdo->quote($lock) . ', 0)')->fetchColumn() !== 1) {
        return ['busy' => true] + indigent_registry_batch_state($pdo, $batchId);
    }
    try {
        $stmt = $pdo->prepare('SELECT * FROM indigent_import_batches WHERE id = ?');
        $stmt->execute([$batchId]);
        $b = $stmt->fetch();
        if (!$b || $b['status'] !== 'processing') {
            return indigent_registry_batch_state($pdo, $batchId);
        }
        $dir = INDIGENT_IMPORT_DIR;

        // Step A: make sure there is a CSV to read.
        if (!$b['csv_file']) {
            $ext = strtolower(pathinfo($b['file_name'], PATHINFO_EXTENSION));
            if ($ext === 'xlsx') {
                set_time_limit(0);
                ini_set('memory_limit', '2048M');
                $csvName = pathinfo($b['stored_file'], PATHINFO_FILENAME) . '.csv';
                indigent_xlsx_to_csv($dir . $b['stored_file'], $dir . $csvName);
                @unlink($dir . $b['stored_file']);
            } else {
                $csvName = $b['stored_file'];
            }
            $pdo->prepare('UPDATE indigent_import_batches SET csv_file = ?, csv_size = ? WHERE id = ?')
                ->execute([$csvName, filesize($dir . $csvName), $batchId]);
            return indigent_registry_batch_state($pdo, $batchId) + ['phase' => 'converted'];
        }

        $fh = fopen($dir . $b['csv_file'], 'r');
        if (!$fh) {
            throw new RuntimeException('The uploaded file is no longer on the server — please import it again.');
        }

        // Step B: header row.
        if (!$b['col_map']) {
            $first = (string)fgets($fh);
            if (str_starts_with($first, "\xFF\xFE") || str_starts_with($first, "\xFE\xFF")) {
                throw new RuntimeException('The file is saved as UTF-16 ("Unicode text"). In Excel use Save As → "CSV UTF-8" or Excel Workbook (.xlsx).');
            }
            $delim = indigent_detect_delimiter($first);
            rewind($fh);
            $header = fgetcsv($fh, 0, $delim, '"', '') ?: [];
            $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)($header[0] ?? ''));
            $err = null;
            $unknown = [];
            $absent = [];
            $colMap = indigent_registry_header_map($header, $err, $unknown, $absent);
            if ($colMap === null) {
                throw new RuntimeException($err);
            }
            $notes = [];
            if ($unknown) {
                $notes[] = 'Ignored unrecognised column(s): ' . implode(', ', array_slice($unknown, 0, 15)) . (count($unknown) > 15 ? '…' : '');
            }
            if ($absent) {
                $notes[] = 'Not in the file (left blank): ' . implode(', ', array_slice($absent, 0, 15)) . (count($absent) > 15 ? '…' : '');
            }
            $pdo->prepare('UPDATE indigent_import_batches SET delimiter = ?, col_map = ?, header_notes = ?, csv_offset = ? WHERE id = ?')
                ->execute([$delim, json_encode($colMap), $notes ? implode('. ', $notes) . '.' : null, ftell($fh), $batchId]);
            fclose($fh);
            return indigent_registry_batch_state($pdo, $batchId) + ['phase' => 'header'];
        }

        // Step C: rows.
        $colMap = array_map('strval', json_decode($b['col_map'], true));
        $checked = json_decode($b['checked_fields'] ?? '[]', true) ?: [];
        $area = indigent_registry_batch_meta($pdo, $batchId);
        fseek($fh, (int)$b['csv_offset']);
        $stage = $pdo->prepare(
            'INSERT INTO indigent_import_rows (batch_id, source_row_no, data, issues, status, resolution, outcome_note, application_id, resolved_by, resolved_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $read = 0; $created = 0; $updated = 0; $rejected = 0; $exceptions = 0;
        $tally = [];
        $rowNo = (int)$b['total_rows'] + 1; // header is row 1
        $eof = false;
        $pdo->beginTransaction();
        while (true) {
            if ($read % 200 === 0 && microtime(true) - $started > $budget) {
                break;
            }
            $row = fgetcsv($fh, 0, $b['delimiter'] ?: ',', '"', '');
            if ($row === false) {
                $eof = true;
                break;
            }
            $read++;
            $rowNo++;
            $data = indigent_registry_row_data($row, $colMap);
            if ($data === null) {
                continue;
            }
            $data = indigent_registry_apply_area($data, $area);
            $issues = array_merge(indigent_registry_issues($data, $checked), indigent_registry_area_issues($data, $area));
            $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($issues) {
                $exceptions++;
                $tally = indigent_registry_tally($issues, 1, $tally);
                $stage->execute([$batchId, $rowNo, $json, json_encode($issues), 'exception', null, null, null, null, null]);
                continue;
            }
            $r = indigent_registry_import_row($pdo, $data, [], $b['mode'], $userId, $batchId);
            if ($r['status'] === 'imported') {
                str_starts_with($r['note'], 'Updated') ? $updated++ : $created++;
            } else {
                $rejected++;
                $stage->execute([$batchId, $rowNo, $json, '[]', 'rejected', 'clean', mb_substr($r['note'], 0, 500), $r['application_id'], $userId, date('Y-m-d H:i:s')]);
            }
        }
        $offset = ftell($fh);
        fclose($fh);
        $pdo->prepare(
            'UPDATE indigent_import_batches SET csv_offset = ?, total_rows = total_rows + ?, created_count = created_count + ?, updated_count = updated_count + ?,
                    rejected_count = rejected_count + ?, exception_rows = exception_rows + ?, clean_rows = clean_rows + ? WHERE id = ?'
        )->execute([$offset, $read, $created, $updated, $rejected, $exceptions, $created + $updated + $rejected, $batchId]);
        $built = $pdo->prepare('SELECT built FROM indigent_import_count_state WHERE batch_id = ?');
        $built->execute([$batchId]);
        if ((int)$built->fetchColumn() === 1) {
            indigent_registry_counts_add($pdo, $batchId, $tally); // new batches keep their field summary live
        }
        $pdo->commit();

        if ($eof) {
            $pdo->prepare("UPDATE indigent_import_batches SET status = 'done', csv_offset = csv_size, finished_at = NOW() WHERE id = ?")->execute([$batchId]);
            $s = indigent_registry_batch_state($pdo, $batchId);
            log_import_run($pdo, 'indigent_registry', $b['mode'], $b['file_name'], null, null, (int)$s['total_rows'],
                (int)$s['created_count'], (int)$s['updated_count'], (int)$s['rejected_count'], (int)$s['exception_rows'],
                [['row' => 'all', 'outcome' => 'summary', 'reason' => 'See Beneficiary Applications > Exception report, batch #' . $batchId]], $userId);
            @unlink($dir . $b['csv_file']);
        }
        return indigent_registry_batch_state($pdo, $batchId);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        indigent_registry_fail_batch($pdo, $batchId, $e->getMessage());
        return indigent_registry_batch_state($pdo, $batchId);
    } finally {
        $pdo->query('SELECT RELEASE_LOCK(' . $pdo->quote($lock) . ')');
    }
}

// ---------------------------------------------------------------------------
// Pending issue counts (exception-report field summary) and bulk actions that
// scale to millions of staged rows: everything runs in resumable, time-boxed
// steps driven by the browser, like the import itself.
// ---------------------------------------------------------------------------

/** True for the "no date" placeholders source systems write: 0, 0000-00-00, 00/00/0000 (optionally with 00:00 time). */
function indigent_registry_is_null_date(string $v): bool
{
    $v = trim($v);
    return $v === '0' || preg_match('#^0{1,4}[-/.]0{1,2}[-/.]0{1,4}( 0{1,2}:0{2}(:0{2}(\.0+)?)?)?$#', $v) === 1;
}

/** Adds a list of issues to a [field => [problem => n]] tally, scaled by $sign. */
function indigent_registry_tally(array $issues, int $sign = 1, array $into = []): array
{
    foreach ($issues as $i) {
        $into[$i['field']][$i['problem']] = ($into[$i['field']][$i['problem']] ?? 0) + $sign;
    }
    return $into;
}

/** Applies a tally to a batch's pending issue counts. */
function indigent_registry_counts_add(PDO $pdo, int $batchId, array $tally): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO indigent_import_issue_counts (batch_id, field, problem, pending) VALUES (?, ?, ?, GREATEST(0, ?))
         ON DUPLICATE KEY UPDATE pending = GREATEST(0, pending + VALUES(pending))'
    );
    $neg = $pdo->prepare('UPDATE indigent_import_issue_counts SET pending = GREATEST(0, pending + ?) WHERE batch_id = ? AND field = ? AND problem = ?');
    foreach ($tally as $field => $byProblem) {
        foreach ($byProblem as $problem => $n) {
            if ($n > 0) {
                $stmt->execute([$batchId, $field, $problem, $n]);
            } elseif ($n < 0) {
                $neg->execute([$n, $batchId, $field, $problem]);
            }
        }
    }
}

/** Whether a staged row is already reflected in its batch's counts (built, or behind the rebuild scan). */
function indigent_registry_counts_live(PDO $pdo, int $batchId, int $rowId): bool
{
    $s = $pdo->prepare('SELECT built, scan_id FROM indigent_import_count_state WHERE batch_id = ?');
    $s->execute([$batchId]);
    $st = $s->fetch();
    return $st && ((int)$st['built'] === 1 || $rowId <= (int)$st['scan_id']);
}

/** Adds (+1) or removes (-1) one staged row's issues from the pending counts, if counted. */
function indigent_registry_counts_row(PDO $pdo, int $batchId, int $rowId, array $issues, int $sign): void
{
    if ($issues && indigent_registry_counts_live($pdo, $batchId, $rowId)) {
        indigent_registry_counts_add($pdo, $batchId, indigent_registry_tally($issues, $sign));
    }
}

/**
 * One time-boxed step of (re)building a batch's pending counts by scanning its exception rows.
 * Used for batches imported before counts existed. Returns ['built' => bool, 'percent' => float].
 */
function indigent_registry_counts_rebuild_step(PDO $pdo, int $batchId, float $budget = 15.0): array
{
    $started = microtime(true);
    $lock = 'indigent_counts_' . $batchId;
    if ((int)$pdo->query('SELECT GET_LOCK(' . $pdo->quote($lock) . ', 0)')->fetchColumn() !== 1) {
        return ['built' => false, 'busy' => true, 'percent' => 0];
    }
    try {
        $s = $pdo->prepare('SELECT built, scan_id FROM indigent_import_count_state WHERE batch_id = ?');
        $s->execute([$batchId]);
        $st = $s->fetch();
        if ($st && (int)$st['built'] === 1) {
            return ['built' => true, 'percent' => 100];
        }
        $bs = $pdo->prepare('SELECT status FROM indigent_import_batches WHERE id = ?');
        $bs->execute([$batchId]);
        if (in_array($bs->fetchColumn(), ['uploading', 'processing'], true)) {
            return ['built' => false, 'waiting' => true, 'percent' => 0]; // build once the import has finished writing rows
        }
        if (!$st) {
            $pdo->prepare('DELETE FROM indigent_import_issue_counts WHERE batch_id = ?')->execute([$batchId]);
            $pdo->prepare('INSERT INTO indigent_import_count_state (batch_id, built, scan_id) VALUES (?, 0, 0)')->execute([$batchId]);
            $st = ['built' => 0, 'scan_id' => 0];
        }
        $scanId = (int)$st['scan_id'];
        $maxStmt = $pdo->prepare("SELECT MAX(id) FROM indigent_import_rows WHERE status = 'exception' AND batch_id = ?");
        $maxStmt->execute([$batchId]);
        $maxId = (int)$maxStmt->fetchColumn();
        $sel = $pdo->prepare("SELECT id, issues FROM indigent_import_rows WHERE status = 'exception' AND batch_id = ? AND id > ? ORDER BY id LIMIT 2000 LOCK IN SHARE MODE");
        $finished = false;
        while (microtime(true) - $started < $budget) {
            $pdo->beginTransaction();
            $sel->execute([$batchId, $scanId]);
            $rows = $sel->fetchAll();
            $tally = [];
            foreach ($rows as $r) {
                $tally = indigent_registry_tally(json_decode($r['issues'] ?? '[]', true) ?: [], 1, $tally);
                $scanId = (int)$r['id'];
            }
            indigent_registry_counts_add($pdo, $batchId, $tally);
            $pdo->prepare('UPDATE indigent_import_count_state SET scan_id = ? WHERE batch_id = ?')->execute([$scanId, $batchId]);
            $pdo->commit();
            if (count($rows) < 2000) {
                $status = $pdo->prepare('SELECT status FROM indigent_import_batches WHERE id = ?');
                $status->execute([$batchId]);
                if (!in_array($status->fetchColumn(), ['uploading', 'processing'], true)) {
                    $pdo->prepare('UPDATE indigent_import_count_state SET built = 1 WHERE batch_id = ?')->execute([$batchId]);
                    $finished = true;
                }
                break;
            }
        }
        return ['built' => $finished, 'percent' => $finished ? 100 : ($maxId > 0 ? round(min($scanId, $maxId) / $maxId * 100, 1) : 0)];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['built' => false, 'error' => $e->getMessage(), 'percent' => 0];
    } finally {
        $pdo->query('SELECT RELEASE_LOCK(' . $pdo->quote($lock) . ')');
    }
}

/**
 * One time-boxed step of a bulk exception-report action over every matching row:
 *   accept  — import each row as it is (gaps recorded on the application)
 *   cleanse — move each row to the cleansing queue
 *   recheck — re-evaluate each row against $newChecked (the batch's required fields are
 *             replaced first); rows that are now clean are imported, the rest stay.
 * $cursor is the last staged row id handled; pass back the returned cursor until done.
 */
/**
 * One time-boxed step of an exception-report action over every matching row (id > $cursor):
 *   accept / cleanse / recheck — as on the page;
 *   autofix            — fill flagged fields from the same record (includes/indigent_recommend.php rules,
 *                        each change logged), then import the rows left with no issues;
 *   accept_noncritical — import the rows whose remaining issues are all in $fieldsList (the fields the
 *                        recommended plan treats as not needed to decide or install), gaps recorded;
 *   cleanse_critical   — move to cleansing only the rows with an issue outside $fieldsList.
 */
function indigent_registry_bulk_step(PDO $pdo, string $op, int $batchId, string $field, int $cursor, int $userId, ?array $newChecked = null, float $budget = 20.0, ?array $fieldsList = null): array
{
    if ($op === 'autofix') {
        require_once __DIR__ . '/indigent_recommend.php';
    }
    $started = microtime(true);
    $where = "status = 'exception' AND id > ?";
    $params = [$cursor];
    if ($batchId > 0) {
        $where .= ' AND batch_id = ?';
        $params[] = $batchId;
    }
    if ($field !== '') {
        $where .= ' AND issues LIKE ?';
        $params[] = '%"field":"' . $field . '"%';
    }
    if ($op === 'recheck') {
        if ($batchId <= 0 || $newChecked === null) {
            return ['error' => 'Choose a batch to re-check.'];
        }
        $pdo->prepare('UPDATE indigent_import_batches SET checked_fields = ? WHERE id = ?')->execute([json_encode(array_values($newChecked)), $batchId]);
    }
    $sel = $pdo->prepare("SELECT * FROM indigent_import_rows WHERE $where ORDER BY id LIMIT 250");
    $move = $pdo->prepare("UPDATE indigent_import_rows SET status = 'cleansing', resolution = 'moved_to_cleansing', resolved_by = ?, resolved_at = NOW() WHERE id = ? AND status = 'exception'");
    $setIssues = $pdo->prepare('UPDATE indigent_import_rows SET issues = ? WHERE id = ?');
    $out = ['processed' => 0, 'imported' => 0, 'rejected' => 0, 'moved' => 0, 'remaining_exceptions' => 0, 'done' => false];
    while (microtime(true) - $started < $budget) {
        $params[0] = $cursor;
        $sel->execute($params);
        $rows = $sel->fetchAll();
        if (!$rows) {
            $out['done'] = true;
            break;
        }
        $pdo->beginTransaction();
        foreach ($rows as $row) {
            $cursor = (int)$row['id'];
            $out['processed']++;
            $old = json_decode($row['issues'] ?? '[]', true) ?: [];
            if ($op === 'cleanse') {
                $move->execute([$userId, $row['id']]);
                indigent_registry_counts_row($pdo, (int)$row['batch_id'], (int)$row['id'], $old, -1);
                $out['moved']++;
                continue;
            }
            if ($op === 'autofix') {
                $recs = indigent_recommendations_for_row(json_decode($row['data'], true) ?: [], $old, indigent_rec_rejected($pdo, [(int)$row['id']])[(int)$row['id']] ?? []);
                if (!$recs) {
                    $out['remaining_exceptions']++;
                    continue;
                }
                $new = indigent_rec_apply($pdo, $row, $recs, $userId); // updates the row's data and issues, logs each change
                indigent_registry_counts_row($pdo, (int)$row['batch_id'], (int)$row['id'], $old, -1);
                $out['fixed'] = ($out['fixed'] ?? 0) + 1;
                if ($new) {
                    indigent_registry_counts_row($pdo, (int)$row['batch_id'], (int)$row['id'], $new, 1);
                    $out['remaining_exceptions']++;
                    continue;
                }
                $fresh = $pdo->query('SELECT * FROM indigent_import_rows WHERE id = ' . (int)$row['id'])->fetch();
                $fresh['issues'] = '[]'; // already taken out of the counts above
                $r = indigent_registry_resolve_row($pdo, $fresh, 'autofixed', $userId);
                $r['status'] === 'imported' ? $out['imported']++ : $out['rejected']++;
                continue;
            }
            if ($op === 'cleanse_critical') {
                // Only rows with at least one issue outside the minor fields; the rest stay for steps 1-3.
                $fieldsOk = array_flip($fieldsList ?? []);
                if (!array_filter($old, fn($i) => !isset($fieldsOk[$i['field']]))) {
                    $out['remaining_exceptions']++;
                    continue;
                }
                $move->execute([$userId, $row['id']]);
                indigent_registry_counts_row($pdo, (int)$row['batch_id'], (int)$row['id'], $old, -1);
                $out['moved']++;
                continue;
            }
            if ($op === 'accept_noncritical') {
                $fieldsOk = array_flip($fieldsList ?? []);
                if (!$old || array_filter($old, fn($i) => !isset($fieldsOk[$i['field']]))) {
                    $out['remaining_exceptions']++;
                    continue;
                }
                $r = indigent_registry_resolve_row($pdo, $row, 'accepted_noncritical', $userId);
                $r['status'] === 'imported' ? $out['imported']++ : $out['rejected']++;
                continue;
            }
            if ($op === 'recheck') {
                $new = indigent_registry_row_issues($pdo, (int)$row['batch_id'], json_decode($row['data'], true) ?: [], $newChecked);
                if ($new) {
                    if ($new !== $old) {
                        $setIssues->execute([json_encode($new), $row['id']]);
                        indigent_registry_counts_row($pdo, (int)$row['batch_id'], (int)$row['id'], $old, -1);
                        indigent_registry_counts_row($pdo, (int)$row['batch_id'], (int)$row['id'], $new, 1);
                    }
                    $out['remaining_exceptions']++;
                    continue;
                }
            }
            $r = indigent_registry_resolve_row($pdo, $row, $op === 'recheck' ? 'clean_on_recheck' : 'accepted_as_is', $userId);
            $r['status'] === 'imported' ? $out['imported']++ : $out['rejected']++; // resolve_row updates the counts
        }
        $pdo->commit();
    }
    $out['cursor'] = $cursor;
    return $out;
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
