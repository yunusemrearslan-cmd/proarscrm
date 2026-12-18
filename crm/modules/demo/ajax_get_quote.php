<?php
/**
 * Proars CRM - AJAX Teklif Bilgisi (Demo Takibi için)
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();

if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

header('Content-Type: application/json; charset=utf-8');

if (!canAccessModule('crm.demo', 'view')) {
    http_response_code(403);
    echo json_encode(['error' => 'Forbidden']);
    exit;
}

$pdo = getDBConnection();

// Tek teklif + kalemleri
if (isset($_GET['id'])) {
    $id = intval($_GET['id']);
    $stmt = $pdo->prepare("SELECT q.*, c.customer_type, c.company_name, c.first_name, c.last_name
                            FROM quotes q
                            LEFT JOIN customers c ON q.customer_id = c.id
                            WHERE q.id = ? AND q.deleted_at IS NULL");
    $stmt->execute([$id]);
    $quote = $stmt->fetch();

    if (!$quote) {
        echo json_encode(['error' => 'Teklif bulunamadı']);
        exit;
    }

    $stmt = $pdo->prepare("SELECT id, product_id, product_name, quantity
                            FROM quote_items WHERE quote_id = ? ORDER BY sort_order ASC");
    $stmt->execute([$id]);
    $items = $stmt->fetchAll();

    echo json_encode([
        'id' => $quote['id'],
        'quote_no' => $quote['quote_no'],
        'customer_name' => getCustomerDisplayName($quote),
        'items' => $items
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// Arama (Select2 için)
$term = trim($_GET['term'] ?? '');
$results = [];

if (strlen($term) >= 1) {
    $s = "%{$term}%";
    $stmt = $pdo->prepare("SELECT q.id, q.quote_no, c.customer_type, c.company_name, c.first_name, c.last_name
                            FROM quotes q
                            LEFT JOIN customers c ON q.customer_id = c.id
                            WHERE q.deleted_at IS NULL AND (q.quote_no LIKE ? OR c.company_name LIKE ? OR c.first_name LIKE ? OR c.last_name LIKE ?)
                            ORDER BY q.created_at DESC LIMIT 20");
    $stmt->execute([$s, $s, $s, $s]);
    while ($row = $stmt->fetch()) {
        $results[] = [
            'id'   => $row['id'],
            'text' => $row['quote_no'] . ' — ' . getCustomerDisplayName($row)
        ];
    }
}

echo json_encode(['results' => $results], JSON_UNESCAPED_UNICODE);
