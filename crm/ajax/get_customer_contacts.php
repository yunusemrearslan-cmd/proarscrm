<?php
/**
 * Proars CRM - Müşteri Yetkililerini Getir (AJAX)
 */
require_once __DIR__ . '/../config/app.php';
startSecureSession();

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Yetkisiz erişim']);
    exit;
}

$customerId = intval($_GET['customer_id'] ?? 0);

if ($customerId <= 0) {
    echo json_encode([]);
    exit;
}

$pdo = getDBConnection();
$stmt = $pdo->prepare("SELECT id, name_surname, title, is_primary FROM customer_contacts WHERE customer_id = ? ORDER BY name_surname ASC");
$stmt->execute([$customerId]);
$contacts = $stmt->fetchAll(PDO::FETCH_ASSOC);

echo json_encode($contacts);
