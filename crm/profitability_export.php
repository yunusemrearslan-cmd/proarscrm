<?php
/** --------------------------------------------------------------
 *  Profitability CSV export – matches the currently filtered table
 *  in crm/modules/customers/profitability.php
 *  Relies on:
 *    – config/app.php, startSecureSession(), auth_check.php
 *    – report_data.php  (reportFilters, reportCustomerLabel)
 *    – profitability.php (customerProfitability)
 * -------------------------------------------------------------- */
require_once __DIR__ . '/config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

if (!canViewCosts()) {
    http_response_code(403);
    exit('Yetkisiz erişim.');
}

require_once INCLUDES_PATH . 'report_data.php';
require_once INCLUDES_PATH . 'profitability.php';

$pdo = getDBConnection();
$f = reportFilters($_GET);               // from, to, customer, user
$data = customerProfitability($pdo, $f['from'], $f['to']);
$rows = $data['rows'];
$from = $f['from'];
$to = $f['to'];

// ---------- CSV headers ----------
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="profitability_' . $from . '_' . $to . '.csv"');

// ---------- output column names (match the on‑screen table) ----------
$headers = [
    'Müşteri',
    'Gelir',
    'Kaynak',
    'S&O Maliyeti',
    'Destek Maliyeti',
    'Risk Karşılığı',
    'Net Kâr',
    'Marj'
];
echo implode(';', $headers) . "\n";

// ---------- output rows ----------
foreach ($rows as $row) {
    // customer label – use the helper from report_data.php
    $customerLabel = reportCustomerLabel($row['customer']);

    // revenue (already filtered period)
    $revenue = $row['revenue'];

    // source
    $source = $row['source'];

    // S&O maliyeti (purchase orders cost)
    $cogs = $row['cogs'];

    // destek maliyeti (ticket cost * tickets + hour cost)
    $support = $row['support'];

    // risk karşılığı (provision)
    $risk = $row['provision'];

    // net kâr
    $net = $row['net'];

    // marj (percentage, may be null)
    $margin = $row['margin'] !== null ? number_format($row['margin'] * 100, 1, ',', '.') . ' %' : '-';

    // format money using TL (or the currency stored – here we assume TL)
    $fmt = function ($val) { return number_format((float)$val, 2, ',', '.'); };

    $rowCsv = [
        $customerLabel,
        $fmt($revenue),
        $source,
        $fmt($cogs),
        $fmt($support),
        $fmt($risk),
        $fmt($net),
        $margin
    ];
    echo implode(';', $rowCsv) . "\n";
}