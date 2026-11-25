<?php
/**
 * Broadband > AI Report — a graphical dashboard of broadband delivery with
 * one-click export to PDF and PowerPoint.
 *
 * All figures come from the automated engine in includes/broadband_report.php
 * (live SQL aggregates + computed narrative — no external AI call). The page
 * renders KPIs, the narrative and fallback tables server-side, then draws the
 * charts and builds the PDF / PowerPoint files in the browser using Chart.js,
 * jsPDF and PptxGenJS from a CDN — the same CDN approach as rollout_map.php.
 * If a library can't load (no internet), the KPIs, narrative and tables still
 * work and a notice explains that charts/downloads need a connection.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/broadband_report.php';
require_role(['admin', 'manager']);

$report = generate_broadband_report($pdo, $_GET);
$filters = $report['filters'];
$k = $report['kpis'];
$settings = get_site_settings($pdo);
$projects = $pdo->query('SELECT id, project_name FROM projects ORDER BY project_name')->fetchAll();

// KPI tiles: [number, label, modifier class]
$tiles = [
    [number_format($k['total_sites']), 'Listed rollout sites', ''],
    [number_format($k['deployed']), 'Deployed & online', 'is-good'],
    [number_format($k['not_deployed']), 'Awaiting deployment', 'is-warn'],
    [ai_pct_text($k['deployment_rate']), 'Deployment rate', ''],
    [ai_pct_text($k['pre_assessed_pct']), 'Pre-assessment coverage', ''],
    [number_format($k['suitable']), 'Found suitable', ''],
    [number_format($k['completions_approved']), 'Completions approved', 'is-good'],
    [number_format($k['households_connected']), 'Households connected', ''],
];

$pageTitle = 'Broadband AI Report';
include __DIR__ . '/../includes/header.php';
?>
<div class="page-header">
    <div>
        <h1>Broadband AI Report</h1>
        <p class="subtitle">Automated delivery dashboard &mdash; every figure is a live database total and every insight is computed from it. Export to PDF or PowerPoint for reporting.</p>
    </div>
    <div class="actions-row" style="margin:0;">
        <button type="button" class="btn" id="btnPdf" disabled>Download PDF</button>
        <button type="button" class="btn" id="btnPptx" disabled>Download PowerPoint</button>
        <button type="button" class="btn btn-secondary" onclick="window.print()">Print</button>
    </div>
</div>

<div class="card no-print">
    <form method="get" class="form-grid" style="margin:0;">
        <div class="field">
            <label for="province">Province</label>
            <select id="province" name="province" onchange="this.form.submit()">
                <option value="">All provinces</option>
                <?php foreach (sa_provinces() as $p): ?>
                    <option value="<?= e($p) ?>" <?= $filters['province'] === $p ? 'selected' : '' ?>><?= e($p) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="project_id">Project</label>
            <select id="project_id" name="project_id" onchange="this.form.submit()">
                <option value="">All projects</option>
                <?php foreach ($projects as $p): ?>
                    <option value="<?= (int)$p['id'] ?>" <?= $filters['project_id'] === (int)$p['id'] ? 'selected' : '' ?>><?= e($p['project_name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field" style="align-self:end;">
            <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/broadband/ai_report.php">Reset filters</a>
        </div>
    </form>
    <p class="hint" style="margin:10px 0 0;">Showing: <strong><?= e($report['scope_label']) ?></strong>. Generated <?= format_datetime($report['generated_at']) ?>.</p>
</div>

<div id="cdnNotice" class="card no-print" style="display:none; border-left:4px solid var(--orange);">
    The chart / export libraries could not be loaded (check that assets/vendor/ is present on the server). The figures, summary and tables below are complete without them.
</div>

<div class="card">
    <h2 style="margin-top:0; font-size:15px; text-transform:uppercase; letter-spacing:.04em; color:#5b6b78;">Executive Summary</h2>
    <div class="exec-summary"><?= e($report['narrative']['executive_summary']) ?></div>
    <div class="stats-grid" style="margin-top:18px;">
        <?php foreach ($tiles as [$num, $label, $mod]): ?>
            <div class="stat-tile <?= $mod ?>"><div class="stat-num"><?= e($num) ?></div><div class="stat-label"><?= e($label) ?></div></div>
        <?php endforeach; ?>
    </div>
</div>

<div class="chart-grid">
    <div class="card chart-card"><h3>Deployment status</h3><div class="chart-box"><canvas id="chartDeployment"></canvas></div></div>
    <div class="card chart-card"><h3>Rollout pipeline by stage</h3><div class="chart-box"><canvas id="chartStatus"></canvas></div></div>
    <div class="card chart-card"><h3>Sites by province</h3><div class="chart-box"><canvas id="chartProvince"></canvas></div></div>
    <div class="card chart-card"><h3>Pre-assessment outcomes</h3><div class="chart-box"><canvas id="chartPreassess"></canvas></div></div>
    <div class="card chart-card"><h3>Deployments brought online (12 months)</h3><div class="chart-box"><canvas id="chartOverTime"></canvas></div></div>
    <div class="card chart-card"><h3>Site completions by status</h3><div class="chart-box"><canvas id="chartCompletions"></canvas></div></div>
</div>

<div class="card">
    <h2 style="margin-top:0; font-size:15px; text-transform:uppercase; letter-spacing:.04em; color:#5b6b78;">Automated insights</h2>
    <ul class="insight-list">
        <?php foreach ($report['narrative']['insights'] as $line): ?>
            <li><?= e($line) ?></li>
        <?php endforeach; ?>
    </ul>
</div>

<div class="card">
    <h2 style="margin-top:0; font-size:15px; text-transform:uppercase; letter-spacing:.04em; color:#5b6b78;">Sites by province</h2>
    <div class="table-wrap">
    <table class="report-table">
        <thead><tr><th>Province</th><th>Listed sites</th><th>Deployed (online)</th><th>Deployment rate</th></tr></thead>
        <tbody>
        <?php foreach ($report['by_province'] as $row):
            $rate = $row['count'] > 0 ? round($row['deployed'] / $row['count'] * 100, 1) . '%' : 'n/a'; ?>
            <tr><td><?= e($row['province']) ?></td><td><?= number_format($row['count']) ?></td><td><?= number_format($row['deployed']) ?></td><td><?= $rate ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$report['by_province']): ?><tr><td colspan="4">No sites match these filters.</td></tr><?php endif; ?>
        </tbody>
    </table>
    </div>
</div>

<style>
    .chart-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(340px, 1fr)); gap: 16px; margin: 16px 0; }
    .chart-card h3 { margin: 0 0 12px; font-size: 14px; color: var(--brand); }
    .chart-box { position: relative; height: 260px; }
    .exec-summary { background: #f8f8f6; border-left: 4px solid var(--orange); padding: 14px 18px; border-radius: 4px; font-size: 14px; line-height: 1.6; }
    .stat-tile.is-good .stat-num { color: #1e8e3e; }
    .stat-tile.is-warn .stat-num { color: #c5221f; }
    .insight-list { margin: 0; padding-left: 20px; line-height: 1.7; font-size: 13.5px; }
    .insight-list li { margin-bottom: 4px; }
    table.report-table { width: 100%; border-collapse: collapse; font-size: 12.5px; }
    table.report-table th, table.report-table td { border: 1px solid var(--border); padding: 6px 9px; text-align: left; }
    table.report-table th { background: #eef2f5; }
    @media print { .no-print { display: none !important; } .chart-grid { grid-template-columns: 1fr 1fr; } }
</style>

<?php /* Libraries are served locally from assets/vendor so the charts work even when the
   browser can't reach (or blocks) external CDNs; the CDN is only a fallback if a local file is missing. */ ?>
<script src="<?= APP_BASE_URL ?>/assets/vendor/chart.umd.min.js"></script>
<script>window.Chart || document.write('<script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js"><\/script>');</script>
<script src="<?= APP_BASE_URL ?>/assets/vendor/jspdf.umd.min.js"></script>
<script>window.jspdf || document.write('<script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"><\/script>');</script>
<script src="<?= APP_BASE_URL ?>/assets/vendor/pptxgen.bundle.js"></script>
<script>window.PptxGenJS || document.write('<script src="https://cdn.jsdelivr.net/npm/pptxgenjs@3.12.0/dist/pptxgen.bundle.js"><\/script>');</script>
<script>
(function () {
    var REPORT = <?= json_encode($report, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    var ORG = <?= json_encode($settings['site_name'] ?? APP_NAME) ?>;
    var SCOPE = REPORT.scope_label;
    var GENERATED = <?= json_encode(format_datetime($report['generated_at'])) ?>;
    var BRAND = '#17365d', ORANGE = '#f29900';
    var PALETTE = ['#17365d', '#1e8e3e', '#f29900', '#5b8def', '#9c27b0', '#00897b', '#d93025', '#6b7a85'];

    if (typeof Chart === 'undefined') {
        document.getElementById('cdnNotice').style.display = '';
        return;
    }

    // Fill chart backgrounds white so exported PNGs aren't transparent.
    Chart.register({
        id: 'whiteBg',
        beforeDraw: function (c) {
            var ctx = c.ctx;
            ctx.save();
            ctx.globalCompositeOperation = 'destination-over';
            ctx.fillStyle = '#ffffff';
            ctx.fillRect(0, 0, c.width, c.height);
            ctx.restore();
        }
    });
    Chart.defaults.animation = false;
    Chart.defaults.font.family = "'Segoe UI', system-ui, sans-serif";

    var charts = {};
    function nf(n) { return (n || 0).toLocaleString(); }

    function make(id, config) {
        var el = document.getElementById(id);
        if (!el) { return; }
        charts[id] = new Chart(el, config);
    }

    // 1. Deployment doughnut
    make('chartDeployment', {
        type: 'doughnut',
        data: {
            labels: REPORT.by_deployment.map(function (d) { return d.label; }),
            datasets: [{ data: REPORT.by_deployment.map(function (d) { return d.count; }),
                backgroundColor: REPORT.by_deployment.map(function (d) { return d.color; }) }]
        },
        options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'bottom' } } }
    });

    // 2. Pipeline by status (horizontal bar)
    make('chartStatus', {
        type: 'bar',
        data: {
            labels: REPORT.by_status.map(function (d) { return d.label; }),
            datasets: [{ label: 'Sites', data: REPORT.by_status.map(function (d) { return d.count; }), backgroundColor: BRAND }]
        },
        options: { indexAxis: 'y', responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } },
            scales: { x: { beginAtZero: true, ticks: { precision: 0 } } } }
    });

    // 3. Sites by province (listed vs deployed)
    make('chartProvince', {
        type: 'bar',
        data: {
            labels: REPORT.by_province.map(function (d) { return d.province; }),
            datasets: [
                { label: 'Listed', data: REPORT.by_province.map(function (d) { return d.count; }), backgroundColor: BRAND },
                { label: 'Deployed', data: REPORT.by_province.map(function (d) { return d.deployed; }), backgroundColor: '#1e8e3e' }
            ]
        },
        options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'bottom' } },
            scales: { y: { beginAtZero: true, ticks: { precision: 0 } } } }
    });

    // 4. Pre-assessment outcomes doughnut
    var pa = REPORT.pre_assessment;
    make('chartPreassess', {
        type: 'doughnut',
        data: {
            labels: ['Suitable', 'Not suitable', 'In progress', 'Not started'],
            datasets: [{ data: [pa.suitable, pa.not_suitable, pa.in_progress, pa.not_started],
                backgroundColor: ['#1e8e3e', '#d93025', '#f29900', '#c6ccd2'] }]
        },
        options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'bottom' } } }
    });

    // 5. Deployment over time (cumulative line)
    make('chartOverTime', {
        type: 'line',
        data: {
            labels: REPORT.deployment_over_time.map(function (d) { return d.label; }),
            datasets: [{ label: 'Cumulative online', data: REPORT.deployment_over_time.map(function (d) { return d.cumulative; }),
                borderColor: ORANGE, backgroundColor: 'rgba(242,153,0,.15)', fill: true, tension: 0.25, pointRadius: 3 }]
        },
        options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } },
            scales: { y: { beginAtZero: true, ticks: { precision: 0 } } } }
    });

    // 6. Completions by status
    make('chartCompletions', {
        type: 'bar',
        data: {
            labels: REPORT.completions_by_status.map(function (d) { return d.status; }),
            datasets: [{ label: 'Completions', data: REPORT.completions_by_status.map(function (d) { return d.count; }),
                backgroundColor: ['#5b8def', '#17365d', '#1e8e3e', '#d93025'] }]
        },
        options: { responsive: true, maintainAspectRatio: false, plugins: {
            legend: { display: false },
            tooltip: { callbacks: { afterLabel: function (ctx) {
                var hh = REPORT.completions_by_status[ctx.dataIndex].households;
                return nf(hh) + ' household(s)';
            } } }
        }, scales: { y: { beginAtZero: true, ticks: { precision: 0 } } } }
    });

    // --- Export helpers ----------------------------------------------------
    function chartImage(id) {
        var c = charts[id];
        return c ? c.toBase64Image('image/png', 1) : null;
    }
    var CHART_TITLES = {
        chartDeployment: 'Deployment status',
        chartStatus: 'Rollout pipeline by stage',
        chartProvince: 'Sites by province',
        chartPreassess: 'Pre-assessment outcomes',
        chartOverTime: 'Deployments brought online (12 months)',
        chartCompletions: 'Site completions by status'
    };
    function fileStamp() { return new Date().toISOString().slice(0, 10); }

    var k = REPORT.kpis;
    var KPI_ROWS = [
        ['Listed rollout sites', nf(k.total_sites)],
        ['Deployed & online', nf(k.deployed)],
        ['Awaiting deployment', nf(k.not_deployed)],
        ['Deployment rate', k.deployment_rate === null ? 'n/a' : k.deployment_rate + '%'],
        ['Pre-assessment coverage', k.pre_assessed_pct === null ? 'n/a' : k.pre_assessed_pct + '%'],
        ['Found suitable', nf(k.suitable)],
        ['Completions approved', nf(k.completions_approved)],
        ['Households connected', nf(k.households_connected)]
    ];

    // --- PDF (jsPDF) -------------------------------------------------------
    function buildPdf() {
        var jsPDF = window.jspdf.jsPDF;
        var doc = new jsPDF({ unit: 'pt', format: 'a4' });
        var W = doc.internal.pageSize.getWidth(), H = doc.internal.pageSize.getHeight();
        var M = 40, y = M;

        doc.setFillColor(23, 54, 93); doc.rect(0, 0, W, 70, 'F');
        doc.setTextColor(255); doc.setFontSize(16); doc.setFont('helvetica', 'bold');
        doc.text(ORG, M, 32);
        doc.setFontSize(13); doc.setFont('helvetica', 'normal');
        doc.text('Broadband Delivery Report', M, 52);
        y = 92;
        doc.setTextColor(60); doc.setFontSize(10);
        doc.text('Scope: ' + SCOPE, M, y); y += 14;
        doc.text('Generated: ' + GENERATED, M, y); y += 20;

        doc.setDrawColor(242, 153, 0); doc.setLineWidth(2); doc.line(M, y, W - M, y); y += 18;
        doc.setFont('helvetica', 'bold'); doc.setFontSize(12); doc.setTextColor(23, 54, 93);
        doc.text('Executive Summary', M, y); y += 16;
        doc.setFont('helvetica', 'normal'); doc.setFontSize(10); doc.setTextColor(40);
        var sum = doc.splitTextToSize(REPORT.narrative.executive_summary, W - 2 * M);
        doc.text(sum, M, y); y += sum.length * 13 + 10;

        // KPI table (two columns of pairs)
        doc.setFont('helvetica', 'bold'); doc.setFontSize(12); doc.setTextColor(23, 54, 93);
        doc.text('Key figures', M, y); y += 8;
        doc.setFontSize(10); doc.setTextColor(40);
        var colW = (W - 2 * M) / 2;
        KPI_ROWS.forEach(function (row, i) {
            var col = i % 2, rowY = y + Math.floor(i / 2) * 20 + 14;
            var x = M + col * colW;
            doc.setFont('helvetica', 'normal'); doc.text(row[0] + ':', x, rowY);
            doc.setFont('helvetica', 'bold'); doc.text(String(row[1]), x + colW - 60, rowY, { align: 'right' });
        });
        y += Math.ceil(KPI_ROWS.length / 2) * 20 + 24;

        // Charts, two per row
        var ids = Object.keys(CHART_TITLES);
        var cw = (W - 2 * M - 16) / 2, ch = cw * 0.62;
        ids.forEach(function (id, i) {
            if (i % 2 === 0 && y + ch + 24 > H - M) { doc.addPage(); y = M; }
            var col = i % 2, x = M + col * (cw + 16);
            var img = chartImage(id);
            doc.setFont('helvetica', 'bold'); doc.setFontSize(9); doc.setTextColor(23, 54, 93);
            doc.text(CHART_TITLES[id], x, y + 10);
            if (img) { doc.addImage(img, 'PNG', x, y + 16, cw, ch); }
            if (col === 1) { y += ch + 34; }
        });
        if (ids.length % 2 === 1) { y += ch + 34; }

        // Insights + province table on a fresh page
        doc.addPage(); y = M;
        doc.setFont('helvetica', 'bold'); doc.setFontSize(12); doc.setTextColor(23, 54, 93);
        doc.text('Automated insights', M, y); y += 16;
        doc.setFont('helvetica', 'normal'); doc.setFontSize(10); doc.setTextColor(40);
        REPORT.narrative.insights.forEach(function (line) {
            var lines = doc.splitTextToSize('•  ' + line, W - 2 * M);
            if (y + lines.length * 13 > H - M) { doc.addPage(); y = M; }
            doc.text(lines, M, y); y += lines.length * 13 + 4;
        });
        y += 10;
        doc.setFont('helvetica', 'bold'); doc.setFontSize(12); doc.setTextColor(23, 54, 93);
        doc.text('Sites by province', M, y); y += 6;
        drawTable(doc, M, y, W - 2 * M, ['Province', 'Listed', 'Deployed', 'Rate'],
            REPORT.by_province.map(function (r) {
                return [r.province, nf(r.count), nf(r.deployed),
                    r.count > 0 ? Math.round(r.deployed / r.count * 1000) / 10 + '%' : 'n/a'];
            }), [0.46, 0.18, 0.18, 0.18], H, M);

        doc.save('Broadband_Report_' + fileStamp() + '.pdf');
    }

    // Minimal table renderer for jsPDF.
    function drawTable(doc, x, y, width, headers, rows, weights, pageH, margin) {
        var rowH = 18, cx;
        y += 10;
        doc.setFontSize(9);
        doc.setFillColor(238, 242, 245); doc.setDrawColor(200);
        doc.rect(x, y, width, rowH, 'F');
        doc.setFont('helvetica', 'bold'); doc.setTextColor(40);
        cx = x; headers.forEach(function (h, i) { doc.text(String(h), cx + 4, y + 12); cx += width * weights[i]; });
        y += rowH;
        doc.setFont('helvetica', 'normal');
        rows.forEach(function (r) {
            if (y + rowH > pageH - margin) { doc.addPage(); y = margin; }
            cx = x; doc.setDrawColor(220); doc.line(x, y, x + width, y);
            r.forEach(function (cell, i) { doc.text(String(cell), cx + 4, y + 12); cx += width * weights[i]; });
            y += rowH;
        });
        return y;
    }

    // --- PowerPoint (PptxGenJS) -------------------------------------------
    function buildPptx() {
        var pptx = new PptxGenJS();
        pptx.defineLayout({ name: 'W', width: 13.33, height: 7.5 });
        pptx.layout = 'W';
        var NAVY = '17365D', GREY = '5B6B78';

        // Title slide
        var s1 = pptx.addSlide();
        s1.background = { color: 'FFFFFF' };
        s1.addShape(pptx.ShapeType.rect, { x: 0, y: 0, w: '100%', h: 2.2, fill: { color: NAVY } });
        s1.addText(ORG, { x: 0.6, y: 0.5, w: 12, h: 0.6, fontSize: 24, bold: true, color: 'FFFFFF' });
        s1.addText('Broadband Delivery Report', { x: 0.6, y: 1.15, w: 12, h: 0.6, fontSize: 18, color: 'FFFFFF' });
        s1.addText([
            { text: 'Scope: ', options: { bold: true } }, { text: SCOPE }
        ], { x: 0.6, y: 2.6, w: 12, h: 0.4, fontSize: 14, color: '333333' });
        s1.addText('Generated: ' + GENERATED, { x: 0.6, y: 3.0, w: 12, h: 0.4, fontSize: 12, color: GREY });
        s1.addText('Automated report — every figure is a live database total; every insight is computed from it. No external AI service was used.',
            { x: 0.6, y: 6.6, w: 12, h: 0.6, fontSize: 10, italic: true, color: GREY });

        // Executive summary + KPIs
        var s2 = pptx.addSlide();
        s2.addText('Executive Summary', { x: 0.5, y: 0.3, w: 12, h: 0.5, fontSize: 20, bold: true, color: NAVY });
        s2.addText(REPORT.narrative.executive_summary, { x: 0.5, y: 0.95, w: 12.3, h: 1.6, fontSize: 13, color: '333333', valign: 'top' });
        var kpiRows = KPI_ROWS.map(function (r) {
            return [{ text: r[0], options: { color: GREY } }, { text: String(r[1]), options: { bold: true, align: 'right' } }];
        });
        s2.addTable(kpiRows, { x: 0.5, y: 2.7, w: 6.2, colW: [4.0, 2.2], rowH: 0.4, fontSize: 12,
            border: { type: 'solid', color: 'E2E8ED', pt: 1 } });
        var depImg = chartImage('chartDeployment');
        if (depImg) { s2.addImage({ data: depImg, x: 7.2, y: 2.7, w: 5.6, h: 3.5 }); }

        // One slide per chart
        Object.keys(CHART_TITLES).forEach(function (id, i) {
            var img = chartImage(id);
            var slide = pptx.addSlide();
            slide.addText(CHART_TITLES[id], { x: 0.5, y: 0.3, w: 12, h: 0.5, fontSize: 20, bold: true, color: NAVY });
            if (img) { slide.addImage({ data: img, x: 1.2, y: 1.0, w: 7.6, h: 4.8 }); }
            var insight = REPORT.narrative.insights[i];
            if (insight) {
                slide.addText(insight, { x: 9.1, y: 1.4, w: 3.8, h: 4.0, fontSize: 13, color: '333333', valign: 'top',
                    fill: { color: 'F8F8F6' }, line: { color: ORANGE, width: 2 }, margin: 8 });
            }
        });

        // Province table slide
        var s3 = pptx.addSlide();
        s3.addText('Sites by province', { x: 0.5, y: 0.3, w: 12, h: 0.5, fontSize: 20, bold: true, color: NAVY });
        var head = ['Province', 'Listed sites', 'Deployed (online)', 'Deployment rate'].map(function (h) {
            return { text: h, options: { bold: true, color: 'FFFFFF', fill: { color: NAVY } } };
        });
        var body = REPORT.by_province.map(function (r) {
            return [r.province, nf(r.count), nf(r.deployed),
                r.count > 0 ? Math.round(r.deployed / r.count * 1000) / 10 + '%' : 'n/a'];
        });
        if (!body.length) { body = [['No sites match these filters.', '', '', '']]; }
        s3.addTable([head].concat(body), { x: 0.5, y: 1.0, w: 12.3, colW: [5.4, 2.3, 2.3, 2.3], rowH: 0.4, fontSize: 12,
            border: { type: 'solid', color: 'E2E8ED', pt: 1 }, align: 'left', valign: 'middle' });

        pptx.writeFile({ fileName: 'Broadband_Report_' + fileStamp() + '.pptx' });
    }

    // Wire the buttons once the libraries are present.
    var btnPdf = document.getElementById('btnPdf'), btnPptx = document.getElementById('btnPptx');
    if (window.jspdf && window.jspdf.jsPDF) {
        btnPdf.disabled = false;
        btnPdf.addEventListener('click', function () {
            btnPdf.disabled = true; var t = btnPdf.textContent; btnPdf.textContent = 'Preparing…';
            try { buildPdf(); } catch (e) { alert('Could not build the PDF: ' + e.message); }
            btnPdf.textContent = t; btnPdf.disabled = false;
        });
    }
    if (typeof PptxGenJS !== 'undefined') {
        btnPptx.disabled = false;
        btnPptx.addEventListener('click', function () {
            btnPptx.disabled = true; var t = btnPptx.textContent; btnPptx.textContent = 'Preparing…';
            try { buildPptx(); } catch (e) { alert('Could not build the PowerPoint: ' + e.message); }
            btnPptx.textContent = t; btnPptx.disabled = false;
        });
    }
    if (btnPdf.disabled && btnPptx.disabled) { document.getElementById('cdnNotice').style.display = ''; }
})();
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
