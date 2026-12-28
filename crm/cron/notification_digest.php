<?php
/**
 * Proars CRM · Cron: günlük bildirim özeti (digest)
 *
 * Düşük öncelikli bildirimleri (isDigestEvent) kullanıcı başına tek e-postada toplar.
 * Çalıştırma: php crm/cron/notification_digest.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    die("Bu script sadece komut satırı (CLI) ile çalıştırılabilir.\n");
}

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/functions.php';
require_once INCLUDES_PATH . 'notifications.php';

try {
    $pdo = new PDO(
        'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4',
        DB_USER,
        DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
} catch (PDOException $e) {
    error_log('Notification digest: DB bağlantı hatası: ' . $e->getMessage());
    exit(1);
}

if (!function_exists('sendMailWithSettings')) {
    require_once INCLUDES_PATH . 'mailer.php';
}

// Kullanıcı başına okunmamış, digest'e dahil edilmemiş bildirimleri topla.
// Olay listesi isDigestEvent()/digestEvents() kaynağından türetilir (hardcode yok).
try {
    $digestEventList = function_exists('digestEvents') ? digestEvents() : [];
    if (empty($digestEventList)) {
        $rows = [];
    } else {
        $placeholders = implode(',', array_fill(0, count($digestEventList), '?'));
        $stmt = $pdo->prepare("SELECT n.id AS notif_id, n.event, n.user_id, u.email, u.username, n.title, n.body, n.created_at
                              FROM notifications n
                              JOIN users u ON u.id = n.user_id
                              WHERE n.is_read = 0 AND n.digest_sent = 0
                                AND n.event IN ($placeholders)
                              ORDER BY n.user_id, n.created_at");
        $stmt->execute($digestEventList);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {
    error_log('Notification digest: ' . $e->getMessage());
    exit(1);
}

$byUser = [];
foreach ($rows as $r) {
    $byUser[(int)$r['user_id']][] = $r;
}

$count = 0;
foreach ($byUser as $userId => $items) {
    $email = trim((string)($items[0]['email'] ?? ''));
    if ($email === '') {
        continue;
    }
    $lines = [];
    foreach ($items as $it) {
        $lines[] = '- ' . ($it['title'] ?? '') . ' (' . ($it['created_at'] ?? '') . ')';
    }
    $body = "<p>Sayın " . htmlspecialchars((string)($items[0]['username'] ?? '')) . ",</p>"
        . "<p>Bugünkü bildirim özetiniz:</p><ul><li>"
        . implode("</li><li>", array_map('htmlspecialchars', $lines))
        . "</li></ul>";

    try {
        $ok = sendMailWithSettings($pdo, [
            'to' => $email,
            'subject' => 'Günlük bildirim özeti',
            'body' => $body,
            'context' => 'notification_digest',
            'related_type' => '',
            'related_id' => 0,
        ]);
        if ($ok) {
            // İşaretle: only the digested notification rows for this user.
            $ids = array_map(static function (array $it): int { return (int)$it['notif_id']; }, $items);
            if (!empty($ids)) {
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $upd = $pdo->prepare("UPDATE notifications SET digest_sent = 1 WHERE id IN ($placeholders) AND digest_sent = 0");
                $upd->execute($ids);
            }
            $count++;
        } else {
            error_log('Notification digest mail failed: sendMailWithSettings returned false');
        }
    } catch (Throwable $e) {
        error_log('Notification digest mail failed: ' . $e->getMessage());
    }
}

error_log("Notification digest: {$count} kullanıcıya özet gönderildi.");
exit(0);
