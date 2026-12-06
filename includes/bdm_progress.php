<?php
/**
 * BDM Progress Report — beneficiary installations imported per phase
 * (bdm_installations), the phase dashboard and its duplicate checks.
 * Used by bdm/progress.php and bdm/progress_import.php.
 *
 * Each installation row stores normalised match keys (serial_key, name_key,
 * address_key, invoice_key, plus the digits-only id_number) so duplicate checks
 * are indexed GROUP BYs. A key is NULL when there is nothing meaningful to
 * compare, so blanks never count as duplicates.
 */
require_once __DIR__ . '/indigent_registry.php'; // indigent_province_canonical()

const BDM_PHASES = [1 => 'Phase 1', 2 => 'Phase 2', 3 => 'Phase 3', 4 => 'Phase 4'];

/** Import columns: field => [template header, accepted header aliases (lowercase letters/digits only)]. */
function bdm_install_columns(): array
{
    return [
        'reference_number' => ['ReferenceNumber', ['referencenumber', 'reference', 'referenceno', 'refno', 'ref', 'applicationreference', 'applicationnumber']],
        'first_name' => ['FirstName', ['firstname', 'firstnames', 'name', 'names', 'givenname']],
        'surname' => ['LastName', ['lastname', 'surname', 'familyname']],
        'full_name' => ['BeneficiaryName', ['beneficiaryname', 'beneficiary', 'fullname', 'nameandsurname', 'applicantname']],
        'id_number' => ['IDNumber', ['idnumber', 'idno', 'saidnumber', 'identitynumber', 'rsaidnumber', 'beneficiaryid', 'beneficiaryidnumber']],
        'contact_number' => ['CellPhoneNumber', ['cellphonenumber', 'cellphone', 'cellnumber', 'phone', 'phonenumber', 'contactnumber', 'mobile']],
        'address' => ['Address', ['address', 'physicaladdress', 'streetaddress', 'installationaddress', 'residentialaddress']],
        'addr_number' => ['FlatOrBldOrFarmnumber', ['flatorbldorfarmnumber', 'housenumber', 'standnumber', 'erfnumber']],
        'addr_name' => ['FlatOrBldOrFarmName', ['flatorbldorfarmname']],
        'addr_street_no' => ['StreetnumberOrWardnumber', ['streetnumberorwardnumber', 'streetnumber']],
        'addr_street' => ['StreetnameOrLocalmunicipality', ['streetnameorlocalmunicipality', 'streetname', 'street']],
        'addr_suburb' => ['SuburbOrDistrictmunicipality', ['suburbordistrictmunicipality', 'suburb', 'village', 'section']],
        'town' => ['Town', ['town', 'townorcity', 'city', 'area']],
        // Registry files carry Province2 (where the household is) and Province (postal); prefer Province2.
        'province' => ['Province', ['province2', 'province']],
        'addr_province' => ['Province', ['province']],
        'district' => ['District_Municipality', ['districtmunicipality', 'district']],
        'local_municipality' => ['Local_Municipality', ['localmunicipality', 'municipality', 'localmunicipalityname']],
        'serial_number' => ['serial_number', ['serialnumber', 'stbserial', 'stbserialnumber', 'decoderserial', 'decoderserialnumber', 'settopboxserial', 'boxserial', 'serial', 'serialno']],
        'dish_serial' => ['antenna_dish_serial', ['antennadishserial', 'dishserial', 'antennaserial', 'dishserialnumber']],
        'box_type' => ['box_type', ['boxtype', 'stbtype', 'devicetype']],
        'installer_name' => ['installer_name', ['installername', 'installer', 'technician', 'technicianname']],
        'installation_company' => ['InstallationCompany', ['installationcompany', 'installingcompany', 'company', 'serviceprovider', 'contractor', 'installercompany']],
        'task_id' => ['installationTaskID', ['installationtaskid', 'taskid', 'jobnumber', 'jobcard', 'jobcardnumber']],
        'installed_on' => ['InstallationDate', ['installationdate', 'dateinstalled', 'installeddate', 'installdate', 'dateofinstallation']],
        'status' => ['InstallationStatus', ['installationstatus', 'status']],
        'invoice_number' => ['InvoiceNumber', ['invoicenumber', 'invoiceno', 'invoice', 'invoiceref', 'invoicereference']],
        'invoice_amount' => ['InvoiceAmount', ['invoiceamount', 'amount', 'invoicevalue', 'invoicetotal', 'cost']],
        'invoice_date' => ['InvoiceDate', ['invoicedate', 'dateinvoiced']],
    ];
}

/**
 * Reads an uploaded CSV or Excel file as rows (header first). CSV is streamed
 * with its delimiter detected; .xlsx is streamed row by row too
 * (bdm_xlsx_stream_rows), so very large workbooks don't run out of memory.
 * Used by the BDM imports (Progress Report, Approvals, Procurement, Issued Stock).
 */
function bdm_progress_read_rows(array $file, ?string &$error): ?iterable
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $error = in_array($file['error'] ?? 0, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
            ? 'The file is larger than the ' . number_format(upload_limit_bytes() / 1048576) . ' MB upload limit — split it into smaller files, or save it as CSV.'
            : 'Please choose a CSV or Excel (.xlsx) file to import.';
        return null;
    }
    $ext = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
    if ($ext === 'xlsx') {
        $zip = new ZipArchive();
        if ($zip->open($file['tmp_name']) !== true) {
            $error = 'Could not open the file as an Excel (.xlsx) workbook. Save it as .xlsx or CSV and try again.';
            return null;
        }
        $zip->close();
        return bdm_skip_blank_lead(bdm_xlsx_stream_rows($file['tmp_name']));
    }
    if ($ext !== 'csv' && $ext !== 'txt') {
        return read_import_rows($file, $error, true);
    }
    $fh = fopen($file['tmp_name'], 'r');
    // The delimiter is judged on the first non-blank line (a file may start with empty lines).
    $first = '';
    for ($i = 0; $i < 50 && ($line = fgets($fh)) !== false; $i++) {
        if (trim(str_replace([',', ';', "\t", '"'], '', $line)) !== '') {
            $first = $line;
            break;
        }
    }
    rewind($fh);
    $counts = [',' => substr_count($first, ','), ';' => substr_count($first, ';'), "\t" => substr_count($first, "\t")];
    $delim = array_search(max($counts), $counts, true);
    return bdm_skip_blank_lead((function () use ($fh, $delim) {
        // No escape character: standard CSV (as Excel writes it) only doubles quotes, and PHP's default
        // backslash escape would break values ending in "\" such as Windows folder paths.
        while (($r = fgetcsv($fh, 0, $delim, '"', '')) !== false) {
            yield $r;
        }
        fclose($fh);
    })());
}

/**
 * Drops the empty rows at the top of a file, so the first row a caller sees is its first real row
 * (normally the header). Keys stay the rows' 0-based positions in the file, for accurate row numbers.
 */
function bdm_skip_blank_lead(iterable $rows): \Generator
{
    $started = false;
    foreach ($rows as $k => $r) {
        if (!$started && count(array_filter((array)$r, fn($v) => trim((string)$v) !== '')) === 0) {
            continue;
        }
        $started = true;
        yield $k => $r;
    }
}

/** Streams the first worksheet of an .xlsx as rows (header first) — see xlsx_stream_rows() in includes/functions.php. */
function bdm_xlsx_stream_rows(string $path): \Generator
{
    yield from xlsx_stream_rows($path);
}

/** Lowercase letters/digits only — how headers are compared. */
function bdm_header_key(string $h): string
{
    return strtolower(preg_replace('/[^a-z0-9]/i', '', preg_replace('/^\xEF\xBB\xBF/', '', $h)));
}

/** Maps a file's header row to field => column index. */
function bdm_install_map_header(array $header): array
{
    $keys = array_map(fn($h) => bdm_header_key((string)$h), $header);
    $map = [];
    foreach (bdm_install_columns() as $field => [, $aliases]) {
        foreach ($aliases as $alias) {
            $i = array_search($alias, $keys, true);
            if ($i !== false && !in_array($i, $map, true)) {
                $map[$field] = $i;
                break;
            }
        }
    }
    return $map;
}

/** Normalised match keys. Each returns null when there is nothing to compare. */
function bdm_key_serial(?string $v): ?string
{
    $k = strtoupper(preg_replace('/[^a-z0-9]/i', '', (string)$v));
    return strlen($k) >= 4 && !preg_match('/^0+$/', $k) ? substr($k, 0, 80) : null;
}
function bdm_key_name(?string $v): ?string
{
    $k = trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9 ]/', ' ', strtolower((string)$v))));
    return strlen($k) >= 3 && strpos($k, ' ') !== false ? substr($k, 0, 190) : null; // needs a first name and a surname
}
function bdm_key_address(?string $v): ?string
{
    $k = trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9 ]/', ' ', strtolower((string)$v))));
    return strlen($k) >= 6 ? substr($k, 0, 190) : null;
}
function bdm_key_invoice(?string $v): ?string
{
    $k = strtoupper(preg_replace('/[^a-z0-9]/i', '', (string)$v));
    return $k !== '' && !preg_match('/^0+$/', $k) ? substr($k, 0, 80) : null;
}

/**
 * Turns one file row into a bdm_installations record, or returns a reason it
 * can't be imported. Returns [record|null, reason|null, warnings[]].
 */
function bdm_install_row(array $row, array $map): array
{
    $get = fn(string $f) => isset($map[$f]) ? trim((string)($row[$map[$f]] ?? '')) : '';
    $cut = fn(string $v, int $n) => $v === '' ? null : mb_substr($v, 0, $n);
    $warn = [];

    $first = $get('first_name');
    $last = $get('surname');
    $full = $get('full_name') !== '' ? $get('full_name') : trim("$first $last");
    $id = preg_replace('/\D/', '', $get('id_number'));
    if ($id !== '' && strlen($id) !== 13) {
        $warn[] = 'ID number is not 13 digits';
    }
    $serial = $get('serial_number');
    if ($full === '' && $id === '' && $serial === '') {
        return [null, 'no beneficiary name, ID number or serial number', []];
    }

    $address = $get('address');
    if ($address === '') {
        $address = implode(', ', array_filter([
            trim($get('addr_number') . ' ' . $get('addr_name')),
            trim($get('addr_street_no') . ' ' . $get('addr_street')),
            $get('addr_suburb'),
        ], fn($v) => $v !== ''));
    }
    $installed = $get('installed_on') !== '' ? parse_import_date_or_serial($get('installed_on')) : null;
    if ($get('installed_on') !== '' && !$installed) {
        $warn[] = 'installation date not recognised';
    }
    $invoiceDate = $get('invoice_date') !== '' ? parse_import_date_or_serial($get('invoice_date')) : null;
    // Amounts: "R 1 200,50" and "1.200,50" use a decimal comma; "1,200.50" a thousands comma.
    $amountRaw = str_replace([' ', "\u{A0}", 'R', 'r'], '', $get('invoice_amount'));
    if (preg_match('/^-?\d+,\d{1,2}$/', $amountRaw) || preg_match('/^-?\d{1,3}(\.\d{3})+,\d{1,2}$/', $amountRaw)) {
        $amountRaw = str_replace(['.', ','], ['', '.'], $amountRaw);
    } else {
        $amountRaw = str_replace(',', '', $amountRaw);
    }
    $amount = $amountRaw !== '' && is_numeric($amountRaw) ? round((float)$amountRaw, 2) : null;
    if ($amountRaw !== '' && $amount === null) {
        $warn[] = 'invoice amount is not a number';
    }
    $province = $get('province') !== '' ? $get('province') : $get('addr_province');

    $rec = [
        'reference_number' => $cut($get('reference_number'), 50),
        'first_name' => $cut($first, 100), 'surname' => $cut($last, 100), 'full_name' => mb_substr($full, 0, 200),
        'id_number' => $cut($id, 20), 'contact_number' => $cut($get('contact_number'), 30),
        'address' => $cut($address, 400),
        'province' => $cut(indigent_province_canonical($province) ?? $province, 50),
        'district' => $cut($get('district'), 150), 'local_municipality' => $cut($get('local_municipality'), 150), 'town' => $cut($get('town'), 150),
        'serial_number' => $cut($serial, 80), 'dish_serial' => $cut($get('dish_serial'), 80), 'box_type' => $cut($get('box_type'), 80),
        'installer_name' => $cut($get('installer_name'), 150), 'installation_company' => $cut($get('installation_company'), 150),
        'task_id' => $cut($get('task_id'), 80), 'installed_on' => $installed, 'status' => $cut($get('status'), 50),
        'invoice_number' => $cut($get('invoice_number'), 80), 'invoice_amount' => $amount, 'invoice_date' => $invoiceDate,
        'serial_key' => bdm_key_serial($serial), 'dish_key' => bdm_key_serial($get('dish_serial')), 'name_key' => bdm_key_name($full),
        'address_key' => bdm_key_address($address), 'invoice_key' => bdm_key_invoice($get('invoice_number')),
    ];
    return [$rec, null, $warn];
}

/** "Limpopo › Sekhukhune District Municipality › Elias Motsoaledi", or '' for no area. */
function bdm_area_label(?array $area): string
{
    return $area ? implode(' › ', array_filter([$area['province'] ?? null, $area['district'] ?? null, $area['local'] ?? null])) : '';
}

/**
 * Applies an import area (from indigent_import_area()) to one installation:
 * a blank province / district / local municipality is filled in from the
 * area, and a row whose location lies outside it is refused.
 * Returns [record, null] or [null, reason]. Names are compared leniently
 * ("Sekhukhune" = "Sekhukhune District Municipality").
 */
function bdm_install_apply_area(array $rec, array $area): array
{
    if (!$area['province']) {
        return [$rec, null];
    }
    $outside = fn(string $what, string $value) => [null, "$what \"$value\" is outside the import area (" . bdm_area_label($area) . ')'];
    if ($rec['province'] === null) {
        $rec['province'] = $area['province'];
    } elseif ($rec['province'] !== $area['province']) {
        return $outside('province', $rec['province']);
    }
    if ($area['district']) {
        if ($rec['district'] === null) {
            $rec['district'] = $area['district'];
        } elseif (sa_municipality_key($rec['district']) !== sa_municipality_key($area['district'])) {
            return $outside('district', $rec['district']);
        }
    }
    if ($area['local']) {
        if ($rec['local_municipality'] === null) {
            $rec['local_municipality'] = $area['local'];
        } elseif (sa_municipality_key($rec['local_municipality']) !== sa_municipality_key($area['local'])) {
            return $outside('local municipality', $rec['local_municipality']);
        }
    }
    return [$rec, null];
}

/**
 * Deletes a phase's installations inside an area (the whole phase when the
 * area is blank) — used by an import in "replace" mode. Returns the count.
 */
function bdm_install_delete_area(PDO $pdo, int $phase, array $area): int
{
    return $pdo->exec('DELETE FROM bdm_installations WHERE phase = ' . $phase . ' AND ' . bdm_area_condition($pdo, $area));
}

/**
 * SQL condition (on bdm_installations, optional table alias) for "inside this
 * area" ('1 = 1' for no area). District and local municipality names are
 * matched leniently, as on import: the spellings actually stored for the
 * province are compared with sa_municipality_key() and listed exactly.
 */
function bdm_area_condition(PDO $pdo, ?array $area, string $alias = ''): string
{
    if (!$area || !$area['province']) {
        return '1 = 1';
    }
    $a = $alias !== '' ? $alias . '.' : '';
    $sql = "{$a}province = " . $pdo->quote($area['province']);
    foreach (['district' => 'district', 'local' => 'local_municipality'] as $key => $col) {
        if (!$area[$key]) {
            continue;
        }
        $s = $pdo->prepare("SELECT DISTINCT $col FROM bdm_installations WHERE province = ? AND $col IS NOT NULL");
        $s->execute([$area['province']]);
        $want = sa_municipality_key($area[$key]);
        $names = array_filter($s->fetchAll(PDO::FETCH_COLUMN), fn($v) => sa_municipality_key((string)$v) === $want);
        if (!$names) {
            return '0 = 1';
        }
        $sql .= " AND {$a}$col IN (" . implode(',', array_map([$pdo, 'quote'], $names)) . ')';
    }
    return $sql;
}

/**
 * The area chosen in a filter (GET province / district_municipality /
 * local_municipality). An inconsistent choice is narrowed back to the part
 * that is valid, so a stale link still shows something sensible.
 */
function bdm_area_from_request(array $q): array
{
    $p = trim((string)($q['province'] ?? ''));
    $d = trim((string)($q['district_municipality'] ?? ''));
    $l = trim((string)($q['local_municipality'] ?? ''));
    return indigent_import_area($p, $d, $l) ?? indigent_import_area($p, $d, '') ?? indigent_import_area($p, '', '')
        ?? ['province' => null, 'district' => null, 'local' => null];
}

/**
 * The five duplicate checks: key column, label, and what a match means.
 * 'id' uses id_number directly (digits only, at least 6 digits).
 */
function bdm_dup_checks(): array
{
    return [
        'serial' => ['col' => 'serial_key', 'label' => 'Serial numbers', 'what' => 'The same set-top box serial number on more than one installation.'],
        'id' => ['col' => 'id_number', 'label' => 'ID numbers', 'what' => 'The same beneficiary ID number on more than one installation.'],
        'name' => ['col' => 'name_key', 'label' => 'Beneficiary names', 'what' => 'The same beneficiary full name on more than one installation (may include different people with the same name).'],
        'address' => ['col' => 'address_key', 'label' => 'Addresses', 'what' => 'More than one installation at the same address.'],
        'invoice' => ['col' => 'invoice_key', 'label' => 'Invoices', 'what' => 'The same invoice number claimed on more than one installation.'],
    ];
}

/** SQL condition for "this row's key belongs to a duplicate group" (across all phases). */
function bdm_dup_condition(string $check, string $alias = 'i'): string
{
    $col = bdm_dup_checks()[$check]['col'];
    $valid = $check === 'id' ? "CHAR_LENGTH($col) >= 6" : "$col IS NOT NULL";
    return "$alias.$col IN (SELECT $col FROM bdm_installations WHERE $valid GROUP BY $col HAVING COUNT(*) > 1)";
}

/**
 * Groups and records for one check. Duplicates are always found across all
 * installations; with a scope (SQL condition, e.g. a phase and area), only
 * groups with at least one installation in that scope are counted.
 */
function bdm_dup_summary(PDO $pdo, string $check, string $scope = ''): array
{
    $col = bdm_dup_checks()[$check]['col'];
    $valid = $check === 'id' ? "CHAR_LENGTH($col) >= 6" : "$col IS NOT NULL";
    $having = $scope !== '' ? " AND SUM($scope) > 0" : '';
    $r = $pdo->query("SELECT COUNT(*) grp, COALESCE(SUM(n), 0) recs, COALESCE(SUM(phases > 1), 0) cross_phase
                      FROM (SELECT COUNT(*) n, COUNT(DISTINCT phase) phases FROM bdm_installations WHERE $valid GROUP BY $col HAVING COUNT(*) > 1$having) g")->fetch();
    return array_map('intval', $r);
}

/** One page of duplicate groups for a check: [groups (key, n, phases), total groups]. */
function bdm_dup_groups(PDO $pdo, string $check, string $scope, int $limit, int $offset): array
{
    $col = bdm_dup_checks()[$check]['col'];
    $valid = $check === 'id' ? "CHAR_LENGTH($col) >= 6" : "$col IS NOT NULL";
    $having = 'COUNT(*) > 1' . ($scope !== '' ? " AND SUM($scope) > 0" : '');
    $total = (int)$pdo->query("SELECT COUNT(*) FROM (SELECT 1 FROM bdm_installations WHERE $valid GROUP BY $col HAVING $having) g")->fetchColumn();
    $groups = $pdo->query("SELECT $col k, COUNT(*) n, GROUP_CONCAT(DISTINCT phase ORDER BY phase) phases
                           FROM bdm_installations WHERE $valid GROUP BY $col HAVING $having
                           ORDER BY n DESC, k LIMIT $limit OFFSET $offset")->fetchAll();
    return [$groups, $total];
}

/** The installations in the given duplicate groups, grouped by key. */
function bdm_dup_records(PDO $pdo, string $check, array $keys): array
{
    if (!$keys) {
        return [];
    }
    $col = bdm_dup_checks()[$check]['col'];
    $s = $pdo->prepare("SELECT * FROM bdm_installations WHERE $col IN (" . implode(',', array_fill(0, count($keys), '?')) . ") ORDER BY $col, phase, installed_on, id");
    $s->execute(array_values($keys));
    $out = [];
    foreach ($s->fetchAll() as $r) {
        $out[$r[$col]][] = $r;
    }
    return $out;
}
