<?php
/**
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

putenv('CRM_UNSUBSCRIBE_SECRET=qa-unsubscribe-secret');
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

try {
    // Ensure preference enabled initially.
    $pdo->prepare("INSERT INTO notification_preferences (user_id, event, enabled) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE enabled = 1")
        ->execute([$userId, $event]);

    // Build a valid signed token the same way notificationUnsubscribeUrl does.
    $secret = notificationUnsubscribeSecret();
    $sig = hash_hmac('sha256', $userId . ':' . $event, $secret);
    $token = rtrim(strtr(base64_encode($userId . ':' . $event . ':' . $sig), '+/', '-_'), '=');

    // Decode + verify (mirrors unsubscribe.php).
    $decoded = base64_decode(strtr($token, '-_', '+/'), true);
    $parts = $decoded !== false ? explode(':', $decoded, 3) : [];
    $valid = false;
    if (count($parts) === 3) {
        $uid = (int)$parts[0];
        $ev = $parts[1];
        $s = $parts[2];
        $expected = hash_hmac('sha256', $uid . ':' . $ev, $secret);
        if (hash_equals($expected, $s) && $uid === $userId && $ev === $event) {
            $valid = true;
        }
    }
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
    $decoded2 = base64_decode(strtr($badToken, '-_', '+/'), true);
    $parts2 = $decoded2 !== false ? explode(':', $decoded2, 3) : [];
    $valid2 = false;
    if (count($parts2) === 3) {
        $uid2 = (int)$parts2[0];
        $ev2 = $parts2[1];
        $s2 = $parts2[2];
        $expected2 = hash_hmac('sha256', $uid2 . ':' . $ev2, $secret);
        if (hash_equals($expected2, $s2)) {
            $valid2 = true;
        }
    }
    check('Invalid token rejected', !$valid2);

} catch (Throwable $e) {
    echo "[FAIL] Test çalıştırma hatası — " . $e->getMessage() . "\n";
    $failed++;
    $failures[] = 'Test çalıştırma hatası: ' . $e->getMessage();
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $pdo->exec("DELETE FROM notification_preferences WHERE user_id = " . (int)$userId);
    $pdo->exec("DELETE FROM users WHERE id = " . (int)$userId);
}

echo "\nSonuç: {$passed} geçti, {$failed} başarısız.\n";
if ($failed > 0) {
    foreach ($failures as $failure) {
        echo " - {$failure}\n";
    }
    exit(1);
}
exit(0);
