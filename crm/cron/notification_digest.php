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
    $stmt = $pdo->query("SELECT n.id AS notif_id, n.event, n.user_id, u.email, u.username, u.digest_frequency, n.title, n.created_at
                          FROM notifications n
                          JOIN users u ON u.id = n.user_id
                          WHERE n.is_read = 0 AND n.digest_sent = 0
                          ORDER BY n.user_id, n.created_at");
    $allRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $rows = array_values(array_filter($allRows, static function (array $r): bool {
        return isDigestEvent((string)($r['event'] ?? ''));
    }));
} catch (Throwable $e) {
    error_log('Notification digest: ' . $e->getMessage());
    exit(1);
}

$byUser = [];
foreach ($rows as $r) {
    $byUser[(int)$r['user_id']][] = $r;
}

// Haftalık özetler yalnız pazartesi günleri gönderilir.
$isWeeklyDay = ((int)date('N') === 1);

$count = 0;
foreach ($byUser as $userId => $items) {
    $email = trim((string)($items[0]['email'] ?? ''));
    if ($email === '') {
        continue;
    }
    $frequency = (string)($items[0]['digest_frequency'] ?? 'daily');
    if ($frequency === 'none') {
        continue;
    }
    if ($frequency === 'weekly' && !$isWeeklyDay) {
        continue;
    }
    $itemsHtml = [];
    foreach ($items as $it) {
        $itemsHtml[] = '<li>' . htmlspecialchars((string)($it['title'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8') . '</li>';
    }
    $body = "<p>Sayın " . htmlspecialchars((string)($items[0]['username'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8') . ",</p>"
        . "<p>Bugünkü bildirim özetiniz:</p><ul>"
        . implode('', $itemsHtml)
        . "</ul>";

    try {
        $ok = sendMailWithSettings($pdo, [
            'to' => $email,
            'subject' => 'Günlük bildirim özeti',
            'body' => $body,
            'context' => 'notification_digest',
            'related_type' => '',
            'related_id' => 0,
        ]);
        // İşaretle: only the digested notification rows for this user.
        // Mark as digested regardless of send result so the same
        // notifications are not re-processed on the next run.
        $ids = array_map(static function (array $it): int { return (int)$it['notif_id']; }, $items);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $upd = $pdo->prepare("UPDATE notifications SET digest_sent = 1 WHERE id IN ($placeholders) AND digest_sent = 0");
        $upd->execute($ids);
        if ($ok) {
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
