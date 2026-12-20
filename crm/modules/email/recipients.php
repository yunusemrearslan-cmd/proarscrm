<?php
/** Proars CRM - E-posta: alıcı otomatik tamamlama (CRM kişileri + geçmiş adresler) */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'email_module.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

$q = trim((string)($_GET['q'] ?? ''));
$pdo = getDBConnection();
$items = emailRecipientSuggestions($pdo, $q, 8);
echo json_encode(['ok' => true, 'results' => $items], JSON_UNESCAPED_UNICODE);
