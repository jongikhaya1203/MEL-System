<?php
/**
 * BDM Reconciliation (bdm/reconciliation.php) — follows every serial through
 * the BDM registers:
 *   procured  (bdm_procurement, Procurement)
 *   issued    (bdm_issued, Issued Stock)
 *   installed (bdm_installations, Progress Report imports and Approvals)
 * and, for information, whether it is still in Stock on Hand (assets in stock).
 *
 * Set-top boxes are followed by STB serial through all three stages; dishes by
 * antenna/dish serial through issued and installed (procurement files carry
 * no dish serials). Serials are compared by their normalised keys, so
 * "STB-0001", "stb 0001" and "STB0001" are the same box.
 *
 * Each serial gets a category from which stages it reached (e.g. "110" =
 * procured and issued, not installed) plus cross-checks: a phase mismatch
 * between stages, a different beneficiary ID at issue and at installation,
 * and the same serial more than once in one register.
 */
require_once __DIR__ . '/bdm_progress.php';

/** Item types: stages => [table, key column, serial column, phase column, beneficiary ID column]. */
function bdm_recon_types(): array
{
    return [
        'stb' => ['label' => 'Set-top boxes', 'serial' => 'STB serial', 'stages' => [
            'procured' => ['bdm_procurement', 'stb_key', 'stb_serial', 'phase', null],
            'issued' => ['bdm_issued', 'stb_key', 'stb_serial', 'phase', 'id_key'],
            'installed' => ['bdm_installations', 'serial_key', 'serial_number', 'phase', 'id_number'],
        ], 'stock' => "SELECT serial_key k FROM assets WHERE status = 'in_stock' AND serial_key IS NOT NULL"],
        'dish' => ['label' => 'Dishes', 'serial' => 'Antenna/dish serial', 'stages' => [
            'issued' => ['bdm_issued', 'dish_key', 'dish_serial', 'phase', 'id_key'],
            'installed' => ['bdm_installations', 'dish_key', 'dish_serial', 'phase', 'id_number'],
        ], 'stock' => null],
    ];
}

/**
 * Categories by stage code (procured, issued, installed as 1/0):
 * code => [label, what it means, status: good | warning | serious | critical | info].
 */
function bdm_recon_categories(string $type): array
{
    if ($type === 'dish') {
        return [
            '011' => ['Issued and installed', 'Issued and then installed — reconciled.', 'good'],
            '010' => ['Issued, not yet installed', 'Issued to an installer but no installation recorded yet.', 'warning'],
            '001' => ['Installed without an issue record', 'Installed, but never recorded as issued.', 'serious'],
        ];
    }
    return [
        '111' => ['Fully reconciled', 'Procured, issued and installed.', 'good'],
        '100' => ['Procured, not yet issued', 'Procured but not issued — it should be in stock.', 'info'],
        '110' => ['Issued, not yet installed', 'Issued to an installer but no installation recorded yet.', 'warning'],
        '101' => ['Installed without an issue record', 'Procured and installed, but never recorded as issued.', 'serious'],
        '011' => ['Installed, never procured', 'Issued and installed, but not in any procurement file.', 'serious'],
        '010' => ['Issued, never procured', 'Issued, but not in any procurement file and not installed.', 'serious'],
        '001' => ['Installed only', 'Installed, with no procurement or issue record.', 'critical'],
    ];
}

/** Cross-checks: key => [label, SQL on the recon table, what it means]. */
function bdm_recon_checks(): array
{
    return [
        'phase' => ['Phase mismatch', 'r.phase_lo <> r.phase_hi', 'The serial is recorded under different phases in different registers.'],
        'beneficiary' => ['Different beneficiary', 'r.iss_id IS NOT NULL AND r.inst_id IS NOT NULL AND r.iss_id <> r.inst_id', 'Issued against one ID number but installed at a different one.'],
        'repeat' => ['Repeated in a register', '(r.procured > 1 OR r.issued > 1 OR r.installed > 1)', 'The same serial appears more than once in Procurement, Issued Stock or installations.'],
    ];
}

/**
 * Builds the temporary table recon (one row per serial key) for an item type:
 * k, procured / issued / installed (record counts), in_stock, phases (bitmask
 * of phases seen), phase_lo / phase_hi, iss_id / inst_id, code.
 */
function bdm_recon_build(PDO $pdo, string $type): void
{
    $t = bdm_recon_types()[$type];
    $parts = [];
    foreach (['procured', 'issued', 'installed'] as $stage) {
        if (!isset($t['stages'][$stage])) {
            continue;
        }
        [$table, $key, , $phase, $idCol] = $t['stages'][$stage];
        $parts[] = "SELECT $key k, " . ($stage === 'procured' ? 1 : 0) . ' p, ' . ($stage === 'issued' ? 1 : 0) . ' i, ' . ($stage === 'installed' ? 1 : 0) . " n, 0 s,
                    $phase ph, " . ($stage === 'issued' && $idCol ? $idCol : 'NULL') . ' iid, ' . ($stage === 'installed' && $idCol ? "IF(CHAR_LENGTH($idCol) >= 6, $idCol, NULL)" : 'NULL') . " nid
                    FROM $table WHERE $key IS NOT NULL";
    }
    if ($t['stock']) {
        $parts[] = "SELECT k, 0, 0, 0, 1, NULL, NULL, NULL FROM ({$t['stock']}) st";
    }
    $pdo->exec('DROP TEMPORARY TABLE IF EXISTS recon');
    $pdo->exec("CREATE TEMPORARY TABLE recon (
                    k VARCHAR(100) NOT NULL PRIMARY KEY, procured INT NOT NULL, issued INT NOT NULL, installed INT NOT NULL, in_stock INT NOT NULL,
                    phases TINYINT NOT NULL, phase_lo TINYINT NULL, phase_hi TINYINT NULL, iss_id VARCHAR(20) NULL, inst_id VARCHAR(20) NULL,
                    code CHAR(3) NOT NULL, KEY (code)) ENGINE=InnoDB");
    $pdo->exec('INSERT INTO recon
                SELECT k, SUM(p), SUM(i), SUM(n), SUM(s), COALESCE(BIT_OR(1 << (ph - 1)), 0), MIN(ph), MAX(ph), MIN(iid), MIN(nid),
                       CONCAT(SUM(p) > 0, SUM(i) > 0, SUM(n) > 0)
                FROM (' . implode(' UNION ALL ', $parts) . ') u GROUP BY k HAVING SUM(p) + SUM(i) + SUM(n) > 0');
}

/** The first records of each stage for the given keys: [stage => [key => [records]]]. */
function bdm_recon_details(PDO $pdo, string $type, array $keys): array
{
    $out = [];
    if (!$keys) {
        return $out;
    }
    $in = implode(',', array_map([$pdo, 'quote'], $keys));
    $t = bdm_recon_types()[$type]['stages'];
    $sql = [
        'procured' => fn($c) => "SELECT {$c[1]} k, {$c[2]} serial, phase, supplier, source_file, source_org FROM bdm_procurement WHERE {$c[1]} IN ($in) ORDER BY id",
        'issued' => fn($c) => "SELECT {$c[1]} k, {$c[2]} serial, phase, distribution_number, issue_date, installer_name, id_number, install_status, source_org FROM bdm_issued WHERE {$c[1]} IN ($in) ORDER BY id",
        'installed' => fn($c) => "SELECT {$c[1]} k, {$c[2]} serial, phase, full_name, id_number, installed_on, agency, province, local_municipality, installer_name
                                  FROM bdm_installations WHERE {$c[1]} IN ($in) ORDER BY id",
    ];
    foreach ($t as $stage => $c) {
        foreach ($pdo->query($sql[$stage]($c))->fetchAll() as $r) {
            $out[$stage][$r['k']][] = $r;
        }
    }
    return $out;
}

/** One-line summaries of a stage's records, as shown in the table and the CSV. */
function bdm_recon_describe(string $stage, array $recs): string
{
    if (!$recs) {
        return '';
    }
    $r = $recs[0];
    $s = match ($stage) {
        'procured' => 'Phase ' . $r['phase'] . ($r['source_org'] ? ' by ' . $r['source_org'] : '') . ($r['supplier'] ? ', ' . $r['supplier'] : '') . ($r['source_file'] ? ' (' . $r['source_file'] . ')' : ''),
        'issued' => 'Phase ' . $r['phase'] . ($r['distribution_number'] ? ', ' . $r['distribution_number'] : '') . ($r['issue_date'] ? ' on ' . format_date($r['issue_date']) : '')
            . ($r['installer_name'] ? ' to ' . $r['installer_name'] : '') . ($r['id_number'] ? ' · ID ' . $r['id_number'] : '')
            . ($r['install_status'] === 'installed' ? ' · reported installed' : ' · reported not installed') . ($r['source_org'] ? ' (' . $r['source_org'] . ')' : ''),
        'installed' => 'Phase ' . $r['phase'] . ($r['full_name'] !== '' ? ', ' . $r['full_name'] : '') . ($r['id_number'] ? ' · ID ' . $r['id_number'] : '')
            . ($r['installed_on'] ? ' on ' . format_date($r['installed_on']) : '') . ($r['local_municipality'] || $r['province'] ? ' · ' . implode(', ', array_filter([$r['local_municipality'], $r['province']])) : '')
            . ($r['agency'] ? ' (' . $r['agency'] . ')' : ''),
    };
    return $s . (count($recs) > 1 ? ' + ' . (count($recs) - 1) . ' more' : '');
}
