<?php
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/notifications.php';

header('Content-Type: application/json; charset=utf-8');

// Simple API key auth
$apiKey = (string)($_SERVER['HTTP_X_API_KEY'] ?? $_GET['api_key'] ?? '');
$expectedKey = (string)(getenv('CRM_NOTIFICATION_API_KEY') ?: ($_ENV['CRM_NOTIFICATION_API_KEY'] ?? ''));
if ($expectedKey === '' || !hash_equals($expectedKey, $apiKey)) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    $input = $_POST;
}

$event = trim((string)($input['event'] ?? ''));
$data = is_array($input['data'] ?? null) ? $input['data'] : [];
$recipients = is_array($input['recipients'] ?? null) ? $input['recipients'] : [];
$relatedId = isset($input['related_id']) ? (int)$input['related_id'] : null;
$scheduledAt = isset($input['scheduled_at']) ? (string)$input['scheduled_at'] : null;

if ($event === '' || empty($recipients)) {
    http_response_code(400);
    echo json_encode(['error' => 'event and recipients are required']);
    exit;
}

// Normalize recipients to array of arrays with email
$normalized = [];
foreach ($recipients as $r) {
    if (is_string($r)) {
        $normalized[] = ['email' => $r];
    } elseif (is_array($r)) {
        $normalized[] = $r;
    }
}

$result = notify($event, $data, $normalized, false, false);
$queued = enqueueNotification($event, $data, $normalized, null, $relatedId, $scheduledAt);

echo json_encode([
    'ok' => true,
    'notify' => $result,
    'queued_id' => $queued,
]);
