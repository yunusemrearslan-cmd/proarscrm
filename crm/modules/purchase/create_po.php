<?php
/** 
 * Proars CRM - Stok tahmini üzerinden PO oluşturma
 * stockout.php'ten gelen önerilen miktarda ürünle draft PO oluşturur
 */

require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
requireModuleAccess('crm.purchase');

if (!validateCSRFToken()) {
    setFlashMessage('Güvenlik doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.', 'danger');
    redirect(BASE_URL . 'modules/products/stockout.php');
}

$pdo = getDBConnection();

// Get form data
$productId = intval($_POST['product_id'] ?? 0);
$quantity = intval($_POST['quantity'] ?? 0);
$productName = trim($_POST['product_name'] ?? '');
$productCode = trim($_POST['product_code'] ?? '');

// Validation
if ($productId <= 0 || $quantity <= 0) {
    setFlashMessage('Geçersiz ürün verisi.', 'danger');
    redirect(BASE_URL . 'modules/products/stockout.php');
}

// Generate a simple PO number
$poNo = 'PO-' . date('Ymd') . '-' . str_pad(mt_rand(1000, 9999), 4, '0', STR_PAD_LEFT);

// Create new purchase order in 'pending' (draft) status
$stmt = $pdo->prepare(
    "INSERT INTO purchase_orders (po_no, customer_id, supplier_name, status, order_date, expected_delivery, currency, total_amount, notes)
     VALUES (?, NULL, ?, 'pending', CURDATE(), DATE_ADD(CURDATE(), INTERVAL 14 DAY), 'TRY', 0.00, 'Stok tahmini from stockout - ' . $productName)"
);
$stmt->execute([$poNo, $productName]);

$newPoId = $pdo->lastInsertId();

// Add the product item to the PO
$unitPrice = 0.00; // Will be fetched from product if needed
$stmt2 = $pdo->prepare(
    "INSERT INTO purchase_order_items (po_id, product_id, product_name, stock_code, quantity, unit_price, currency, line_subtotal)
     VALUES (?, ?, ?, ?, ?, ?, 'TRY', ?)"
);
$lineSubtotal = $quantity * $unitPrice;
$stmt2->execute([$newPoId, $productId, $productName, $productCode, $quantity, $unitPrice, $lineSubtotal]);

// Update PO total
$stmt3 = $pdo->prepare(
    "UPDATE purchase_orders SET total_amount = ? WHERE id = ?"
);
$stmt3->execute([$lineSubtotal, $newPoId]);

// Set flash message and redirect
setFlashMessage("{$productName} için {$quantity} adet miktarda PO oluşturuldu. PO No: {$poNo}", 'success');
redirect(BASE_URL . "modules/purchase/form.php?id={$newPoId}&action=edit");
