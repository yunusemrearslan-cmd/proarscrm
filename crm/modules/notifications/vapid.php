<?php
require_once __DIR__ . '/../../config/app.php';
require_once INCLUDES_PATH . 'notifications.php';

header('Content-Type: application/json');

startSecureSession();
if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['publicKey' => '']);
    exit;
}

$keys = vapidKeys();
echo json_encode(['publicKey' => $keys['public']]);
exit;
