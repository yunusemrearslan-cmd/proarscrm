<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once INCLUDES_PATH . 'notifications.php';

$pdo = getDBConnection();

$token = $_GET['token'] ?? '';
$decoded = '';
if ($token !== '') {
    $decoded = base64_decode(strtr($token, '-_', '+/'), true);
}
$parts = $decoded !== false ? explode(':', $decoded, 3) : [];
$userId = 0;
$event = '';
$sig = '';
if (count($parts) === 3) {
    $userId = (int)$parts[0];
    $event = $parts[1];
    $sig = $parts[2];
}

$valid = false;
if ($userId > 0 && $event !== '' && $sig !== '') {
    $secret = function_exists('notificationUnsubscribeSecret') ? notificationUnsubscribeSecret() : (getenv('CRM_UNSUBSCRIBE_SECRET') ?: 'proars-crm-unsubscribe');
    $expected = hash_hmac('sha256', $userId . ':' . $event, $secret);
    if (hash_equals($expected, $sig)) {
        $valid = true;
    }
}

$message = 'Geçersiz veya süresi dolmuş bağlantı.';
$success = false;
if ($valid) {
    try {
        $stmt = $pdo->prepare("INSERT INTO notification_preferences (user_id, event, enabled) VALUES (?, ?, 0) ON DUPLICATE KEY UPDATE enabled = 0");
        $stmt->execute([$userId, $event]);
        $success = true;
        $message = 'Bildirim aboneliğiniz iptal edildi.';
    } catch (Throwable $e) {
        $message = 'İşlem sırasında hata oluştu.';
    }
}

$pageTitle = 'Bildirim Aboneliği İptali';
require_once __DIR__ . '/../../includes/header.php';
?>
<div class="container py-5 text-center">
    <h1 class="h4 mb-3"><?= $success ? 'Başarılı' : 'Hata' ?></h1>
    <p class="text-muted"><?= htmlspecialchars($message) ?></p>
    <a href="<?= BASE_URL ?>modules/notifications/preferences.php" class="btn btn-sm btn-app mt-3">Tercihleri yönet</a>
</div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
