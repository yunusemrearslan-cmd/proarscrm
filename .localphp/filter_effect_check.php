<?php
/**
 * Filtrelerin her karta gerçekten etki edip etmediğini ölçer:
 * filtre yok / durum=received / PB=USD karşılaştırması.
 */
require __DIR__ . '/../crm/config/app.php';
require_once __DIR__ . '/../crm/modules/purchase/dashboard_data.php';
$pdo = getDBConnection();

function probe(PDO $pdo, string $status, string $currency, string $supplier = ''): array
{
    $p = purchaseDashboardPayload($pdo, $status, $currency, $supplier);
    $sum = static fn(array $rows, string $k): float => array_sum(array_map(static fn($r) => (float)($r[$k] ?? 0), $rows));
    return [
        'supplier_rows' => count($p['supplierRows']),
        'supplier_spend' => round($sum($p['supplierRows'], 'total_spent'), 2),
        'product_rows' => count($p['productRows']),
        'product_qty' => (int)$sum($p['productRows'], 'total_quantity_ordered'),
        'monthly_rows' => count($p['monthlyRows']),
        'monthly_total' => round($sum($p['monthlyRows'], 'monthly_total'), 2),
        'payment_rows' => count($p['paymentRows']),
        'payment_total' => round($sum($p['paymentRows'], 'total_amount'), 2),
        'risk_rows' => count($p['riskRows']),
        'open_rows' => count($p['openRows']),
        'recent_rows' => count($p['recentRows']),
        'conversion_total' => round((float)$p['consolidated']['total'], 2),
        'conversion_currencies' => implode(',', array_column($p['consolidated']['converted'], 'currency')),
        'kpi' => implode(' ', array_map(static fn($k) => $k['currency'] . ':' . $k['order_count'] . '/' . round((float)$k['total_spent'], 2), $p['kpis'])),
    ];
}

$cases = [
    'filtre yok'        => ['', ''],
    'durum=received'    => ['received', ''],
    'durum=pending'     => ['pending', ''],
    'PB=USD'            => ['', 'USD'],
    'PB=TRY'            => ['', 'TRY'],
    'tedarikçi=Netkim'  => ['', '', 'Netkim'],
];

$keys = null;
foreach ($cases as $label => $args) {
    $r = probe($pdo, $args[0], $args[1], $args[2] ?? '');
    if ($keys === null) {
        $keys = array_keys($r);
        echo str_pad('kart', 24) . implode('', array_map(static fn($k) => str_pad(substr($k, 0, 13), 14), $keys)) . "\n";
    }
    echo str_pad($label, 24) . implode('', array_map(static fn($k) => str_pad((string)$r[$k], 14), $keys)) . "\n";
}
