<?php
/** Check vendor data patterns */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once __DIR__ . '/../../includes/auth_check.php';

$pdo = new PDO('mysql:host=127.0.0.1;dbname=proars_crm;port=3307', 'root', '');

echo "=== Vendor Data Analysis ===\n\n";

// 1. Distinct supplier_names from POs
$stmt = $pdo->query("SELECT DISTINCT supplier_name FROM purchase_orders WHERE supplier_name IS NOT NULL AND supplier_name <> ''");
$suppliers = $stmt->fetchAll(PDO::FETCH_ASSOC);
echo "1. Distinct supplier_names from POs: " . count($suppliers) . "\n";
foreach ($suppliers as $s) { echo "   - " . $s['supplier_name'] . "\n"; }

// 2. Distinct vendor_names from vw_vendor_summary
$stmt = $pdo->query("SELECT DISTINCT vendor_name FROM vw_vendor_summary WHERE vendor_name IS NOT NULL AND vendor_name <> ''");
$vendors = $stmt->fetchAll(PDO::FETCH_ASSOC);
echo "\n2. Distinct vendor_names from vw_vendor_summary: " . count($vendors) . "\n";
foreach ($vendors as $v) { echo "   - " . $v['vendor_name'] . "\n"; }

// 3. Overlap between suppliers and vendors
$supplierNames = array_column($suppliers, 'supplier_name');
$vendorNames = array_column($vendors, 'vendor_name');
$overlap = array_intersect($supplierNames, $vendorNames);
echo "\n3. Overlap between supplier_names and vendor_names: " . count($overlap) . "\n";
foreach ($overlap as $name) { echo "   - " . $name . " exists in both\n"; }

// 4. POs with customer_id
$stmt = $pdo->query("SELECT COUNT(*) as cnt FROM purchase_orders WHERE customer_id IS NOT NULL AND customer_id > 0");
$row = $stmt->fetch(PDO::FETCH_ASSOC);
echo "\n4. POs with customer_id > 0: " . $row['cnt'] . " out of " . ($row['cnt'] + 14) . "\n";

// 5. Verification: POs where supplier_name differs from customer company_name
$stmt = $pdo->query("SELECT po.id, po.po_no, po.supplier_name, c.company_name 
    FROM purchase_orders po 
    LEFT JOIN customers c ON po.customer_id = c.id 
    WHERE po.supplier_name IS NOT NULL AND po.supplier_name <> '' AND c.company_name IS NOT NULL AND c.company_name <> ''
    LIMIT 10");
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
echo "\n5. Sample POs with supplier vs customer name:\n";
foreach ($rows as $r) { echo "   PO " . $r['po_no'] . ": supplier=" . $r['supplier_name'] . " customer=" . $r['company_name'] . " " . ($r['supplier_name'] === $r['company_name'] ? "MATCH" : "DIFFER") . "\n"; }

// 6. Summary metrics per vendor using current matching (supplier_name = vendor_name)
$stmt = $pdo->query("SELECT s.vendor_name, COUNT(p.id) as po_count, SUM(p.grand_total) as total_spent 
    FROM vw_vendor_summary s 
    LEFT JOIN purchase_orders p ON p.supplier_name = s.vendor_name 
    WHERE s.vendor_name IS NOT NULL AND s.vendor_name <> ''
    GROUP BY s.vendor_name 
    ORDER BY po_count DESC 
    LIMIT 10");
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
echo "\n6. Current matching - top vendors by PO count:\n";
foreach ($rows as $r) { echo "   " . $r['vendor_name'] . ": " . $r['po_count'] . " POs, $" . number_format($r['total_spent'] ?? 0, 2) . "\n"; }

echo "\n=== Analysis Complete ===\n";
echo "Key finding: vendor matching by supplier_name text causes ambiguity.\n";
echo "Fix: Use vendor_id from views + add verification of name differences.\n";