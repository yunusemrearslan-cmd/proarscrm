<?php
/**
 * Proars CRM - AJAX Ürün Hızlı Ekleme (teklif formundaki modal için)
 * URL: modules/products/ajax_add.php  (form.php buraya POST eder)
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

$canSeeCost = canViewCosts();

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Geçersiz istek']);
    exit;
}

// CSRF: ana teklif formundaki token ile aynı oturum token'ını tüketmeden doğrula
// (validateCSRFToken() tek kullanımlık olup ana formun token'ını yakardı)
$token = $_POST['csrf_token'] ?? '';
if (empty($token) || empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token)) {
    http_response_code(403);
    echo json_encode(['error' => 'Güvenlik doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.']);
    exit;
}

if (!canAccessModule('crm.products', 'manage')) {
    http_response_code(403);
    echo json_encode(['error' => 'Bu işlem için yetkiniz yok.']);
    exit;
}

$pdo = getDBConnection();

$stock_code = trim($_POST['stock_code'] ?? '');
$name = trim($_POST['name'] ?? '');
$unit_price = floatval($_POST['unit_price'] ?? 0);
$cost_price = $canSeeCost ? floatval($_POST['cost_price'] ?? 0) : 0;
$currency = trim($_POST['currency'] ?? 'TRY');
$vat_rate_id = intval($_POST['vat_rate_id'] ?? 0);

if (!array_key_exists($currency, CURRENCIES)) {
    $currency = 'TRY';
}
if ($unit_price < 0 || $cost_price < 0) {
    http_response_code(422);
    echo json_encode(['error' => 'Fiyatlar negatif olamaz.']);
    exit;
}

if ($stock_code === '' || $name === '') {
    http_response_code(422);
    echo json_encode(['error' => 'Stok Kodu ve Ürün Adı zorunludur.']);
    exit;
}

// Stok kodu benzersizliği (kullanıcı dostu mesaj için önden kontrol)
$stmt = $pdo->prepare("SELECT id FROM products WHERE stock_code = ?");
$stmt->execute([$stock_code]);
if ($stmt->fetch()) {
    http_response_code(409);
    echo json_encode(['error' => 'Bu stok kodu zaten kullanımda.']);
    exit;
}

try {
    $stmt = $pdo->prepare("INSERT INTO products (stock_code, name, unit_price, cost_price, currency, vat_rate_id, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, 1, NOW(), NOW())");
    $stmt->execute([
        $stock_code,
        $name,
        $unit_price,
        $cost_price,
        $currency,
        $vat_rate_id > 0 ? $vat_rate_id : null
    ]);

    $newId = $pdo->lastInsertId();

    // Eklenen ürünü KDV oranıyla birlikte geri döndür (formdaki kâr hesabı cost_price kullanır)
    $stmt = $pdo->prepare("SELECT p.id, p.stock_code, p.name, p.unit_price, p.cost_price, p.currency, p.image, p.description,
                                v.rate as vat_rate_val, v.name as vat_name
                           FROM products p
                           LEFT JOIN vat_rates v ON p.vat_rate_id = v.id
                           WHERE p.id = ?");
    $stmt->execute([$newId]);
    $newProduct = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$canSeeCost) {
        unset($newProduct['cost_price']);
    }

    echo json_encode([
        'success' => true,
        'product' => $newProduct
    ]);
} catch (PDOException $e) {
    error_log('Hızlı ürün ekleme hatası: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Ürün eklenirken bir hata oluştu.']);
}
