<?php
/**
 * BDM > Stock on Hand — export the asset register (same filters as bdm/assets.php)
 * as CSV or Excel. Streamed row by row, so large registers export without running
 * out of memory. The CSV columns are exactly what bdm/asset_import.php reads back.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/assets.php';
require_login();

$format = ($_GET['format'] ?? 'csv') === 'excel' ? 'excel' : 'csv';
$f = asset_filters($_GET);
[$where, $params] = asset_where($pdo, $f);
$scope = implode('_', array_filter([$f['province'], $f['district'], $f['local']])) ?: 'all';
$filename = 'bdm_assets_' . preg_replace('/[^A-Za-z0-9]+/', '-', $scope) . '_' . date('Y-m-d');

set_time_limit(0);
session_write_close();
$pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
$stmt = $pdo->prepare(asset_select_sql($where) . ' ORDER BY a.province, a.district, a.local_municipality, a.captured_on, a.id');
$stmt->execute($params);

if ($format === 'csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, asset_export_columns());
    while ($a = $stmt->fetch()) {
        fputcsv($out, asset_export_row($a));
    }
    fclose($out);
    exit;
}

// Excel: an HTML table with the Excel MIME type, like the app's other Excel exports.
header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '.xls"');
echo "\xEF\xBB\xBF<table border=\"1\"><tr>";
foreach (asset_export_columns() as $h) {
    echo '<th>' . e($h) . '</th>';
}
echo '</tr>';
while ($a = $stmt->fetch()) {
    echo '<tr>';
    foreach (asset_export_row($a) as $i => $cell) {
        // Serial numbers and tags as text so Excel keeps leading zeros and long digits.
        $style = in_array($i, [0, 4], true) ? ' style="mso-number-format:\'\@\'"' : '';
        echo "<td$style>" . e((string)($cell ?? '')) . '</td>';
    }
    echo "</tr>\n";
}
echo '</table>';
