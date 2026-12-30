<?php
require_once __DIR__ . '/../../config/app.php';
require_once INCLUDES_PATH . 'auth.php';
require_once INCLUDES_PATH . 'functions.php';

header('Content-Type: application/json');

if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'unauthorized']);
    exit;
}

$raw = file_get_contents('php://input');
$payload = json_decode($raw, true);
if (!is_array($payload) || empty($payload['endpoint'])) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'invalid subscription']);
    exit;
}

$userId = (int)($_SESSION['user_id'] ?? 0);
$endpoint = (string)$payload['endpoint'];
$keys = $payload['keys'] ?? [];
$p256dh = (string)($keys['p256dh'] ?? '');
$auth = (string)($keys['auth'] ?? '');
$encoding = (string)($payload['contentEncoding'] ?? 'aes128gcm');

if ($p256dh === '' || $auth === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'missing keys']);
    exit;
}

try {
    $pdo = getDBConnection();
    $stmt = $pdo->prepare('INSERT INTO push_subscriptions (user_id, endpoint, p256dh, auth, content_encoding) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE p256dh = VALUES(p256dh), auth = VALUES(auth), content_encoding = VALUES(content_encoding), updated_at = NOW()');
    $stmt->execute([$userId, $endpoint, $p256dh, $auth, $encoding]);
    echo json_encode(['ok' => true]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
}
exit;
