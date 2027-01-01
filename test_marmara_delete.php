<?php
$pdo = new PDO("mysql:host=127.0.0.1;port=3307;dbname=proars_crm", "root", "");
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Find POs with Marmara in supplier name
$stmt = $pdo->query("SELECT id, po_no, supplier_name, status, currency, grand_total FROM purchase_orders WHERE supplier_name LIKE '%Marmara%'");
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
echo "Matching POs by supplier name:\n";
foreach ($rows as $r) {
    echo "  ID: " . $r["id"] . " | PO: " . $r["po_no"] . " | Supplier: " . $r["supplier_name"] . " | Status: " . $r["status"] . " | Currency: " . $r["currency"] . " | Total: " . $r["grand_total"] . "\n";
}

// Also check by PO number pattern
$stmt2 = $pdo->query("SELECT id, po_no, supplier_name, status, currency, grand_total FROM purchase_orders WHERE po_no LIKE 'PO-2026-110%'");
$rows2 = $stmt2->fetchAll(PDO::FETCH_ASSOC);
echo "\nMatching POs by po_no pattern:\n";
foreach ($rows2 as $r) {
    echo "  ID: " . $r["id"] . " | PO: " . $r["po_no"] . " | Supplier: " . $r["supplier_name"] . " | Status: " . $r["status"] . " | Currency: " . $r["currency"] . " | Total: " . $r["grand_total"] . "\n";
}
?>