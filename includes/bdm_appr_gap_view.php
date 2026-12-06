<?php
/**
 * The Sentech approval gap analysis report — rendered inside bdm/approvals_compare.php (?view=report).
 * Expects from the page: $pdo, $phase, $phaseParam, $builtAt, $qs, $provRows, $tot, $noSerial.
 * The figures come from bdm_appr_gap_prepare.php (shared with the PowerPoint export).
 */
require __DIR__ . '/bdm_appr_gap_prepare.php';
?>
<style>
.rp h2 { margin: 0 0 6px; }
.rp h3 { margin: 16px 0 6px; font-size: 15px; }
.rp p, .rp li { font-size: 13.5px; line-height: 1.5; }
.rp table td, .rp table th { font-size: 13px; vertical-align: top; }
.rp .num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
.rp .bar { display: inline-block; height: 9px; border-radius: 3px; background: var(--orange); vertical-align: middle; }
.rp .bar.grey { background: #c9d3dc; }
.rp .finding { border: 1px solid var(--border); border-left: 4px solid var(--orange); border-radius: 6px; padding: 10px 14px; margin: 0 0 10px; background: #fff; }
.rp .finding.sev-Critical { border-left-color: #7a1c16; }
.rp .finding.sev-High { border-left-color: var(--red); }
.rp .finding.sev-Medium { border-left-color: var(--amber); }
.rp .finding.sev-Low { border-left-color: var(--accent); }
.rp .finding h3 { margin: 0 0 6px; display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
.rp .finding dl { display: grid; grid-template-columns: 110px 1fr; gap: 4px 10px; margin: 0; font-size: 13px; }
.rp .finding dt { font-weight: 600; color: #46545f; }
.rp .finding dd { margin: 0; }
.rp .finding ol { margin: 0; padding-left: 18px; }
.rp .toc { columns: 2; font-size: 13.5px; margin: 0; padding-left: 18px; }
.rp .verdict { font-size: 15px; font-weight: 600; }
.rp .flagship { border-top: 4px solid #7a1c16; }
.rp .lead { font-size: 14px; }
@media print {
    .sidenav, .topbar, .no-print, .pr-tabs { display: none !important; }
    .rp .card { break-inside: avoid-page; box-shadow: none; }
    .rp .finding { break-inside: avoid; }
    body { background: #fff; }
}
</style>

<div class="rp">
<div class="page-header">
    <div>
        <h1>Sentech approval gap analysis report</h1>
        <p class="subtitle">Why USAASA does not agree with Sentech's approvals — evidence, root causes, corrective actions and the installer submission watch list (<?= e($scope) ?>)</p>
    </div>
    <div class="actions-row no-print" style="margin:0;">
        <a class="btn btn-secondary" href="<?= e($qs(['view' => null])) ?>">&larr; Comparison</a>
        <a class="btn btn-secondary" href="<?= e($qs(['export' => 'gaps'])) ?>">Gap register (CSV)</a>
        <a class="btn btn-secondary" href="<?= e($qs(['export' => 'installers'])) ?>">Installer scorecard (CSV)</a>
        <a class="btn btn-secondary" href="<?= e($qs(['export' => 'pptx'])) ?>">Export to PowerPoint</a>
        <a class="btn btn-secondary" href="<?= e($qs(['export' => 'docx'])) ?>">Export to Word</a>
        <button type="button" class="btn btn-primary" onclick="window.print()">Print / save as PDF</button>
    </div>
</div>

<nav class="pr-tabs" aria-label="Phase">
    <a class="pr-tab<?= $phase === null ? ' is-active' : '' ?>" href="<?= e($qs(['phase' => null])) ?>">Any phase</a>
    <?php foreach ([BDM_APPR_BASELINE => 'Baseline'] + BDM_PHASES as $pn => $label): ?>
        <a class="pr-tab<?= $phase === $pn ? ' is-active' : '' ?>" href="<?= e($qs(['phase' => $pn === BDM_APPR_BASELINE ? 'baseline' : $pn])) ?>"><?= e($label) ?></a>
    <?php endforeach; ?>
</nav>

<p class="hint">Data: the approvals files of both agencies as at <?= e(format_datetime($builtAt)) ?>; report calculated <?= e(format_datetime($genAt)) ?> and recalculated automatically after imports and decisions
    · <a class="no-print" href="<?= e($qs(['rebuild' => 1])) ?>">Recalculate now</a> (takes up to a minute). Rejected rows are excluded throughout.</p>

<?php if (!$sRows): ?>
    <div class="alert alert-info">No Sentech approval rows<?= $phase !== null ? ' for ' . e($scope) : '' ?> — nothing to analyse.</div>
<?php else: ?>

<!-- 1. Executive summary -------------------------------------------------------------------- -->
<div class="card">
    <h2>1. Executive summary</h2>
    <div class="alert <?= $verdict[1] ?> verdict">Overall assessment of the Sentech approval report: <?= e($verdict[0]) ?> —
        <?= $fitCount['Pass'] ?> of <?= count($fit) ?> quality criteria met, <?= $fitCount['Watch'] ?> on watch, <?= $fitCount['Fail'] ?> failed.</div>
    <div class="stats-grid">
        <div class="stat-tile"><div class="stat-num"><?= $pc($B['both_n'], $union) ?></div><div class="stat-label">Agreement (boxes in both ÷ boxes in either)</div></div>
        <div class="stat-tile"><div class="stat-num"><?= $pc($B['both_n'], $B['sentech']) ?></div><div class="stat-label">Sentech approvals confirmed by USAASA</div></div>
        <div class="stat-tile is-overdue"><div class="stat-num"><?= $n($B['s_only']) ?></div><div class="stat-label">&#9888; Sentech-only boxes (the gap)</div></div>
        <div class="stat-tile<?= $decl ? ' is-overdue' : '' ?>"><div class="stat-num"><?= $pc($decl, $sRows) ?></div><div class="stat-label">Sentech rows that are "Declined"</div></div>
        <div class="stat-tile<?= $B['s_extra_rows'] ? ' is-overdue' : '' ?>"><div class="stat-num"><?= $n($B['s_extra_rows']) ?></div><div class="stat-label">Duplicate Sentech rows (same STB)</div></div>
        <div class="stat-tile<?= $bandCount['Critical'] ? ' is-overdue' : '' ?>"><div class="stat-num"><?= $n($bandCount['Critical'] + $bandCount['High']) ?></div><div class="stat-label">Installers flagged Critical / High</div></div>
    </div>
    <p class="lead">Sentech's approval files hold <strong><?= $n($sRows) ?></strong> rows for <strong><?= $n($B['sentech']) ?></strong> distinct set-top boxes; USAASA approved
        <strong><?= $n($B['usaasa']) ?></strong> boxes. <strong><?= $n($B['both_n']) ?></strong> boxes are in both, so USAASA confirms
        <strong><?= $pc($B['both_n'], $B['sentech']) ?></strong> of what Sentech approved and the two agree on <strong><?= $pc($B['both_n'], $union) ?></strong> of all boxes either approved.
        The gap — <strong><?= $n($B['s_only']) ?></strong> boxes approved by Sentech only<?= $B['u_only'] ? ' and ' . $n($B['u_only']) . ' by USAASA only' : '' ?> — is not random:
        <strong><?= $pc($explained, $gapBoxes) ?></strong> of the Sentech-only boxes have a data condition that explains why USAASA would not (or could not yet) approve them.</p>
    <h3>Key messages</h3>
    <ol>
        <?php foreach (array_slice($F, 0, 6) as $i => $f): ?>
            <li><strong><?= e($f['title']) ?>.</strong> <?= $f['evidence'] ?></li>
        <?php endforeach; ?>
    </ol>
    <h3>Contents</h3>
    <ol class="toc">
        <li><a href="#s-fit">Fit-for-purpose test of the Sentech approval report</a></li>
        <li><a href="#s-gap">Justification of the gap: why USAASA does not agree</a></li>
        <li><a href="#s-drivers">Risk-factor comparison (agreed vs not agreed)</a></li>
        <li><a href="#s-findings">Key findings</a></li>
        <li><a href="#s-prov">Province analysis</a></li>
        <li><a href="#s-actions">Corrective action plan</a></li>
        <li><a href="#s-flagship">Installer flagship: poor submissions</a></li>
        <li><a href="#s-oversight">Oversight framework</a></li>
        <li><a href="#s-method">Method and data notes</a></li>
    </ol>
</div>

<!-- 2. Fit for purpose ------------------------------------------------------------------------ -->
<div class="card" id="s-fit">
    <h2>2. Fit-for-purpose test of the Sentech approval report</h2>
    <p>A Sentech approval report that USAASA can rely on must meet each criterion below. Shares are of all <?= $n($sRows) ?> Sentech rows unless stated.</p>
    <div class="table-wrap"><table>
        <thead><tr><th>#</th><th>Criterion</th><th>Measured as</th><th class="num">Actual</th><th class="num">Target</th><th>Status</th><th>Why it matters</th></tr></thead>
        <tbody>
        <?php foreach ($fit as $i => [$crit, $measure, $v, $target, $watch, $why]): [$st, $cls] = $fitStatus($v, $target, $watch); ?>
            <tr><td><?= $i + 1 ?></td><td><strong><?= e($crit) ?></strong></td><td><?= e($measure) ?></td>
                <td class="num"><?= number_format($v * 100, 2) ?>%</td><td class="num">&le; <?= number_format($target * 100, $target * 100 < 1 && $target > 0 ? 1 : 0) ?>%</td>
                <td><span class="badge <?= $cls ?>"><?= $st ?></span></td><td class="hint" style="margin:0;"><?= e($why) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <p class="hint">Pass: at or below target. Watch: above target but within the tolerance band. Fail: beyond tolerance — the report should not be relied on for payment until corrected.</p>
</div>

<!-- 3. Gap justification ---------------------------------------------------------------------- -->
<div class="card" id="s-gap">
    <h2>3. Justification of the gap: why USAASA does not agree</h2>
    <p>Each of the <strong><?= $n($gapBoxes) ?></strong> Sentech-only boxes is given the <em>first</em> reason below that applies to it (a waterfall, so every box is counted once).
        The order runs from conditions that make a USAASA approval impossible, through timing, to data-quality failures that make verification impossible.</p>
    <div class="table-wrap"><table>
        <thead><tr><th>Most likely reason</th><th class="num">Boxes</th><th class="num">Share of gap</th><th style="min-width:140px;"></th><th>What it means</th><th>Correction owner</th></tr></thead>
        <tbody>
        <?php $maxWf = max(1, max($wf)); foreach (BDM_GAP_REASONS as $k => [$label, $expl, $owner]): ?>
            <tr><td><strong><?= e($label) ?></strong></td><td class="num"><?= $n($wf[$k]) ?></td><td class="num"><?= $pc($wf[$k], $gapBoxes) ?></td>
                <td><span class="bar<?= $k === 'unexplained' ? ' grey' : '' ?>" style="width:<?= round($wf[$k] / $maxWf * 140) ?>px"></span></td>
                <td><?= e($expl) ?></td><td><?= e($owner) ?></td></tr>
        <?php endforeach; ?>
            <tr class="total"><td><strong>Total Sentech-only boxes</strong></td><td class="num"><strong><?= $n($gapBoxes) ?></strong></td><td class="num">100%</td><td></td>
                <td colspan="2"><?= $pc($explained, $gapBoxes) ?> explained by the data; <?= $pc($wf['unexplained'], $gapBoxes) ?> need USAASA's reason code.</td></tr>
        </tbody>
    </table></div>

    <h3>Gap reasons by province (boxes)</h3>
    <div class="table-wrap"><table>
        <thead><tr><th>Province</th><?php foreach (BDM_GAP_REASONS as [$label]): ?><th class="num" style="max-width:110px;"><?= e($label) ?></th><?php endforeach; ?><th class="num">Total</th></tr></thead>
        <tbody>
        <?php ksort($wfProv); foreach ($wfProv as $p => $r): $t = array_sum($r); $mx = array_search(max($r), $r, true); ?>
            <tr><td><?= e($p) ?></td>
                <?php foreach (BDM_GAP_REASONS as $k => $_): ?><td class="num"<?= $k === $mx ? ' style="font-weight:700;"' : '' ?>><?= isset($r[$k]) ? $n($r[$k]) : '<span class="hint">0</span>' ?></td><?php endforeach; ?>
                <td class="num"><strong><?= $n($t) ?></strong></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <p class="hint">Bold: the largest reason in the province. Download every Sentech-only box with its reason, installer and exceptions: <a class="no-print" href="<?= e($qs(['export' => 'gaps'])) ?>">gap register (CSV)</a>.</p>

    <h3>Phase classification (agreed boxes)</h3>
    <div class="table-wrap"><table style="max-width:560px;">
        <thead><tr><th>Sentech phase</th><th>USAASA phase</th><th class="num">Boxes</th><th class="num">Share</th></tr></thead>
        <tbody>
        <?php foreach ($G['phase_matrix'] as $r): $same = $r['s_phase'] === $r['u_phase']; ?>
            <tr><td><?= e($r['s_phase'] === null ? 'No phase' : bdm_appr_phase_label((int)$r['s_phase'])) ?></td>
                <td><?= e($r['u_phase'] === null ? 'No phase' : bdm_appr_phase_label((int)$r['u_phase'])) ?></td>
                <td class="num"><?= $n($r['n']) ?></td><td class="num"><?= $pc($r['n'], $B['both_n']) ?> <?= $same ? '<span class="badge badge-risk-low">match</span>' : '<span class="badge badge-risk-high">differs</span>' ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>

    <?php if ($G['top_repeats'] || $G['junk_serials']): ?>
    <h3>STB serials Sentech reports most often</h3>
    <div class="table-wrap"><table style="max-width:760px;">
        <thead><tr><th>STB serial (normalised)</th><th>Province</th><th class="num">Sentech rows</th><th class="num">USAASA rows</th></tr></thead>
        <tbody>
        <?php foreach ($G['top_repeats'] as $r): ?>
            <tr><td style="font-family:Consolas,monospace;"><?= e($r['k']) ?></td><td><?= e((string)$r['s_prov']) ?></td><td class="num"><?= $n($r['s']) ?></td><td class="num"><?= $n($r['u']) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <p class="hint">Repeats per box: <?= e(implode(' · ', array_map(fn($t, $c) => ($t >= 6 ? '6+' : $t) . '× ' . $n($c), array_keys($G['repeat_dist']), $G['repeat_dist']))) ?> boxes.</p>
    <?php endif; ?>
</div>

<!-- 4. Risk factors ------------------------------------------------------------------------------ -->
<div class="card" id="s-drivers">
    <h2>4. Risk-factor comparison: agreed against not agreed</h2>
    <p>For each data problem, the share of Sentech rows with it among boxes USAASA <em>agreed</em> with is set against the share among boxes USAASA did <em>not</em> approve.
        A ratio well above 1 means the problem is concentrated in the gap — strong evidence that it is a reason for USAASA's non-agreement. A ratio near 1 means it is a
        systemic weakness of the whole Sentech report (it does not explain the gap, but still has to be corrected).</p>
    <div class="table-wrap"><table>
        <thead><tr><th>Problem</th><th class="num">In agreed rows</th><th class="num">In not-agreed rows</th><th class="num">Ratio</th><th>Reading</th><th>Why USAASA would not agree</th></tr></thead>
        <tbody>
        <?php foreach ($lift as $k => $l): [$lab, $cls] = $liftLabel($l); ?>
            <tr><td><strong><?= e($l['label']) ?></strong></td>
                <td class="num"><?= number_format($l['ra'] * 100, 1) ?>%</td><td class="num"><?= number_format($l['rg'] * 100, 1) ?>%</td>
                <td class="num"><?= is_infinite($l['lift']) ? '—' : number_format($l['lift'], 2) . '×' ?></td>
                <td><span class="badge <?= $cls ?>"><?= $lab ?></span></td><td class="hint" style="margin:0;"><?= e($l['why']) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <p class="hint">Rows: <?= $n($S['a']['n']) ?> on agreed boxes, <?= $n($S['g']['n']) ?> on Sentech-only boxes, <?= $n($S['n']['n']) ?> without an STB serial (not compared; see Finding on STB serials).</p>
</div>

<!-- 5. Findings ---------------------------------------------------------------------------------- -->
<div class="card" id="s-findings">
    <h2>5. Key findings</h2>
    <p>Ordered by severity. Each finding gives the evidence, its effect on the approval report, the likely root cause and the corrections required.</p>
    <?php foreach ($F as $i => $f): ?>
        <div class="finding sev-<?= $f['sev'] ?>">
            <h3><span>F<?= $i + 1 ?>. <?= e($f['title']) ?></span> <span class="badge <?= $sevClass[$f['sev']] ?>"><?= $f['sev'] ?></span></h3>
            <dl>
                <dt>Evidence</dt><dd><?= $f['evidence'] ?></dd>
                <dt>Impact</dt><dd><?= e($f['impact']) ?></dd>
                <dt>Root cause</dt><dd><?= e($f['cause']) ?></dd>
                <dt>Correction</dt><dd><ol><?php foreach ($f['recs'] as $r): ?><li><?= e($r) ?></li><?php endforeach; ?></ol></dd>
            </dl>
        </div>
    <?php endforeach; ?>
</div>

<!-- 6. Provinces ------------------------------------------------------------------------------- -->
<div class="card" id="s-prov">
    <h2>6. Province analysis</h2>
    <p>Sentech rows per province, worst agreement first. Percentages are of the province's Sentech rows; "not agreed" is of the rows with an STB serial.</p>
    <div class="table-wrap"><table>
        <thead><tr><th>Province</th><th class="num">Sentech rows</th><th class="num">Box agreement</th><th class="num">Not agreed</th><th class="num">Declined</th><th class="num">Exceptions</th>
            <th class="num">Missing component serials</th><th class="num">Closed before completed</th><th class="num">No STB serial</th><th>Largest gap reason</th></tr></thead>
        <tbody>
        <?php foreach ($provs as $p => $r): $m = $r['agreed'] + $r['gap']; $gr = $m ? $r['gap'] / $m : 0; $pr = $provRows[$p] ?? null; $pu = $pr ? $pr['usaasa'] + $pr['sentech'] - $pr['both_n'] : 0;
            $w = $wfProv[$p] ?? []; arsort($w); $wk = array_key_first($w); ?>
            <tr><td><strong><?= e($p) ?></strong></td><td class="num"><?= $n($r['n']) ?></td>
                <td class="num"><?= $pr ? $pc($pr['both_n'], $pu, 0) : '—' ?></td>
                <td class="num"><span class="badge <?= $gr > 0.2 ? 'badge-risk-critical' : ($gr > 0.1 ? 'badge-risk-high' : ($gr > 0.05 ? 'badge-risk-medium' : 'badge-risk-low')) ?>"><?= $pc($r['gap'], $m) ?></span></td>
                <td class="num"><?= $pc($r['declined'], $r['n']) ?></td><td class="num"><?= $pc($r['any_exception'], $r['n']) ?></td><td class="num"><?= $pc($r['components'], $r['n']) ?></td>
                <td class="num"><?= $pc($r['closed_before'], $r['n']) ?></td><td class="num"><?= $n($r['no_serial']) ?></td>
                <td><?= $wk ? e(BDM_GAP_REASONS[$wk][0]) . ' (' . $n($w[$wk]) . ')' : '—' ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <h3>Files behind the comparison</h3>
    <div class="table-wrap"><table>
        <thead><tr><th>Agency</th><th>Province</th><th class="num">Files</th><th class="num">Rows</th><th>Phase chosen on import</th><th>Last import</th><th>Note</th></tr></thead>
        <tbody>
        <?php foreach ($G['files'] as $r): $ov = $r['agency'] === 'Sentech' ? ($G['file_overlap'][$r['province']] ?? 0) : 0; ?>
            <tr><td><?= e($r['agency']) ?></td><td><?= e($r['province']) ?></td><td class="num"><?= (int)$r['files'] ?></td><td class="num"><?= $n($r['rows_n']) ?></td>
                <td><?= e(implode(', ', array_map(fn($x) => bdm_appr_phase_label((int)$x), explode(',', (string)$r['phases'])))) ?></td><td><?= e(format_datetime($r['last_import'])) ?></td>
                <td><?= $ov ? '<span class="badge badge-risk-high">' . $n($ov) . ' STB serials in more than one file</span>' : '' ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
</div>

<!-- 7. Action plan ------------------------------------------------------------------------------ -->
<div class="card" id="s-actions">
    <h2>7. Corrective action plan</h2>
    <p>Every correction from the findings, with an owner and a target date counted from the issue of this report. Progress should be tested by re-running this report after each corrected file is imported:
        the fit-for-purpose criteria in section 2 are the measures of success.</p>
    <div class="table-wrap"><table>
        <thead><tr><th>#</th><th>Finding</th><th>Action</th><th>Owner</th><th>Priority</th><th>Due</th></tr></thead>
        <tbody>
        <?php foreach ($actions as $i => [$fi, $act, $sev, $owner, $due]): ?>
            <tr><td><?= $i + 1 ?></td><td><?= $fi ?></td><td><?= e($act) ?></td><td><?= e($owner) ?></td><td><span class="badge <?= $sevClass[$sev] ?>"><?= $sev ?></span></td><td><?= $due ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
</div>

<!-- 8. Installer flagship ----------------------------------------------------------------------- -->
<div class="card flagship" id="s-flagship">
    <h2>8. Installer flagship: poor submissions</h2>
    <p>Each installer entity is scored on the quality of the installations it submitted through Sentech. The score (0 = clean, 100 = every row failing every test) weighs:
        <?= e(implode(', ', array_map(fn($k, $w) => BDM_GAP_SCORE_LABELS[$k] . " $w%", array_keys(BDM_GAP_SCORE_WEIGHTS), BDM_GAP_SCORE_WEIGHTS))) ?>.
        Bands: <?= e(implode(', ', array_map(fn($b, $min) => "$b ≥ $min", array_keys(BDM_GAP_BANDS), BDM_GAP_BANDS))) ?>, Low below <?= min(BDM_GAP_BANDS) ?>.
        The programme as a whole scores <strong><?= number_format($programme['score'], 1) ?></strong>, so a Critical installer submits about twice the programme's level of problems.
        Installers with fewer than <?= BDM_GAP_MIN_ROWS ?> rows are scored in the CSV but not ranked here.</p>
    <div class="stats-grid">
        <div class="stat-tile is-overdue"><div class="stat-num"><?= $n($bandCount['Critical']) ?></div><div class="stat-label"><span class="badge badge-risk-critical">Critical</span> installers</div></div>
        <div class="stat-tile is-overdue"><div class="stat-num"><?= $n($bandCount['High']) ?></div><div class="stat-label"><span class="badge badge-risk-high">High</span> installers</div></div>
        <div class="stat-tile"><div class="stat-num"><?= $n($bandCount['Medium']) ?></div><div class="stat-label"><span class="badge badge-risk-medium">Medium</span> installers</div></div>
        <div class="stat-tile"><div class="stat-num"><?= $n($bandCount['Low']) ?></div><div class="stat-label"><span class="badge badge-risk-low">Low</span> installers</div></div>
        <div class="stat-tile"><div class="stat-num"><?= $pc($flaggedGap, $S['g']['n']) ?></div><div class="stat-label">of not-agreed rows come from Critical / High installers</div></div>
    </div>
    <p>Critical and High installers submitted <strong><?= $n($flaggedRows) ?></strong> Sentech rows (<?= $pc($flaggedRows, $sRows) ?> of all) and <strong><?= $n($flaggedGap) ?></strong> of the
        <?= $n($S['g']['n']) ?> rows USAASA did not agree with.</p>
    <h3>Watch list — the <?= count($top) ?> poorest submitters</h3>
    <div class="table-wrap"><table>
        <thead><tr><th>#</th><th>Installer</th><th>Provinces</th><th class="num">Rows</th><th class="num">Not agreed</th><th class="num">Declined</th><th class="num">Exceptions</th>
            <th class="num">Shared STB</th><th class="num">Missing serials</th><th class="num">Closed before</th><th class="num">Score</th><th>Band</th><th>Main issues</th><th class="no-print">Evidence</th></tr></thead>
        <tbody>
        <?php $rank = 0; foreach ($top as $ik => $i): $rt = fn($k) => number_format($i['rates'][$k] * 100, 1) . '%'; [, $bc] = bdm_appr_gap_band($i['score']); ?>
            <tr><td><?= ++$rank ?></td><td><strong><?= e($i['name']) ?></strong></td><td><?= e(implode(', ', $i['provinces'])) ?></td><td class="num"><?= $n($i['n']) ?></td>
                <td class="num"><?= $rt('gap') ?></td><td class="num"><?= $rt('declined') ?></td><td class="num"><?= $rt('any_exception') ?></td><td class="num"><?= $rt('s_shared') ?></td>
                <td class="num"><?= $rt('components') ?></td><td class="num"><?= $rt('closed_before') ?></td><td class="num"><strong><?= number_format($i['score'], 1) ?></strong></td>
                <td><span class="badge <?= $bc ?>"><?= $i['band'] ?></span></td>
                <td><?= e(implode('; ', array_map(fn($k) => BDM_GAP_SCORE_LABELS[$k], $i['top']))) ?></td>
                <td class="no-print" style="white-space:nowrap;"><a href="<?= e($qs(['export' => 'installer_rows', 'installer' => $ik])) ?>">Flagged rows</a> ·
                    <a href="<?= e($qs(['export' => 'gaps', 'installer' => $ik])) ?>">Gap boxes</a></td></tr>
        <?php endforeach; ?>
            <tr class="total"><td></td><td>Programme average</td><td></td><td class="num"><?= $n($programme['n']) ?></td>
                <?php foreach (['gap', 'declined', 'any_exception', 's_shared', 'components', 'closed_before'] as $k): ?><td class="num"><?= number_format($programme['rates'][$k] * 100, 1) ?>%</td><?php endforeach; ?>
                <td class="num"><?= number_format($programme['score'], 1) ?></td><td colspan="3"></td></tr>
        </tbody>
    </table></div>
    <p class="hint">Full scorecard of all <?= $n(count($G['installers'])) ?> installer entities: <a href="<?= e($qs(['export' => 'installers'])) ?>">installer scorecard (CSV)</a>.
        Installer names are grouped ignoring case and spacing; one entity spelt differently in different files is still listed more than once.</p>

    <h3>Consequence management by band</h3>
    <div class="table-wrap"><table>
        <thead><tr><th>Band</th><th>Required action</th><th>Verification</th><th>Payment</th></tr></thead>
        <tbody>
            <tr><td><span class="badge badge-risk-critical">Critical</span></td><td>Formal notice of poor performance; no new work allocations until a corrective action plan is accepted; contract review if no improvement within one reporting cycle.</td>
                <td>100% verification of submitted installations (call-back and site sample) before Sentech approval.</td><td>Withhold payment on flagged rows until corrected and re-verified; recover payments on duplicate or declined claims.</td></tr>
            <tr><td><span class="badge badge-risk-high">High</span></td><td>Written warning and corrective action plan within 14 days; refresher training on job-card capture (serial scanning, mandatory fields).</td>
                <td>25% verification sample.</td><td>Pay clean rows only; flagged rows held for correction.</td></tr>
            <tr><td><span class="badge badge-risk-medium">Medium</span></td><td>Performance letter with the installer's flagged-rows list; correction within 30 days.</td>
                <td>10% verification sample.</td><td>Normal, flagged rows held.</td></tr>
            <tr><td><span class="badge badge-risk-low">Low</span></td><td>No action beyond routine monitoring; recognise good performers in allocations.</td><td>Routine 5% sample.</td><td>Normal.</td></tr>
        </tbody>
    </table></div>
</div>

<!-- 9. Oversight framework --------------------------------------------------------------------- -->
<div class="card" id="s-oversight">
    <h2>9. Oversight framework for a fit-for-purpose Sentech approval report</h2>
    <h3>Data standard (agreed between Sentech, USAASA and the BDM office)</h3>
    <ol>
        <li>One row per installation, latest decision only, State = Approved; declined and pending tasks submitted separately with a reason code.</li>
        <li>Mandatory and validated: BDM Phase (same calendar as USAASA), installer entity (registered name), task type, beneficiary ID (13-digit, checksum), contact number, STB, smart card, LNB and dish serials (format-checked, no URLs), completion and closed dates (closed &ge; completed &le; extract date).</li>
        <li>One file per province per extract, with a fixed cut-off date shared with USAASA; files named <em>Province_Agency_Phase_CutOffDate</em>.</li>
    </ol>
    <h3>Monthly reconciliation cycle</h3>
    <ol>
        <li><strong>Day 1–3:</strong> Sentech and USAASA submit approvals for the same cut-off date; both imported here (Approvals &gt; import, "All phases").</li>
        <li><strong>Day 4:</strong> BDM office reviews import exceptions and rejects non-conforming rows; this report is re-run.</li>
        <li><strong>Day 5–10:</strong> Gap register shared with Sentech (data corrections) and USAASA (reason codes for unexplained boxes); installer flagged-row lists issued to Critical / High installers.</li>
        <li><strong>Day 15:</strong> Joint reconciliation meeting: agreement rate, fit-for-purpose criteria and action-plan progress signed off by both agencies.</li>
        <li><strong>Quarterly:</strong> installer watch list reviewed by the contract manager; consequence management applied.</li>
    </ol>
    <h3>Key oversight indicators (targets)</h3>
    <ul>
        <li>Sentech approvals confirmed by USAASA &ge; 95% (now <?= $pc($B['both_n'], $B['sentech']) ?>).</li>
        <li>Declined rows in the Sentech approval report = 0 (now <?= $n($decl) ?>).</li>
        <li>Duplicate rows per STB serial = 0 (now <?= $n($B['s_extra_rows']) ?>).</li>
        <li>Phase agreement on agreed boxes &ge; 99% (now <?= $pc($B['both_n'] - $B['phase_diff'], $B['both_n']) ?>).</li>
        <li>Rows with complete component serials &ge; 98% (now <?= $pc($sRows - $comp, $sRows) ?>).</li>
        <li>Unexplained gap boxes = 0 after USAASA reason codes (now <?= $n($wf['unexplained']) ?>).</li>
        <li>Critical installers = 0 by the next quarter (now <?= $n($bandCount['Critical']) ?>).</li>
    </ul>
</div>

<!-- 10. Method ------------------------------------------------------------------------------- -->
<div class="card" id="s-method">
    <h2>10. Method and data notes</h2>
    <ul>
        <li><strong>Source:</strong> the rows of every Sentech and USAASA approvals file imported under BDM &gt; Approvals (rows rejected on import excluded), <?= $phase !== null ? 'limited to rows recorded under ' . e($scope) : 'all phases' ?>.</li>
        <li><strong>Matching:</strong> boxes are matched on the STB serial with spaces, dashes and letter case ignored. A box is "agreed" when both agencies have at least one row for it; "Sentech-only" when only Sentech has.</li>
        <li><strong>Agreement</strong> = boxes in both ÷ boxes in either. <strong>Confirmation</strong> = boxes in both ÷ boxes approved by Sentech.</li>
        <li><strong>Gap reasons</strong> are assigned in the order of section 3; a box that meets several conditions is counted under the first. "Completed after USAASA's file cut-off" uses the latest completion date in USAASA's file for the province.
            "Beneficiary approved by USAASA under another STB" matches the beneficiary ID or smart card number.</li>
        <li><strong>Row-level rates</strong> (sections 2, 4, 6, 8) count Sentech rows, so a box reported three times counts three times — which is how the duplication shows.</li>
        <li><strong>Limits:</strong> the data shows what USAASA approved, not why it did not approve the rest; the "No data explanation" group can only be closed with USAASA's reason codes.
            Installer names are taken as written in the files.</li>
        <?php if ($noSerial): ?><li>Approval rows without an STB serial (not matched): <?= e(implode(', ', array_map(fn($a, $c) => $n($c) . " $a", array_keys($noSerial), $noSerial))) ?>.</li><?php endif; ?>
    </ul>
</div>
<?php endif; ?>
</div>
