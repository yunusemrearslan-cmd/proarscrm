<?php
/**
 * Proars CRM - AJAX Ürün Bilgisi
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();

if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

header('Content-Type: application/json; charset=utf-8');

if (!canAccessModule('crm.products', 'view')) {
    http_response_code(403);
    echo json_encode(['error' => 'Forbidden']);
    exit;
}

$pdo = getDBConnection();

// Tek ürün bilgisi
if (isset($_GET['id'])) {
    $id = intval($_GET['id']);
    $stmt = $pdo->prepare("SELECT p.*, v.rate as vat_rate_val, v.name as vat_name
                            FROM products p
                            LEFT JOIN vat_rates v ON p.vat_rate_id = v.id
                            WHERE p.id = ? AND p.is_active = 1");
    $stmt->execute([$id]);
    $product = $stmt->fetch();
    if ($product) {
        $product['image_url'] = $product['image'] ? BASE_URL . 'download.php?type=product&id=' . (int)$product['id'] : '';
        echo json_encode($product, JSON_UNESCAPED_UNICODE);
    } else {
        echo json_encode(['error' => 'Ürün bulunamadı']);
    }
    exit;
}

// Arama (Select2 için)
$term = trim($_GET['term'] ?? '');
$results = [];

if (strlen($term) >= 1) {
    $s = "%{$term}%";
    $stmt = $pdo->prepare("SELECT p.id, p.stock_code, p.name, p.unit_price, p.currency, v.rate as vat_rate_val
                            FROM products p
                            LEFT JOIN vat_rates v ON p.vat_rate_id = v.id
                            WHERE p.is_active = 1 AND (p.name LIKE ? OR p.stock_code LIKE ?)
                            ORDER BY p.name LIMIT 20");
    $stmt->execute([$s, $s]);
    while ($row = $stmt->fetch()) {
        $results[] = [
            'id'   => $row['id'],
            'text' => '[' . $row['stock_code'] . '] ' . $row['name'] . ' — ' . formatMoney($row['unit_price'], $row['currency'])
        ];
    }
}

echo json_encode(['results' => $results], JSON_UNESCAPED_UNICODE);
