<?php
/**
 * Salt-okunur doğrulama: pano kartları durum filtresine uyuyor mu?
 * Kullanım: php .localphp/filter_check.php
 */
require __DIR__ . '/../crm/config/app.php'; // database.php + functions.php'yi de yükler
require __DIR__ . '/../crm/modules/purchase/dashboard_data.php';

$pdo = getDBConnection();

function show(string $label, array $rows, array $cols): void
{
    echo str_repeat('-', 60) . "\n" . $label . ' (' . count($rows) . " satır)\n";
    foreach ($rows as $r) {
        $bits = [];
        foreach ($cols as $c) { $bits[] = $c . '=' . (string)($r[$c] ?? ''); }
        echo '  ' . implode(' | ', $bits) . "\n";
    }
}

foreach ([['', 'FİLTRESİZ'], ['pending', 'DURUM=pending'], ['received', 'DURUM=received']] as [$status, $label]) {
    $p = purchaseDashboardPayload($pdo, $status, '', '');
    echo "\n=== {$label} ===\n";
    show('supplierRows', $p['supplierRows'], ['supplier_name', 'currency', 'order_count', 'total_spent']);
    show('productRows', $p['productRows'], ['product_name', 'total_quantity_ordered', 'total_spent']);
    show('monthlyRows', $p['monthlyRows'], ['currency', 'orders_count', 'monthly_total']);
}

// Görünümlerin kapsamı (kartların kullanmadığı görünümler)
echo "\n=== GÖRÜNÜM KAPSAMI ===\n";
foreach (['vw_purchasing_cost_savings', 'vw_purchasing_by_product'] as $v) {
    $cols = $pdo->query("SHOW COLUMNS FROM {$v}")->fetchAll(PDO::FETCH_COLUMN);
    $n = (int)$pdo->query("SELECT COUNT(*) FROM {$v}")->fetchColumn();
    echo "{$v}: {$n} satır; kolonlar: " . implode(', ', $cols) . "\n";
}
