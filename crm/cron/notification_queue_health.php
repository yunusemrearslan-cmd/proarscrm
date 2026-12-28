<?php
/**
 * Proars CRM · Cron: bildirim kuyruğu sağlık kontrolü (stuck queue)
 *
 * notification_queue'daki bekleyen (pending/processing) satırların sayısını
 * ve en eski kaydın yaşını kontrol eder; eşik aşıldığında yöneticilere e-posta gönderir.
 * Çalıştırma: php crm/cron/notification_queue_health.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    die("Bu script sadece komut satırı (CLI) ile çalıştırılabilir.\n");
}

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/functions.php';

try {
    $pdo = new PDO(
        'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4',
        DB_USER,
        DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
} catch (PDOException $e) {
    error_log('Queue health cron: DB bağlantı hatası: ' . $e->getMessage());
    exit(1);
}

if (!function_exists('sendMailWithSettings')) {
    require_once INCLUDES_PATH . 'mailer.php';
}

// Eşikler (env ile yapılandırılabilir)
$maxDepth = (int)(getenv('CRM_QUEUE_MAX_DEPTH') ?: 100);
$maxAgeMinutes = (int)(getenv('CRM_QUEUE_MAX_AGE_MINUTES') ?: 15);

$depth = 0;
$oldestAgeMinutes = 0;
$oldestCreatedAt = null;
try {
    $depth = (int)$pdo->query("SELECT COUNT(*) FROM notification_queue WHERE status IN ('pending','processing')")->fetchColumn();
    $row = $pdo->query("SELECT created_at FROM notification_queue WHERE status IN ('pending','processing') ORDER BY created_at ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if ($row && !empty($row['created_at'])) {
        $oldestCreatedAt = $row['created_at'];
        $oldest = new DateTime($oldestCreatedAt);
        $now = new DateTime();
        $diff = $now->getTimestamp() - $oldest->getTimestamp();
        $oldestAgeMinutes = (int)floor($diff / 60);
    }
} catch (Throwable $e) {
    error_log('Queue health cron: ' . $e->getMessage());
    exit(1);
}

$stuck = ($depth > $maxDepth) || ($oldestAgeMinutes > $maxAgeMinutes && $depth > 0);

if (!$stuck) {
    error_log("Queue health cron: kuyruk sağlıklı (depth={$depth}, oldest_age={$oldestAgeMinutes}dk).");
    exit(0);
}

// Yöneticilere bildir.
$admins = [];
try {
    $rows = $pdo->query("SELECT email, username FROM users WHERE is_active = 1 AND role IN ('admin','manager') AND email IS NOT NULL AND email <> ''")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $u) {
        $admins[] = ['email' => $u['email'], 'name' => $u['username']];
    }
} catch (Throwable $e) {
}

if (empty($admins)) {
    error_log("Queue health cron: kuyruk sıkıştı (depth={$depth}, oldest_age={$oldestAgeMinutes}dk) ama yönetici e-postası yok.");
    exit(0);
}

$reasons = [];
if ($depth > $maxDepth) {
    $reasons[] = "bekleyen satır sayısı {$depth} (eşik: {$maxDepth})";
}
if ($oldestAgeMinutes > $maxAgeMinutes && $depth > 0) {
    $reasons[] = "en eski kayıt {$oldestAgeMinutes} dakikadır bekliyor (eşik: {$maxAgeMinutes}dk, created_at={$oldestCreatedAt})";
}

$body = '<p>Bildirim kuyruğu sıkışmış olabilir:</p><ul>';
foreach ($reasons as $r) {
    $body .= '<li>' . htmlspecialchars($r) . '</li>';
}
$body .= '</ul><p>Toplam bekleyen: ' . $depth . '</p><p>Lütfen notification_queue tablosunu inceleyin.</p>';

$sent = 0;
foreach ($admins as $a) {
    try {
        $ok = sendMailWithSettings($pdo, [
            'to' => $a['email'],
            'subject' => 'CRM: bildirim kuyruğu sıkıştı',
            'body' => $body,
            'context' => 'notification_queue_health',
            'related_type' => '',
            'related_id' => 0,
        ]);
        if ($ok) {
            $sent++;
        }
    } catch (Throwable $e) {
        error_log('Queue health cron mail failed: ' . $e->getMessage());
    }
}

error_log("Queue health cron: sıkıştı (depth={$depth}, oldest_age={$oldestAgeMinutes}dk), {$sent} yöneticiye bildirildi.");
exit(0);
