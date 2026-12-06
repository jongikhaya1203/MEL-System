<?php
/**
 * BDM > Approvals > Sentech against USAASA — gap analysis report (bdm/approvals_compare.php?view=report).
 *
 * Explains why USAASA does not agree with every Sentech approval: each Sentech approval row
 * (bdm_approval_rows of a Sentech file, decision not "rejected") is tested for the data
 * conditions that would stop USAASA approving it, and the rates in the boxes USAASA agreed
 * with are compared with the rates in the boxes it didn't ("lift"). Sentech-only boxes are
 * then given one most-likely reason each (a waterfall). The same tests, per installer, make
 * the installer watch list of poor submissions.
 *
 * Built from the stored comparison (bdm_approval_compare) and cached in bdm_report_cache
 * against the comparison's build time, so it is recomputed only after approval data changes.
 */
require_once __DIR__ . '/bdm_approvals.php';

/**
 * Tests on a Sentech approval row r: key => [label, SQL (true = problem), why USAASA would not agree].
 * s_shared / multi_box use the temporary tables made by bdm_appr_gap_temp().
 */
function bdm_appr_gap_flags(): array
{
    return [
        'declined' => ['Declined in Sentech\'s own workflow', "r.state LIKE 'Declin%'",
            'The row is in the Sentech approvals file but its State is "Declined": Sentech did not approve the task, so USAASA has nothing to confirm.'],
        'no_installer' => ['Installer not named', 'r.installer_name IS NULL',
            'Without the installer USAASA cannot hold anyone to account for the installation or verify the claim against the contract.'],
        's_shared' => ['STB serial used for more than one beneficiary', 'xs.k IS NOT NULL',
            'One set-top box cannot be installed in two households: USAASA pays it once at most and treats the rest as duplicate claims.'],
        'multi_box' => ['Beneficiary has more than one STB', 'xm.k IS NOT NULL',
            'The programme allows one subsidised installation per qualifying household (ID number).'],
        'miss_sc' => ['Smart card number missing', 'r.smartcard_key IS NULL',
            'The smart card ties the decoder to an active subscription; without it the installation cannot be verified as activated.'],
        'miss_lnb' => ['LNB serial missing', 'r.lnb_key IS NULL',
            'Without the LNB serial the satellite components cannot be traced to issued stock.'],
        'miss_dish' => ['Antenna/dish serial missing', 'r.dish_key IS NULL',
            'Without the dish serial the outdoor installation cannot be traced to issued stock.'],
        'bad_id' => ['ID number missing or invalid', "(r.id_number IS NULL OR r.exceptions LIKE '%ID number %')",
            'USAASA checks the beneficiary against the indigent register by ID number; an invalid ID cannot be matched.'],
        'no_date' => ['Completion date missing or unreadable', "(r.completed_on IS NULL OR r.exceptions LIKE '%Completion Date %')",
            'Without a completion date the installation cannot be placed in a claim period.'],
        'closed_before' => ['Closed before it was completed', "r.exceptions LIKE '%Closed At Date is before%'",
            'A task closed before its completion date shows the dates were back-filled or captured wrongly — a control red flag.'],
        'bad_phone' => ['Contact number missing or invalid', "(r.contact_number IS NULL OR r.exceptions LIKE '%Contact number %')",
            'USAASA verifies a sample of installations by calling beneficiaries; no valid number, no verification.'],
        'task_type' => ['Task type missing or generic', "(r.task_type IS NULL OR r.task_type = 'taskCompletionApproval')",
            'The task type should name the installation (DTH / DTT); a blank or workflow-step value hides what was installed.'],
        'any_exception' => ['Any exception on import', 'r.exception_count > 0',
            'The row failed at least one import check (mandatory field, ID, contact number, serial or date).'],
    ];
}

/** Reasons a Sentech-only box is given, in waterfall order: key => [label, explanation, owner]. */
const BDM_GAP_REASONS = [
    'declined' => ['Declined in Sentech\'s own workflow', 'Every Sentech row for the box has State "Declined" — it is not a Sentech approval at all and should not be in the Sentech approvals report.', 'Sentech'],
    'after_cutoff' => ['Completed after USAASA\'s file cut-off', 'Completed after the latest completion date in USAASA\'s file for the province — USAASA has not had the chance to approve it yet (timing, not disagreement).', 'USAASA'],
    'swap' => ['Beneficiary approved by USAASA under another STB', 'USAASA approved the same beneficiary ID or smart card with a different STB serial — a box swap or a serial captured wrongly by one of the two agencies.', 'Sentech / installer'],
    'shared' => ['STB serial used for more than one beneficiary', 'Sentech recorded the same STB serial against different beneficiaries — a duplicate claim or a placeholder serial.', 'Installer'],
    'incomplete' => ['Incomplete installation evidence', 'Smart card, LNB or dish serial or the completion date is missing — USAASA cannot verify the installation.', 'Installer'],
    'integrity' => ['Data-integrity failure', 'Invalid ID or contact number, task closed before completion, or another import exception.', 'Installer / Sentech'],
    'multi' => ['Beneficiary has more than one STB', 'The beneficiary ID appears with more than one STB serial at Sentech — one installation per household.', 'Installer'],
    'unexplained' => ['No data explanation', 'Nothing in the data explains why USAASA has not approved the box — needs USAASA\'s reason code.', 'USAASA / BDM office'],
];


/**
 * Finds the Sentech key sets the report needs and stores each in a small temporary table:
 *   tmp_gap_shared — STB serials Sentech recorded against more than one beneficiary ID;
 *   tmp_gap_multi  — beneficiary IDs Sentech recorded with more than one STB serial;
 *   tmp_gap_swap   — Sentech-only STB serials whose beneficiary ID or smart card USAASA approved under another STB.
 * Returns ['overlap' => [province => STB serials in more than one Sentech file of the province]].
 * The keys are found in PHP from one streamed read: grouping the approval rows in SQL is very slow on a
 * server with a small InnoDB buffer pool.
 */
function bdm_appr_gap_temp(PDO $pdo, ?int $phase): array
{
    @ini_set('memory_limit', '1024M');
    $pf = $phase !== null ? ' AND r.phase = ' . (int)$phase : '';
    $pk = $pdo->quote($phase === null ? 'any' : (string)$phase);
    $sOnly = array_fill_keys($pdo->query("SELECT k FROM bdm_approval_compare WHERE phase_key = $pk AND s > 0 AND u = 0")->fetchAll(PDO::FETCH_COLUMN), true);
    $batchProv = $pdo->query('SELECT id, province FROM bdm_approval_batches')->fetchAll(PDO::FETCH_KEY_PAIR);

    $buffered = $pdo->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    $stbId = $idStb = $stbBatch = $shared = $multi = $overlap = $candId = $candSc = [];
    try {
        $s = $pdo->query("SELECT r.stb_key, r.id_key, r.batch_id, r.smartcard_key FROM bdm_approval_rows r JOIN bdm_approval_batches b ON b.id = r.batch_id
                          WHERE b.agency = 'Sentech' AND r.decision <> 'rejected' AND r.stb_key IS NOT NULL$pf");
        while ([$stb, $id, $batch, $sc] = $s->fetch(PDO::FETCH_NUM)) {
            if (!isset($stbBatch[$stb])) {
                $stbBatch[$stb] = $batch;
            } elseif ($stbBatch[$stb] !== $batch && ($batchProv[$stbBatch[$stb]] ?? null) === ($batchProv[$batch] ?? null)) {
                $overlap[$stb] = $stbBatch[$stb];
            }
            if ($id !== null) {
                if (!isset($stbId[$stb])) {
                    $stbId[$stb] = $id;
                } elseif ($stbId[$stb] !== $id) {
                    $shared[$stb] = true;
                }
                if (!isset($idStb[$id])) {
                    $idStb[$id] = $stb;
                } elseif ($idStb[$id] !== $stb) {
                    $multi[$id] = true;
                }
            }
            if (isset($sOnly[$stb])) {
                if ($id !== null) {
                    $candId[$id][$stb] = true;
                }
                if ($sc !== null) {
                    $candSc[$sc][$stb] = true;
                }
            }
        }
        $s->closeCursor();
        unset($stbId, $idStb, $stbBatch);
        // USAASA approvals of the same beneficiary / smart card under another STB serial.
        $swap = [];
        $s = $pdo->query("SELECT r.stb_key, r.id_key, r.smartcard_key FROM bdm_approval_rows r JOIN bdm_approval_batches b ON b.id = r.batch_id
                          WHERE b.agency = 'USAASA' AND r.decision <> 'rejected' AND r.stb_key IS NOT NULL$pf");
        while ([$stb, $id, $sc] = $s->fetch(PDO::FETCH_NUM)) {
            foreach ([[$candId, $id], [$candSc, $sc]] as [$cand, $v]) {
                if ($v !== null && isset($cand[$v])) {
                    foreach ($cand[$v] as $sStb => $_) {
                        if ($sStb !== $stb) {
                            $swap[$sStb] = true;
                        }
                    }
                }
            }
        }
        $s->closeCursor();
    } finally {
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, $buffered);
    }

    bdm_appr_gap_temp_drop($pdo);
    foreach (['tmp_gap_shared' => [80, array_keys($shared)], 'tmp_gap_multi' => [20, array_keys($multi)], 'tmp_gap_swap' => [80, array_keys($swap)]] as $t => [$len, $keys]) {
        $pdo->exec("CREATE TEMPORARY TABLE $t (k VARCHAR($len) NOT NULL PRIMARY KEY)");
        foreach (array_chunk($keys, 500) as $chunk) {
            $pdo->exec("INSERT IGNORE INTO $t (k) VALUES " . implode(',', array_map(fn($k) => '(' . $pdo->quote((string)$k) . ')', $chunk)));
        }
    }
    $byProv = [];
    foreach ($overlap as $batch) {
        $p = $batchProv[$batch] ?? '?';
        $byProv[$p] = ($byProv[$p] ?? 0) + 1;
    }
    return ['overlap' => $byProv];
}

/** Drops the temporary tables. */
function bdm_appr_gap_temp_drop(PDO $pdo): void
{
    $pdo->exec('DROP TEMPORARY TABLE IF EXISTS tmp_gap_shared, tmp_gap_multi, tmp_gap_swap');
}

/** Latest completion date in USAASA's files, per province: the cut-off after which USAASA can't have approved a box yet. */
function bdm_appr_gap_cutoffs(PDO $pdo): array
{
    return $pdo->query("SELECT b.province, MAX(r.completed_on) FROM bdm_approval_batches b JOIN bdm_approval_rows r ON r.batch_id = b.id
                        WHERE b.agency = 'USAASA' AND r.decision <> 'rejected' GROUP BY b.province")->fetchAll(PDO::FETCH_KEY_PAIR);
}

/** Per reason (BDM_GAP_REASONS order, except "unexplained"), SQL testing a Sentech-only box's rows (grouped by STB serial). */
function bdm_appr_gap_reason_sql(PDO $pdo, array $cutoffs): array
{
    $cut = $cutoffs ? 'CASE b.province ' . implode(' ', array_map(fn($p, $d) => 'WHEN ' . $pdo->quote($p) . ' THEN ' . $pdo->quote((string)$d), array_keys($cutoffs), $cutoffs)) . ' END' : 'NULL';
    return [
        'declined' => "MIN(r.state LIKE 'Declin%')",
        'after_cutoff' => "COALESCE(MAX(r.completed_on > $cut), 0)",
        'swap' => 'MAX(xw.k IS NOT NULL)',
        'shared' => 'MAX(xs.k IS NOT NULL)',
        'incomplete' => 'MAX(r.smartcard_key IS NULL OR r.lnb_key IS NULL OR r.dish_key IS NULL OR r.completed_on IS NULL)',
        'integrity' => 'MAX(r.exception_count > 0)',
        'multi' => 'MAX(xm.k IS NOT NULL)',
    ];
}

/** SQL CASE naming the first reason that holds, over the columns of bdm_appr_gap_reason_sql() selected as x.<reason>. */
function bdm_appr_gap_reason_case(array $rs): string
{
    return 'CASE ' . implode(' ', array_map(fn($k) => "WHEN x.$k THEN '$k'", array_keys($rs))) . " ELSE 'unexplained' END";
}

/** The FROM clause over Sentech approval rows, with the comparison row and the temporary key tables. */
function bdm_appr_gap_from(PDO $pdo, ?int $phase): string
{
    $pk = $pdo->quote($phase === null ? 'any' : (string)$phase);
    return "bdm_approval_rows r JOIN bdm_approval_batches b ON b.id = r.batch_id
            LEFT JOIN bdm_approval_compare c ON c.phase_key = $pk AND c.k = r.stb_key
            LEFT JOIN tmp_gap_shared xs ON xs.k = r.stb_key LEFT JOIN tmp_gap_multi xm ON xm.k = r.id_key LEFT JOIN tmp_gap_swap xw ON xw.k = r.stb_key
            WHERE b.agency = 'Sentech' AND r.decision <> 'rejected'" . ($phase !== null ? ' AND r.phase = ' . (int)$phase : '');
}

/** Installer grouping key (names differ in case and spacing between files). */
const BDM_GAP_INSTALLER_KEY = "UPPER(TRIM(COALESCE(r.installer_name, '')))";

/**
 * Installer poor-submission score, 0 (clean) to 100: weighted share of the installer's Sentech rows with each problem.
 * key => weight; 'gap' is the share USAASA did not agree with (of the rows with an STB serial).
 */
const BDM_GAP_SCORE_WEIGHTS = ['gap' => 30, 'declined' => 20, 'any_exception' => 15, 's_shared' => 15, 'components' => 10, 'closed_before' => 5, 'multi_box' => 5];
const BDM_GAP_SCORE_LABELS = [
    'gap' => 'Not approved by USAASA', 'declined' => 'Declined tasks submitted', 'any_exception' => 'Import exceptions',
    's_shared' => 'STB serial on several beneficiaries', 'components' => 'Missing smart card / LNB / dish serial',
    'closed_before' => 'Closed before completed', 'multi_box' => 'Beneficiary with several STBs',
];
/** Installers with fewer Sentech rows than this are scored but not ranked on the watch list (too few to judge). */
const BDM_GAP_MIN_ROWS = 50;

/**
 * Lowest score of each band. Medium starts at about the programme-wide score (≈20 at the first run),
 * High at 1.5× and Critical at 2× it.
 */
const BDM_GAP_BANDS = ['Critical' => 40, 'High' => 30, 'Medium' => 20];

/** Band for a score: [label, badge class]. */
function bdm_appr_gap_band(float $score): array
{
    foreach (BDM_GAP_BANDS as $band => $min) {
        if ($score >= $min) {
            return [$band, 'badge-risk-' . strtolower($band)];
        }
    }
    return ['Low', 'badge-risk-low'];
}

/** Scores one installer row of the report (counts → rates → score, band). */
function bdm_appr_gap_score(array $i): array
{
    $rate = fn($k) => $i['n'] ? $i[$k] / $i['n'] : 0;
    $matched = $i['agreed'] + $i['gap'];
    $parts = [
        'gap' => $matched ? $i['gap'] / $matched : 0,
        'declined' => $rate('declined'), 'any_exception' => $rate('any_exception'), 's_shared' => $rate('s_shared'),
        'components' => $rate('components'), 'closed_before' => $rate('closed_before'), 'multi_box' => $rate('multi_box'),
    ];
    $score = 0;
    foreach (BDM_GAP_SCORE_WEIGHTS as $k => $w) {
        $score += $parts[$k] * $w;
    }
    // The problems that weigh most for this installer, for the "main issues" column.
    $contrib = [];
    foreach (BDM_GAP_SCORE_WEIGHTS as $k => $w) {
        $contrib[$k] = $parts[$k] * $w;
    }
    arsort($contrib);
    return $i + ['rates' => $parts, 'score' => round($score, 1), 'band' => bdm_appr_gap_band($score)[0], 'top' => array_keys(array_filter(array_slice($contrib, 0, 3, true), fn($v) => $v >= 1))];
}

/**
 * The whole report for a phase filter (null = any phase): returns [data, generated_at].
 * $builtAt is the comparison's build time: the cache is valid while it is unchanged.
 */
function bdm_appr_gap_report(PDO $pdo, ?int $phase, string $builtAt, bool $force = false): array
{
    $key = 'appr_gap_' . ($phase === null ? 'any' : $phase);
    if (!$force) {
        $s = $pdo->prepare('SELECT payload, created_at FROM bdm_report_cache WHERE cache_key = ?');
        $s->execute([$key]);
        if (($hit = $s->fetch()) && ($d = json_decode($hit['payload'], true)) && ($d['built_at'] ?? '') === $builtAt) {
            return [$d, $hit['created_at']];
        }
    }
    $lock = $pdo->quote('bdm_appr_gap_' . $key);
    $pdo->query("SELECT GET_LOCK($lock, 280)");
    try {
        $d = bdm_appr_gap_compute($pdo, $phase);
        $d['built_at'] = $builtAt;
        $now = date('Y-m-d H:i:s');
        $pdo->prepare('REPLACE INTO bdm_report_cache (cache_key, payload, created_at) VALUES (?, ?, ?)')
            ->execute([$key, json_encode($d, JSON_UNESCAPED_UNICODE), $now]);
        return [$d, $now];
    } finally {
        $pdo->query("SELECT RELEASE_LOCK($lock)");
    }
}

/** Runs the report's queries. */
function bdm_appr_gap_compute(PDO $pdo, ?int $phase): array
{
    $flags = bdm_appr_gap_flags();
    $pk = $pdo->quote($phase === null ? 'any' : (string)$phase);
    $keys = bdm_appr_gap_temp($pdo, $phase);
    $from = bdm_appr_gap_from($pdo, $phase);
    $d = ['phase' => $phase, 'flags' => array_map(fn($f) => [$f[0], $f[2]], $flags), 'file_overlap' => $keys['overlap']];

    // 1. One pass over the Sentech rows: per province x installer x result, every flag counted.
    $sel = '';
    foreach ($flags as $k => [, $sql]) {
        $sel .= ", SUM($sql) $k";
    }
    $sel .= ', SUM(r.smartcard_key IS NULL OR r.lnb_key IS NULL OR r.dish_key IS NULL) components';
    $rows = $pdo->query("SELECT b.province prov, " . BDM_GAP_INSTALLER_KEY . " ik, MIN(r.installer_name) iname,
                                CASE WHEN c.k IS NULL THEN 'n' WHEN c.u > 0 THEN 'a' ELSE 'g' END st, COUNT(*) n $sel
                         FROM $from GROUP BY prov, ik, st")->fetchAll();
    $fkeys = array_merge(array_keys($flags), ['components']);
    $blank = array_fill_keys(array_merge(['n'], $fkeys), 0);
    $byStatus = ['a' => $blank, 'g' => $blank, 'n' => $blank];
    $prov = $inst = [];
    foreach ($rows as $r) {
        foreach (array_merge(['n'], $fkeys) as $k) {
            $byStatus[$r['st']][$k] += (int)$r[$k];
        }
        $p = $r['prov'];
        $prov[$p] ??= ['n' => 0, 'agreed' => 0, 'gap' => 0, 'no_serial' => 0] + array_fill_keys($fkeys, 0);
        $ik = $r['ik'] === '' ? '(installer not named)' : $r['ik'];
        $inst[$ik] ??= ['name' => $r['iname'] ?? '(installer not named)', 'n' => 0, 'agreed' => 0, 'gap' => 0, 'no_serial' => 0, 'provinces' => []] + array_fill_keys($fkeys, 0);
        foreach ([&$prov[$p], &$inst[$ik]] as &$t) {
            $t['n'] += (int)$r['n'];
            $t[['a' => 'agreed', 'g' => 'gap', 'n' => 'no_serial'][$r['st']]] += (int)$r['n'];
            foreach ($fkeys as $k) {
                $t[$k] += (int)$r[$k];
            }
        }
        unset($t);
        $inst[$ik]['provinces'][$p] = ($inst[$ik]['provinces'][$p] ?? 0) + (int)$r['n'];
    }
    $d['by_status'] = $byStatus;
    $d['provinces'] = $prov;
    foreach ($inst as $ik => $i) {
        arsort($i['provinces']);
        $i['provinces'] = array_slice(array_keys($i['provinces']), 0, 3);
        $inst[$ik] = bdm_appr_gap_score($i);
    }
    uasort($inst, fn($x, $y) => [$y['score'], $y['n']] <=> [$x['score'], $x['n']]);
    $d['installers'] = $inst;

    // 2. Box-level comparison (from the stored comparison).
    $d['boxes'] = array_map('intval', $pdo->query("SELECT COUNT(*) total, SUM(u > 0) usaasa, SUM(s > 0) sentech, SUM(u > 0 AND s > 0) both_n, SUM(s > 0 AND u = 0) s_only,
                SUM(u > 0 AND s = 0) u_only, SUM(u > 0 AND s > 0 AND u_prov <> s_prov) prov_diff, SUM(u > 0 AND s > 0 AND NOT (u_phase <=> s_phase)) phase_diff,
                SUM(s > 1) s_repeat, SUM(u > 1) u_repeat, SUM(GREATEST(s - 1, 0)) s_extra_rows
                FROM bdm_approval_compare WHERE phase_key = $pk")->fetch());
    // Sentech phase against USAASA phase, for the boxes both approved.
    $d['phase_matrix'] = $pdo->query("SELECT s_phase, u_phase, COUNT(*) n FROM bdm_approval_compare WHERE phase_key = $pk AND u > 0 AND s > 0 GROUP BY s_phase, u_phase ORDER BY n DESC")->fetchAll();
    // Province pairs where the two agencies disagree on the province.
    $d['prov_pairs'] = $pdo->query("SELECT s_prov, u_prov, COUNT(*) n FROM bdm_approval_compare WHERE phase_key = $pk AND u > 0 AND s > 0 AND u_prov <> s_prov
                                    GROUP BY s_prov, u_prov ORDER BY n DESC LIMIT 10")->fetchAll();
    // The STB serials Sentech repeats most.
    $d['top_repeats'] = $pdo->query("SELECT c.k, c.s, c.u, c.s_prov FROM bdm_approval_compare c WHERE c.phase_key = $pk AND c.s > 2 ORDER BY c.s DESC LIMIT 10")->fetchAll();
    $d['repeat_dist'] = $pdo->query("SELECT LEAST(s, 6) times, COUNT(*) n FROM bdm_approval_compare WHERE phase_key = $pk AND s > 0 GROUP BY times ORDER BY times")->fetchAll(PDO::FETCH_KEY_PAIR);

    // 3. Files: provinces loaded more than once by the same agency (overlapping STB serials between files).
    $d['files'] = $pdo->query("SELECT b.agency, b.province, COUNT(*) files, SUM(b.total_rows) rows_n, GROUP_CONCAT(b.file_name ORDER BY b.id SEPARATOR ' | ') names,
                                      GROUP_CONCAT(b.phase ORDER BY b.id) phases, MAX(b.imported_at) last_import
                               FROM bdm_approval_batches b WHERE b.agency IN ('USAASA', 'Sentech') GROUP BY b.agency, b.province ORDER BY b.agency, b.province")->fetchAll();
    // Values captured as an STB serial that are not serials (web addresses scanned from the box's QR code, placeholders).
    $junk = "(c.k LIKE '%HTTP%' OR c.k LIKE '%WWW%' OR c.k LIKE '%COZA%' OR c.k REGEXP '^(.)\\\\1+$' OR CHAR_LENGTH(c.k) < 6)";
    $d['junk_serials'] = $pdo->query("SELECT c.k, c.s, c.u FROM bdm_approval_compare c WHERE c.phase_key = $pk AND c.s > 0 AND $junk ORDER BY c.s DESC LIMIT 10")->fetchAll();
    // Junk values, and values long enough to be two serials run together (a scan of two barcodes into one cell).
    $d['serial_quality'] = array_map('intval', $pdo->query("SELECT SUM($junk) junk, SUM($junk AND c.u = 0) junk_gap, SUM($junk * c.s) junk_rows,
            SUM(NOT $junk AND CHAR_LENGTH(c.k) > 24) joined, SUM(NOT $junk AND CHAR_LENGTH(c.k) > 24 AND c.u = 0) joined_gap
            FROM bdm_approval_compare c WHERE c.phase_key = $pk AND c.s > 0")->fetch());
    // USAASA's own declined rows (in its approvals file, not rejected on import).
    $d['usaasa_declined'] = (int)$pdo->query("SELECT COUNT(*) FROM bdm_approval_rows r JOIN bdm_approval_batches b ON b.id = r.batch_id
            WHERE b.agency = 'USAASA' AND r.decision <> 'rejected' AND r.state LIKE 'Declin%'" . ($phase !== null ? ' AND r.phase = ' . (int)$phase : ''))->fetchColumn();

    // 4. Waterfall: one reason per Sentech-only box.
    $cutoffs = bdm_appr_gap_cutoffs($pdo);
    $d['cutoffs'] = $cutoffs;
    $rs = bdm_appr_gap_reason_sql($pdo, $cutoffs);
    $inner = implode(', ', array_map(fn($k, $sql) => "$sql $k", array_keys($rs), $rs));
    $case = bdm_appr_gap_reason_case($rs);
    $d['waterfall'] = $pdo->query("SELECT $case reason, x.prov, COUNT(*) n FROM (
            SELECT r.stb_key, MIN(b.province) prov, $inner FROM $from AND c.u = 0 GROUP BY r.stb_key) x GROUP BY reason, x.prov")->fetchAll();

    bdm_appr_gap_temp_drop($pdo);
    return $d;
}

/**
 * Streams a CSV of the Sentech-only boxes, one row per box with its waterfall reason,
 * installer and Sentech details. $installer (grouping key) limits it to one installer.
 */
function bdm_appr_gap_export_gaps(PDO $pdo, ?int $phase, $out, ?string $installer = null): void
{
    bdm_appr_gap_temp($pdo, $phase);
    $rs = bdm_appr_gap_reason_sql($pdo, bdm_appr_gap_cutoffs($pdo));
    $inner = implode(', ', array_map(fn($k, $sql) => "$sql $k", array_keys($rs), $rs));
    $case = bdm_appr_gap_reason_case($rs);
    $where = $installer !== null ? ' AND ' . BDM_GAP_INSTALLER_KEY . ' = ' . $pdo->quote($installer) : '';
    $s = $pdo->query("SELECT $case reason, x.* FROM (
            SELECT r.stb_key, MIN(r.stb_serial) stb_serial, MIN(b.province) province, MIN(r.installer_name) installer, MIN(r.state) state,
                   MIN(r.id_number) id_number, MIN(TRIM(CONCAT(COALESCE(r.initials, ''), ' ', COALESCE(r.beneficiary_name, '')))) beneficiary,
                   MIN(r.completed_on) completed_on, COUNT(*) sentech_rows, MIN(b.file_name) file_name,
                   GROUP_CONCAT(DISTINCT r.exceptions SEPARATOR ' ') exceptions, $inner
            FROM " . bdm_appr_gap_from($pdo, $phase) . " AND c.u = 0$where GROUP BY r.stb_key) x ORDER BY x.province, x.installer, x.stb_key");
    fputcsv($out, ['STB serial', 'Province', 'Installer', 'Most likely reason', 'Owner', 'Sentech state', 'Beneficiary', 'ID number', 'Completed', 'Sentech rows', 'Import exceptions', 'Sentech file']);
    foreach ($s as $r) {
        $ex = [];
        foreach (explode('] [', trim((string)$r['exceptions'], '[] ')) as $part) {
            foreach ((array)json_decode('[' . $part . ']', true) as $m) {
                $ex[$m] = true;
            }
        }
        fputcsv($out, [$r['stb_serial'], $r['province'], $r['installer'] ?? '', BDM_GAP_REASONS[$r['reason']][0], BDM_GAP_REASONS[$r['reason']][2], $r['state'],
            $r['beneficiary'], $r['id_number'], $r['completed_on'], $r['sentech_rows'], implode('; ', array_keys($ex)), $r['file_name']]);
    }
    bdm_appr_gap_temp_drop($pdo);
}

/** Streams a CSV of one installer's Sentech rows that have at least one problem, with the problems listed. */
function bdm_appr_gap_export_installer_rows(PDO $pdo, ?int $phase, $out, string $installer): void
{
    bdm_appr_gap_temp($pdo, $phase);
    $flags = bdm_appr_gap_flags();
    unset($flags['any_exception']);
    $sel = implode(', ', array_map(fn($k, $f) => "{$f[1]} f_$k", array_keys($flags), $flags));
    $s = $pdo->query("SELECT r.stb_serial, b.province, r.installer_name, r.state, r.task_type, TRIM(CONCAT(COALESCE(r.initials, ''), ' ', COALESCE(r.beneficiary_name, ''))) beneficiary,
                             r.id_number, r.contact_number, r.smart_card_number, r.lnb_serial, r.dish_serial, r.completed_on, r.closed_on, b.file_name, r.source_row, r.exceptions,
                             CASE WHEN c.k IS NULL THEN 'No STB serial' WHEN c.u > 0 THEN 'Agreed by USAASA' ELSE 'Not approved by USAASA' END usaasa, $sel
                      FROM " . bdm_appr_gap_from($pdo, $phase) . ' AND ' . BDM_GAP_INSTALLER_KEY . ' = ' . $pdo->quote($installer) . ' ORDER BY b.province, r.id');
    fputcsv($out, ['STB serial', 'Province', 'Installer', 'Sentech state', 'Task type', 'Beneficiary', 'ID number', 'Contact', 'Smart card', 'LNB serial', 'Dish serial',
        'Completed', 'Closed', 'USAASA', 'Problems', 'Import exceptions', 'Sentech file', 'File row']);
    foreach ($s as $r) {
        $problems = [];
        foreach ($flags as $k => [$label]) {
            if ($r["f_$k"]) {
                $problems[] = $label;
            }
        }
        if ($r['usaasa'] === 'Not approved by USAASA') {
            array_unshift($problems, 'Not approved by USAASA');
        }
        if (!$problems) {
            continue;
        }
        fputcsv($out, [$r['stb_serial'], $r['province'], $r['installer_name'], $r['state'], $r['task_type'], $r['beneficiary'], $r['id_number'], $r['contact_number'],
            $r['smart_card_number'], $r['lnb_serial'], $r['dish_serial'], $r['completed_on'], $r['closed_on'], $r['usaasa'], implode('; ', $problems),
            implode('; ', $r['exceptions'] ? (json_decode($r['exceptions'], true) ?: []) : []), $r['file_name'], $r['source_row']]);
    }
    bdm_appr_gap_temp_drop($pdo);
}
