<?php
/**
 * BDM > AI Reporting — beneficiary dashboard for the Broadcasting Digital Migration
 * programme: number of beneficiaries, the registry exception report and cleansing
 * queue, demographics by province / district / local municipality, and age and
 * gender (derived from ID numbers). Exports: demographics CSV, exception report CSV,
 * awaiting-cleansing CSV. Figures come from includes/bdm_report.php (live SQL
 * aggregates and computed insights — no external AI service). Charts use the
 * locally served Chart.js in assets/vendor.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/bdm_report.php';
require_role(['admin', 'manager']);

$report = generate_bdm_report($pdo, $_GET);
$f = $report['filters'];
$k = $report['kpis'];
$bands = $report['bands'];

// Demographics CSV: every province / district / local municipality in scope, with gender and age bands.
if (($_GET['export'] ?? '') === 'demographics') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="bdm_beneficiary_demographics_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['BDM beneficiary demographics', $report['scope_label'], 'Generated ' . $report['generated_at']]);
    fputcsv($out, array_merge(['Province', 'District municipality', 'Local municipality', 'Beneficiaries', 'Female', 'Male', 'Gender unknown'],
        array_map(fn($b) => $b === 'Unknown' ? 'Age unknown' : "Age $b", $bands)));
    foreach ($report['detail'] as $key => $d) {
        fputcsv($out, array_merge(explode('|', $key), [$d['total'], $d['Female'], $d['Male'], $d['Unknown']], array_values($d['bands'])));
    }
    fclose($out);
    exit;
}

$options = bdm_location_options($pdo, $f);
$drillParam = ['province' => 'province', 'district' => 'district', 'local' => 'local'][$report['level']];
$drillUrl = function (string $name) use ($f, $report, $drillParam): ?string {
    if ($name === 'Unspecified' || ($report['level'] === 'local' && $f['local'] !== '')) {
        return null;
    }
    return '?' . http_build_query(array_filter(array_merge($f, [$drillParam => $name])));
};
$filterQs = http_build_query(array_filter($f));
$tiles = [
    [number_format($k['beneficiaries']), 'Beneficiaries', 'is-good'],
    [number_format($k['districts']), 'Districts covered', ''],
    [number_format($k['awaiting_decision']), 'Exception report (awaiting decision)', $k['awaiting_decision'] ? 'is-warn' : ''],
    [number_format($k['awaiting_cleansing']), 'Awaiting cleansing', $k['awaiting_cleansing'] ? 'is-warn' : ''],
    [number_format($k['imported_from_registry']), 'Imported from registry', ''],
    [number_format($k['with_data_gaps']), 'Accepted with data gaps', ''],
    [$k['known_age'] ? bdm_pct($k['aged_60_plus'], $k['known_age']) : '—', 'Aged 60+', ''],
    [number_format($report['by_gender']['Female']) . ' / ' . number_format($report['by_gender']['Male']), 'Female / male', ''],
];
$issueLabels = indigent_registry_fields();

$pageTitle = 'BDM AI Reporting';
include __DIR__ . '/../includes/header.php';
?>
<div class="page-header">
    <div>
        <h1>BDM AI Reporting</h1>
        <p class="subtitle">Beneficiaries, data quality and demographics &mdash; every figure is a live database total and every insight is computed from it</p>
    </div>
    <div class="actions-row no-print" style="margin:0;">
        <button type="button" class="btn btn-secondary" onclick="window.print()">Print</button>
    </div>
</div>

<div class="card no-print">
    <form method="get" class="form-grid" style="margin:0;">
        <div class="field">
            <label for="province">Province</label>
            <select id="province" name="province" onchange="this.form.district && (this.form.district.value=''); this.form.local && (this.form.local.value=''); this.form.submit()">
                <option value="">All provinces</option>
                <?php foreach (sa_provinces() as $p): ?>
                    <option value="<?= e($p) ?>" <?= $f['province'] === $p ? 'selected' : '' ?>><?= e($p) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php if ($f['province'] !== ''): ?>
        <div class="field">
            <label for="district">District municipality</label>
            <select id="district" name="district" onchange="this.form.local && (this.form.local.value=''); this.form.submit()">
                <option value="">All districts</option>
                <?php foreach ($options['districts'] as $d): ?>
                    <option value="<?= e($d) ?>" <?= $f['district'] === $d ? 'selected' : '' ?>><?= e($d) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <?php if ($f['district'] !== ''): ?>
        <div class="field">
            <label for="local">Local municipality</label>
            <select id="local" name="local" onchange="this.form.submit()">
                <option value="">All local municipalities</option>
                <?php foreach ($options['locals'] as $l): ?>
                    <option value="<?= e($l) ?>" <?= $f['local'] === $l ? 'selected' : '' ?>><?= e($l) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <div class="field" style="align-self:end;">
            <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/bdm/ai_reporting.php">Reset</a>
        </div>
    </form>
    <p class="hint" style="margin:10px 0 0;">Showing: <strong><?= e($report['scope_label']) ?></strong>.
        Beneficiary figures as at <?= format_datetime($report['figures_at']) ?> (kept for 15 minutes) &mdash;
        <a href="?<?= e(http_build_query(array_merge(array_filter($f), ['refresh' => 1]))) ?>">Refresh figures</a>.
        Exception and cleansing figures are live and cover all import batches.</p>
</div>

<div id="cdnNotice" class="card no-print" style="display:none; border-left:4px solid var(--orange);">
    The chart library could not be loaded (check that assets/vendor/ is present on the server). All figures and tables below are complete without it.
</div>

<div class="card">
    <h2 class="sec-title">Summary</h2>
    <ul class="insight-list">
        <?php foreach ($report['insights'] as $line): ?><li><?= e($line) ?></li><?php endforeach; ?>
    </ul>
    <div class="stats-grid" style="margin-top:18px;">
        <?php foreach ($tiles as [$num, $label, $mod]): ?>
            <div class="stat-tile <?= $mod ?>"><div class="stat-num"><?= e($num) ?></div><div class="stat-label"><?= e($label) ?></div></div>
        <?php endforeach; ?>
    </div>
</div>

<div class="card">
    <h2 class="sec-title">Exception report &amp; cleansing</h2>
    <div class="actions-row no-print">
        <a class="btn" href="<?= APP_BASE_URL ?>/indigent/exceptions.php?download=csv">Export exception report (CSV)</a>
        <a class="btn" href="<?= APP_BASE_URL ?>/indigent/cleansing.php?download=csv">Export awaiting cleansing (CSV)</a>
        <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/indigent/exceptions.php">Open exception report</a>
        <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/indigent/cleansing.php">Open cleansing queue</a>
    </div>
    <p class="hint">Exports include every original registry column plus the issues found, so they can be corrected in Excel. Large exports stream straight to your download.</p>
    <div class="chart-grid">
        <div class="chart-card"><h3>Registry records by status</h3><div class="chart-box"><canvas id="chStaging"></canvas></div></div>
        <div class="chart-card"><h3>Top fields causing exceptions</h3><div class="chart-box"><canvas id="chIssues"></canvas></div></div>
    </div>
    <?php if ($report['top_issues']): ?>
    <div class="table-wrap" style="margin-top:12px;">
    <table class="report-table">
        <thead><tr><th>Field</th><th>Problem</th><th>Rows awaiting decision</th></tr></thead>
        <tbody>
        <?php foreach ($report['top_issues'] as $t): ?>
            <tr><td><strong><?= e($t['field']) ?></strong> <span class="hint"><?= e($issueLabels[$t['field']][0] ?? '') ?></span></td>
                <td><?= $t['problem'] === 'missing' ? 'Missing' : 'Invalid' ?></td><td><?= number_format((int)$t['n']) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>
</div>

<div class="card">
    <h2 class="sec-title">Beneficiaries by location &mdash; <?= e($report['level_label']) ?></h2>
    <div class="actions-row no-print">
        <a class="btn btn-secondary" href="?<?= $filterQs ? $filterQs . '&' : '' ?>export=demographics">Export demographics (CSV)</a>
    </div>
    <div class="chart-grid">
        <div class="chart-card wide"><h3>Beneficiaries by <?= e(strtolower($report['level_label'])) ?></h3><div class="chart-box tall"><canvas id="chLocation"></canvas></div></div>
        <div class="chart-card"><h3>Gender</h3><div class="chart-box"><canvas id="chGender"></canvas></div></div>
    </div>
    <div class="table-wrap" style="margin-top:12px;">
    <table class="report-table">
        <thead><tr><th><?= e($report['level_label']) ?></th><th>Beneficiaries</th><th>Share</th><th>Female</th><th>Male</th><th>Gender unknown</th></tr></thead>
        <tbody>
        <?php foreach ($report['by_location'] as $name => $d): $u = $drillUrl((string)$name); ?>
            <tr>
                <td><?= $u ? '<a href="' . e($u) . '">' . e((string)$name) . '</a>' : e((string)$name) ?></td>
                <td><?= number_format($d['total']) ?></td><td><?= bdm_pct($d['total'], $k['beneficiaries']) ?></td>
                <td><?= number_format($d['Female']) ?></td><td><?= number_format($d['Male']) ?></td><td><?= number_format($d['Unknown']) ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$report['by_location']): ?><tr><td colspan="6">No beneficiaries in this selection.</td></tr><?php endif; ?>
        </tbody>
    </table>
    </div>
    <?php if ($report['level'] !== 'local'): ?><p class="hint no-print">Click a name to drill down to its <?= $report['level'] === 'province' ? 'district municipalities' : 'local municipalities' ?>.</p><?php endif; ?>
</div>

<div class="card">
    <h2 class="sec-title">Age categories</h2>
    <p class="hint" style="margin-top:0;">Age is calculated from the date of birth in each SA ID number (as at today); beneficiaries without a valid ID number are shown as Unknown.</p>
    <div class="chart-grid">
        <div class="chart-card wide"><h3>Beneficiaries by age category and gender</h3><div class="chart-box tall"><canvas id="chAge"></canvas></div></div>
    </div>
    <div class="table-wrap" style="margin-top:12px;">
    <table class="report-table">
        <thead><tr><th><?= e($report['level_label']) ?></th><?php foreach ($bands as $b): ?><th><?= e($b) ?></th><?php endforeach; ?><th>Total</th></tr></thead>
        <tbody>
        <?php foreach ($report['by_location'] as $name => $d): ?>
            <tr><td><?= e((string)$name) ?></td>
                <?php foreach ($bands as $b): ?><td><?= number_format($d['bands'][$b]) ?></td><?php endforeach; ?>
                <td><strong><?= number_format($d['total']) ?></strong></td></tr>
        <?php endforeach; ?>
        <?php if ($report['by_location']): ?>
            <tr style="background:#f6f8fa;"><td><strong>All</strong></td>
                <?php foreach ($bands as $b): ?><td><strong><?= number_format(array_sum($report['by_band_gender'][$b])) ?></strong></td><?php endforeach; ?>
                <td><strong><?= number_format($k['beneficiaries']) ?></strong></td></tr>
        <?php endif; ?>
        </tbody>
    </table>
    </div>
</div>

<style>
    .sec-title { margin-top: 0; font-size: 15px; text-transform: uppercase; letter-spacing: .04em; color: #5b6b78; }
    .chart-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 16px; margin: 14px 0 0; }
    .chart-card { border: 1px solid var(--border); border-radius: 6px; padding: 14px; background: #fff; min-width: 0; }
    .chart-card.wide { grid-column: span 2; }
    @media (max-width: 760px) { .chart-card.wide { grid-column: auto; } }
    .chart-card h3 { margin: 0 0 10px; font-size: 14px; color: var(--brand); }
    .chart-box { position: relative; height: 260px; }
    .chart-box.tall { height: 320px; }
    .stat-tile.is-good .stat-num { color: #1e8e3e; }
    .stat-tile.is-warn .stat-num { color: #c5221f; }
    .insight-list { margin: 0; padding-left: 20px; line-height: 1.7; font-size: 13.5px; }
    table.report-table { width: 100%; border-collapse: collapse; font-size: 12.5px; }
    table.report-table th, table.report-table td { border: 1px solid var(--border); padding: 6px 9px; text-align: left; }
    table.report-table th { background: #eef2f5; }
    @media print { .no-print { display: none !important; } .chart-card.wide { grid-column: span 2; } }
</style>

<script src="<?= APP_BASE_URL ?>/assets/vendor/chart.umd.min.js"></script>
<script>
(function () {
    if (typeof Chart === 'undefined') { document.getElementById('cdnNotice').style.display = ''; return; }
    var R = <?= json_encode([
        'staging' => $report['staging'],
        'issues' => array_map(fn($t) => ['label' => $t['field'] . ($t['problem'] === 'missing' ? ' (missing)' : ' (invalid)'), 'n' => (int)$t['n']], $report['top_issues']),
        'location' => array_map(null, array_map('strval', array_keys(array_slice($report['by_location'], 0, 20, true))), array_column(array_slice($report['by_location'], 0, 20, true), 'total'),
            array_column(array_slice($report['by_location'], 0, 20, true), 'Female'), array_column(array_slice($report['by_location'], 0, 20, true), 'Male')),
        'gender' => $report['by_gender'],
        'bands' => $bands,
        'bandGender' => $report['by_band_gender'],
    ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    var NAVY = '#17365d', ORANGE = '#f29900', GREEN = '#1e8e3e', RED = '#d93025', GREY = '#c6ccd2', PINK = '#c2185b', BLUE = '#5b8def';
    Chart.defaults.font.family = "'Segoe UI', system-ui, sans-serif";
    Chart.defaults.animation = false;
    function nf(n) { return Number(n || 0).toLocaleString(); }
    var tick = { callback: function (v) { return nf(v); }, precision: 0 };

    var st = R.staging;
    new Chart(document.getElementById('chStaging'), {
        type: 'doughnut',
        data: { labels: ['Awaiting decision', 'Awaiting cleansing', 'Imported after review', 'Rejected (duplicates)', 'Discarded'],
            datasets: [{ data: [st.exception, st.cleansing, st.imported, st.rejected, st.discarded], backgroundColor: [RED, ORANGE, GREEN, NAVY, GREY] }] },
        options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'bottom' }, tooltip: { callbacks: { label: function (c) { return c.label + ': ' + nf(c.raw); } } } } }
    });
    new Chart(document.getElementById('chIssues'), {
        type: 'bar',
        data: { labels: R.issues.map(function (i) { return i.label; }), datasets: [{ data: R.issues.map(function (i) { return i.n; }), backgroundColor: ORANGE }] },
        options: { indexAxis: 'y', responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { x: { beginAtZero: true, ticks: tick } } }
    });
    new Chart(document.getElementById('chLocation'), {
        type: 'bar',
        data: { labels: R.location.map(function (l) { return l[0]; }),
            datasets: [
                { label: 'Female', data: R.location.map(function (l) { return l[2]; }), backgroundColor: PINK, stack: 'g' },
                { label: 'Male', data: R.location.map(function (l) { return l[3]; }), backgroundColor: NAVY, stack: 'g' },
                { label: 'Unknown', data: R.location.map(function (l) { return l[1] - l[2] - l[3]; }), backgroundColor: GREY, stack: 'g' }
            ] },
        options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'bottom' } },
            scales: { x: { stacked: true }, y: { stacked: true, beginAtZero: true, ticks: tick } } }
    });
    new Chart(document.getElementById('chGender'), {
        type: 'doughnut',
        data: { labels: ['Female', 'Male', 'Unknown'], datasets: [{ data: [R.gender.Female, R.gender.Male, R.gender.Unknown], backgroundColor: [PINK, NAVY, GREY] }] },
        options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'bottom' } } }
    });
    new Chart(document.getElementById('chAge'), {
        type: 'bar',
        data: { labels: R.bands,
            datasets: ['Female', 'Male', 'Unknown'].map(function (g, i) {
                return { label: g, data: R.bands.map(function (b) { return R.bandGender[b][g]; }), backgroundColor: [PINK, NAVY, GREY][i], stack: 'a' };
            }) },
        options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'bottom' } },
            scales: { x: { stacked: true }, y: { stacked: true, beginAtZero: true, ticks: tick } } }
    });
})();
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
