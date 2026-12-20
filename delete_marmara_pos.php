<?php
$pdo = new PDO("mysql:host=127.0.0.1;port=3307;dbname=proars_crm", "root", "");
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// The seeded demo POs are IDs 9999, 10000, 10001
// User said "two Marmara Bilişim sample POs" - deleting 9999 and 10000
$poIdsToDelete = [9999, 10000];

foreach ($poIdsToDelete as $poId) {
    // First, delete line items for this PO
    $stmt = $pdo->prepare("DELETE FROM purchase_order_items WHERE po_id = ?");
    $stmt->execute([$poId]);
    $itemsDeleted = $stmt->rowCount;
    echo "Deleted $itemsDeleted items for PO ID $poId\n";
    
    // Then delete the PO itself
    $stmt2 = $pdo->prepare("DELETE FROM purchase_orders WHERE id = ?");
    $stmt2->execute([$poId]);
    $poDeleted = $stmt2->rowCount;
    echo "Deleted $poDeleted PO ID $poId\n";
}

echo "\nRemaining POs:\n";
$stmt3 = $pdo->query("SELECT id, po_no, supplier_name, status, currency, grand_total FROM purchase_orders ORDER BY id");
$rows3 = $stmt3->fetchAll(PDO::FETCH_ASSOC);
foreach ($rows3 as $r) {
    echo "  ID: " . $r["id"] . " | PO: " . $r["po_no"] . " | Supplier: " . $r["supplier_name"] . " | Status: " . $r["status"] . " | Currency: " . $r["currency"] . " | Total: " . $r["grand_total"] . "\n";
}

// Check item counts remaining
$stmt4 = $pdo->query("SELECT COUNT(*) as cnt FROM purchase_order_items");
$row4 = $stmt4->fetch(PDO::FETCH_ASSOC);
echo "\nTotal remaining PO items: " . $row4["cnt"] . "\n";
?>