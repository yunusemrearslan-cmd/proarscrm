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
try {
    $stmt = $pdo->query("SELECT n.user_id, u.email, u.username, n.title, n.body, n.created_at
                          FROM notifications n
                          JOIN users u ON u.id = n.user_id
                          WHERE n.is_read = 0 AND n.digest_sent = 0
                            AND n.event IN ('ticket.updated','customer.created','order.updated','contract.created','contract.updated')
                          ORDER BY n.user_id, n.created_at");
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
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
        sendMailWithSettings($pdo, [
            'to' => $email,
            'subject' => 'Günlük bildirim özeti',
            'body' => $body,
            'context' => 'notification_digest',
            'related_type' => '',
            'related_id' => 0,
        ]);
        // İşaretle
        $pdo->prepare("UPDATE notifications SET digest_sent = 1 WHERE user_id = ? AND is_read = 0 AND digest_sent = 0")->execute([$userId]);
        $count++;
    } catch (Throwable $e) {
        error_log('Notification digest mail failed: ' . $e->getMessage());
    }
}

error_log("Notification digest: {$count} kullanıcıya özet gönderildi.");
exit(0);
