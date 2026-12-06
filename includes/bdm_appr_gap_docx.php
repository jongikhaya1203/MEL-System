<?php
/**
 * Word export of the Sentech approval gap analysis report (bdm/approvals_compare.php?view=report&export=docx).
 * Included in the page's scope after bdm_appr_gap_prepare.php; builds the document from the same figures as
 * the web report (same ten sections) and sends it as a download.
 */
require_once __DIR__ . '/docx_writer.php';

$plain = fn(string $s) => html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
$scopeLabel = $phase !== null ? $scope : 'All phases';
$sevCol = ['Critical' => '7A1C16', 'High' => 'B3261E', 'Medium' => 'A86400', 'Low' => '0A7D55'];
$tint = ['Critical' => 'F3D9D7', 'High' => 'FDE3E1', 'Medium' => 'FFF2D6', 'Low' => 'E1F3EA', 'Fail' => 'FDE3E1', 'Watch' => 'FFF2D6', 'Pass' => 'E1F3EA'];
$tintText = ['Critical' => '7A1C16', 'High' => 'B3261E', 'Medium' => 'A86400', 'Low' => '0A5C3B', 'Fail' => 'B3261E', 'Watch' => 'A86400', 'Pass' => '0A5C3B'];
$badge = fn(string $label, ?string $key = null) => ['text' => $label, 'fill' => $tint[$key ?? $label] ?? 'F4F6F8', 'color' => $tintText[$key ?? $label] ?? '1D2730', 'bold' => true, 'align' => 'center'];
$pct1 = fn(float $r) => number_format($r * 100, 1) . '%';
$zebra = 'F4F6F8';
$W = DocxWriter::TEXT_CM;

$doc = new DocxWriter("Sentech approval gap analysis report — $scopeLabel", "Sentech approval gap analysis report · $scopeLabel · " . date('d M Y'),
    (string)(current_user()['full_name'] ?? ''));

// --- Title block --------------------------------------------------------------------------------
$doc->para('BDM PROGRAMME · SENTECH AGAINST USAASA APPROVALS', ['bold' => true, 'color' => 'F58220', 'size' => 10, 'after' => 2]);
$doc->para('Sentech approval gap analysis report', ['style' => 'Title']);
$doc->para('Why USAASA does not agree with Sentech\'s approvals — evidence, root causes, corrective actions and the installer watch list of poor submissions.',
    ['size' => 12, 'color' => '6B7A85', 'after' => 8]);
$doc->table([4, $W - 4], [
    ['Scope', $scopeLabel],
    ['Approvals data as at', format_datetime($builtAt)],
    ['Report calculated', format_datetime($genAt)],
    ['Prepared by', (string)(current_user()['full_name'] ?? '') . ' (MEL System, BDM > Approvals > Sentech against USAASA)'],
], ['header' => false, 'size' => 9.5]);

if (!$sRows) {
    $doc->callout('No Sentech approval rows for ' . $scopeLabel . ' — nothing to analyse.', 'E3EFFA', '16407A');
} else {
    $vk = $fitCount['Fail'] ? 'Fail' : ($fitCount['Watch'] ? 'Watch' : 'Pass');
    $doc->callout([['Overall assessment: ' . $verdict[0] . ' — ', ['bold' => true]],
        ["{$fitCount['Pass']} of " . count($fit) . " quality criteria met, {$fitCount['Watch']} on watch, {$fitCount['Fail']} failed.", []]], $tint[$vk], $tintText[$vk], $tintText[$vk]);

    $doc->para('Contents', ['bold' => true, 'size' => 11, 'before' => 6, 'after' => 2]);
    $doc->bullets(['Executive summary', 'Fit-for-purpose test of the Sentech approval report', 'Justification of the gap: why USAASA does not agree',
        'Risk-factor comparison: agreed against not agreed', 'Key findings', 'Province analysis', 'Corrective action plan',
        'Installer flagship: poor submissions', 'Oversight framework', 'Method and data notes'], true, ['size' => 10]);

    // --- 1. Executive summary ----------------------------------------------------------------------
    $doc->pageBreak()->heading('1. Executive summary');
    // Headline figures: big number over its label; red where the figure is a problem.
    $kpi = fn(string $num, string $label, bool $bad = false) => ['runs' => [[$num, ['size' => 18, 'bold' => true, 'color' => $bad ? 'B3261E' : '3A3B3D']],
        ["\n" . $label, ['size' => 9, 'color' => '6B7A85', 'bold' => false]]], 'text' => '', 'align' => 'center', 'fill' => $bad ? 'FDF3F2' : 'FFFFFF'];
    $doc->table(array_fill(0, 3, $W / 3), [
        [$kpi($pc($B['both_n'], $union), 'Agreement (boxes in both ÷ boxes in either)'),
         $kpi($pc($B['both_n'], $B['sentech']), 'Sentech approvals confirmed by USAASA'),
         $kpi($n($B['s_only']), 'Sentech-only boxes (the gap)', $B['s_only'] > 0)],
        [$kpi($pc($decl, $sRows), 'Sentech rows that are "Declined"', $decl > 0),
         $kpi($n($B['s_extra_rows']), 'Duplicate Sentech rows (same STB)', $B['s_extra_rows'] > 0),
         $kpi($n($bandCount['Critical'] + $bandCount['High']), 'Installers flagged Critical / High', $bandCount['Critical'] > 0)],
    ], ['header' => false, 'size' => 10]);
    $doc->para([
        ["Sentech's approval files hold ", []], [$n($sRows), ['bold' => true]], [' rows for ', []], [$n($B['sentech']), ['bold' => true]],
        [' distinct set-top boxes; USAASA approved ', []], [$n($B['usaasa']), ['bold' => true]], [' boxes. ', []], [$n($B['both_n']), ['bold' => true]],
        [' boxes are in both, so USAASA confirms ', []], [$pc($B['both_n'], $B['sentech']), ['bold' => true]],
        [' of what Sentech approved and the two agree on ', []], [$pc($B['both_n'], $union), ['bold' => true]], [' of all boxes either approved. The gap — ', []],
        [$n($B['s_only']) . ' boxes approved by Sentech only' . ($B['u_only'] ? ' and ' . $n($B['u_only']) . ' by USAASA only' : ''), ['bold' => true]],
        [' — is not random: ', []], [$pc($explained, $gapBoxes), ['bold' => true]],
        [' of the Sentech-only boxes have a data condition that explains why USAASA would not (or could not yet) approve them.', []],
    ]);
    $doc->heading('Key messages', 3);
    $doc->bullets(array_map(fn($f) => [[$f['title'] . '. ', ['bold' => true]], [$plain($f['evidence']), []]], array_slice($F, 0, 6)), true);

    // --- 2. Fit for purpose ------------------------------------------------------------------------
    $doc->heading('2. Fit-for-purpose test of the Sentech approval report');
    $doc->para("A Sentech approval report that USAASA can rely on must meet each criterion below. Shares are of all {$n($sRows)} Sentech rows unless stated.");
    $rows = [['#', 'Criterion', 'Measured as', 'Actual', 'Target', 'Status']];
    foreach ($fit as $i => [$crit, $measure, $v, $target, $watch, $why]) {
        [$st] = $fitStatus($v, $target, $watch);
        $rows[] = [(string)($i + 1), ['text' => $crit, 'bold' => true], $measure . ' — ' . $why, number_format($v * 100, 2) . '%',
            '≤ ' . number_format($target * 100, $target * 100 < 1 && $target > 0 ? 1 : 0) . '%', $badge($st)];
    }
    $doc->table([0.7, 3.4, 8.1, 1.8, 1.6, 1.8], $rows, ['size' => 8.5, 'zebra' => $zebra, 'align' => ['center', 'left', 'left', 'right', 'right', 'center']]);
    $doc->para('Pass: at or below target. Watch: above target but within the tolerance band. Fail: beyond tolerance — the report should not be relied on for payment until corrected.',
        ['size' => 8.5, 'color' => '6B7A85', 'italic' => true]);

    // --- 3. Gap justification ----------------------------------------------------------------------
    $doc->heading('3. Justification of the gap: why USAASA does not agree');
    $doc->para("Each of the {$n($gapBoxes)} Sentech-only boxes is given the first reason below that applies to it (a waterfall, so every box is counted once). "
        . 'The order runs from conditions that make a USAASA approval impossible, through timing, to data-quality failures that make verification impossible.');
    $rows = [['Most likely reason', 'Boxes', 'Share', 'What it means', 'Owner']];
    foreach (BDM_GAP_REASONS as $k => [$label, $expl, $owner]) {
        $rows[] = [['text' => $label, 'bold' => true], $n($wf[$k]), $pc($wf[$k], $gapBoxes), $expl, $owner];
    }
    $rows[] = [['text' => 'Total Sentech-only boxes', 'bold' => true, 'fill' => $zebra], ['text' => $n($gapBoxes), 'bold' => true, 'fill' => $zebra], ['text' => '100%', 'fill' => $zebra],
        ['text' => $pc($explained, $gapBoxes) . ' explained by the data; ' . $pc($wf['unexplained'], $gapBoxes) . ' need USAASA\'s reason code.', 'fill' => $zebra], ['text' => '', 'fill' => $zebra]];
    $doc->table([3.8, 1.5, 1.4, 8.0, 2.7], $rows, ['size' => 8.5, 'align' => ['left', 'right', 'right', 'left', 'left']]);

    $doc->heading('Gap reasons by province (boxes)', 3);
    $short = ['declined' => 'Declined', 'after_cutoff' => 'After cut-off', 'swap' => 'Other STB at USAASA', 'shared' => 'Shared STB',
        'incomplete' => 'Incomplete evidence', 'integrity' => 'Data integrity', 'multi' => 'Several STBs', 'unexplained' => 'Unexplained'];
    $rows = [array_merge(['Province'], array_values($short), ['Total'])];
    ksort($wfProv);
    foreach ($wfProv as $p => $r) {
        $mx = array_search(max($r), $r, true);
        $row = [['text' => $p, 'bold' => true]];
        foreach (array_keys($short) as $k) {
            $row[] = ['text' => $n($r[$k] ?? 0), 'align' => 'right'] + ($k === $mx ? ['fill' => $tint['Medium'], 'bold' => true, 'color' => $tintText['Medium']] : []);
        }
        $row[] = ['text' => $n(array_sum($r)), 'align' => 'right', 'bold' => true];
        $rows[] = $row;
    }
    $doc->table(array_merge([2.4], array_fill(0, 8, 1.6), [2.2]), $rows, ['size' => 8, 'align' => array_merge(['left'], array_fill(0, 9, 'center'))]);
    $doc->para('Highlighted: the largest reason in the province. The gap register (CSV, on the web report) lists every Sentech-only box with its reason, installer and exceptions.',
        ['size' => 8.5, 'color' => '6B7A85', 'italic' => true]);

    $doc->heading('Phase classification (agreed boxes)', 3);
    $rows = [['Sentech phase', 'USAASA phase', 'Boxes', 'Share']];
    foreach ($G['phase_matrix'] as $r) {
        $rows[] = [$r['s_phase'] === null ? 'No phase' : bdm_appr_phase_label((int)$r['s_phase']), $r['u_phase'] === null ? 'No phase' : bdm_appr_phase_label((int)$r['u_phase']),
            ['text' => $n($r['n']), 'align' => 'right'], $badge($pc($r['n'], $B['both_n']), $r['s_phase'] === $r['u_phase'] ? 'Pass' : 'Fail')];
    }
    $doc->table([3.5, 3.5, 2.5, 2.5], $rows, ['size' => 9]);

    if ($G['top_repeats']) {
        $doc->heading('STB serials Sentech reports most often', 3);
        $rows = [['STB serial (normalised)', 'Province', 'Sentech rows', 'USAASA rows']];
        foreach ($G['top_repeats'] as $r) {
            $rows[] = [['text' => $r['k'], 'font' => 'Consolas'], (string)$r['s_prov'], ['text' => $n($r['s']), 'align' => 'right'], ['text' => $n($r['u']), 'align' => 'right']];
        }
        $doc->table([7.0, 3.5, 2.5, 2.5], $rows, ['size' => 8.5, 'zebra' => $zebra]);
        $doc->para('Repeats per box: ' . implode(' · ', array_map(fn($t, $c) => ($t >= 6 ? '6+' : $t) . '× ' . $n($c), array_keys($G['repeat_dist']), $G['repeat_dist'])) . ' boxes.',
            ['size' => 8.5, 'color' => '6B7A85']);
    }

    // --- 4. Risk factors -------------------------------------------------------------------------
    $doc->heading('4. Risk-factor comparison: agreed against not agreed');
    $doc->para('For each data problem, the share of Sentech rows with it among boxes USAASA agreed with is set against the share among boxes USAASA did not approve. '
        . 'A ratio well above 1 means the problem is concentrated in the gap — strong evidence that it is a reason for USAASA\'s non-agreement. A ratio near 1 means it is a '
        . 'systemic weakness of the whole Sentech report: it does not explain the gap, but still has to be corrected.');
    $rows = [['Problem', 'Agreed', 'Not agreed', 'Ratio', 'Reading', 'Why USAASA would not agree']];
    foreach ($lift as $l) {
        [$lab] = $liftLabel($l);
        $key = match (true) { str_starts_with($lab, 'Strong') => 'Critical', $lab === 'Driver' => 'High', str_starts_with($lab, 'Systemic') => 'Medium', default => 'Low' };
        $rows[] = [['text' => $l['label'], 'bold' => true], $pct1($l['ra']), $pct1($l['rg']), is_infinite($l['lift']) ? '—' : number_format($l['lift'], 2) . '×', $badge($lab, $key), $l['why']];
    }
    $doc->table([3.6, 1.5, 1.6, 1.4, 2.6, 6.7], $rows, ['size' => 8.5, 'zebra' => $zebra, 'align' => ['left', 'right', 'right', 'right', 'center', 'left']]);
    $doc->para("Rows: {$n($S['a']['n'])} on agreed boxes, {$n($S['g']['n'])} on Sentech-only boxes, {$n($S['n']['n'])} without an STB serial (not compared).", ['size' => 8.5, 'color' => '6B7A85']);

    // --- 5. Findings ---------------------------------------------------------------------------------
    $doc->heading('5. Key findings');
    $doc->para('Ordered by severity. Each finding gives the evidence, its effect on the approval report, the likely root cause and the corrections required.');
    foreach ($F as $i => $f) {
        $doc->heading('F' . ($i + 1) . '. ' . $f['title'], 2);
        $doc->para([['Severity: ' . $f['sev'], ['bold' => true, 'color' => $sevCol[$f['sev']]]]], ['after' => 3]);
        $doc->callout([['Evidence. ', ['bold' => true]], [$plain($f['evidence']), []]], 'F4F6F8', '1D2730', $sevCol[$f['sev']]);
        $doc->para([['Impact. ', ['bold' => true]], [$f['impact'], []]]);
        $doc->para([['Root cause. ', ['bold' => true]], [$f['cause'], []]]);
        $doc->para([['Correction required:', ['bold' => true]]], ['after' => 2]);
        $doc->bullets($f['recs'], true);
    }

    // --- 6. Provinces --------------------------------------------------------------------------------
    $doc->heading('6. Province analysis');
    $doc->para('Sentech rows per province, worst agreement first. Percentages are of the province\'s Sentech rows; "not agreed" is of the rows with an STB serial.');
    $rows = [['Province', 'Sentech rows', 'Box agree-ment', 'Not agreed', 'Declined', 'Excep-tions', 'Missing serials', 'Closed before', 'No STB serial', 'Largest gap reason']];
    foreach ($provs as $p => $r) {
        $m = $r['agreed'] + $r['gap'];
        $gr = $m ? $r['gap'] / $m : 0;
        $pr = $provRows[$p] ?? null;
        $pu = $pr ? $pr['usaasa'] + $pr['sentech'] - $pr['both_n'] : 0;
        $w = $wfProv[$p] ?? [];
        arsort($w);
        $wk = array_key_first($w);
        $rows[] = [['text' => $p, 'bold' => true], $n($r['n']), $pr ? $pc($pr['both_n'], $pu, 0) : '—',
            $badge($pc($r['gap'], $m), $gr > 0.2 ? 'Critical' : ($gr > 0.1 ? 'High' : ($gr > 0.05 ? 'Medium' : 'Low'))),
            $pc($r['declined'], $r['n']), $pc($r['any_exception'], $r['n']), $pc($r['components'], $r['n']), $pc($r['closed_before'], $r['n']), $n($r['no_serial']),
            ['text' => $wk ? $short[$wk] . ' (' . $n($w[$wk]) . ')' : '—', 'align' => 'left']];
    }
    $doc->table([2.4, 1.6, 1.4, 1.5, 1.5, 1.5, 1.6, 1.5, 1.5, 2.9], $rows,
        ['size' => 8, 'zebra' => $zebra, 'align' => ['left', 'right', 'right', 'center', 'right', 'right', 'right', 'right', 'right', 'left']]);
    $doc->heading('Files behind the comparison', 3);
    $rows = [['Agency', 'Province', 'Files', 'Rows', 'Phase chosen on import', 'Last import', 'Note']];
    foreach ($G['files'] as $r) {
        $ov = $r['agency'] === 'Sentech' ? ($G['file_overlap'][$r['province']] ?? 0) : 0;
        $rows[] = [$r['agency'], $r['province'], ['text' => (string)(int)$r['files'], 'align' => 'right'], ['text' => $n($r['rows_n']), 'align' => 'right'],
            implode(', ', array_map(fn($x) => bdm_appr_phase_label((int)$x), explode(',', (string)$r['phases']))), format_datetime($r['last_import']),
            $ov ? $badge($n($ov) . ' STB serials in more than one file', 'High') : ''];
    }
    $doc->table([1.7, 2.6, 1.1, 1.8, 3.2, 3.0, 4.0], $rows, ['size' => 8, 'zebra' => $zebra]);

    // --- 7. Action plan -------------------------------------------------------------------------------
    $doc->heading('7. Corrective action plan');
    $doc->para('Every correction from the findings, with an owner and a target date counted from the issue of this report. Progress is tested by re-running this report after each '
        . 'corrected file is imported: the fit-for-purpose criteria in section 2 are the measures of success.');
    $rows = [['#', 'Finding', 'Action', 'Owner', 'Priority', 'Due']];
    foreach ($actions as $i => [$fi, $act, $sev, $owner, $due]) {
        $rows[] = [(string)($i + 1), $fi, $act, $owner, $badge($sev), $due];
    }
    $doc->table([0.7, 1.2, 9.0, 2.9, 1.8, 1.8], $rows, ['size' => 8.5, 'zebra' => $zebra, 'align' => ['center', 'center', 'left', 'left', 'center', 'center']]);

    // --- 8. Installer flagship ----------------------------------------------------------------------
    $doc->heading('8. Installer flagship: poor submissions');
    $doc->para('Each installer entity is scored on the quality of the installations it submitted through Sentech. The score (0 = clean, 100 = every row failing every test) weighs: '
        . implode(', ', array_map(fn($k, $w) => BDM_GAP_SCORE_LABELS[$k] . " $w%", array_keys(BDM_GAP_SCORE_WEIGHTS), BDM_GAP_SCORE_WEIGHTS)) . '. Bands: '
        . implode(', ', array_map(fn($b, $min) => "$b ≥ $min", array_keys(BDM_GAP_BANDS), BDM_GAP_BANDS)) . ', Low below ' . min(BDM_GAP_BANDS) . '. The programme as a whole scores '
        . number_format($programme['score'], 1) . ', so a Critical installer submits about twice the programme\'s level of problems. Installers with fewer than ' . BDM_GAP_MIN_ROWS
        . ' rows are scored but not ranked.');
    $doc->table(array_fill(0, 5, $W / 5), [
        [$badge('Critical'), $badge('High'), $badge('Medium'), $badge('Low'), ['text' => 'Share of not-agreed rows', 'bold' => true, 'align' => 'center']],
        [['text' => $n($bandCount['Critical']) . ' installers', 'align' => 'center', 'bold' => true], ['text' => $n($bandCount['High']) . ' installers', 'align' => 'center', 'bold' => true],
         ['text' => $n($bandCount['Medium']) . ' installers', 'align' => 'center', 'bold' => true], ['text' => $n($bandCount['Low']) . ' installers', 'align' => 'center', 'bold' => true],
         ['text' => $pc($flaggedGap, $S['g']['n']) . ' from Critical / High', 'align' => 'center', 'bold' => true]],
    ], ['header' => false, 'size' => 10]);
    $doc->para("Critical and High installers submitted {$n($flaggedRows)} Sentech rows ({$pc($flaggedRows, $sRows)} of all) and {$n($flaggedGap)} of the {$n($S['g']['n'])} rows USAASA did not agree with.");
    $doc->heading('Watch list — the ' . count($top) . ' poorest submitters', 3);
    $rows = [['#', 'Installer', 'Province', 'Rows', 'Not agreed', 'Declined', 'Excep-tions', 'Shared STB', 'Missing serials', 'Closed before', 'Score', 'Band']];
    $rank = 0;
    foreach ($top as $i) {
        $rows[] = [(string)++$rank, ['text' => $i['name'], 'bold' => true], $i['provinces'][0] ?? '', $n($i['n']), $pct1($i['rates']['gap']), $pct1($i['rates']['declined']),
            $pct1($i['rates']['any_exception']), $pct1($i['rates']['s_shared']), $pct1($i['rates']['components']), $pct1($i['rates']['closed_before']),
            ['text' => number_format($i['score'], 1), 'bold' => true], $badge($i['band'])];
    }
    $rows[] = array_map(fn($c) => (is_array($c) ? $c : ['text' => $c]) + ['fill' => $zebra, 'bold' => true], ['', 'Programme average', '', $n($programme['n']),
        $pct1($programme['rates']['gap']), $pct1($programme['rates']['declined']), $pct1($programme['rates']['any_exception']), $pct1($programme['rates']['s_shared']),
        $pct1($programme['rates']['components']), $pct1($programme['rates']['closed_before']), number_format($programme['score'], 1), '']);
    $doc->table([0.6, 3.8, 1.8, 1.4, 1.2, 1.4, 1.2, 1.1, 1.2, 1.2, 1.0, 1.4], $rows,
        ['size' => 7.5, 'align' => ['center', 'left', 'left', 'right', 'right', 'right', 'right', 'right', 'right', 'right', 'right', 'center']]);
    $doc->para('The full scorecard of all ' . $n(count($G['installers'])) . ' installer entities, and each installer\'s flagged rows and gap boxes, can be downloaded from the web report.',
        ['size' => 8.5, 'color' => '6B7A85', 'italic' => true]);
    $doc->heading('Consequence management by band', 3);
    $doc->table([2.0, 6.6, 4.3, 4.5], [
        ['Band', 'Required action', 'Verification', 'Payment'],
        [$badge('Critical'), 'Formal notice of poor performance; no new work allocations until a corrective action plan is accepted; contract review if no improvement within one reporting cycle.',
            '100% verification of submitted installations (call-back and site sample) before Sentech approval.', 'Withhold payment on flagged rows until corrected and re-verified; recover payments on duplicate or declined claims.'],
        [$badge('High'), 'Written warning and corrective action plan within 14 days; refresher training on job-card capture (serial scanning, mandatory fields).', '25% verification sample.', 'Pay clean rows only; flagged rows held for correction.'],
        [$badge('Medium'), 'Performance letter with the installer\'s flagged-rows list; correction within 30 days.', '10% verification sample.', 'Normal; flagged rows held.'],
        [$badge('Low'), 'Routine monitoring; recognise good performers in allocations.', 'Routine 5% sample.', 'Normal.'],
    ], ['size' => 8.5]);

    // --- 9. Oversight ------------------------------------------------------------------------------
    $doc->heading('9. Oversight framework for a fit-for-purpose Sentech approval report');
    $doc->heading('Data standard (agreed between Sentech, USAASA and the BDM office)', 3);
    $doc->bullets([
        'One row per installation, latest decision only, State = Approved; declined and pending tasks submitted separately with a reason code.',
        'Mandatory and validated: BDM Phase (same calendar as USAASA), installer entity (registered name), task type, beneficiary ID (13-digit, checksum), contact number, STB, smart card, LNB and dish serials (format-checked, no URLs), completion and closed dates (closed ≥ completed ≤ extract date).',
        'One file per province per extract, with a fixed cut-off date shared with USAASA; files named Province_Agency_Phase_CutOffDate.',
    ], true);
    $doc->heading('Monthly reconciliation cycle', 3);
    $doc->bullets([
        [['Day 1–3: ', ['bold' => true]], ['Sentech and USAASA submit approvals for the same cut-off date; both imported (Approvals > import, "All phases").', []]],
        [['Day 4: ', ['bold' => true]], ['BDM office reviews import exceptions and rejects non-conforming rows; this report is re-run.', []]],
        [['Day 5–10: ', ['bold' => true]], ['gap register shared with Sentech (data corrections) and USAASA (reason codes for unexplained boxes); flagged-row lists issued to Critical / High installers.', []]],
        [['Day 15: ', ['bold' => true]], ['joint reconciliation meeting; agreement rate, fit-for-purpose criteria and action-plan progress signed off by both agencies.', []]],
        [['Quarterly: ', ['bold' => true]], ['installer watch list reviewed by the contract manager; consequence management applied.', []]],
    ]);
    $doc->heading('Key oversight indicators', 3);
    $doc->table([9.4, 4.0, 4.0], [
        ['Indicator', 'Target', 'Now'],
        ['Sentech approvals confirmed by USAASA', '≥ 95%', $pc($B['both_n'], $B['sentech'])],
        ['Declined rows in the Sentech approval report', '0', $n($decl)],
        ['Duplicate rows per STB serial', '0', $n($B['s_extra_rows'])],
        ['Phase agreement on agreed boxes', '≥ 99%', $pc($B['both_n'] - $B['phase_diff'], $B['both_n'])],
        ['Rows with complete component serials', '≥ 98%', $pc($sRows - $comp, $sRows)],
        ['Unexplained gap boxes (after USAASA reason codes)', '0', $n($wf['unexplained'])],
        ['Critical installers by the next quarter', '0', $n($bandCount['Critical'])],
    ], ['size' => 9, 'zebra' => $zebra, 'align' => ['left', 'center', 'center']]);

    // --- 10. Method -------------------------------------------------------------------------------
    $doc->heading('10. Method and data notes');
    $notes = [
        [['Source: ', ['bold' => true]], ['the rows of every Sentech and USAASA approvals file imported under BDM > Approvals (rows rejected on import excluded), ' . ($phase !== null ? 'limited to rows recorded under ' . $scope : 'all phases') . '.', []]],
        [['Matching: ', ['bold' => true]], ['boxes are matched on the STB serial with spaces, dashes and letter case ignored. A box is "agreed" when both agencies have at least one row for it; "Sentech-only" when only Sentech has.', []]],
        [['Agreement ', ['bold' => true]], ['= boxes in both ÷ boxes in either. ', []], ['Confirmation ', ['bold' => true]], ['= boxes in both ÷ boxes approved by Sentech.', []]],
        [['Gap reasons ', ['bold' => true]], ['are assigned in the order of section 3; a box that meets several conditions is counted under the first. "Completed after USAASA\'s file cut-off" uses the latest completion date in USAASA\'s file for the province. "Beneficiary approved by USAASA under another STB" matches the beneficiary ID or smart card number.', []]],
        [['Row-level rates ', ['bold' => true]], ['(sections 2, 4, 6, 8) count Sentech rows, so a box reported three times counts three times — which is how the duplication shows.', []]],
        [['Limits: ', ['bold' => true]], ['the data shows what USAASA approved, not why it did not approve the rest; the "No data explanation" group can only be closed with USAASA\'s reason codes. Installer names are taken as written in the files.', []]],
    ];
    if ($noSerial) {
        $notes[] = 'Approval rows without an STB serial (not matched): ' . implode(', ', array_map(fn($a, $c) => $n($c) . " $a", array_keys($noSerial), $noSerial)) . '.';
    }
    $doc->bullets($notes);
}

$doc->send('sentech_gap_analysis' . ($phaseParam !== null ? "_phase-$phaseParam" : '') . '_' . date('Ymd') . '.docx');
