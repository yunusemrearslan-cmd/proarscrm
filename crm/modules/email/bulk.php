<?php
/** Proars CRM - E-posta: toplu işlem uç noktası (sil, taşı, okundu, yıldız) */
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
    echo json_encode(['ok' => false, 'error' => 'Güvenlik doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$pdo = getDBConnection();
$ids = $_POST['ids'] ?? [];
if (is_string($ids)) $ids = explode(',', $ids);
if (!is_array($ids)) $ids = [];
$action = (string)($_POST['action'] ?? '');
$target = (string)($_POST['target_folder'] ?? '');
if ($target === '__inbox') $target = '';

$res = emailBulkAction($pdo, $ids, $action, $target);
$res['csrf_token'] = generateCSRFToken();
http_response_code(!empty($res['ok']) ? 200 : 422);
echo json_encode($res, JSON_UNESCAPED_UNICODE);
