<?php
/**
 * Proars CRM - Bildirim API (polling / gerçek zamanlı teslimat)
 *
 * GET ?action=unread_count  -> {"unread": N}
 * GET ?action=recent&limit=  -> {"items": [...]}
 */
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once INCLUDES_PATH . 'notifications.php';

header('Content-Type: application/json; charset=UTF-8');

$pdo = getDBConnection();
$userId = (int)($_SESSION['user_id'] ?? 0);
$action = (string)($_GET['action'] ?? 'unread_count');

if ($userId <= 0) {
    http_response_code(401);
    echo json_encode(['error' => 'unauthorized']);
    exit;
}

if ($action === 'unread_count') {
    echo json_encode(['unread' => unreadNotificationCount($pdo, $userId)]);
    exit;
}

if ($action === 'recent') {
    $limit = max(1, min(50, (int)($_GET['limit'] ?? 10)));
    try {
        $stmt = $pdo->prepare('SELECT id, event, title, body, related_type, related_id, is_read, created_at FROM notifications WHERE user_id = ? ORDER BY id DESC LIMIT ' . $limit);
        $stmt->execute([$userId]);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $items = [];
    }
    echo json_encode(['items' => $items, 'unread' => unreadNotificationCount($pdo, $userId)]);
    exit;
}

http_response_code(400);
echo json_encode(['error' => 'unknown action']);
exit;
