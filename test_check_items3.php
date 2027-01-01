<?php
$pdo = new PDO("mysql:host=127.0.0.1;port=3307;dbname=proars_crm", "root", "");
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Check items for seeded demo POs 9999, 10000, 10001
$poIds = [9999, 10000, 10001];
foreach ($poIds as $poId) {
    $stmt = $pdo->prepare("SELECT id, po_id, product_name, stock_code, quantity, line_total, currency FROM purchase_order_items WHERE po_id = ?");
    $stmt->execute([$poId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    echo "PO ID $poId items:\n";
    foreach ($rows as $r) {
        echo "  Item ID: " . $r["id"] . " | product: " . $r["product_name"] . " | stock: " . $r["stock_code"] . " | qty: " . $r["quantity"] . " | total: " . $r["line_total"] . " | currency: " . $r["currency"] . "\n";
    }
    echo "\n";
}
?>