<?php
require __DIR__ . '/../crm/config/app.php';
require __DIR__ . '/../crm/modules/purchase/dashboard_data.php';
$pdo = getDBConnection();
$p = purchaseDashboardPayload($pdo, '', '', '');
foreach (['summary','supplierRows','productRows','riskRows','openRows','recentRows','paymentRows','monthlyRows'] as $k) {
    printf("%-13s %d satir\n", $k, count($p[$k]));
}
echo "kpis: " . json_encode($p['kpis'], JSON_UNESCAPED_UNICODE) . "\n";
echo "consolidated: toplam=" . $p['consolidated']['total'] . " eksik=" . implode(',', $p['consolidated']['missing']) . "\n";
echo "--- view dogrudan ---\n";
foreach (['vw_purchasing_cost_savings','vw_purchasing_by_product','vw_purchasing_summary','vw_outstanding_pos','vw_recent_purchase_orders'] as $v) {
    try { $n = $pdo->query("SELECT COUNT(*) FROM $v")->fetchColumn(); echo str_pad($v, 32) . "$n satir\n"; }
    catch (Throwable $e) { echo str_pad($v, 32) . "HATA: " . substr($e->getMessage(), 0, 70) . "\n"; }
}
