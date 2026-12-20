<?php
/** Test service form stock deduction */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once __DIR__ . '/../../includes/auth_check.php';

$pdo = new PDO('mysql:host=127.0.0.1;dbname=proars_crm;port=3307', 'root', '');

// Test: Create a service form with parts and approve it
// First, let's check products and service forms status

echo "=== Test: Service Form Stock Deduction ===\n\n";

// Check a product with stock
$prodStmt = $pdo->query("SELECT id, stock_code, stock_quantity, cost_price, name FROM products LIMIT 3");
$products = $prodStmt->fetchAll(PDO::FETCH_ASSOC);
echo "Mevcut ürünler:\n";
foreach ($products as $p) {
    echo "  ID={$p['id']} StockCode={$p['stock_code']} Stock={$p['stock_quantity']} Cost={$p['cost_price']} Name={$p['name']}\n";
}

// Check current service forms
$stmt = $pdo->query('SELECT id, form_no, status FROM service_forms LIMIT 5');
$forms = $stmt->fetchAll(PDO::FETCH_ASSOC);
echo "\nServis formları: " . count($forms) . "\n";

// Test: Insert a service form with parts JSON and approve it
$formNo = 'SF-TEST-001';
$partsJson = json_encode([
    ['product_id' => $products[0]['id'], 'quantity' => 2],
    ['product_id' => ($products[1] ?? null)['id'] ?? 0, 'quantity' => 1]
]);

$insert = $pdo->prepare("
    INSERT INTO service_forms 
    (form_no, type, ticket_id, customer_id, device_id,
     reported_issue, diagnosis, work_done,
     labor_hours, labor_rate, is_warranty, status, currency, parts_used)
    VALUES (?, 'onsite', 1, 1, 1,
     'Test arıza', 'Test tanı', 'Test Çalışma',
     2, 150, 0, 'draft', 'TRY', ?)
");
$insert->execute([$partsJson]);

$formId = $pdo->lastInsertId();
echo "\nOluşturulan form ID: $formId\n";

// Now approve it (this should deduct stock)
$update = $pdo->prepare("UPDATE service_forms SET status = 'approved' WHERE id = ?");
$update->execute([$formId]);
echo "Form onaylandı.\n";

// Check stock after approval
echo "\nStok durumundan sonra:\n";
$prodStmt2 = $pdo->query("SELECT id, stock_code, stock_quantity, cost_price, name FROM products LIMIT 3");
$products2 = $prodStmt2->fetchAll(PDO::FETCH_ASSOC);
foreach ($products2 as $p) {
    echo "  ID={$p['id']} StockCode={$p['stock_code']} Stock={$p['stock_quantity']} Cost={$p['cost_price']} Name={$p['name']}\n";
}

// Check stock movements
$movementStmt = $pdo->query("SELECT id, movement_type, reference_type, reference_id, product_id, quantity FROM stock_movements LIMIT 10");
$movements = $movementStmt->fetchAll(PDO::FETCH_ASSOC);
echo "\nStok hareketleri (son 10):\n";
foreach ($movements as $m) {
    echo "  ID={$m['id']} Type={$m['movement_type']} Ref={$m['reference_type']} RefID={$m['reference_id']} Prod={$m['product_id']} Qty={$m['quantity']}\n";
}

// Check parts_cost on the form
$formStmt = $pdo->prepare("SELECT form_no, parts_cost, status FROM service_forms WHERE id = ?");
$formStmt->execute([$formId]);
$form = $formStmt->fetch(PDO::FETCH_ASSOC);
echo "\nForm parts_cost: {$form['parts_cost']} Status: {$form['status']}\n";

echo "\n=== Test Tamam ===\n";