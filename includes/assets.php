<?php
/**
 * BDM > Stock on Hand — shared helpers for the asset register (bdm/assets.php),
 * capture form (bdm/asset_form.php), setup (bdm/asset_setup.php), import and export.
 *
 * Locations always come from the SA municipal reference list (province > district >
 * local municipality); a named site (asset_locations) is optional. Stock on hand is
 * every asset with status 'in_stock'.
 */

/** Who may capture / edit assets, import, and manage setup (setup also needs super admin). */
const ASSET_CAPTURE_ROLES = ['admin', 'manager', 'field_worker', 'indigent_capturer', 'planner'];
const ASSET_MANAGE_ROLES = ['admin', 'manager'];

function asset_conditions(): array
{
    return ['new' => 'New', 'damaged' => 'Damaged', 'for_repair' => 'For repair'];
}

function asset_statuses(): array
{
    return ['in_stock' => 'In stock', 'issued' => 'Issued / installed', 'written_off' => 'Written off'];
}

/** Asset types as a flat list in tree order, each with 'depth' and 'path' ("Parent › Child"). */
function asset_types_tree(PDO $pdo, bool $activeOnly = true): array
{
    $rows = $pdo->query('SELECT * FROM asset_types' . ($activeOnly ? ' WHERE is_active = 1' : '') . ' ORDER BY sort_order, name')->fetchAll();
    $byParent = [];
    foreach ($rows as $r) {
        $byParent[(int)$r['parent_id']][] = $r;
    }
    $out = [];
    $walk = function (int $parent, int $depth, string $path) use (&$walk, &$out, $byParent) {
        foreach ($byParent[$parent] ?? [] as $r) {
            $r['depth'] = $depth;
            $r['path'] = $path === '' ? $r['name'] : $path . ' › ' . $r['name'];
            $out[] = $r;
            $walk((int)$r['id'], $depth + 1, $r['path']);
        }
    };
    $walk(0, 0, '');
    // Types whose parent is inactive/missing still show, at the top level.
    $seen = array_column($out, 'id');
    foreach ($rows as $r) {
        if (!in_array($r['id'], $seen, true)) {
            $r['depth'] = 0;
            $r['path'] = $r['name'];
            $out[] = $r;
        }
    }
    return $out;
}

function asset_products(PDO $pdo, bool $activeOnly = true): array
{
    return $pdo->query('SELECT p.*, t.name AS type_name FROM asset_products p JOIN asset_types t ON t.id = p.asset_type_id'
        . ($activeOnly ? ' WHERE p.is_active = 1' : '') . ' ORDER BY t.sort_order, p.name')->fetchAll();
}

function asset_locations_list(PDO $pdo, bool $activeOnly = true): array
{
    return $pdo->query('SELECT * FROM asset_locations' . ($activeOnly ? ' WHERE is_active = 1' : '') . ' ORDER BY province, district, local_municipality, name')->fetchAll();
}

/** Next asset tag, e.g. AST-2026-000042. */
function asset_next_tag(PDO $pdo): string
{
    $prefix = 'AST-' . date('Y') . '-';
    $s = $pdo->prepare('SELECT asset_tag FROM assets WHERE asset_tag LIKE ? ORDER BY id DESC LIMIT 1');
    $s->execute([$prefix . '%']);
    $last = $s->fetchColumn();
    $n = $last ? (int)substr($last, strlen($prefix)) + 1 : 1;
    return $prefix . str_pad((string)$n, 6, '0', STR_PAD_LEFT);
}

/** Canonical serial number: trimmed, internal whitespace removed, upper-case. '' when blank. */
function asset_clean_serial(string $s): string
{
    return strtoupper(preg_replace('/\s+/', '', trim($s)));
}

/** Duplicate-check key: letters and digits only ("SN-0001" = "sn 0001" = "SN0001"); matches assets.serial_key. */
function asset_serial_key(string $s): string
{
    return preg_replace('/[^A-Z0-9]/', '', strtoupper($s));
}

/** The asset already holding this serial (ignoring punctuation / spacing), or null. */
function asset_find_by_serial(PDO $pdo, string $serial, ?int $exceptId = null): ?array
{
    $key = asset_serial_key($serial);
    if ($key === '') {
        return null;
    }
    $s = $pdo->prepare('SELECT id, asset_tag, serial_number FROM assets WHERE serial_key = ?' . ($exceptId ? ' AND id <> ' . (int)$exceptId : ''));
    $s->execute([$key]);
    return $s->fetch() ?: null;
}

/**
 * Validates an asset (array of form/import values) and returns [clean values, errors].
 * Keys: product_id, serial_number, serial_capture_method, asset_condition, status, province, district,
 * local_municipality, location_id, location_detail, latitude, longitude, notes, captured_by_name, captured_on.
 * The asset type always follows the product.
 */
function asset_validate(PDO $pdo, array $in, ?int $editingId = null): array
{
    $errors = [];
    $v = fn($k) => trim((string)($in[$k] ?? ''));
    $out = [];

    $s = $pdo->prepare('SELECT id, asset_type_id, is_active FROM asset_products WHERE id = ?');
    $s->execute([(int)$v('product_id')]);
    $product = $s->fetch();
    if (!$product) {
        $errors[] = 'Choose a product from the catalogue.';
    } else {
        $out['product_id'] = (int)$product['id'];
        $out['asset_type_id'] = (int)$product['asset_type_id'];
    }

    $serial = asset_clean_serial($v('serial_number'));
    if ($serial !== '' && mb_strlen($serial) > 100) {
        $errors[] = 'Serial number is longer than 100 characters.';
    }
    if ($serial !== '' && ($dup = asset_find_by_serial($pdo, $serial, $editingId))) {
        $errors[] = "Serial number $serial is already captured as asset {$dup['asset_tag']}" . ($dup['serial_number'] !== $serial ? " (as {$dup['serial_number']})" : '') . '.';
    }
    $out['serial_number'] = $serial !== '' ? $serial : null;
    $out['serial_capture_method'] = in_array($v('serial_capture_method'), ['manual', 'scanned', 'import'], true) ? $v('serial_capture_method') : 'manual';

    $out['asset_condition'] = array_key_exists($v('asset_condition'), asset_conditions()) ? $v('asset_condition') : null;
    if ($out['asset_condition'] === null) {
        $errors[] = 'Choose the condition (New, Damaged or For repair).';
    }
    $out['status'] = array_key_exists($v('status'), asset_statuses()) ? $v('status') : 'in_stock';

    $out['province'] = $v('province');
    $out['district'] = $v('district');
    $out['local_municipality'] = $v('local_municipality');
    if (!sa_validate_municipality($out['province'], $out['district'], $out['local_municipality'])) {
        $errors[] = 'Choose a valid province, district and municipality.';
    }
    $out['location_id'] = null;
    if ((int)$v('location_id') > 0) {
        $l = $pdo->prepare('SELECT id, province, district, local_municipality FROM asset_locations WHERE id = ?');
        $l->execute([(int)$v('location_id')]);
        $loc = $l->fetch();
        if (!$loc) {
            $errors[] = 'The chosen site no longer exists.';
        } elseif ($loc['province'] !== $out['province'] || $loc['district'] !== $out['district'] || $loc['local_municipality'] !== $out['local_municipality']) {
            $errors[] = 'The chosen site is not in the selected municipality.';
        } else {
            $out['location_id'] = (int)$loc['id'];
        }
    }
    $out['location_detail'] = $v('location_detail') !== '' ? mb_substr($v('location_detail'), 0, 255) : null;

    foreach (['latitude' => [-90, 90], 'longitude' => [-180, 180]] as $k => [$min, $max]) {
        $raw = str_replace(',', '.', $v($k));
        if ($raw === '') {
            $out[$k] = null;
        } elseif (!is_numeric($raw) || (float)$raw < $min || (float)$raw > $max) {
            $errors[] = ucfirst($k) . ' must be a number between ' . $min . ' and ' . $max . '.';
            $out[$k] = null;
        } else {
            $out[$k] = round((float)$raw, 7);
        }
    }
    if (($out['latitude'] === null) !== ($out['longitude'] === null)) {
        $errors[] = 'Capture both latitude and longitude, or neither.';
    }

    $out['notes'] = $v('notes') !== '' ? $v('notes') : null;
    $out['captured_by_name'] = mb_substr($v('captured_by_name'), 0, 150);
    if ($out['captured_by_name'] === '') {
        $errors[] = 'Enter who captured the asset.';
    }
    $date = parse_import_date_or_serial($v('captured_on'));
    if ($date === null || $date > date('Y-m-d')) {
        $errors[] = 'Enter a valid capture date (not in the future).';
    }
    $out['captured_on'] = $date;
    return [$out, $errors];
}

/** Inserts a validated asset; returns its id. */
function asset_insert(PDO $pdo, array $a, int $userId): int
{
    $a['asset_tag'] = asset_next_tag($pdo);
    $a['captured_by_user'] = $userId;
    $cols = array_keys($a);
    $pdo->prepare('INSERT INTO assets (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')')
        ->execute(array_values($a));
    return (int)$pdo->lastInsertId();
}

function asset_update(PDO $pdo, int $id, array $a, int $userId): void
{
    $a['updated_by'] = $userId;
    $set = implode(', ', array_map(fn($c) => "$c = ?", array_keys($a)));
    $pdo->prepare("UPDATE assets SET $set WHERE id = ?")->execute([...array_values($a), $id]);
}

/** Register filters from the request, and the matching WHERE clause (alias a). */
function asset_filters(array $in): array
{
    $f = [
        'province' => in_array($in['province'] ?? '', sa_provinces(), true) ? $in['province'] : '',
        'district' => trim((string)($in['district'] ?? '')),
        'local' => trim((string)($in['local'] ?? '')),
        'type' => (int)($in['type'] ?? 0),
        'product' => (int)($in['product'] ?? 0),
        'condition' => array_key_exists($in['condition'] ?? '', asset_conditions()) ? $in['condition'] : '',
        'status' => array_key_exists($in['status'] ?? '', asset_statuses()) ? $in['status'] : '',
        'from' => parse_import_date((string)($in['from'] ?? '')) ?? '',
        'to' => parse_import_date((string)($in['to'] ?? '')) ?? '',
        'q' => trim((string)($in['q'] ?? '')),
        'audit' => in_array($in['audit'] ?? '', ['never', 'due', 'not_found', 'recent'], true) ? $in['audit'] : '',
    ];
    if ($f['province'] === '') {
        $f['district'] = '';
    }
    if ($f['district'] === '') {
        $f['local'] = '';
    }
    return $f;
}

function asset_where(PDO $pdo, array $f): array
{
    $w = [];
    $p = [];
    foreach (['province' => 'a.province', 'district' => 'a.district', 'local' => 'a.local_municipality', 'condition' => 'a.asset_condition', 'status' => 'a.status'] as $k => $col) {
        if ($f[$k] !== '') {
            $w[] = "$col = ?";
            $p[] = $f[$k];
        }
    }
    if ($f['type'] > 0) {
        // A type includes its sub-types.
        $ids = asset_type_descendants($pdo, $f['type']);
        $w[] = 'a.asset_type_id IN (' . implode(',', array_map('intval', $ids)) . ')';
    }
    if ($f['product'] > 0) {
        $w[] = 'a.product_id = ?';
        $p[] = $f['product'];
    }
    if ($f['from'] !== '') {
        $w[] = 'a.captured_on >= ?';
        $p[] = $f['from'];
    }
    if ($f['to'] !== '') {
        $w[] = 'a.captured_on <= ?';
        $p[] = $f['to'];
    }
    $due = (int)ASSET_AUDIT_DUE_DAYS;
    if ($f['audit'] === 'never') {
        $w[] = 'a.last_audited_on IS NULL';
    } elseif ($f['audit'] === 'due') {
        $w[] = "(a.last_audited_on IS NULL OR a.last_audited_on < CURDATE() - INTERVAL $due DAY OR a.last_audit_outcome = 'not_found')";
    } elseif ($f['audit'] === 'not_found') {
        $w[] = "a.last_audit_outcome = 'not_found'";
    } elseif ($f['audit'] === 'recent') {
        $w[] = "a.last_audited_on >= CURDATE() - INTERVAL $due DAY AND a.last_audit_outcome <> 'not_found'";
    }
    if ($f['q'] !== '') {
        $w[] = '(a.serial_number LIKE ? OR a.asset_tag LIKE ? OR a.captured_by_name LIKE ? OR a.location_detail LIKE ?)';
        $like = '%' . $f['q'] . '%';
        array_push($p, $like, $like, $like, $like);
    }
    return [$w ? 'WHERE ' . implode(' AND ', $w) : '', $p];
}

/** A type id plus all of its descendants. */
function asset_type_descendants(PDO $pdo, int $typeId): array
{
    $all = $pdo->query('SELECT id, parent_id FROM asset_types')->fetchAll();
    $ids = [$typeId];
    do {
        $added = false;
        foreach ($all as $t) {
            if ($t['parent_id'] !== null && in_array((int)$t['parent_id'], $ids, true) && !in_array((int)$t['id'], $ids, true)) {
                $ids[] = (int)$t['id'];
                $added = true;
            }
        }
    } while ($added);
    return $ids;
}

// ---------------------------------------------------------------------------
// Asset audits
// ---------------------------------------------------------------------------

/** An audit is due when an asset has never been audited, or not for this many days. */
const ASSET_AUDIT_DUE_DAYS = 90;

function asset_audit_outcomes(): array
{
    return ['confirmed' => 'Location confirmed', 'location_changed' => 'Location changed', 'not_found' => 'Not found'];
}

/** Finds an asset by serial number (ignoring spaces / punctuation / case) or by asset tag, with its product and site. */
function asset_find_by_code(PDO $pdo, string $code): ?array
{
    $code = trim($code);
    if ($code === '') {
        return null;
    }
    $sql = asset_select_sql('WHERE a.serial_key = ? OR a.asset_tag = ?') . ' LIMIT 1';
    $s = $pdo->prepare($sql);
    $s->execute([asset_serial_key($code), strtoupper($code)]);
    return $s->fetch() ?: null;
}

/** An asset's audits, newest first. */
function asset_audit_history(PDO $pdo, int $assetId, int $limit = 20): array
{
    $s = $pdo->prepare('SELECT au.*, pl.name AS prev_site, nl.name AS new_site FROM asset_audits au
                        LEFT JOIN asset_locations pl ON pl.id = au.prev_location_id
                        LEFT JOIN asset_locations nl ON nl.id = au.new_location_id
                        WHERE au.asset_id = ? ORDER BY au.audited_at DESC, au.id DESC LIMIT ' . (int)$limit);
    $s->execute([$assetId]);
    return $s->fetchAll();
}

/**
 * Validates and records an audit of $asset. $in holds: outcome, asset_condition, province, district,
 * local_municipality, location_id, location_detail (used when the location changed), latitude,
 * longitude (GPS at the audit), auditor_name, audited_on, notes, serial_capture_method.
 * Updates the asset (location / condition / GPS / last audit). Returns errors ([] on success).
 */
function asset_record_audit(PDO $pdo, array $asset, array $in, int $userId): array
{
    $v = fn($k) => trim((string)($in[$k] ?? ''));
    $errors = [];
    $outcome = array_key_exists($v('outcome'), asset_audit_outcomes()) ? $v('outcome') : null;
    if (!$outcome) {
        $errors[] = 'Say whether the asset is at its recorded location, has moved, or was not found.';
    }
    $condition = array_key_exists($v('asset_condition'), asset_conditions()) ? $v('asset_condition') : $asset['asset_condition'];
    $auditor = mb_substr($v('auditor_name'), 0, 150);
    if ($auditor === '') {
        $errors[] = 'Enter who carried out the audit.';
    }
    $date = parse_import_date_or_serial($v('audited_on'));
    if ($date === null || $date > date('Y-m-d')) {
        $errors[] = 'Enter a valid audit date (not in the future).';
    }
    $lat = str_replace(',', '.', $v('latitude'));
    $lng = str_replace(',', '.', $v('longitude'));
    $gps = null;
    if ($lat !== '' || $lng !== '') {
        if (!is_numeric($lat) || !is_numeric($lng) || abs((float)$lat) > 90 || abs((float)$lng) > 180) {
            $errors[] = 'GPS must be a valid latitude and longitude.';
        } else {
            $gps = [round((float)$lat, 7), round((float)$lng, 7)];
        }
    }

    // Where the asset is now.
    $new = ['province' => $asset['province'], 'district' => $asset['district'], 'local_municipality' => $asset['local_municipality'],
        'location_id' => $asset['location_id'], 'location_detail' => $asset['location_detail']];
    if ($outcome === 'location_changed') {
        $new = ['province' => $v('province'), 'district' => $v('district'), 'local_municipality' => $v('local_municipality'),
            'location_id' => (int)$v('location_id') ?: null, 'location_detail' => $v('location_detail') !== '' ? mb_substr($v('location_detail'), 0, 255) : null];
        if (!sa_validate_municipality($new['province'], $new['district'], $new['local_municipality'])) {
            $errors[] = 'Choose the new province, district and municipality.';
        }
        if ($new['location_id']) {
            $l = $pdo->prepare('SELECT province, district, local_municipality FROM asset_locations WHERE id = ?');
            $l->execute([$new['location_id']]);
            $site = $l->fetch();
            if (!$site || $site['province'] !== $new['province'] || $site['district'] !== $new['district'] || $site['local_municipality'] !== $new['local_municipality']) {
                $errors[] = 'The chosen site is not in the new municipality.';
            }
        }
        if ($new['province'] === $asset['province'] && $new['district'] === $asset['district'] && $new['local_municipality'] === $asset['local_municipality']
            && (int)$new['location_id'] === (int)$asset['location_id'] && (string)$new['location_detail'] === (string)$asset['location_detail'] && !$gps) {
            $errors[] = 'You said the location changed but nothing differs — change the location, capture GPS, or choose "Location confirmed".';
        }
    }
    if ($errors) {
        return $errors;
    }

    $pdo->beginTransaction();
    $pdo->prepare(
        'INSERT INTO asset_audits (asset_id, audited_on, auditor_name, audited_by_user, serial_capture_method, outcome,
            prev_province, prev_district, prev_local, prev_location_id, prev_location_detail, prev_latitude, prev_longitude, prev_condition,
            new_province, new_district, new_local, new_location_id, new_location_detail, new_condition, latitude, longitude, notes)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $asset['id'], $date, $auditor, $userId, $v('serial_capture_method') === 'scanned' ? 'scanned' : 'manual', $outcome,
        $asset['province'], $asset['district'], $asset['local_municipality'], $asset['location_id'], $asset['location_detail'], $asset['latitude'], $asset['longitude'], $asset['asset_condition'],
        $outcome === 'not_found' ? null : $new['province'], $outcome === 'not_found' ? null : $new['district'], $outcome === 'not_found' ? null : $new['local_municipality'],
        $outcome === 'not_found' ? null : $new['location_id'], $outcome === 'not_found' ? null : $new['location_detail'], $outcome === 'not_found' ? null : $condition,
        $gps[0] ?? null, $gps[1] ?? null, $v('notes') !== '' ? $v('notes') : null,
    ]);

    // Bring the asset record up to date: it always shows the latest known state.
    $set = ['last_audited_on' => $date, 'last_audit_outcome' => $outcome, 'last_audited_by' => $auditor, 'updated_by' => $userId];
    if ($outcome !== 'not_found') {
        $set['asset_condition'] = $condition;
        if ($outcome === 'location_changed') {
            $set += $new;
            $set['latitude'] = $gps[0] ?? null;   // the old coordinates no longer apply
            $set['longitude'] = $gps[1] ?? null;
        } elseif ($gps && $asset['latitude'] === null) {
            $set['latitude'] = $gps[0];          // confirmed in place: fill in GPS if it was missing
            $set['longitude'] = $gps[1];
        }
    }
    $cols = implode(', ', array_map(fn($c) => "$c = ?", array_keys($set)));
    $pdo->prepare("UPDATE assets SET $cols WHERE id = ?")->execute([...array_values($set), $asset['id']]);
    $pdo->commit();
    return [];
}

/** Audit state of an asset for display: ['label', 'badge class', 'due' bool]. */
function asset_audit_state(array $a): array
{
    if (!$a['last_audited_on']) {
        return ['Never audited', 'badge-progress', true];
    }
    $days = (int)floor((time() - strtotime($a['last_audited_on'])) / 86400);
    if ($a['last_audit_outcome'] === 'not_found') {
        return ['Not found ' . format_date($a['last_audited_on']), 'badge-overdue', true];
    }
    return [format_date($a['last_audited_on']) . ($days > ASSET_AUDIT_DUE_DAYS ? ' (due)' : ''), $days > ASSET_AUDIT_DUE_DAYS ? 'badge-progress' : 'badge-closed', $days > ASSET_AUDIT_DUE_DAYS];
}

/** A header row normalised for matching: lower case, letters and digits only ("Serial Number" = "serial_number" = "serialnumber"). */
function asset_import_norm_header(array $row): array
{
    return array_map(fn($h) => strtolower(preg_replace('/[^a-z0-9]/i', '', preg_replace('/^\xEF\xBB\xBF/', '', (string)$h))), $row);
}

/**
 * Picks the sheet and header row of an import file (bdm/asset_import.php): the row, within the first
 * 10 of any sheet, holding the most known column names, so title rows, blank rows or a PivotTable
 * sheet in front of the data don't break the import. $sheets: [sheet name => rows] (one '' sheet
 * for a CSV). Returns ['sheet' => name, 'at' => row index, 'score' => matching columns,
 * 'pivot' => whether a PivotTable summary was seen]. A score under 3 means no usable header.
 */
function asset_import_pick_sheet(array $sheets): array
{
    $known = array_map(fn($c) => strtolower(preg_replace('/[^a-z0-9]/i', '', $c)), asset_export_columns());
    $best = ['score' => 0, 'sheet' => array_key_first($sheets), 'at' => 0, 'pivot' => false];
    foreach ($sheets as $name => $rows) {
        foreach (array_slice($rows, 0, 15, true) as $i => $r) {
            if ($i < 10) {
                $score = count(array_intersect(array_unique(asset_import_norm_header($r)), $known));
                if ($score > $best['score']) {
                    [$best['score'], $best['sheet'], $best['at']] = [$score, $name, $i];
                }
            }
            foreach ($r as $cell) {
                if (preg_match('/^(Row Labels|Column Labels|Grand Total|(Count|Sum|Average) of )/i', trim((string)$cell))) {
                    $best['pivot'] = true;
                }
            }
        }
    }
    return $best;
}

/** Export / import column layout (import matches these headers by name). */
function asset_export_columns(): array
{
    return [
        'Asset Tag', 'Asset Type', 'Product SKU', 'Product', 'Serial Number', 'Serial Captured By', 'Condition', 'Status',
        'Province', 'District', 'Municipality', 'Site', 'Location Detail', 'Latitude', 'Longitude',
        'Captured By', 'Date Captured', 'Notes', 'Last Audited', 'Last Audit Outcome', 'Last Audited By',
    ];
}

/** SELECT used by the register, export and stock queries. */
function asset_select_sql(string $where): string
{
    return "SELECT a.*, t.name AS type_name, p.sku, p.name AS product_name, l.name AS site_name, u.full_name AS user_name
            FROM assets a
            JOIN asset_types t ON t.id = a.asset_type_id
            JOIN asset_products p ON p.id = a.product_id
            LEFT JOIN asset_locations l ON l.id = a.location_id
            JOIN users u ON u.id = a.captured_by_user
            $where";
}

function asset_export_row(array $a): array
{
    return [
        $a['asset_tag'], $a['type_name'], $a['sku'], $a['product_name'], $a['serial_number'],
        ['manual' => 'Typed', 'scanned' => 'Scanned', 'import' => 'Imported'][$a['serial_capture_method']] ?? '',
        asset_conditions()[$a['asset_condition']] ?? $a['asset_condition'], asset_statuses()[$a['status']] ?? $a['status'],
        $a['province'], $a['district'], $a['local_municipality'], $a['site_name'], $a['location_detail'],
        $a['latitude'], $a['longitude'], $a['captured_by_name'], $a['captured_on'], $a['notes'],
        $a['last_audited_on'], asset_audit_outcomes()[$a['last_audit_outcome'] ?? ''] ?? '', $a['last_audited_by'],
    ];
}
