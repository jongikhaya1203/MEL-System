<?php
/**
 * Broadband AI Report engine — automated, rule-based reporting for the
 * broadband delivery programme, powering the dashboard at
 * broadband/ai_report.php and its PDF / PowerPoint exports.
 *
 * Like includes/ai_report.php, "AI" here means automated: every number is a
 * live SQL aggregate and every narrative sentence is template text filled in
 * from those numbers — there is no call to an external AI service, matching
 * this app's zero-external-dependency design.
 *
 * It reuses ai_pct() / ai_pct_text() and the shared helpers
 * connectivity_statuses(), rollout_statuses() and sa_provinces() from
 * includes/functions.php (which already require_once's includes/ai_report.php).
 *
 * Scope note: the rollout, deployment and pre-assessment sections honour both
 * the province and project filters. Site completions have no province column
 * (they record a free-text location), so the completions section honours the
 * project filter only — flagged in the narrative when a province is selected.
 */

/**
 * Validates the raw filter input against the live reference data and returns
 * [$filters, $where, $params] where $where/$params apply to the
 * broadband_rollout_sites alias `r`.
 */
function broadband_report_filters(PDO $pdo, array $input): array
{
    $province = (string)($input['province'] ?? '');
    $projectId = (int)($input['project_id'] ?? 0);

    $filters = ['province' => '', 'project_id' => 0, 'project_name' => '', 'province_selected' => false];
    $where = [];
    $params = [];

    if ($province !== '' && in_array($province, sa_provinces(), true)) {
        $filters['province'] = $province;
        $filters['province_selected'] = true;
        $where[] = 'r.province = ?';
        $params[] = $province;
    }
    if ($projectId > 0) {
        $stmt = $pdo->prepare('SELECT project_name FROM projects WHERE id = ?');
        $stmt->execute([$projectId]);
        $name = $stmt->fetchColumn();
        if ($name !== false) {
            $filters['project_id'] = $projectId;
            $filters['project_name'] = (string)$name;
            $where[] = 'r.project_id = ?';
            $params[] = $projectId;
        }
    }
    return [$filters, $where, $params];
}

/** Builds a readable label for the active filters, e.g. "Gauteng · Project X". */
function broadband_report_scope_label(array $filters): string
{
    $parts = [];
    if ($filters['province'] !== '') {
        $parts[] = $filters['province'];
    }
    if ($filters['project_name'] !== '') {
        $parts[] = $filters['project_name'];
    }
    return $parts ? implode(' · ', $parts) : 'All provinces and projects';
}

/**
 * Orchestrator: runs every aggregation and the narrative for the given
 * filters and returns the full report snapshot (also JSON-encoded into the
 * page for the browser charts).
 */
function generate_broadband_report(PDO $pdo, array $input): array
{
    [$filters, $where, $params] = broadband_report_filters($pdo, $input);
    $clause = $where ? ' WHERE ' . implode(' AND ', $where) : '';

    // --- Deployment (connectivity) tally -----------------------------------
    $deployStmt = $pdo->prepare("SELECT connectivity_status, COUNT(*) c FROM broadband_rollout_sites r$clause GROUP BY connectivity_status");
    $deployStmt->execute($params);
    $deployRaw = $deployStmt->fetchAll(PDO::FETCH_KEY_PAIR);
    $byDeployment = [];
    foreach (connectivity_statuses() as $key => $meta) {
        $byDeployment[] = ['key' => $key, 'label' => $key, 'count' => (int)($deployRaw[$key] ?? 0), 'color' => $meta['color']];
    }
    $total = array_sum(array_map(fn($d) => $d['count'], $byDeployment));
    $online = (int)($deployRaw['Online'] ?? 0);
    $new = (int)($deployRaw['New'] ?? 0);
    $offline = (int)($deployRaw['Offline'] ?? 0);

    // --- Rollout pipeline by status ----------------------------------------
    $statusStmt = $pdo->prepare("SELECT status, COUNT(*) c FROM broadband_rollout_sites r$clause GROUP BY status");
    $statusStmt->execute($params);
    $statusRaw = $statusStmt->fetchAll(PDO::FETCH_KEY_PAIR);
    $byStatus = [];
    foreach (rollout_statuses() as $st) {
        $byStatus[] = ['label' => $st, 'count' => (int)($statusRaw[$st] ?? 0)];
    }

    // --- By province (site count + deployed) -------------------------------
    $provStmt = $pdo->prepare(
        "SELECT province, COUNT(*) c, SUM(connectivity_status = 'Online') deployed
         FROM broadband_rollout_sites r$clause GROUP BY province ORDER BY c DESC"
    );
    $provStmt->execute($params);
    $byProvince = array_map(fn($row) => [
        'province' => $row['province'] !== null && $row['province'] !== '' ? $row['province'] : 'Unspecified',
        'count' => (int)$row['c'],
        'deployed' => (int)$row['deployed'],
    ], $provStmt->fetchAll());

    // --- By site type ------------------------------------------------------
    $typeStmt = $pdo->prepare(
        "SELECT CASE WHEN site_type IS NULL OR site_type = '' THEN 'Unspecified'
                     WHEN site_type = 'Other' AND site_type_other <> '' THEN site_type_other
                     ELSE site_type END AS t,
                COUNT(*) c
         FROM broadband_rollout_sites r$clause GROUP BY t ORDER BY c DESC"
    );
    $typeStmt->execute($params);
    $bySiteType = array_map(fn($row) => ['label' => $row['t'], 'count' => (int)$row['c']], $typeStmt->fetchAll());

    // --- Pre-assessment outcomes ------------------------------------------
    // Left join so sites with no pre-assessment count as "Not started".
    $paStmt = $pdo->prepare(
        "SELECT
            SUM(pa.id IS NOT NULL AND pa.suitable_for_rollout = 'Y') suitable,
            SUM(pa.id IS NOT NULL AND pa.suitable_for_rollout = 'N') not_suitable,
            SUM(pa.id IS NOT NULL AND (pa.suitable_for_rollout IS NULL OR pa.suitable_for_rollout NOT IN ('Y','N'))) in_progress,
            SUM(pa.id IS NULL) not_started,
            SUM(pa.id IS NOT NULL) assessed
         FROM broadband_rollout_sites r
         LEFT JOIN site_pre_assessments pa ON pa.rollout_site_id = r.id" . $clause
    );
    $paStmt->execute($params);
    $pa = $paStmt->fetch() ?: [];
    $preAssessment = [
        'suitable' => (int)($pa['suitable'] ?? 0),
        'not_suitable' => (int)($pa['not_suitable'] ?? 0),
        'in_progress' => (int)($pa['in_progress'] ?? 0),
        'not_started' => (int)($pa['not_started'] ?? 0),
    ];
    $assessed = (int)($pa['assessed'] ?? 0);

    // --- Deployment over time (last 12 months, sites brought Online) -------
    $start = date('Y-m-01', strtotime('-11 months'));
    $otStmt = $pdo->prepare(
        "SELECT DATE_FORMAT(connectivity_changed_at, '%Y-%m') ym, COUNT(*) c
         FROM broadband_rollout_sites r
         WHERE r.connectivity_status = 'Online' AND r.connectivity_changed_at >= ?"
        . ($where ? ' AND ' . implode(' AND ', $where) : '') .
        " GROUP BY ym"
    );
    $otStmt->execute(array_merge([$start], $params));
    $otRaw = $otStmt->fetchAll(PDO::FETCH_KEY_PAIR);
    $deploymentOverTime = [];
    $cumulative = 0;
    for ($i = 11; $i >= 0; $i--) {
        $ym = date('Y-m', strtotime("-$i months"));
        $count = (int)($otRaw[$ym] ?? 0);
        $cumulative += $count;
        $deploymentOverTime[] = [
            'month' => $ym,
            'label' => date('M y', strtotime($ym . '-01')),
            'count' => $count,
            'cumulative' => $cumulative,
        ];
    }
    $recentOnline = array_sum(array_map(fn($m) => $m['count'], array_slice($deploymentOverTime, -3)));

    // --- Site completions (project filter only; no province column) --------
    $compWhere = [];
    $compParams = [];
    if ($filters['project_id'] > 0) {
        $compWhere[] = 's.project_id = ?';
        $compParams[] = $filters['project_id'];
    }
    $compClause = $compWhere ? ' WHERE ' . implode(' AND ', $compWhere) : '';
    $compStmt = $pdo->prepare(
        "SELECT status, COUNT(*) c, COALESCE(SUM(households_connected), 0) hh FROM sites s$compClause GROUP BY status"
    );
    $compStmt->execute($compParams);
    $compRaw = [];
    foreach ($compStmt->fetchAll() as $row) {
        $compRaw[$row['status']] = ['count' => (int)$row['c'], 'households' => (int)$row['hh']];
    }
    $completionsByStatus = [];
    foreach (['Submitted', 'Verified', 'Approved', 'Rejected'] as $st) {
        $completionsByStatus[] = [
            'status' => $st,
            'count' => $compRaw[$st]['count'] ?? 0,
            'households' => $compRaw[$st]['households'] ?? 0,
        ];
    }
    $approvedCount = $compRaw['Approved']['count'] ?? 0;
    $householdsConnected = $compRaw['Approved']['households'] ?? 0;

    // --- KPIs --------------------------------------------------------------
    $kpis = [
        'total_sites' => $total,
        'deployed' => $online,
        'not_deployed' => $new,
        'offline' => $offline,
        'deployment_rate' => ai_pct($online, $total),
        'pre_assessed' => $assessed,
        'pre_assessed_pct' => ai_pct($assessed, $total),
        'suitable' => $preAssessment['suitable'],
        'completions_approved' => $approvedCount,
        'households_connected' => $householdsConnected,
    ];

    $snapshot = [
        'filters' => $filters,
        'scope_label' => broadband_report_scope_label($filters),
        'generated_at' => date('Y-m-d H:i:s'),
        'kpis' => $kpis,
        'by_status' => $byStatus,
        'by_deployment' => $byDeployment,
        'by_province' => $byProvince,
        'by_site_type' => $bySiteType,
        'pre_assessment' => $preAssessment,
        'deployment_over_time' => $deploymentOverTime,
        'completions_by_status' => $completionsByStatus,
        'recent_online' => $recentOnline,
    ];
    $snapshot['narrative'] = broadband_report_narrative($snapshot);
    return $snapshot;
}

/** Computes the executive summary and the list of insight sentences. */
function broadband_report_narrative(array $s): array
{
    $k = $s['kpis'];
    $insights = [];

    // Deployment
    $dep = "Of {$k['total_sites']} listed rollout site(s), {$k['deployed']} are deployed and online ("
        . ai_pct_text($k['deployment_rate']) . "). {$k['not_deployed']} are not yet deployed";
    $dep .= $k['offline'] > 0 ? ", and {$k['offline']} are offline." : '.';
    $insights[] = $dep;

    // Provinces
    $prov = $s['by_province'];
    if (count($prov) >= 2) {
        $top = $prov[0];
        $bottom = $prov[count($prov) - 1];
        $insights[] = "Listed sites span " . count($prov) . " province(s). {$top['province']} has the most ({$top['count']}), "
            . "and {$bottom['province']} the fewest ({$bottom['count']}).";
    } elseif (count($prov) === 1) {
        $insights[] = "All listed sites are in {$prov[0]['province']} ({$prov[0]['count']}).";
    }

    // Pre-assessment coverage
    $pa = $s['pre_assessment'];
    $cov = "{$k['pre_assessed']} of {$k['total_sites']} site(s) have a pre-assessment on file ("
        . ai_pct_text($k['pre_assessed_pct']) . " coverage)";
    $cov .= $pa['suitable'] > 0 ? ", of which {$pa['suitable']} were found suitable for rollout." : '.';
    if ($pa['not_started'] > 0) {
        $cov .= " {$pa['not_started']} site(s) have not been pre-assessed yet.";
    }
    $insights[] = $cov;

    // Pipeline bottleneck
    $topStatus = null;
    foreach ($s['by_status'] as $row) {
        if ($topStatus === null || $row['count'] > $topStatus['count']) {
            $topStatus = $row;
        }
    }
    if ($topStatus && $topStatus['count'] > 0) {
        $insights[] = "The pipeline is concentrated at the \"{$topStatus['label']}\" stage ({$topStatus['count']} site(s)).";
    }

    // Momentum
    if ($s['recent_online'] > 0) {
        $insights[] = "{$s['recent_online']} site(s) were brought online in the last three months.";
    } else {
        $insights[] = "No sites were brought online in the last three months.";
    }

    // Completions
    $comp = "Across site completions" . ($s['filters']['province_selected'] ? ' (not filtered by province)' : '')
        . ", {$k['completions_approved']} were approved for payment, connecting "
        . number_format($k['households_connected']) . " household(s).";
    $insights[] = $comp;

    // Executive summary — one paragraph combining the headline and the main concern.
    $summary = "This report covers {$s['scope_label']}. "
        . "{$k['deployed']} of {$k['total_sites']} listed site(s) are deployed and online ("
        . ai_pct_text($k['deployment_rate']) . "), and site completions have connected "
        . number_format($k['households_connected']) . " household(s) to date. ";
    $concerns = [];
    if ($k['not_deployed'] > 0) {
        $concerns[] = "{$k['not_deployed']} site(s) await deployment";
    }
    if ($k['total_sites'] > 0 && ($k['pre_assessed_pct'] === null || $k['pre_assessed_pct'] < 100)) {
        $concerns[] = "pre-assessment coverage stands at " . ai_pct_text($k['pre_assessed_pct']);
    }
    if ($k['offline'] > 0) {
        $concerns[] = "{$k['offline']} deployed site(s) are currently offline";
    }
    $summary .= $concerns
        ? "⚠ Needs attention: " . implode('; ', $concerns) . '.'
        : 'No outstanding delivery concerns were flagged.';

    return ['executive_summary' => $summary, 'insights' => $insights];
}
