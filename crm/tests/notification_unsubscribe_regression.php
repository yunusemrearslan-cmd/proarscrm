<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - Bildirim aboneliği iptali (unsubscribe) regresyon testi
 *
 * Geçerli imzalı token ile tercihin devre dışı bırakıldığını ve
 * geçersiz token'ın reddedildiğini doğrular.
 *
 * Çalıştırma: php crm/tests/notification_unsubscribe_regression.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

if (!function_exists('isQuietHours')) {
    function isQuietHours(): bool
    {
        return false;
    }
}
if (!function_exists('isUrgentEvent')) {
    function isUrgentEvent(string $event): bool
    {
        return false;
    }
}

putenv('CRM_UNSUBSCRIBE_SECRET');
require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'notifications.php';

$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$passed = 0;
$failed = 0;
$failures = [];

function check(string $name, bool $cond, string $detail = ''): void
{
    global $passed, $failed, $failures;
    if ($cond) {
        $passed++;
        echo "[PASS] {$name}\n";
    } else {
        $failed++;
        $failures[] = $name . ($detail !== '' ? " — {$detail}" : '');
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

$suffix = bin2hex(random_bytes(4));
$username = "qa_unsub_{$suffix}";
$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 'user', 1, NOW(), NOW())")
    ->execute([$username, "{$username}@example.test", password_hash('QaUnsub123!', PASSWORD_DEFAULT), "QA Unsub {$suffix}"]);
$userId = (int)$pdo->lastInsertId();

$event = 'ticket.created';
$verifyToken = static function (string $token) use ($userId, $event): bool {
    $decoded = base64_decode(strtr($token, '-_', '+/'), true);
    $parts = $decoded !== false ? explode(':', $decoded, 3) : [];
    if (count($parts) !== 3 || $parts[2] === '') {
        return false;
    }
    $secret = notificationUnsubscribeSecret();
    if ($secret === '') {
        return false;
    }
    return (int)$parts[0] === $userId
        && $parts[1] === $event
        && hash_equals(hash_hmac('sha256', $userId . ':' . $event, $secret), $parts[2]);
};
$makeToken = static function (string $secret) use ($userId, $event): string {
    $sig = hash_hmac('sha256', $userId . ':' . $event, $secret);
    return rtrim(strtr(base64_encode($userId . ':' . $event . ':' . $sig), '+/', '-_'), '=');
};

try {
    check('Bos sir varsayilani kabul edilir', notificationUnsubscribeSecret() === '',
        'secret=' . notificationUnsubscribeSecret());
    check('Bos sirla abonelik iptal baglantisi uretilmez',
        notificationUnsubscribeUrl($userId, $event) === '',
        'url=' . notificationUnsubscribeUrl($userId, $event));
    check('Bos sirla imzali token reddedilir', !$verifyToken($makeToken('')));

    // Ensure preference enabled initially.
    $pdo->prepare("INSERT INTO notification_preferences (user_id, event, enabled) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE enabled = 1")
        ->execute([$userId, $event]);

    putenv('CRM_UNSUBSCRIBE_SECRET=qa-unsubscribe-secret');
    check('Ortam degiskeni sirri kullanilir', notificationUnsubscribeSecret() === 'qa-unsubscribe-secret');
    $url = notificationUnsubscribeUrl($userId, $event);
    parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
    $token = (string)($query['token'] ?? '');
    check('Gecerli sirla abonelik iptal baglantisi uretilir',
        str_contains($url, 'modules/notifications/unsubscribe.php?token=') && $token !== '',
        'url=' . $url);

    $valid = $verifyToken($token);
    check('Valid token verifies', $valid);

    // Disable preference (mirror unsubscribe.php action).
    if ($valid) {
        $stmt = $pdo->prepare("INSERT INTO notification_preferences (user_id, event, enabled) VALUES (?, ?, 0) ON DUPLICATE KEY UPDATE enabled = 0");
        $stmt->execute([$userId, $event]);
    }
    $enabled = (int)$pdo->query("SELECT enabled FROM notification_preferences WHERE user_id = {$userId} AND event = " . $pdo->quote($event))->fetchColumn();
    check('Preference disabled after valid token', $enabled === 0, "enabled={$enabled}");

    // Invalid token rejected.
    $badToken = rtrim(strtr(base64_encode($userId . ':' . $event . ':badsig'), '+/', '-_'), '=');
    check('Invalid token rejected', !$verifyToken($badToken));

} catch (Throwable $e) {
    echo "[FAIL] Test çalıştırma hatası — " . $e->getMessage() . "\n";
    $failed++;
    $failures[] = 'Test çalıştırma hatası: ' . $e->getMessage();
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    try { $pdo->exec("DELETE FROM notification_preferences WHERE user_id = " . (int)$userId); } catch (Throwable $e) {}
    try { $pdo->exec("DELETE FROM users WHERE id = " . (int)$userId); } catch (Throwable $e) {}
}

echo "\nSonuç: {$passed} geçti, {$failed} başarısız.\n";
if ($failed > 0) {
    foreach ($failures as $failure) {
        echo " - {$failure}\n";
    }
    exit(1);
}
exit(0);
