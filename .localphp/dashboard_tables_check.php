<?php
/**
 * Dashboard veri katmanını (purchaseDashboardPayload) çalıştırır ve
 * beş tablonun satırlarını yazdırır. Salt okunur.
 */
require __DIR__ . '/../crm/config/app.php';
require_once __DIR__ . '/../crm/modules/purchase/dashboard_data.php';

$pdo = getDBConnection();
$payload = purchaseDashboardPayload($pdo, '', '', '');

function dumpRows(string $label, array $rows): void
{
    echo "\n=== {$label} — " . count($rows) . " satır ===\n";
    if (!$rows) { echo "(boş)\n"; return; }
    $cols = array_keys($rows[0]);
    echo implode(' | ', $cols) . "\n";
    echo str_repeat('-', 90) . "\n";
    foreach ($rows as $r) {
        $cells = [];
        foreach ($cols as $c) {
            $v = $r[$c];
            if (is_float($v)) { $v = number_format($v, 2, ',', '.'); }
            $cells[] = (string)$v;
        }
        $line = implode(' | ', $cells);
        if (str_contains($line, 'TEST')) { $line .= '   <<< TEST'; }
        echo $line . "\n";
    }
}

dumpRows('Tedarikçi (supplierRows)', $payload['supplierRows']);
dumpRows('Ürün (productRows)', $payload['productRows']);
dumpRows('Açık PO (openRows)', $payload['openRows']);
dumpRows('Aylık (monthlyRows)', $payload['monthlyRows']);
dumpRows('Ödeme (paymentRows)', $payload['paymentRows']);
dumpRows('Risk (riskRows)', $payload['riskRows']);
dumpRows('Son PO (recentRows)', $payload['recentRows']);

echo "\n=== KPI ===\n";
foreach ($payload['kpis'] as $k => $v) {
    echo str_pad($k, 26) . (is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : (is_float($v) ? number_format($v, 2, ',', '.') : (string)$v)) . "\n";
}
