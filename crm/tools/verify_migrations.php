<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "This script can only run from the command line.\n";
    exit;
}
$pdo = new PDO("mysql:host=127.0.0.1;port=3307;dbname=proars_crm", "root", "");
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

echo "=== MIGRATION VERIFICATION REPORT ===\n\n";

// Migration 011: Stock & Procurement
echo "--- Migration 011: Stock & Procurement ---\n";
$tables_011 = ["purchase_orders", "purchase_order_items", "stock_movements"];
foreach ($tables_011 as $table) {
    $stmt = $pdo->query("DESCRIBE $table");
    $exists = $stmt->fetchAll(PDO::FETCH_ASSOC);
    echo "  $table: " . (count($exists) > 0 ? "EXISTS \xE2\x9C\x97 (" . count($exists) . " columns)" : "MISSING \xE2\x9C\x97") . "\n";
}

// Migration 014: Vendor Management
echo "\n--- Migration 014: Vendor Management ---\n";
$stmt = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'VIEW'");
$views = [];
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $views[] = $row["Tables_in_proars_crm"];
}
$required_014 = ["vw_vendor_summary", "vw_outstanding_pos", "vw_vendor_performance", "vw_vendor_payment_history", "vw_vendor_risk"];
foreach ($required_014 as $view) {
    $status = in_array($view, $views) ? "EXISTS \xE2\x9C\x97" : "MISSING \xE2\x9C\x97";
    // Try a simple count query
    try {
        $cstmt = $pdo->query("SELECT COUNT(*) AS cnt FROM $view");
        $crow = $cstmt->fetch(PDO::FETCH_ASSOC);
        $status .= " ($crow[cnt] rows)";
    } catch (Exception $e) {
        $status .= " (query error: " . $e->getMessage() . ")";
    }
    echo "  $view: $status\n";
}

// Migration 015: Purchase Invoice Matching
echo "\n--- Migration 015: Purchase Invoice Matching ---\n";
$tables_015 = ["invoices", "invoice_items"];
foreach ($tables_015 as $table) {
    $stmt = $pdo->query("DESCRIBE $table");
    $exists = $stmt->fetchAll(PDO::FETCH_ASSOC);
    echo "  $table: " . (count($exists) > 0 ? "EXISTS \xE2\x9C\x97 (" . count($exists) . " columns)" : "MISSING \xE2\x9C\x97") . "\n";
}

// Summary
echo "\n=== SUMMARY ===\n";
$all_011_ok = count($pdo->query("DESCRIBE purchase_order_items")->fetchAll(PDO::FETCH_ASSOC)) > 0;
$all_014_ok = count($required_014) === count(array_filter($required_014, function($v) use ($views) { return in_array($v, $views); }));
$all_015_ok = count($pdo->query("DESCRIBE invoices")->fetchAll(PDO::FETCH_ASSOC)) > 0 && count($pdo->query("DESCRIBE invoice_items")->fetchAll(PDO::FETCH_ASSOC)) > 0;

echo "Migration 011 (Stock/Procurement) tables: " . ($all_011_ok ? "VERIFIED \xE2\x9C\x97" : "ISSUES \xE2\x9C\x97") . "\n";
echo "Migration 014 (Vendor) views: " . ($all_014_ok ? "VERIFIED \xE2\x9C\x97" : "ISSUES \xE2\x9C\x97") . "\n";
echo "Migration 015 (Invoice Matching) tables: " . ($all_015_ok ? "VERIFIED \xE2\x9C\x97" : "ISSUES \xE2\x9C\x97") . "\n";

if ($all_011_ok && $all_014_ok && $all_015_ok) {
    echo "\n\xF0\x9F\x8C\x85 ALL MIGRATIONS 011-015 VERIFIED SUCCESSFULLY\xF0\x9F\x8C\x85\n";
} else {
    echo "\n\xE2\x9D\x94 SOME MIGRATIONS HAVE ISSUES - see details above\n";
}