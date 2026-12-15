<?php
$pdo = new PDO("mysql:host=127.0.0.1;port=3307;dbname=proars_crm", "root", "");
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Get current PO count
$stmt = $pdo->query("SELECT COUNT(*) as cnt FROM purchase_orders");
$row = $stmt->fetch(PDO::FETCH_ASSOC);
echo "Total POs: " . $row["cnt"] . "\n";

// Check for any POs with Marmara in name or supplier
$stmt2 = $pdo->query("SELECT id, po_no, supplier_name FROM purchase_orders WHERE supplier_name LIKE '%Marmara%' OR po_no LIKE '%Marmara%'");
$rows2 = $stmt2->fetchAll(PDO::FETCH_ASSOC);
echo "POs with Marmara: " . count($rows2) . "\n";
foreach ($rows2 as $r) {
    echo "  ID: " . $r["id"] . " | PO: " . $r["po_no"] . " | Supplier: " . $r["supplier_name"] . "\n";
}

// Check purchase_order_items count
$stmt3 = $pdo->query("SELECT COUNT(*) as cnt FROM purchase_order_items");
$row3 = $stmt3->fetch(PDO::FETCH_ASSOC);
echo "Total PO items: " . $row3["cnt"] . "\n";

// Check which POs have items
$stmt4 = $pdo->query("SELECT po_id, COUNT(*) as item_count FROM purchase_order_items GROUP BY po_id ORDER BY po_id");
$rows4 = $stmt4->fetchAll(PDO::FETCH_ASSOC);
echo "POs with items:\n";
foreach ($rows4 as $r) {
    echo "  PO ID " . $r["po_id"] . ": " . $r["item_count"] . " items\n";
}
?>