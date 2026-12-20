<?php
/** Proars CRM - E-posta: bekleyen gönderimi geri al */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'email_module.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Yalnızca POST kabul edilir.'], JSON_UNESCAPED_UNICODE);
    exit;
}
if (!validateCSRFToken(false)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Güvenlik doğrulaması başarısız.'], JSON_UNESCAPED_UNICODE);
    exit;
}
$pdo = getDBConnection();
$messageId = (int)($_POST['message_id'] ?? 0);
$res = emailCancelQueuedSend($pdo, $messageId);
$res['csrf_token'] = generateCSRFToken();
http_response_code(!empty($res['ok']) ? 200 : 422);
echo json_encode($res, JSON_UNESCAPED_UNICODE);
