<?php
/**
 * PowerPoint export of the Sentech approval gap analysis report (bdm/approvals_compare.php?view=report&export=pptx).
 * Included in the page's scope after bdm_appr_gap_prepare.php; builds the deck from the same figures as the web
 * report and sends it as a download.
 */
require_once __DIR__ . '/pptx_writer.php';

$plain = fn(string $s) => html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
$C = ['brand' => '3A3B3D', 'orange' => 'F58220', 'text' => '1D2730', 'muted' => '6B7A85', 'border' => 'D9DEE3', 'grey' => 'F4F6F8', 'white' => 'FFFFFF',
    'Critical' => '7A1C16', 'High' => 'B3261E', 'Medium' => 'A86400', 'Low' => '0A7D55'];
$tint = ['Critical' => 'F3D9D7', 'High' => 'FDE3E1', 'Medium' => 'FFF2D6', 'Low' => 'E1F3EA', 'Fail' => 'FDE3E1', 'Watch' => 'FFF2D6', 'Pass' => 'E1F3EA'];
$tintText = ['Critical' => '7A1C16', 'High' => 'B3261E', 'Medium' => 'A86400', 'Low' => '0A5C3B', 'Fail' => 'B3261E', 'Watch' => 'A86400', 'Pass' => '0A5C3B'];
$badge = fn(string $label, ?string $key = null) => ['text' => $label, 'fill' => $tint[$key ?? $label] ?? $C['grey'], 'color' => $tintText[$key ?? $label] ?? $C['text'], 'bold' => true, 'align' => 'ctr'];
$pct1 = fn(float $r) => number_format($r * 100, 1) . '%';
$title = 'Sentech approval gap analysis';
$scopeLabel = $phase !== null ? $scope : 'All phases';

$deck = new PptxWriter("$title — $scopeLabel", (string)(current_user()['full_name'] ?? ''));
$page = 0;
$L = 0.5;                       // left margin
$CW = PptxWriter::W - 2 * $L;   // content width

/** A content slide with the standard heading, section label and footer. */
$slide = function (string $heading, string $section = '', string $sub = '') use ($deck, &$page, $C, $L, $CW, $title, $scopeLabel): PptxSlide {
    $s = $deck->slide();
    $page++;
    $s->rect(0, 0, PptxWriter::W, 0.12, $C['orange']);
    if ($section !== '') {
        $s->text($L, 0.28, $CW, 0.3, strtoupper($section), ['size' => 10, 'bold' => true, 'color' => $C['orange'], 'inset' => 0]);
    }
    $s->text($L, 0.52, $CW, 0.6, $heading, ['size' => 24, 'bold' => true, 'color' => $C['brand'], 'inset' => 0]);
    if ($sub !== '') {
        $s->text($L, 1.08, $CW, 0.4, $sub, ['size' => 12, 'color' => $C['muted'], 'inset' => 0]);
    }
    $s->rect($L, PptxWriter::H - 0.45, $CW, 0.01, $C['border']);
    $s->text($L, PptxWriter::H - 0.42, $CW - 1, 0.3, "$title · $scopeLabel", ['size' => 9, 'color' => $C['muted'], 'inset' => 0]);
    $s->text($L + $CW - 1, PptxWriter::H - 0.42, 1, 0.3, (string)$page, ['size' => 9, 'color' => $C['muted'], 'align' => 'r', 'inset' => 0]);
    return $s;
};
/** KPI tile: big number, label. */
$tile = function (PptxSlide $s, float $x, float $y, float $w, float $h, string $num, string $label, string $accent) use ($C) {
    $s->rect($x, $y, $w, $h, $C['white'], $C['border']);
    $s->rect($x, $y, $w, 0.06, $accent);
    $s->text($x + 0.1, $y + 0.15, $w - 0.2, 0.6, $num, ['size' => 26, 'bold' => true, 'color' => $C['brand']]);
    $s->text($x + 0.1, $y + 0.75, $w - 0.2, $h - 0.8, $label, ['size' => 11, 'color' => $C['muted']]);
};

// --- 1. Title -----------------------------------------------------------------------------
$s = $deck->slide();
$page++;
$s->background($C['brand']);
$s->rect(0, 0, 0.25, PptxWriter::H, $C['orange']);
$s->text(0.9, 1.5, 11.5, 0.4, 'BDM PROGRAMME · SENTECH AGAINST USAASA APPROVALS', ['size' => 13, 'bold' => true, 'color' => $C['orange'], 'inset' => 0]);
$s->text(0.9, 2.0, 11.5, 1.6, "Sentech approval gap analysis report", ['size' => 40, 'bold' => true, 'color' => $C['white'], 'inset' => 0]);
$s->text(0.9, 3.25, 11.5, 0.9, 'Why USAASA does not agree with Sentech\'s approvals — evidence, root causes, corrective actions and the installer watch list of poor submissions',
    ['size' => 16, 'color' => 'D9DEE3', 'inset' => 0]);
$s->text(0.9, 4.5, 11.5, 0.9, ["Scope: $scopeLabel", 'Approvals data as at ' . format_datetime($builtAt) . ' · report calculated ' . format_datetime($genAt)],
    ['size' => 13, 'color' => 'D9DEE3', 'inset' => 0]);
if ($sRows) {
    $vk = $fitCount['Fail'] ? 'Fail' : ($fitCount['Watch'] ? 'Watch' : 'Pass');
    $s->text(0.9, 5.6, 11.5, 0.8, "Overall assessment: {$verdict[0]} — {$fitCount['Pass']} of " . count($fit) . " quality criteria met, {$fitCount['Watch']} on watch, {$fitCount['Fail']} failed",
        ['size' => 15, 'bold' => true, 'color' => $tintText[$vk], 'fill' => $tint[$vk], 'valign' => 'ctr', 'inset' => 0.15]);
}

if (!$sRows) {
    $s = $slide('No Sentech approval rows', '', 'There are no Sentech approval rows for ' . $scopeLabel . ' — nothing to analyse.');
} else {
    // --- 2. Executive summary --------------------------------------------------------------
    $s = $slide('Executive summary', '1 · Summary', "{$n($sRows)} Sentech rows for {$n($B['sentech'])} set-top boxes; USAASA approved {$n($B['usaasa'])} boxes");
    $tw = ($CW - 5 * 0.15) / 6;
    $tiles = [
        [$pc($B['both_n'], $union), 'Agreement (boxes in both ÷ boxes in either)', $C['orange']],
        [$pc($B['both_n'], $B['sentech']), 'Sentech approvals confirmed by USAASA', $C['orange']],
        [$n($B['s_only']), 'Sentech-only boxes (the gap)', $C['High']],
        [$pc($decl, $sRows), 'Sentech rows that are "Declined"', $decl ? $C['High'] : $C['Low']],
        [$n($B['s_extra_rows']), 'Duplicate Sentech rows (same STB)', $B['s_extra_rows'] ? $C['High'] : $C['Low']],
        [$n($bandCount['Critical'] + $bandCount['High']), 'Installers flagged Critical / High', $C['Critical']],
    ];
    foreach ($tiles as $i => [$num, $lab, $acc]) {
        $tile($s, $L + $i * ($tw + 0.15), 1.6, $tw, 1.45, $num, $lab, $acc);
    }
    $s->text($L, 3.25, $CW, 0.35, 'Key messages', ['size' => 14, 'bold' => true, 'color' => $C['brand'], 'inset' => 0]);
    $msgs = [];
    foreach (array_slice($F, 0, 5) as $f) {
        $ev = $plain($f['evidence']);
        $ev = mb_strlen($ev) > 230 ? mb_substr($ev, 0, 227) . '…' : $ev;
        $msgs[] = ['runs' => [[$f['title'] . '. ', ['bold' => true]], [$ev, []]], 'bullet' => true, 'size' => 11.5, 'spaceAfter' => 5];
    }
    $msgs[] = ['runs' => [['The gap is not random. ', ['bold' => true]], [$pc($explained, $gapBoxes) . ' of the Sentech-only boxes have a data condition that explains why USAASA would not (or could not yet) approve them; '
        . $pc($wf['unexplained'], $gapBoxes) . ' need USAASA\'s reason code.', []]], 'bullet' => true, 'size' => 11.5];
    $s->text($L, 3.6, $CW, 3.3, $msgs, ['inset' => 0]);

    // --- 3. Fit for purpose ------------------------------------------------------------------
    $s = $slide('Is the Sentech approval report fit for purpose?', '2 · Fit-for-purpose test',
        "{$verdict[0]}: {$fitCount['Pass']} of " . count($fit) . " criteria met, {$fitCount['Watch']} on watch, {$fitCount['Fail']} failed. Shares are of all {$n($sRows)} Sentech rows unless stated.");
    $rows = [['#', 'Criterion', 'Measured as', 'Actual', 'Target', 'Status']];
    foreach ($fit as $i => [$crit, $measure, $v, $target, $watch]) {
        [$st] = $fitStatus($v, $target, $watch);
        $rows[] = [(string)($i + 1), ['text' => $crit, 'bold' => true], $measure, number_format($v * 100, 2) . '%',
            '≤ ' . number_format($target * 100, $target * 100 < 1 && $target > 0 ? 1 : 0) . '%', $badge($st)];
    }
    $s->table($L, 1.55, [0.4, 3.1, 5.6, 1.05, 1.05, 1.1], $rows, ['size' => 10, 'rowH' => 0.355, 'align' => ['ctr', 'l', 'l', 'r', 'r', 'ctr'], 'zebra' => $C['grey']]);

    // --- 4. Waterfall ---------------------------------------------------------------------------
    $s = $slide('Why USAASA does not agree: reasons for the gap', '3 · Gap justification',
        "Each of the {$n($gapBoxes)} Sentech-only boxes is counted once, under the first reason that applies (order below). {$pc($explained, $gapBoxes)} are explained by the data.");
    $maxWf = max(1, max($wf));
    $y = 1.65;
    $barMax = 4.6;
    foreach (BDM_GAP_REASONS as $k => [$label, , $owner]) {
        $s->text($L, $y, 3.6, 0.5, $label, ['size' => 11.5, 'bold' => true, 'valign' => 'ctr', 'inset' => 0]);
        $bw = $wf[$k] / $maxWf * $barMax;
        $s->rect($L + 3.7, $y + 0.1, max(0.02, $bw), 0.3, $k === 'unexplained' ? 'C9D3DC' : ($k === 'after_cutoff' ? 'F4C89E' : $C['orange']));
        $s->text($L + 3.75 + $bw, $y, 1.9, 0.5, $n($wf[$k]) . '  (' . $pc($wf[$k], $gapBoxes) . ')', ['size' => 11, 'valign' => 'ctr', 'inset' => 0.02]);
        $s->text($L + 10.3, $y, 2.0, 0.5, $owner, ['size' => 10, 'color' => $C['muted'], 'valign' => 'ctr', 'inset' => 0]);
        $y += 0.56;
    }
    $s->text($L + 10.3, 1.35, 2.0, 0.3, 'Correction owner', ['size' => 10, 'bold' => true, 'color' => $C['muted'], 'inset' => 0]);
    $s->text($L, $y + 0.1, $CW, 0.8, 'Order: conditions that make a USAASA approval impossible (declined at Sentech), timing (completed after USAASA\'s file cut-off), '
        . 'then data-quality failures that make verification impossible. "No data explanation" boxes pass every test and need USAASA\'s reason code.',
        ['size' => 10.5, 'color' => $C['muted'], 'inset' => 0]);

    // Reason definitions.
    $s = $slide('What each gap reason means', '3 · Gap justification');
    $rows = [['Reason', 'Boxes', 'What it means', 'Owner']];
    foreach (BDM_GAP_REASONS as $k => [$label, $expl, $owner]) {
        $rows[] = [['text' => $label, 'bold' => true], ['text' => $n($wf[$k]), 'align' => 'r'], $expl, $owner];
    }
    $s->table($L, 1.4, [3.0, 1.0, 6.6, 1.7], $rows, ['size' => 10.5, 'rowH' => 0.58, 'zebra' => $C['grey']]);

    // --- 5. Reasons by province ------------------------------------------------------------------
    $short = ['declined' => 'Declined', 'after_cutoff' => 'After cut-off', 'swap' => 'Other STB at USAASA', 'shared' => 'Shared STB',
        'incomplete' => 'Incomplete evidence', 'integrity' => 'Data integrity', 'multi' => 'Several STBs', 'unexplained' => 'Unexplained'];
    $s = $slide('Gap reasons by province', '3 · Gap justification', 'Sentech-only boxes per province and reason; the largest reason in each province is highlighted.');
    $rows = [array_merge(['Province'], array_values($short), ['Total'])];
    ksort($wfProv);
    foreach ($wfProv as $p => $r) {
        $mx = array_search(max($r), $r, true);
        $row = [['text' => $p, 'bold' => true]];
        foreach (array_keys($short) as $k) {
            $row[] = ['text' => isset($r[$k]) ? $n($r[$k]) : '0', 'align' => 'r'] + ($k === $mx ? ['fill' => $tint['Medium'], 'bold' => true, 'color' => $tintText['Medium']] : []);
        }
        $row[] = ['text' => $n(array_sum($r)), 'align' => 'r', 'bold' => true];
        $rows[] = $row;
    }
    $totRow = [['text' => 'All provinces', 'bold' => true, 'fill' => $C['grey']]];
    foreach (array_keys($short) as $k) {
        $totRow[] = ['text' => $n($wf[$k]), 'align' => 'r', 'bold' => true, 'fill' => $C['grey']];
    }
    $totRow[] = ['text' => $n($gapBoxes), 'align' => 'r', 'bold' => true, 'fill' => $C['grey']];
    $rows[] = $totRow;
    $s->table($L, 1.55, array_merge([1.75], array_fill(0, 8, 1.17), [1.22]), $rows, ['size' => 10.5, 'rowH' => 0.38, 'align' => array_merge(['l'], array_fill(0, 9, 'ctr'))]);

    // --- 6. Phase classification and repeated serials ----------------------------------------------------
    $s = $slide('Phase classification and repeated STB serials', '3 · Gap justification',
        "{$n($B['phase_diff'])} of {$n($B['both_n'])} agreed boxes carry a different phase; {$n($B['s_repeat'])} boxes appear on more than one Sentech row.");
    $s->text($L, 1.55, 5.6, 0.3, 'Sentech phase against USAASA phase (agreed boxes)', ['size' => 12, 'bold' => true, 'inset' => 0]);
    $rows = [['Sentech phase', 'USAASA phase', 'Boxes', 'Share']];
    foreach (array_slice($G['phase_matrix'], 0, 10) as $r) {
        $same = $r['s_phase'] === $r['u_phase'];
        $rows[] = [$r['s_phase'] === null ? 'No phase' : bdm_appr_phase_label((int)$r['s_phase']), $r['u_phase'] === null ? 'No phase' : bdm_appr_phase_label((int)$r['u_phase']),
            ['text' => $n($r['n']), 'align' => 'r'], $badge($pc($r['n'], $B['both_n']), $same ? 'Pass' : 'Fail')];
    }
    $s->table($L, 1.9, [1.6, 1.6, 1.2, 1.2], $rows, ['size' => 10.5, 'rowH' => 0.34]);
    $s->text($L + 6.2, 1.55, 6.1, 0.3, 'STB serials Sentech reports most often', ['size' => 12, 'bold' => true, 'inset' => 0]);
    $rows = [['STB serial (normalised)', 'Province', 'Sentech rows', 'USAASA rows']];
    foreach ($G['top_repeats'] as $r) {
        $rows[] = [['text' => $r['k'], 'font' => 'Consolas'], (string)$r['s_prov'], ['text' => $n($r['s']), 'align' => 'r'], ['text' => $n($r['u']), 'align' => 'r']];
    }
    $s->table($L + 6.2, 1.9, [2.75, 1.35, 1.0, 1.0], $rows, ['size' => 9.5, 'rowH' => 0.3]);
    $s->text($L, 6.3, $CW, 0.5, 'Repeats per box: ' . implode(' · ', array_map(fn($t, $c) => ($t >= 6 ? '6+' : $t) . '× ' . $n($c), array_keys($G['repeat_dist']), $G['repeat_dist'])) . ' boxes.',
        ['size' => 10.5, 'color' => $C['muted'], 'inset' => 0]);

    // --- 7. Risk factors ----------------------------------------------------------------------------
    $s = $slide('Which problems drive the gap?', '4 · Risk-factor comparison',
        'Share of Sentech rows with each problem, on boxes USAASA agreed with against boxes it did not. A ratio well above 1 means the problem is concentrated in the gap.');
    $rows = [['Problem', 'In agreed rows', 'In not-agreed rows', 'Ratio', 'Reading']];
    foreach ($lift as $l) {
        [$lab] = $liftLabel($l);
        $key = match (true) { str_starts_with($lab, 'Strong') => 'Critical', $lab === 'Driver' => 'High', str_starts_with($lab, 'Systemic') => 'Medium', default => 'Low' };
        $rows[] = [['text' => $l['label'], 'bold' => true], ['text' => $pct1($l['ra']), 'align' => 'r'], ['text' => $pct1($l['rg']), 'align' => 'r'],
            ['text' => is_infinite($l['lift']) ? '—' : number_format($l['lift'], 2) . '×', 'align' => 'r', 'bold' => true], $badge($lab, $key)];
    }
    $s->table($L, 1.65, [4.2, 1.8, 1.9, 1.2, 3.2], $rows, ['size' => 10.5, 'rowH' => 0.34, 'zebra' => $C['grey']]);

    // --- 8. Findings, one slide each --------------------------------------------------------------------
    foreach ($F as $i => $f) {
        $s = $slide('F' . ($i + 1) . '. ' . $f['title'], '5 · Key findings');
        $s->text($L + $CW - 1.6, 0.28, 1.6, 0.32, $f['sev'], ['size' => 11, 'bold' => true, 'align' => 'ctr', 'valign' => 'ctr', 'color' => 'FFFFFF', 'fill' => $C[$f['sev']], 'inset' => 0.02]);
        $box = function (float $x, float $y, float $w, float $h, string $label, array|string $body, string $accent) use ($s, $C) {
            $s->rect($x, $y, $w, $h, $C['grey']);
            $s->rect($x, $y, 0.06, $h, $accent);
            $s->text($x + 0.2, $y + 0.08, $w - 0.3, 0.3, strtoupper($label), ['size' => 10, 'bold' => true, 'color' => $C['muted'], 'inset' => 0]);
            $s->text($x + 0.2, $y + 0.38, $w - 0.3, $h - 0.45, $body, ['size' => 12, 'inset' => 0]);
        };
        $box($L, 1.35, $CW, 1.55, 'Evidence', $plain($f['evidence']), $C[$f['sev']]);
        $box($L, 3.05, ($CW - 0.2) / 2, 1.35, 'Impact', $f['impact'], $C['brand']);
        $box($L + ($CW + 0.2) / 2, 3.05, ($CW - 0.2) / 2, 1.35, 'Root cause', $f['cause'], $C['brand']);
        $box($L, 4.55, $CW, 2.35, 'Correction required', array_map(fn($r) => ['text' => $r, 'bullet' => '1.', 'spaceAfter' => 4], $f['recs']), $C['orange']);
    }

    // --- 9. Provinces ------------------------------------------------------------------------------
    $s = $slide('Province analysis', '6 · Provinces', 'Worst agreement first. Percentages are of the province\'s Sentech rows; "not agreed" is of rows with an STB serial.');
    $rows = [['Province', 'Sentech rows', 'Box agreement', 'Not agreed', 'Declined', 'Exceptions', 'Missing serials', 'Closed before', 'No STB serial', 'Largest gap reason']];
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
            ['text' => $wk ? $short[$wk] . ' (' . $n($w[$wk]) . ')' : '—', 'align' => 'l']];
    }
    $s->table($L, 1.55, [1.55, 1.05, 1.05, 1.0, 0.95, 1.0, 1.05, 1.0, 0.95, 2.7], $rows,
        ['size' => 10.5, 'rowH' => 0.4, 'zebra' => $C['grey'], 'align' => ['l', 'r', 'r', 'ctr', 'r', 'r', 'r', 'r', 'r', 'l']]);

    $s = $slide('Files behind the comparison', '6 · Provinces', 'One file per agency per province is expected; overlapping Sentech files double-count approvals.');
    $rows = [['Agency', 'Province', 'Files', 'Rows', 'Phase chosen on import', 'Last import', 'Note']];
    foreach ($G['files'] as $r) {
        $ov = $r['agency'] === 'Sentech' ? ($G['file_overlap'][$r['province']] ?? 0) : 0;
        $rows[] = [$r['agency'], $r['province'], ['text' => (string)(int)$r['files'], 'align' => 'r'], ['text' => $n($r['rows_n']), 'align' => 'r'],
            implode(', ', array_map(fn($x) => bdm_appr_phase_label((int)$x), explode(',', (string)$r['phases']))), format_datetime($r['last_import']),
            $ov ? $badge($n($ov) . ' STB serials in more than one file', 'High') : ''];
    }
    $s->table($L, 1.5, [1.1, 1.8, 0.7, 1.2, 2.2, 2.0, 3.3], $rows, ['size' => 9.5, 'rowH' => 0.27]);

    // --- 10. Action plan (paged) -----------------------------------------------------------------------
    $chunks = array_chunk($actions, 9, true);
    foreach ($chunks as $ci => $chunk) {
        $s = $slide('Corrective action plan' . (count($chunks) > 1 ? ' (' . ($ci + 1) . ' of ' . count($chunks) . ')' : ''), '7 · Actions',
            'Due dates count from the issue of this report. Success is measured by the fit-for-purpose criteria when the report is re-run on corrected files.');
        $rows = [['#', 'Finding', 'Action', 'Owner', 'Priority', 'Due']];
        foreach ($chunk as $i => [$fi, $act, $sev, $owner, $due]) {
            $rows[] = [['text' => (string)($i + 1), 'align' => 'ctr'], ['text' => $fi, 'align' => 'ctr'], $act, $owner, $badge($sev), ['text' => $due, 'align' => 'ctr']];
        }
        $s->table($L, 1.55, [0.45, 0.8, 7.0, 2.0, 1.0, 1.05], $rows, ['size' => 10, 'rowH' => 0.52, 'zebra' => $C['grey']]);
    }

    // --- 11. Installer flagship --------------------------------------------------------------------------
    $s = $slide('Installer flagship: poor submissions', '8 · Installer flagship',
        'Each installer entity is scored 0–100 on the quality of what it submitted through Sentech (0 = clean).');
    $tw = ($CW - 4 * 0.15) / 5;
    foreach ([['Critical', $C['Critical']], ['High', $C['High']], ['Medium', $C['Medium']], ['Low', $C['Low']]] as $i => [$b, $col]) {
        $tile($s, $L + $i * ($tw + 0.15), 1.6, $tw, 1.4, $n($bandCount[$b]), "$b installers" . ($b === 'Low' ? '' : ' (score ≥ ' . BDM_GAP_BANDS[$b] . ')'), $col);
    }
    $tile($s, $L + 4 * ($tw + 0.15), 1.6, $tw, 1.4, $pc($flaggedGap, $S['g']['n']), 'of not-agreed rows come from Critical / High installers', $C['orange']);
    $s->text($L, 3.25, $CW, 3.6, [
        ['runs' => [['How the score works. ', ['bold' => true]], ['Weighted share of the installer\'s Sentech rows with each problem: '
            . implode(', ', array_map(fn($k, $w) => BDM_GAP_SCORE_LABELS[$k] . " $w%", array_keys(BDM_GAP_SCORE_WEIGHTS), BDM_GAP_SCORE_WEIGHTS)) . '.', []]], 'spaceAfter' => 8],
        ['runs' => [['Benchmark. ', ['bold' => true]], ['The programme as a whole scores ' . number_format($programme['score'], 1) . '; a Critical installer submits about twice the programme\'s level of problems. Installers with fewer than '
            . BDM_GAP_MIN_ROWS . ' rows are scored but not ranked.', []]], 'spaceAfter' => 8],
        ['runs' => [['Concentration. ', ['bold' => true]], ["Critical and High installers submitted {$n($flaggedRows)} Sentech rows ({$pc($flaggedRows, $sRows)} of all) and {$n($flaggedGap)} of the {$n($S['g']['n'])} rows USAASA did not agree with.", []]], 'spaceAfter' => 8],
        ['runs' => [['Evidence packs. ', ['bold' => true]], ['Each installer\'s flagged rows and gap boxes can be downloaded from the web report (watch list, "Evidence" column) and the full scorecard as CSV.', []]]],
    ], ['size' => 13, 'inset' => 0]);

    $wl = array_chunk($top, 15, true);
    $rank = 0;
    foreach ($wl as $ci => $chunk) {
        $s = $slide('Watch list — poorest submitters' . (count($wl) > 1 ? ' (' . ($ci + 1) . ' of ' . count($wl) . ')' : ''), '8 · Installer flagship',
            'Ranked by score; percentages are of the installer\'s Sentech rows ("not agreed" of rows with an STB serial).');
        $rows = [['#', 'Installer', 'Main province', 'Rows', 'Not agreed', 'Declined', 'Exceptions', 'Missing serials', 'Closed before', 'Score', 'Band']];
        foreach ($chunk as $i) {
            $rows[] = [['text' => (string)++$rank, 'align' => 'ctr'], ['text' => $i['name'], 'bold' => true], $i['provinces'][0] ?? '', ['text' => $n($i['n']), 'align' => 'r'],
                $pct1($i['rates']['gap']), $pct1($i['rates']['declined']), $pct1($i['rates']['any_exception']), $pct1($i['rates']['components']), $pct1($i['rates']['closed_before']),
                ['text' => number_format($i['score'], 1), 'bold' => true, 'align' => 'r'], $badge($i['band'])];
        }
        if ($ci === count($wl) - 1) {
            $rows[] = [['text' => '', 'fill' => $C['grey']], ['text' => 'Programme average', 'bold' => true, 'fill' => $C['grey']], ['text' => '', 'fill' => $C['grey']],
                ['text' => $n($programme['n']), 'align' => 'r', 'fill' => $C['grey']]];
            foreach (['gap', 'declined', 'any_exception', 'components', 'closed_before'] as $k) {
                $rows[count($rows) - 1][] = ['text' => $pct1($programme['rates'][$k]), 'align' => 'r', 'fill' => $C['grey'], 'bold' => true];
            }
            $rows[count($rows) - 1][] = ['text' => number_format($programme['score'], 1), 'align' => 'r', 'fill' => $C['grey'], 'bold' => true];
            $rows[count($rows) - 1][] = ['text' => '', 'fill' => $C['grey']];
        }
        $s->table($L, 1.5, [0.4, 3.35, 1.4, 0.8, 0.95, 0.9, 0.95, 1.0, 0.95, 0.7, 0.93], $rows,
            ['size' => 9.5, 'rowH' => 0.315, 'align' => ['ctr', 'l', 'l', 'r', 'r', 'r', 'r', 'r', 'r', 'r', 'ctr']]);
    }

    $s = $slide('Consequence management by band', '8 · Installer flagship');
    $s->table($L, 1.4, [1.3, 4.6, 3.2, 3.23], [
        ['Band', 'Required action', 'Verification', 'Payment'],
        [$badge('Critical'), 'Formal notice of poor performance; no new work allocations until a corrective action plan is accepted; contract review if no improvement within one reporting cycle.',
            '100% verification of submitted installations (call-back and site sample) before Sentech approval.', 'Withhold payment on flagged rows until corrected and re-verified; recover payments on duplicate or declined claims.'],
        [$badge('High'), 'Written warning and corrective action plan within 14 days; refresher training on job-card capture (serial scanning, mandatory fields).', '25% verification sample.', 'Pay clean rows only; flagged rows held for correction.'],
        [$badge('Medium'), 'Performance letter with the installer\'s flagged-rows list; correction within 30 days.', '10% verification sample.', 'Normal; flagged rows held.'],
        [$badge('Low'), 'Routine monitoring; recognise good performers in allocations.', 'Routine 5% sample.', 'Normal.'],
    ], ['size' => 12, 'rowH' => 1.05]);

    // --- 12. Oversight -------------------------------------------------------------------------------
    $s = $slide('Oversight framework for a fit-for-purpose Sentech approval report', '9 · Oversight');
    $half = ($CW - 0.3) / 2;
    $s->text($L, 1.35, $half, 0.35, 'Data standard (Sentech, USAASA and BDM office)', ['size' => 13, 'bold' => true, 'color' => $C['orange'], 'inset' => 0]);
    $s->text($L, 1.75, $half, 2.6, array_map(fn($t) => ['text' => $t, 'bullet' => '1.', 'spaceAfter' => 5], [
        'One row per installation, latest decision only, State = Approved; declined and pending tasks submitted separately with a reason code.',
        'Mandatory and validated: BDM Phase (USAASA\'s calendar), installer entity, task type, 13-digit ID, contact number, STB / smart card / LNB / dish serials (format-checked, no URLs), completion ≤ closed ≤ extract date.',
        'One file per province per extract, with a cut-off date shared with USAASA.',
    ]), ['size' => 11.5, 'inset' => 0]);
    $s->text($L + $half + 0.3, 1.35, $half, 0.35, 'Monthly reconciliation cycle', ['size' => 13, 'bold' => true, 'color' => $C['orange'], 'inset' => 0]);
    $s->text($L + $half + 0.3, 1.75, $half, 2.6, array_map(fn($t) => ['text' => $t, 'bullet' => true, 'spaceAfter' => 4], [
        'Day 1–3: both agencies submit approvals for the same cut-off; imported as "All phases".',
        'Day 4: BDM office reviews import exceptions; this report is re-run.',
        'Day 5–10: gap register to Sentech (corrections) and USAASA (reason codes); flagged-row lists to Critical / High installers.',
        'Day 15: joint reconciliation meeting signs off agreement rate, criteria and action progress.',
        'Quarterly: watch list reviewed by the contract manager; consequences applied.',
    ]), ['size' => 11.5, 'inset' => 0]);
    $s->text($L, 4.45, $CW, 0.35, 'Key oversight indicators', ['size' => 13, 'bold' => true, 'color' => $C['orange'], 'inset' => 0]);
    $s->table($L, 4.85, [6.5, 2.6, 3.23], [
        ['Indicator', 'Target', 'Now'],
        ['Sentech approvals confirmed by USAASA', '≥ 95%', $pc($B['both_n'], $B['sentech'])],
        ['Declined rows in the Sentech approval report', '0', $n($decl)],
        ['Duplicate rows per STB serial', '0', $n($B['s_extra_rows'])],
        ['Phase agreement on agreed boxes', '≥ 99%', $pc($B['both_n'] - $B['phase_diff'], $B['both_n'])],
        ['Rows with complete component serials', '≥ 98%', $pc($sRows - $comp, $sRows)],
        ['Unexplained gap boxes / Critical installers', '0 / 0', $n($wf['unexplained']) . ' / ' . $n($bandCount['Critical'])],
    ], ['size' => 10.5, 'rowH' => 0.28, 'align' => ['l', 'ctr', 'ctr'], 'zebra' => $C['grey']]);

    // --- 13. Method --------------------------------------------------------------------------------------
    $s = $slide('Method and data notes', '10 · Method');
    $notes = [
        'Source: the rows of every Sentech and USAASA approvals file imported under BDM > Approvals (rows rejected on import excluded), ' . ($phase !== null ? 'limited to rows recorded under ' . $scope : 'all phases') . '.',
        'Matching: boxes are matched on the STB serial with spaces, dashes and letter case ignored. "Agreed" = both agencies have a row for the box; "Sentech-only" = only Sentech has.',
        'Agreement = boxes in both ÷ boxes in either. Confirmation = boxes in both ÷ boxes approved by Sentech.',
        'Gap reasons are assigned in the order shown; a box meeting several conditions counts under the first. The cut-off is the latest completion date in USAASA\'s file for the province. "Beneficiary approved by USAASA under another STB" matches ID number or smart card.',
        'Row-level rates count Sentech rows, so a box reported three times counts three times — which is how duplication shows.',
        'Limits: the data shows what USAASA approved, not why it did not approve the rest; the unexplained group needs USAASA\'s reason codes. Installer names are taken as written in the files.',
    ];
    if ($noSerial) {
        $notes[] = 'Approval rows without an STB serial (not matched): ' . implode(', ', array_map(fn($a, $c) => $n($c) . " $a", array_keys($noSerial), $noSerial)) . '.';
    }
    $s->text($L, 1.4, $CW, 5.4, array_map(fn($t) => ['text' => $t, 'bullet' => true, 'spaceAfter' => 8], $notes), ['size' => 13, 'inset' => 0]);
}

$deck->send('sentech_gap_analysis' . ($phaseParam !== null ? "_phase-$phaseParam" : '') . '_' . date('Ymd') . '.pptx');
