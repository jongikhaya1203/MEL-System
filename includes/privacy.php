<?php
/**
 * POPIA controls for personal information (beneficiary names, ID numbers,
 * contact details, addresses, GPS, photos and signatures).
 *
 *  - Purpose limitation: only PII_ROLES can open beneficiary records
 *    (indigent list/view/print/files); others get 403.
 *  - Minimisation in lists: ID and phone numbers are masked (last digits only)
 *    unless an admin/manager clicks "Show full numbers", which is logged.
 *  - Accountability: every view of a full record, print, photo/signature open,
 *    reveal and export of personal information is written to pii_access_log
 *    (append-only), shown on Admin > Audit Trail.
 *  - Consent: indigent_applications.popia_consent_at/_by, captured on the form.
 *  - Retention: site_settings.pii_retention_months; Admin > Privacy (POPIA)
 *    anonymises applications past it, or one on a data subject's request,
 *    and scrubs their earlier values from the audit trail.
 */

/** Roles that may see beneficiary personal information (portal roles act as their base role). */
const PII_ROLES = ['admin', 'manager', 'field_worker', 'indigent_capturer'];

/** Roles that may unmask ID/phone numbers in lists. */
const PII_REVEAL_ROLES = ['admin', 'manager'];

/** Default retention period for beneficiary applications, in months, until set under Admin > Privacy. */
const PII_DEFAULT_RETENTION_MONTHS = 60;

function can_view_pii(): bool
{
    $u = current_user();
    return $u !== null && in_array($u['role'], PII_ROLES, true);
}

function require_pii_access(): void
{
    require_role(PII_ROLES);
}

/**
 * Records access to personal information. $action: view, print, file, reveal, export, erase.
 * Never throws: logging must not break the page, but a failure is written to the PHP error log.
 */
function pii_log(PDO $pdo, string $action, string $subject, ?int $recordId = null, ?int $count = null, ?string $detail = null): void
{
    try {
        $query = $_GET;
        unset($query['reveal']);
        $detail = $detail ?? ($query ? http_build_query($query) : null);
        $pdo->prepare('INSERT INTO pii_access_log (user_id, action, subject, record_id, record_count, detail, request, ip_address) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([current_user()['id'] ?? null, $action, $subject, $recordId, $count, $detail === null ? null : mb_substr($detail, 0, 500),
                mb_substr(($_SERVER['REQUEST_METHOD'] ?? 'CLI') . ' ' . ($_SERVER['SCRIPT_NAME'] ?? ''), 0, 255), $_SERVER['REMOTE_ADDR'] ?? null]);
    } catch (Throwable $e) {
        error_log('pii_log failed: ' . $e->getMessage());
    }
}

/**
 * True when this page shows full ID/phone numbers (?reveal=1 by an admin/manager).
 * The first call on a page logs the reveal against $subject.
 */
function pii_revealed(?PDO $pdo = null, string $subject = ''): bool
{
    static $logged = false;
    $u = current_user();
    $on = !empty($_GET['reveal']) && $u !== null && in_array($u['role'], PII_REVEAL_ROLES, true);
    if ($on && !$logged && $pdo !== null) {
        $logged = true;
        pii_log($pdo, 'reveal', $subject ?: basename((string)($_SERVER['SCRIPT_NAME'] ?? '')));
    }
    return $on;
}

/** "Show full numbers" / "Mask numbers" link keeping the page's other query parameters (admin/manager only). */
function pii_reveal_toggle(): string
{
    $u = current_user();
    if ($u === null || !in_array($u['role'], PII_REVEAL_ROLES, true)) {
        return '';
    }
    $q = $_GET;
    $on = !empty($q['reveal']);
    if ($on) {
        unset($q['reveal']);
    } else {
        $q['reveal'] = 1;
    }
    $url = strtok((string)($_SERVER['REQUEST_URI'] ?? ''), '?') . ($q ? '?' . http_build_query($q) : '');
    return ' <a class="hint" style="font-weight:400;" href="' . e($url) . '" title="' . ($on ? 'Hide full ID and phone numbers again' : 'Show full ID and phone numbers (recorded in the audit trail)') . '">'
        . ($on ? '(mask)' : '(show full)') . '</a>';
}

/** Keeps the last $keep characters of a value, masking the rest: "•••••••••2082". */
function pii_mask(?string $value, int $keep = 4): string
{
    $value = trim((string)$value);
    if ($value === '') {
        return '';
    }
    $len = mb_strlen($value);
    return $len <= $keep ? str_repeat('•', $len) : str_repeat('•', $len - $keep) . mb_substr($value, -$keep);
}

/** An ID number for a list: masked unless revealed. */
function pii_id(?string $idNumber): string
{
    return pii_revealed() ? (string)$idNumber : pii_mask($idNumber, 4);
}

/** A phone number for a list: masked unless revealed. */
function pii_phone(?string $phone): string
{
    return pii_revealed() ? (string)$phone : pii_mask($phone, 3);
}

/** Retention period in months (Admin > Privacy). */
function pii_retention_months(PDO $pdo): int
{
    try {
        $m = (int)$pdo->query('SELECT pii_retention_months FROM site_settings WHERE id = 1')->fetchColumn();
    } catch (Throwable $e) {
        $m = 0;
    }
    return $m > 0 ? $m : PII_DEFAULT_RETENTION_MONTHS;
}

/**
 * Columns erased when an application is anonymised: column => value written.
 * Kept: reference, province/district/municipality/village, household and income
 * figures, declarations, grant and installation fields — what the programme's
 * statistics need, and none of which identifies the person on its own.
 */
function indigent_anonymise_columns(): array
{
    $null = ['id_number', 'latitude', 'longitude', 'household_photo_filename', 'physical_address', 'signature_filename', 'initials', 'title',
        'cell_phone', 'alt_phone', 'email', 'race', 'disability', 'employer_name', 'work_phone', 'postal_code', 'postal_code2',
        'addr_unit_number', 'addr_building_name', 'addr_street_number', 'addr_street_name', 'addr_suburb', 'addr_town', 'addr_province',
        'affidavit', 'affidavit_path', 'payslip', 'payslip_path', 'proof_of_address', 'proof_of_address_path', 'tv_license', 'tv_license_path',
        'date_of_death', 'source_row', 'data_issues'];
    return ['first_name' => '[erased]', 'surname' => '[erased]'] + array_fill_keys($null, null);
}

/**
 * Anonymises beneficiary applications: erases the personal columns above, deletes
 * their photo and signature files, and replaces their earlier values in the audit
 * trail with an "erased" marker (the audit trail would otherwise keep the very
 * data being erased). One audit row per application records that it was
 * anonymised, by whom and why. Returns the number anonymised.
 *
 * @param int[] $ids
 */
function indigent_anonymise(PDO $pdo, array $ids, string $reason, int $userId): int
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) {
        return 0;
    }
    $in = implode(',', $ids);
    $files = $pdo->query("SELECT household_photo_filename, signature_filename FROM indigent_applications WHERE id IN ($in) AND anonymised_at IS NULL")->fetchAll(PDO::FETCH_NUM);

    $set = [];
    $params = [];
    foreach (indigent_anonymise_columns() as $col => $val) {
        $set[] = "`$col` = ?";
        $params[] = $val;
    }
    $pdo->beginTransaction();
    try {
        // The row-level audit trigger would log the old values, so it is skipped here and one
        // value-free "anonymised" row per application is written instead.
        $pdo->exec("SET @audit_bulk = 'erase', @anon_at = NOW()");
        $s = $pdo->prepare('UPDATE indigent_applications SET ' . implode(', ', $set) . ", anonymised_at = @anon_at, anonymised_by = ? WHERE id IN ($in) AND anonymised_at IS NULL");
        $s->execute(array_merge($params, [$userId]));
        $n = $s->rowCount();
        $pdo->exec('SET @audit_bulk = NULL');

        $marker = $pdo->quote(json_encode(['_erased' => date('Y-m-d H:i:s')]));
        $pdo->exec('SET @audit_erase = 1');
        $pdo->exec("UPDATE data_audit_log SET changes = $marker WHERE table_name = 'indigent_applications' AND record_id IN ('" . implode("','", $ids) . "')");
        $pdo->exec('SET @audit_erase = NULL');
        $pdo->prepare("INSERT INTO data_audit_log (table_name, record_id, action, changes, user_id, ip_address, request)
                       SELECT 'indigent_applications', id, 'update', ?, ?, @audit_ip, @audit_request FROM indigent_applications WHERE id IN ($in) AND anonymised_by = ? AND anonymised_at = @anon_at")
            ->execute([json_encode(['_anonymised' => [null, mb_substr($reason, 0, 255)]]), $userId, $userId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $pdo->exec('SET @audit_bulk = NULL, @audit_erase = NULL');
        throw $e;
    }

    // Files go only after the database change is committed.
    foreach ($files as $pair) {
        foreach ($pair as $f) {
            if ($f && is_file(INDIGENT_STORAGE_DIR . basename($f))) {
                @unlink(INDIGENT_STORAGE_DIR . basename($f));
            }
        }
    }
    pii_log($pdo, 'erase', 'indigent_applications', count($ids) === 1 ? $ids[0] : null, $n, $reason);
    return $n;
}
