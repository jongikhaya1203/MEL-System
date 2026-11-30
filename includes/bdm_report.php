<?php
/**
 * BDM > AI Reporting engine — beneficiary demographics and registry data-quality
 * figures for bdm/ai_reporting.php. Rule-based: every number is a live SQL aggregate
 * and every insight is computed from them (no external AI service).
 *
 * Beneficiaries are indigent_applications rows. Age and gender come from the SA ID
 * number (YYMMDD birth date; digits 7-10 < 5000 = female), computed in SQL so one
 * grouped query over idx_indigent_location (a covering index) feeds the location,
 * age and gender views — fast even with millions of beneficiaries.
 */

require_once __DIR__ . '/indigent_registry.php';

/** Age bands shown on the report, in order: label => [min, max] (inclusive). */
function bdm_age_bands(): array
{
    return [
        'Under 18' => [0, 17], '18–24' => [18, 24], '25–34' => [25, 34], '35–44' => [35, 44],
        '45–59' => [45, 59], '60–69' => [60, 69], '70–79' => [70, 79], '80+' => [80, 200],
    ];
}

/** Normalised filters from the request: province, district, local (each '' when unset). */
function bdm_report_filters(array $in): array
{
    $province = (string)($in['province'] ?? '');
    if (!in_array($province, sa_provinces(), true)) {
        $province = '';
    }
    $district = $province !== '' ? trim((string)($in['district'] ?? '')) : '';
    $local = $district !== '' ? trim((string)($in['local'] ?? '')) : '';
    return ['province' => $province, 'district' => $district, 'local' => $local];
}

/** WHERE clause + params for the location filters. */
function bdm_report_where(array $f): array
{
    $where = [];
    $params = [];
    foreach (['province' => 'province', 'district' => 'district_municipality', 'local' => 'local_municipality'] as $k => $col) {
        if ($f[$k] !== '') {
            $where[] = "$col = ?";
            $params[] = $f[$k];
        }
    }
    return [$where ? 'WHERE ' . implode(' AND ', $where) : '', $params];
}

/**
 * Beneficiary counts grouped by province / district / local municipality / age band / gender.
 * Returns rows: [province, district, local, band (label or 'Unknown'), gender ('Female'|'Male'|'Unknown'), n].
 */
function bdm_demographic_rows(PDO $pdo, array $f): array
{
    [$where, $params] = bdm_report_where($f);
    $bandCase = 'CASE';
    foreach (bdm_age_bands() as $label => [$min, $max]) {
        $bandCase .= ' WHEN age BETWEEN ' . (int)$min . ' AND ' . (int)$max . ' THEN ' . $pdo->quote($label);
    }
    $bandCase .= " ELSE 'Unknown' END";
    $sql = "SELECT province, district_municipality AS district, local_municipality AS local, $bandCase AS band, gender, COUNT(*) AS n
            FROM (
                SELECT province, district_municipality, local_municipality,
                       IF(valid_id, TIMESTAMPDIFF(YEAR, STR_TO_DATE(CONCAT(IF(LEFT(id_number, 2) <= DATE_FORMAT(CURDATE(), '%y'), '20', '19'), LEFT(id_number, 6)), '%Y%m%d'), CURDATE()), NULL) AS age,
                       IF(valid_id, IF(CAST(SUBSTRING(id_number, 7, 4) AS UNSIGNED) < 5000, 'Female', 'Male'), 'Unknown') AS gender
                FROM (
                    SELECT province, district_municipality, local_municipality, id_number,
                           (id_number IS NOT NULL AND id_number REGEXP '^[0-9]{13}$') AS valid_id
                    FROM indigent_applications $where
                ) x
            ) y
            GROUP BY province, district_municipality, local_municipality, band, gender";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/**
 * bdm_demographic_rows() through a 15-minute cache (per location filter), refreshed on
 * demand. Returns [rows, computed_at]. Falls back to a live query if the cache table is missing.
 */
function bdm_cached_demographics(PDO $pdo, array $f, bool $refresh = false): array
{
    $key = md5(json_encode($f));
    try {
        if (!$refresh) {
            $s = $pdo->prepare('SELECT payload, created_at FROM bdm_report_cache WHERE cache_key = ? AND created_at > NOW() - INTERVAL 15 MINUTE');
            $s->execute([$key]);
            if ($hit = $s->fetch()) {
                return [json_decode($hit['payload'], true) ?: [], $hit['created_at']];
            }
        }
        $rows = bdm_demographic_rows($pdo, $f);
        $now = date('Y-m-d H:i:s');
        $pdo->prepare('REPLACE INTO bdm_report_cache (cache_key, payload, created_at) VALUES (?, ?, ?)')
            ->execute([$key, json_encode($rows, JSON_UNESCAPED_UNICODE), $now]);
        return [$rows, $now];
    } catch (PDOException $e) {
        return [bdm_demographic_rows($pdo, $f), date('Y-m-d H:i:s')];
    }
}

/** Districts and local municipalities that hold beneficiaries, for the drill-down selects. */
function bdm_location_options(PDO $pdo, array $f): array
{
    $out = ['districts' => [], 'locals' => []];
    if ($f['province'] !== '') {
        $s = $pdo->prepare("SELECT DISTINCT district_municipality FROM indigent_applications WHERE province = ? AND district_municipality <> '' ORDER BY 1");
        $s->execute([$f['province']]);
        $out['districts'] = $s->fetchAll(PDO::FETCH_COLUMN);
    }
    if ($f['district'] !== '') {
        $s = $pdo->prepare("SELECT DISTINCT local_municipality FROM indigent_applications WHERE province = ? AND district_municipality = ? AND local_municipality <> '' ORDER BY 1");
        $s->execute([$f['province'], $f['district']]);
        $out['locals'] = $s->fetchAll(PDO::FETCH_COLUMN);
    }
    return $out;
}

/**
 * Builds the whole report: KPIs, location breakdown (grouped one level below the current
 * filter), age x gender, location x age matrix, registry data-quality figures and insights.
 */
function generate_bdm_report(PDO $pdo, array $in): array
{
    $f = bdm_report_filters($in);
    [$rows, $figuresAt] = bdm_cached_demographics($pdo, $f, !empty($in['refresh']));
    $bands = array_merge(array_keys(bdm_age_bands()), ['Unknown']);

    // Location level shown: provinces -> districts -> local municipalities -> (one local) itself.
    $level = $f['local'] !== '' ? 'local' : ($f['district'] !== '' ? 'local' : ($f['province'] !== '' ? 'district' : 'province'));
    $levelLabel = ['province' => 'Province', 'district' => 'District municipality', 'local' => 'Local municipality'][$level];

    $total = 0;
    $byBandGender = array_fill_keys($bands, ['Female' => 0, 'Male' => 0, 'Unknown' => 0]);
    $byGender = ['Female' => 0, 'Male' => 0, 'Unknown' => 0];
    $byLoc = [];      // location name => [total, Female, Male, Unknown, bands => [...]]
    $detail = [];     // province|district|local => same shape (for the full table / CSV)
    $districtSet = [];
    $provinceSet = [];
    foreach ($rows as $r) {
        $n = (int)$r['n'];
        $total += $n;
        $byBandGender[$r['band']][$r['gender']] += $n;
        $byGender[$r['gender']] += $n;
        $prov = $r['province'] !== '' ? $r['province'] : 'Unspecified';
        $dist = $r['district'] !== '' ? $r['district'] : 'Unspecified';
        $loc = $r['local'] !== '' ? $r['local'] : 'Unspecified';
        $provinceSet[$prov] = true;
        $districtSet[$prov . '|' . $dist] = true;
        $name = ['province' => $prov, 'district' => $dist, 'local' => $loc][$level];
        bdm_bucket_add($byLoc, $name, $r['gender'], $r['band'], $n, $bands);
        bdm_bucket_add($detail, "$prov|$dist|$loc", $r['gender'], $r['band'], $n, $bands);
    }
    uasort($byLoc, fn($a, $b) => $b['total'] <=> $a['total']);
    ksort($detail);

    // Median age band and share of older people, from the age distribution.
    $known = $total - array_sum($byBandGender['Unknown']);
    $older = 0;
    foreach (['60–69', '70–79', '80+'] as $b) {
        $older += array_sum($byBandGender[$b]);
    }
    $topBand = null;
    foreach (array_keys(bdm_age_bands()) as $b) {
        if ($topBand === null || array_sum($byBandGender[$b]) > array_sum($byBandGender[$topBand])) {
            $topBand = $b;
        }
    }

    // Registry data quality (all batches — staged rows are not yet located beneficiaries).
    $staging = ['exception' => 0, 'cleansing' => 0, 'imported' => 0, 'rejected' => 0, 'discarded' => 0];
    foreach ($pdo->query('SELECT status, COUNT(*) c FROM indigent_import_rows GROUP BY status') as $s) {
        $staging[$s['status']] = (int)$s['c'];
    }
    $cleanImported = (int)$pdo->query('SELECT COALESCE(SUM(created_count + updated_count), 0) FROM indigent_import_batches')->fetchColumn();
    $topIssues = $pdo->query(
        "SELECT field, problem, SUM(pending) n FROM indigent_import_issue_counts GROUP BY field, problem HAVING n > 0 ORDER BY n DESC LIMIT 10"
    )->fetchAll();
    [$where, $params] = bdm_report_where($f);
    $gapStmt = $pdo->prepare('SELECT COUNT(*) FROM indigent_applications ' . ($where ? $where . ' AND' : 'WHERE') . ' data_issues IS NOT NULL');
    $gapStmt->execute($params);
    $withGaps = (int)$gapStmt->fetchColumn();
    $runningBatches = (int)$pdo->query("SELECT COUNT(*) FROM indigent_import_batches WHERE status IN ('uploading','processing')")->fetchColumn();

    $scope = $f['local'] !== '' ? "{$f['local']} ({$f['district']}, {$f['province']})"
        : ($f['district'] !== '' ? "{$f['district']}, {$f['province']}" : ($f['province'] !== '' ? $f['province'] : 'All provinces'));

    $report = [
        'filters' => $f,
        'scope_label' => $scope,
        'generated_at' => date('Y-m-d H:i:s'),
        'figures_at' => $figuresAt,
        'level' => $level,
        'level_label' => $levelLabel,
        'kpis' => [
            'beneficiaries' => $total,
            'provinces' => count($provinceSet),
            'districts' => count($districtSet),
            'awaiting_decision' => $staging['exception'],
            'awaiting_cleansing' => $staging['cleansing'],
            'imported_from_registry' => $cleanImported + $staging['imported'],
            'rejected_duplicates' => $staging['rejected'],
            'with_data_gaps' => $withGaps,
            'known_age' => $known,
            'aged_60_plus' => $older,
            'running_batches' => $runningBatches,
        ],
        'bands' => $bands,
        'by_band_gender' => $byBandGender,
        'by_gender' => $byGender,
        'by_location' => $byLoc,
        'detail' => $detail,
        'staging' => $staging,
        'top_issues' => $topIssues,
        'top_band' => $topBand,
    ];
    $report['insights'] = bdm_report_insights($report);
    return $report;
}

/** Adds a count to a location bucket: [total, Female, Male, Unknown, bands => [band => n]]. */
function bdm_bucket_add(array &$bucket, string $key, string $gender, string $band, int $n, array $bands): void
{
    if (!isset($bucket[$key])) {
        $bucket[$key] = ['total' => 0, 'Female' => 0, 'Male' => 0, 'Unknown' => 0, 'bands' => array_fill_keys($bands, 0)];
    }
    $bucket[$key]['total'] += $n;
    $bucket[$key][$gender] += $n;
    $bucket[$key]['bands'][$band] += $n;
}

function bdm_pct(int $part, int $whole): string
{
    return $whole > 0 ? round($part / $whole * 100, 1) . '%' : '0%';
}

/** Plain-language insights computed from the figures. */
function bdm_report_insights(array $r): array
{
    $k = $r['kpis'];
    $out = [];
    $total = $k['beneficiaries'];
    if ($total === 0) {
        $out[] = "There are no beneficiaries recorded for {$r['scope_label']} yet.";
    } else {
        $out[] = number_format($total) . " beneficiar" . ($total === 1 ? 'y is' : 'ies are') . " recorded for {$r['scope_label']}, across "
            . $k['districts'] . ' district' . ($k['districts'] === 1 ? '' : 's') . ' in ' . $k['provinces'] . ' province' . ($k['provinces'] === 1 ? '' : 's') . '.';
        $locs = $r['by_location'];
        if ($locs) {
            $topName = array_key_first($locs);
            $top = $locs[$topName]['total'];
            $line = 'The largest ' . strtolower($r['level_label']) . " is {$topName} with " . number_format($top) . ' (' . bdm_pct($top, $total) . ')';
            if (count($locs) > 1) {
                $lastName = array_key_last($locs);
                $line .= "; the smallest is {$lastName} with " . number_format($locs[$lastName]['total']);
            }
            $out[] = $line . '.';
        }
        $g = $r['by_gender'];
        if ($g['Female'] + $g['Male'] > 0) {
            $out[] = 'Gender split (from ID numbers): ' . bdm_pct($g['Female'], $g['Female'] + $g['Male']) . ' female, '
                . bdm_pct($g['Male'], $g['Female'] + $g['Male']) . ' male.';
        }
        if ($k['known_age'] > 0) {
            $out[] = 'The most common age group is ' . $r['top_band'] . ' (' . bdm_pct(array_sum($r['by_band_gender'][$r['top_band']]), $k['known_age'])
                . '). ' . bdm_pct($k['aged_60_plus'], $k['known_age']) . ' of beneficiaries with a valid ID are aged 60 or older.';
        }
        $unknown = array_sum($r['by_band_gender']['Unknown']);
        if ($unknown > 0) {
            $out[] = number_format($unknown) . ' beneficiar' . ($unknown === 1 ? 'y has' : 'ies have') . ' no valid ID number, so age and gender are unknown (' . bdm_pct($unknown, $total) . ').';
        }
        if ($k['with_data_gaps'] > 0) {
            $out[] = number_format($k['with_data_gaps']) . ' beneficiar' . ($k['with_data_gaps'] === 1 ? 'y was' : 'ies were') . ' accepted with data gaps (' . bdm_pct($k['with_data_gaps'], $total) . ').';
        }
    }
    if ($k['awaiting_decision'] > 0) {
        $line = number_format($k['awaiting_decision']) . ' registry record(s) are on the exception report awaiting a decision';
        if ($r['top_issues']) {
            $t = $r['top_issues'][0];
            $line .= '; the most common problem is ' . $t['field'] . ' ' . ($t['problem'] === 'missing' ? 'missing' : 'invalid') . ' (' . number_format((int)$t['n']) . ' rows)';
        }
        $out[] = $line . '.';
    }
    if ($k['awaiting_cleansing'] > 0) {
        $out[] = number_format($k['awaiting_cleansing']) . ' registry record(s) are in the cleansing queue waiting to be corrected.';
    }
    if ($k['running_batches'] > 0) {
        $out[] = 'An import is still running, so these figures will change when it finishes.';
    }
    return $out;
}
