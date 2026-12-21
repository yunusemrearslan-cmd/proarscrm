<?php
/**
 * Autocomplete endpoint for global search type-ahead
 * Proars CRM
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

header('Content-Type: application/json');
header('Cache-Control: no-cache, must-revalidate');

$query = trim($_GET['q'] ?? '');
$module = $_GET['module'] ?? '';

if ($query === '') {
    echo json_encode(['suggestions' => []]);
    exit;
}

// Search across modules using LIKE prefix queries
$pdo = getDBConnection();
$like = $query . '%';
$suggestions = [];

// Customers
if (canAccessModule('crm.customers', 'view')) {
    $s = $pdo->prepare('SELECT id, company_name, first_name, last_name FROM customers WHERE company_name LIKE ? OR first_name LIKE ? OR last_name LIKE ? LIMIT 10');
    $s->execute([$like, $like, $like]);
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $name = $c['company_name'] ?? ($c['first_name'] . ' ' . $c['last_name'] ?? '');
        if (stripos($name, $query) !== false) {
            $suggestions[] = ['module' => 'customers', 'label' => $name];
        }
    }
}

// Quotes
if (canAccessModule('crm.quotes', 'view')) {
    $s = $pdo->prepare('SELECT id, quote_no FROM quotes WHERE deleted_at IS NULL AND quote_no LIKE ? LIMIT 10');
    $s->execute([$like]);
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $q) {
        $suggestions[] = ['module' => 'quotes', 'label' => $q['quote_no'] ?? ''];
    }
}

// Purchase Orders
if (canAccessModule('crm.purchase', 'view')) {
    $s = $pdo->prepare('SELECT id, po_no FROM purchase_orders WHERE deleted_at IS NULL AND po_no LIKE ? LIMIT 10');
    $s->execute([$like]);
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $suggestions[] = ['module' => 'purchase_orders', 'label' => $p['po_no'] ?? ''];
    }
}

// Tickets
if (canAccessModule('itsm.tickets', 'view')) {
    $s = $pdo->prepare('SELECT id, ticket_no FROM tickets WHERE ticket_no LIKE ? AND deleted_at IS NULL LIMIT 10');
    $s->execute([$like]);
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $t) {
        $suggestions[] = ['module' => 'tickets', 'label' => $t['ticket_no'] ?? ''];
    }
}

// Calls
if (canAccessModule('crm.calls', 'view')) {
    $s = $pdo->prepare('SELECT id, call_no FROM calls WHERE call_no LIKE ? LIMIT 10');
    $s->execute([$like]);
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $suggestions[] = ['module' => 'calls', 'label' => $c['call_no'] ?? ''];
    }
}

// Orders
if (canAccessModule('crm.orders', 'view')) {
    $s = $pdo->prepare('SELECT id, order_no FROM orders WHERE order_no LIKE ? AND deleted_at IS NULL LIMIT 10');
    $s->execute([$like]);
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $o) {
        $suggestions[] = ['module' => 'orders', 'label' => $o['order_no'] ?? ''];
    }
}

// Simple deduplication by label
$seen = [];
$unique = [];
foreach ($suggestions as $s) {
    $label = $s['label'];
    if (!isset($seen[$label])) {
        $seen[$label] = true;
        $unique[] = $s;
    }
}

echo json_encode(['suggestions' => array_slice($unique, 0, 10)]);