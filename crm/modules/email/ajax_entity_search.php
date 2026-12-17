<?php
/** Proars CRM - E-posta modülü: bağlantı araması (AJAX, JSON) */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'email_module.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

$type = (string)($_GET['type'] ?? '');
$q = trim((string)($_GET['q'] ?? ''));
$types = emailEntityTypes();

if (!isset($types[$type])) {
    http_response_code(400);
    echo json_encode(['results' => [], 'error' => 'Geçersiz kayıt türü']);
    exit;
}
if (!emailCanAccessEntity($type)) {
    http_response_code(403);
    echo json_encode(['results' => [], 'error' => 'Bu kayıt türüne erişim yetkiniz yok']);
    exit;
}
if (mb_strlen($q, 'UTF-8') > 100) {
    $q = mb_substr($q, 0, 100, 'UTF-8');
}

$pdo = getDBConnection();
$results = emailSearchEntities($pdo, $type, $q, 15);
echo json_encode(['results' => $results], JSON_UNESCAPED_UNICODE);
