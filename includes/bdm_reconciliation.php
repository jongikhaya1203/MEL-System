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
        // Dish serials are procured in USAASA procurement files (antenna_dish_serial_number).
        'dish' => ['label' => 'Dishes', 'serial' => 'Antenna/dish serial', 'stages' => [
            'procured' => ['bdm_procurement', 'dish_key', 'dish_serial', 'phase', null],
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
    // Set-top boxes and dishes both go procured -> issued -> installed.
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

/** Cross-checks: key => [label, SQL on the reconciliation table (alias r), what it means]. */
function bdm_recon_checks(): array
{
    return [
        'payment' => ['Approved or paid, not fully reconciled', "(r.pay_approved + r.paid) > 0 AND r.code <> '111'",
            'An installation with this serial is approved for payment or paid, but the serial is missing from Procurement or Issued Stock.'],
        'phase' => ['Phase mismatch', 'r.phase_lo <> r.phase_hi', 'The serial is recorded under different phases in different registers.'],
        'beneficiary' => ['Different beneficiary', 'r.iss_id IS NOT NULL AND r.inst_id IS NOT NULL AND r.iss_id <> r.inst_id', 'Issued against one ID number but installed at a different one.'],
        'repeat' => ['Repeated in a register', '(r.procured > 1 OR r.issued > 1 OR r.installed > 1)', 'The same serial appears more than once in Procurement, Issued Stock or installations.'],
    ];
}

/**
 * What the reconciliation is built from, as a short string: when it differs from the one stored
 * with a build, the source data has changed (new imports, decisions, payments, stock) since.
 */
function bdm_recon_signature(PDO $pdo): string
{
    $parts = [];
    foreach (['bdm_procurement', 'bdm_issued'] as $t) {
        $parts[] = implode('.', $pdo->query("SELECT COUNT(*), COALESCE(MAX(id), 0) FROM $t")->fetch(PDO::FETCH_NUM));
    }
    $parts[] = implode('.', $pdo->query("SELECT COUNT(*), COALESCE(MAX(id), 0), COALESCE(SUM(payment_status = 'approved'), 0), COALESCE(SUM(payment_status = 'paid'), 0) FROM bdm_installations")->fetch(PDO::FETCH_NUM));
    $parts[] = (string)$pdo->query("SELECT COUNT(*) FROM assets WHERE status = 'in_stock'")->fetchColumn();
    return implode('|', $parts);
}

/** The current build of a type: ['gen' => int, 'built_at' => ?string, 'build_seconds' => ?int, 'signature' => ?string] (gen 0 = never built). */
function bdm_recon_meta(PDO $pdo, string $type): array
{
    $s = $pdo->prepare('SELECT * FROM bdm_recon_meta WHERE type = ?');
    $s->execute([$type]);
    return $s->fetch() ?: ['type' => $type, 'gen' => 0, 'built_at' => null, 'build_seconds' => null, 'signature' => null];
}

/** SQL source for the current build of a type, for "SELECT ... FROM {this} AND <conditions>". */
function bdm_recon_from(string $type, int $gen): string
{
    return "bdm_recon r WHERE r.type = '" . ($type === 'dish' ? 'dish' : 'stb') . "' AND r.gen = " . (int)$gen;
}

/**
 * Rebuilds the reconciliation for an item type into a new generation, then switches to it.
 * One INSERT ... SELECT groups the three registers' serials in a single pass (measured faster than
 * merging register by register with ON DUPLICATE KEY UPDATE), with larger sort/temporary buffers
 * for this session only. Returns seconds taken.
 */
function bdm_recon_rebuild(PDO $pdo, string $type, ?int $userId = null): int
{
    $t0 = time();
    $lock = $pdo->quote('mel_recon_' . $type);
    if ((int)$pdo->query("SELECT GET_LOCK($lock, 0)")->fetchColumn() !== 1) {
        throw new RuntimeException('A rebuild of this reconciliation is already running. Wait for it to finish.');
    }
    try {
        $signature = bdm_recon_signature($pdo);
        $gen = (int)$pdo->query("SELECT COALESCE(MAX(gen), 0) + 1 FROM bdm_recon WHERE type = " . $pdo->quote($type))->fetchColumn();
        $gen = max($gen, bdm_recon_meta($pdo, $type)['gen'] + 1);
        $T = bdm_recon_types()[$type];
        $q = $pdo->quote($type);
        // One row per register record: p/i/n = which register, s = in stock, pa/pd = payment approved/paid.
        $parts = [];
        foreach ($T['stages'] as $stage => [$table, $key, , $phase, $idCol]) {
            $parts[] = "SELECT $key k, " . ($stage === 'procured' ? 1 : 0) . ' p, ' . ($stage === 'issued' ? 1 : 0) . ' i, ' . ($stage === 'installed' ? 1 : 0) . " n, 0 s,
                        $phase ph, " . ($stage === 'issued' && $idCol ? $idCol : 'NULL') . ' iid, '
                . ($stage === 'installed' && $idCol ? "IF(CHAR_LENGTH($idCol) >= 6, $idCol, NULL)" : 'NULL') . ' nid, '
                . ($stage === 'installed' ? "payment_status = 'approved' pa, payment_status = 'paid' pd" : '0 pa, 0 pd') . "
                        FROM $table WHERE $key IS NOT NULL";
        }
        if ($T['stock']) {
            $parts[] = "SELECT k, 0, 0, 0, 1, NULL, NULL, NULL, 0, 0 FROM ({$T['stock']}) st";
        }
        // Bigger in-memory buffers for this one grouping (this session only); best effort.
        foreach (['sort_buffer_size' => 64 * 1048576, 'tmp_table_size' => 512 * 1048576, 'max_heap_table_size' => 512 * 1048576] as $var => $val) {
            try {
                $pdo->exec("SET SESSION $var = $val");
            } catch (PDOException $e) {
            }
        }
        $pdo->exec("INSERT INTO bdm_recon (type, gen, k, procured, issued, installed, in_stock, phases, phase_lo, phase_hi, iss_id, inst_id, pay_approved, paid, code)
                    SELECT $q, $gen, k, SUM(p), SUM(i), SUM(n), SUM(s), COALESCE(BIT_OR(1 << (ph - 1)), 0), MIN(ph), MAX(ph), MIN(iid), MIN(nid), SUM(pa), SUM(pd),
                           CONCAT(SUM(p) > 0, SUM(i) > 0, SUM(n) > 0)
                    FROM (" . implode(' UNION ALL ', $parts) . ') u GROUP BY k HAVING SUM(p) + SUM(i) + SUM(n) > 0');
        $secs = time() - $t0;
        $pdo->prepare('INSERT INTO bdm_recon_meta (type, gen, built_at, build_seconds, signature, built_by) VALUES (?, ?, NOW(), ?, ?, ?)
                       ON DUPLICATE KEY UPDATE gen = VALUES(gen), built_at = VALUES(built_at), build_seconds = VALUES(build_seconds), signature = VALUES(signature), built_by = VALUES(built_by)')
            ->execute([$type, $gen, $secs, $signature, $userId]);
        // Old generations go in chunks, after the switch, so readers are never left without data.
        do {
            $n = $pdo->exec("DELETE FROM bdm_recon WHERE type = $q AND gen < $gen LIMIT 50000");
        } while ($n > 0);
        return time() - $t0;
    } finally {
        $pdo->query("SELECT RELEASE_LOCK($lock)")->fetchAll();
    }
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
            . ($r['installer_name'] ? ' to ' . $r['installer_name'] : '') . ($r['id_number'] ? ' · ID ' . (function_exists('pii_id') ? pii_id($r['id_number']) : $r['id_number']) : '')
            . ($r['install_status'] === 'installed' ? ' · reported installed' : ' · reported not installed') . ($r['source_org'] ? ' (' . $r['source_org'] . ')' : ''),
        'installed' => 'Phase ' . $r['phase'] . ($r['full_name'] !== '' ? ', ' . $r['full_name'] : '') . ($r['id_number'] ? ' · ID ' . (function_exists('pii_id') ? pii_id($r['id_number']) : $r['id_number']) : '')
            . ($r['installed_on'] ? ' on ' . format_date($r['installed_on']) : '') . ($r['local_municipality'] || $r['province'] ? ' · ' . implode(', ', array_filter([$r['local_municipality'], $r['province']])) : '')
            . ($r['agency'] ? ' (' . $r['agency'] . ')' : ''),
    };
    return $s . (count($recs) > 1 ? ' + ' . (count($recs) - 1) . ' more' : '');
}
