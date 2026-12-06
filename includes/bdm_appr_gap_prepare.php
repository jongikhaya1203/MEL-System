<?php
/**
 * Derived figures of the Sentech approval gap analysis report, shared by the web view (bdm_appr_gap_view.php)
 * and the PowerPoint export (bdm_appr_gap_pptx.php). Included in their scope; expects $pdo, $phase, $builtAt,
 * $provRows and $noSerial, and sets $G, $genAt, $S, $B, $wf, $fit, $F (findings), $actions, $ranked, $programme and the rest.
 */
[$G, $genAt] = bdm_appr_gap_report($pdo, $phase, $builtAt, !empty($_GET['rebuild']));

$n = fn($x) => number_format((int)$x);
$pc = fn($a, $b, int $dp = 1) => $b ? number_format($a / $b * 100, $dp) . '%' : '—';
$S = $G['by_status'];                         // a = agreed by USAASA, g = Sentech only, n = no STB serial
$B = $G['boxes'];
$sRows = $S['a']['n'] + $S['g']['n'] + $S['n']['n'];
$sum = fn(string $k) => $S['a'][$k] + $S['g'][$k] + $S['n'][$k];
$union = $B['usaasa'] + $B['sentech'] - $B['both_n'];
$scope = $phase !== null ? bdm_appr_phase_label($phase) : 'all phases';
$SQ = $G['serial_quality'] + ['junk' => 0, 'junk_gap' => 0, 'junk_rows' => 0, 'joined' => 0, 'joined_gap' => 0];

// Waterfall totals, by reason and by reason x province.
$wf = array_fill_keys(array_keys(BDM_GAP_REASONS), 0);
$wfProv = [];
foreach ($G['waterfall'] as $w) {
    $wf[$w['reason']] += (int)$w['n'];
    $wfProv[$w['prov']][$w['reason']] = ($wfProv[$w['prov']][$w['reason']] ?? 0) + (int)$w['n'];
}
$gapBoxes = array_sum($wf);
$explained = $gapBoxes - $wf['unexplained'];

// Risk factors: how much more often each problem occurs in the rows USAASA did not agree with.
$lift = [];
foreach ($G['flags'] as $k => [$label, $why]) {
    $ra = $S['a']['n'] ? $S['a'][$k] / $S['a']['n'] : 0;
    $rg = $S['g']['n'] ? $S['g'][$k] / $S['g']['n'] : 0;
    $lift[$k] = ['label' => $label, 'why' => $why, 'ra' => $ra, 'rg' => $rg, 'lift' => $ra > 0 ? $rg / $ra : ($rg > 0 ? INF : 0), 'all' => $sRows ? $sum($k) / $sRows : 0];
}
uasort($lift, fn($x, $y) => $y['lift'] <=> $x['lift']);
$liftLabel = fn(array $l) => match (true) {
    $l['rg'] < 0.01 => ['Rare (under 1% of rows)', 'badge-risk-low'],
    $l['lift'] >= 2 => ['Strong driver', 'badge-risk-critical'],
    $l['lift'] >= 1.3 => ['Driver', 'badge-risk-high'],
    $l['lift'] >= 0.9 => ['Systemic (both groups)', 'badge-risk-medium'],
    default => ['Not a driver', 'badge-risk-low'],
};

// --- Fit-for-purpose test of the Sentech approval report ------------------------------------------
// [criterion, what is measured, actual share, target, watch limit, why it matters]
$overlap = array_sum($G['file_overlap']);
$fit = [
    ['Only approved tasks are reported', 'Rows with Sentech State "Declined"', $sRows ? $sum('declined') / $sRows : 0, 0, 0.01,
        'An approvals report must only contain approved installations; declined tasks inflate the Sentech count and can never be agreed by USAASA.'],
    ['Each box is reported once', 'Rows beyond the first for the same STB serial', $sRows ? $B['s_extra_rows'] / $sRows : 0, 0, 0.01,
        'Repeated rows overstate approvals and create duplicate-payment risk.'],
    ['Each province is loaded once', 'STB serials found in more than one Sentech file of a province', $B['sentech'] ? $overlap / $B['sentech'] : 0, 0, 0.005,
        'A province loaded twice (or a file overlapping another) doubles the approvals counted.'],
    ['Phase recorded as USAASA records it', 'Agreed boxes whose Sentech phase differs from USAASA\'s', $B['both_n'] ? $B['phase_diff'] / $B['both_n'] : 0, 0.01, 0.05,
        'Phase drives budget, targets and payment tranches; a phase-level reconciliation is impossible while Sentech reports everything under one phase.'],
    ['STB serial present and genuine', 'Rows with no STB serial, or a web address / placeholder / joined serials', $sRows ? ($S['n']['n'] + $SQ['junk_rows'] + $SQ['joined']) / $sRows : 0, 0.002, 0.01,
        'The STB serial is the only key both agencies share — a missing or junk serial cannot be reconciled or paid.'],
    ['Smart card, LNB and dish serials complete', 'Rows missing at least one component serial', $sRows ? $sum('components') / $sRows : 0, 0.02, 0.05,
        'Component serials prove the full kit was installed and tie it to issued stock.'],
    ['Valid beneficiary ID', 'Rows with a missing or invalid ID number', $sRows ? $sum('bad_id') / $sRows : 0, 0.002, 0.01,
        'USAASA verifies eligibility against the indigent register by ID number.'],
    ['Coherent dates', 'Rows closed before completion, or without a completion date', $sRows ? ($sum('closed_before') + $sum('no_date')) / $sRows : 0, 0.01, 0.03,
        'Incoherent dates point to back-filled records and prevent placing the installation in a claim period.'],
    ['One box per household', 'Rows whose STB is on several beneficiaries, or whose beneficiary has several STBs', $sRows ? ($sum('s_shared') + $sum('multi_box')) / $sRows : 0, 0.001, 0.005,
        'One subsidised installation per qualifying household; anything else is a duplicate claim.'],
    ['Installer and task type identified', 'Rows without installer or with a blank / generic task type', $sRows ? ($sum('no_installer') + $sum('task_type')) / $sRows : 0, 0.005, 0.02,
        'Accountability for every installation sits with a named installer and a defined task.'],
    ['Beneficiary reachable for verification', 'Rows with a missing or invalid contact number', $sRows ? $sum('bad_phone') / $sRows : 0, 0.01, 0.03,
        'USAASA\'s call-back verification needs a valid South African number.'],
    ['Agreement with USAASA', 'Sentech-approved boxes not approved by USAASA', $B['sentech'] ? $B['s_only'] / $B['sentech'] : 0, 0.05, 0.10,
        'The end test: a fit-for-purpose Sentech approval should be confirmed by USAASA at least 95% of the time.'],
    ['Same province as USAASA', 'Agreed boxes in a different province at USAASA', $B['both_n'] ? $B['prov_diff'] / $B['both_n'] : 0, 0.001, 0.005,
        'Provincial targets and installer contracts are managed per province.'],
];
$fitStatus = fn(float $v, float $target, float $watch) => $v <= $target ? ['Pass', 'badge-risk-low'] : ($v <= $watch ? ['Watch', 'badge-risk-medium'] : ['Fail', 'badge-risk-high']);
$fitCount = ['Pass' => 0, 'Watch' => 0, 'Fail' => 0];
foreach ($fit as $f) {
    $fitCount[$fitStatus($f[2], $f[3], $f[4])[0]]++;
}
$verdict = $fitCount['Fail'] ? ['Not fit for purpose', 'alert-error'] : ($fitCount['Watch'] ? ['Fit for purpose with reservations', 'alert-warning'] : ['Fit for purpose', 'alert-success']);

// --- Installers ----------------------------------------------------------------------------------
foreach ($G['installers'] as &$i) {
    $i['band'] = bdm_appr_gap_band($i['score'])[0]; // bands from the current thresholds, not the cached ones
}
unset($i);
$ranked = array_filter($G['installers'], fn($i) => $i['n'] >= BDM_GAP_MIN_ROWS);
$bandCount = array_count_values(array_column($ranked, 'band')) + ['Critical' => 0, 'High' => 0, 'Medium' => 0, 'Low' => 0];
$programme = ['n' => 0, 'agreed' => 0, 'gap' => 0, 'no_serial' => 0, 'declined' => 0, 'any_exception' => 0, 's_shared' => 0, 'components' => 0, 'closed_before' => 0, 'multi_box' => 0];
foreach ($G['installers'] as $i) {
    foreach ($programme as $k => $_) {
        $programme[$k] += $i[$k];
    }
}
$programme = bdm_appr_gap_score($programme);
$flaggedRows = array_sum(array_map(fn($i) => in_array($i['band'], ['Critical', 'High'], true) ? $i['n'] : 0, $ranked));
$flaggedGap = array_sum(array_map(fn($i) => in_array($i['band'], ['Critical', 'High'], true) ? $i['gap'] : 0, $ranked));
$top = array_slice($ranked, 0, 30, true);

// --- Findings (built from the data; only those that apply) --------------------------------------
$F = [];
$add = function (string $sev, string $title, string $evidence, string $impact, string $cause, array $recs) use (&$F) {
    $F[] = compact('sev', 'title', 'evidence', 'impact', 'cause', 'recs');
};
$decl = $sum('declined');
if ($decl) {
    $add('Critical', 'Declined tasks are reported as Sentech approvals',
        "{$n($decl)} of {$n($sRows)} Sentech rows ({$pc($decl, $sRows)}) have State \"Declined\". {$n($wf['declined'])} Sentech-only boxes consist only of declined rows. "
        . "At the same time {$n($S['a']['declined'])} declined rows are on boxes USAASA did approve.",
        'Overstates Sentech approvals and the gap with USAASA; where USAASA approved a box Sentech declined, one of the two agencies paid or approved against a failed quality check.',
        'The Sentech extract is a task-history export (every approval decision) rather than a list of approved installations; a box re-submitted after a decline appears more than once.',
        ['Sentech to filter its approval report to State = "Approved" (latest decision per task) before submission.',
         'BDM office to reconcile the ' . $n($S['a']['declined']) . ' declined-at-Sentech / approved-at-USAASA rows with both agencies and confirm which decision stands.',
         'Exclude declined rows from the "Approved by Sentech" count in this comparison until the file is corrected.']);
}
if ($B['s_extra_rows'] || $overlap) {
    $ovTxt = $overlap ? ' ' . implode('; ', array_map(fn($p, $c) => "$p: {$n($c)} STB serials appear in more than one Sentech file", array_keys($G['file_overlap']), $G['file_overlap'])) . '.' : '';
    $add('Critical', 'The same boxes are reported more than once',
        "{$n($B['s_repeat'])} boxes appear on more than one Sentech row — {$n($B['s_extra_rows'])} surplus rows ({$pc($B['s_extra_rows'], $sRows)} of all Sentech rows).$ovTxt",
        'Raw row counts overstate Sentech approvals; duplicate rows are the main channel for duplicate claims.',
        'A province file loaded twice (e.g. once as Baseline and once as "All phases"), and task-history rows (decline, re-submission, approval) for the same box.',
        ['Remove the duplicate Sentech load per province: keep one current file per province and delete the superseded batch (BDM > Approvals > file > delete).',
         'Sentech to submit one row per installation (latest status), with a unique task reference.',
         'Add an import control: block a Sentech file when more than 1% of its STB serials are already in another Sentech file for the province.']);
}
if ($B['phase_diff']) {
    $pm = implode('; ', array_map(fn($r) => "Sentech " . ($r['s_phase'] === null ? 'no phase' : bdm_appr_phase_label((int)$r['s_phase'])) . ' vs USAASA ' . ($r['u_phase'] === null ? 'no phase' : bdm_appr_phase_label((int)$r['u_phase'])) . ": {$n($r['n'])}", array_slice($G['phase_matrix'], 0, 5)));
    $add('High', 'Sentech and USAASA classify the phase differently',
        "{$n($B['phase_diff'])} of {$n($B['both_n'])} agreed boxes ({$pc($B['phase_diff'], $B['both_n'])}) carry a different phase. $pm.",
        'Per-phase agreement reads 0% even where both agencies approved the box, so phase targets, budgets and payment tranches cannot be reconciled.',
        'Sentech files were imported as "Baseline" (or without a BDM Phase column) while USAASA assigns Phase 1–4 per installation.',
        ['Sentech to include the BDM Phase per installation, using the same phase calendar as USAASA.',
         'Re-import the Sentech files as "All phases" once the phase column is populated.',
         'Programme office to publish one phase calendar (start/end dates and task types per phase) binding on both agencies.']);
}
if ($SQ['junk'] || $SQ['joined'] || $S['n']['n']) {
    $ex = array_slice(array_map(fn($r) => $r['k'] . ' (' . $n($r['s']) . '×)', $G['junk_serials']), 0, 3);
    $add('High', 'STB serial field holds values that are not serials',
        "{$n($S['n']['n'])} Sentech rows have no usable STB serial; {$n($SQ['junk'])} distinct values look like a web address or placeholder ({$n($SQ['junk_rows'])} rows, e.g. " . e(implode(', ', $ex) ?: '—') . "); "
        . "{$n($SQ['joined'])} values are long enough to be two or more serials run together.",
        'These boxes cannot be matched to USAASA, to procurement or to issued stock — they fall into the gap and cannot be paid.',
        'Installers scan the QR code (www.sentech.co.za link) instead of the serial barcode, or scan several barcodes into one field; the field is not validated at capture.',
        ['Sentech to validate the STB serial at capture (manufacturer format, length, no URL), and reject the job card otherwise.',
         'Installers concerned to re-capture the correct serial from the box label (list from the gap register export).',
         'Add a serial-format rule to the approvals import so these rows are flagged as exceptions.']);
}
$comp = $sum('components');
if ($comp) {
    $add('High', 'Installation evidence is incomplete',
        "{$n($comp)} rows ({$pc($comp, $sRows)}) miss a smart card, LNB or dish serial (smart card {$n($sum('miss_sc'))}, LNB {$n($sum('miss_lnb'))}, dish {$n($sum('miss_dish'))}). "
        . "Missing evidence is the most likely reason for {$n($wf['incomplete'])} Sentech-only boxes.",
        'USAASA cannot verify that the full kit was installed and activated, nor trace components to issued stock.',
        'Optional fields on the installer job card; approvals given on the STB serial alone.',
        ['Make smart card, LNB and dish serials mandatory on the job card and in Sentech\'s approval step.',
         'Sentech not to approve an installation without all four serials.',
         'Installers with the highest missing-serial rates (see watch list) to supply the missing serials within 14 days.']);
}
$cb = $sum('closed_before');
if ($cb) {
    $add('Medium', 'Tasks closed before they were completed',
        "{$n($cb)} rows ({$pc($cb, $sRows)}) have a Closed At date earlier than the Completion date; {$n($sum('no_date'))} rows have no usable completion date.",
        'Undermines the audit trail: the installation date cannot be relied on for claim periods or for the USAASA cut-off.',
        'Completion date entered after the fact (back-dated or keyed as the approval date), or the two date fields swapped in the export.',
        ['Sentech to confirm the meaning of both date fields and correct the export if they are swapped.',
         'Reject job cards whose completion date is after closure; require the GPS/time stamp of the installation photo as completion date.']);
}
$shared = $sum('s_shared') + $sum('multi_box');
if ($shared) {
    $add('High', 'Boxes shared between households / households with several boxes',
        "{$n($sum('s_shared'))} rows carry an STB serial recorded against more than one beneficiary ID; {$n($sum('multi_box'))} rows belong to a beneficiary with more than one STB.",
        'Duplicate-claim and fraud risk: one box can be paid once, one household is entitled to one installation.',
        'Re-use of a serial on a second job card, data-capture error, or a household re-registered under another ID.',
        ['Forensic review of the affected serials and IDs (gap register export, reason "STB serial used for more than one beneficiary").',
         'Recover payments made on duplicate claims; refer repeat cases to the installer\'s contract manager.']);
}
if ($wf['after_cutoff']) {
    $add('Medium', 'Part of the gap is timing, not disagreement',
        "{$n($wf['after_cutoff'])} Sentech-only boxes were completed after the latest completion date in USAASA's file for their province ("
        . implode(', ', array_map(fn($p, $dt) => "$p " . format_date($dt), array_keys($G['cutoffs']), $G['cutoffs'])) . ').',
        'These boxes inflate the apparent gap; they should be re-tested when USAASA\'s next file is loaded.',
        'The two agencies\' extracts are taken at different dates.',
        ['Agree a common monthly cut-off date for both agencies\' approval extracts.',
         'Report timing differences separately from disagreements in the monthly reconciliation.']);
}
if ($wf['unexplained']) {
    $add('Medium', 'Part of the gap has no explanation in the data',
        "{$n($wf['unexplained'])} Sentech-only boxes ({$pc($wf['unexplained'], $gapBoxes)} of the gap) pass every data test in this report and were completed before USAASA's cut-off.",
        'Without USAASA\'s reason for not approving them, neither Sentech nor the installer can correct them.',
        'USAASA\'s approvals file lists only what was approved; declined or pending items and their reasons are not shared.',
        ['USAASA to provide, per province, the boxes it declined or holds pending, with a standard reason code (e.g. not verified, beneficiary not eligible, evidence missing, duplicate).',
         'Joint Sentech/USAASA review of the unexplained list (gap register export, reason "No data explanation") within 30 days.']);
}
if ($G['usaasa_declined']) {
    $add('Low', 'USAASA\'s own approvals file contains declined tasks',
        "{$n($G['usaasa_declined'])} USAASA rows have State \"Declined\" but are counted as USAASA approvals.",
        'Overstates USAASA approvals (and so the agreement), as declined tasks do on the Sentech side.',
        'USAASA\'s extract also includes declined decisions.',
        ['USAASA to submit approved installations only; until then exclude declined rows from the comparison.']);
}
if ($B['prov_diff']) {
    $add('Low', 'Province recorded differently',
        "{$n($B['prov_diff'])} agreed boxes are in a different province at USAASA than at Sentech.",
        'Provincial targets and installer payments are attributed to the wrong province.',
        'Box installed near a provincial border, or filed in the wrong provincial file.',
        ['Confirm the province from the installation\'s GPS position and correct the file it is reported in.']);
}
$sevRank = ['Critical' => 0, 'High' => 1, 'Medium' => 2, 'Low' => 3];
usort($F, fn($x, $y) => $sevRank[$x['sev']] <=> $sevRank[$y['sev']]);
$sevClass = ['Critical' => 'badge-risk-critical', 'High' => 'badge-risk-high', 'Medium' => 'badge-risk-medium', 'Low' => 'badge-risk-low'];

// Province view.
$provs = $G['provinces'];
uasort($provs, fn($x, $y) => ($y['gap'] / max(1, $y['agreed'] + $y['gap'])) <=> ($x['gap'] / max(1, $x['agreed'] + $x['gap'])));

// Action plan: every correction from the findings, with owner and due date.
$actions = [];
foreach ($F as $i => $f) {
    foreach ($f['recs'] as $j => $r) {
        $actions[] = ['F' . ($i + 1), $r, $f['sev'], match (true) {
            str_starts_with($r, 'Sentech') => 'Sentech', str_starts_with($r, 'USAASA') => 'USAASA', str_starts_with($r, 'Installers') => 'Installers (via Sentech)',
            str_starts_with($r, 'Joint') => 'Sentech + USAASA', default => 'BDM programme office',
        }, ['Critical' => '14 days', 'High' => '30 days', 'Medium' => '60 days', 'Low' => '90 days'][$f['sev']]];
    }
}
