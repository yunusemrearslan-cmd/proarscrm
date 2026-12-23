<?php
/**
 * Proars CRM - AJAX Ürün Hızlı Ekleme
 */
require_once __DIR__ . '/config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
requireModuleAccess('crm.products', 'manage');

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['error' => 'Geçersiz istek']);
    exit;
}

// AJAX ucu: ana formun token'ını tüketmeden doğrula
if (!validateCSRFToken(false)) {
    http_response_code(403);
    echo json_encode(['error' => 'Güvenlik doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.']);
    exit;
}

$pdo = getDBConnection();

$stock_code = trim($_POST['stock_code'] ?? '');
$name = trim($_POST['name'] ?? '');
$unit_price = floatval($_POST['unit_price'] ?? 0);
$currency = trim($_POST['currency'] ?? 'TRY');
$vat_rate_id = intval($_POST['vat_rate_id'] ?? 0);

if (empty($stock_code) || empty($name)) {
    echo json_encode(['error' => 'Stok Kodu ve Ürün Adı zorunludur.']);
    exit;
}

try {
    $stmt = $pdo->prepare("INSERT INTO products (stock_code, name, unit_price, currency, vat_rate_id, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 1, NOW(), NOW())");
    $stmt->execute([
        $stock_code,
        $name,
        $unit_price,
        $currency,
        $vat_rate_id ?: null
    ]);
    
    $newId = $pdo->lastInsertId();
    
    // Eklenen ürünü KDV oranıyla birlikte geri çekelim
    $stmt = $pdo->prepare("SELECT p.id, p.stock_code, p.name, p.unit_price, p.currency, p.image, p.description,
                                v.rate as vat_rate_val, v.name as vat_name
                           FROM products p 
                           LEFT JOIN vat_rates v ON p.vat_rate_id = v.id
                           WHERE p.id = ?");
    $stmt->execute([$newId]);
    $newProduct = $stmt->fetch(PDO::FETCH_ASSOC);
    
    echo json_encode([
        'success' => true,
        'product' => $newProduct
    ]);

} catch (Exception $e) {
    // Aynı stok kodu vs. hatası olabilir
    echo json_encode(['error' => 'Ürün eklenirken bir hata oluştu: ' . $e->getMessage()]);
}
