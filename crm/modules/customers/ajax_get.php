<?php
/**
 * Proars CRM - AJAX Müşteri Bilgisi
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();

if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

header('Content-Type: application/json; charset=utf-8');

if (!canAccessModule('crm.customers', 'view')) {
    http_response_code(403);
    echo json_encode(['error' => 'Forbidden']);
    exit;
}

$pdo = getDBConnection();

// Tek müşteri bilgisi
if (isset($_GET['id'])) {
    $id = intval($_GET['id']);
    $stmt = $pdo->prepare("SELECT * FROM customers WHERE id = ? AND is_active = 1 AND deleted_at IS NULL");
    $stmt->execute([$id]);
    $customer = $stmt->fetch();
    if ($customer) {
        $customer['display_name'] = getCustomerDisplayName($customer);
        echo json_encode($customer, JSON_UNESCAPED_UNICODE);
    } else {
        echo json_encode(['error' => 'Müşteri bulunamadı']);
    }
    exit;
}

// Arama (Select2 için)
$term = trim($_GET['term'] ?? '');
$results = [];

if (strlen($term) >= 2) {
    $s = "%{$term}%";
    $stmt = $pdo->prepare("SELECT id, customer_type, company_name, first_name, last_name, phone, city
                            FROM customers
                            WHERE is_active = 1 AND (company_name LIKE ? OR first_name LIKE ? OR last_name LIKE ? OR phone LIKE ?)
                            ORDER BY company_name, first_name LIMIT 20");
    $stmt->execute([$s, $s, $s, $s]);
    while ($row = $stmt->fetch()) {
        $results[] = [
            'id'   => $row['id'],
            'text' => getCustomerDisplayName($row) . ($row['city'] ? ' — ' . $row['city'] : '')
        ];
    }
}

echo json_encode(['results' => $results], JSON_UNESCAPED_UNICODE);
