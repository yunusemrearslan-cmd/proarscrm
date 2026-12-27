<?php
/**
 * Proars CRM - Bildirim temizliği regresyon testi
 *
 * notify() tekrar engelleme (dedup), sessiz saat erteleme ve kuyruk
 * işleme yollarını doğrular.
 *
 * Çalıştırma: php crm/tests/notification_cleanup_regression.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

// Quiet-hours davranışını deterministik yapmak için yardımcıları
// notifications.php yüklenmeden önce tanımla.
if (!defined('CRM_QA_MODE')) {
    define('CRM_QA_MODE', true);
}
$GLOBALS['qa_force_quiet'] = false;
if (!function_exists('isQuietHours')) {
    function isQuietHours(): bool
    {
        return (bool)($GLOBALS['qa_force_quiet'] ?? false);
    }
}
if (!function_exists('isUrgentEvent')) {
    function isUrgentEvent(string $event): bool
    {
        return false;
    }
}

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

$recipients = [['email' => 'qa-notify@example.invalid', 'name' => 'QA Notify']];
$event = 'ticket.created';

try {
    $pdo->beginTransaction();

    // ---- 1. Dedup: aynı olay + kayıt 5 dk içinde ikinci kez gönderilmez ----
    $GLOBALS['qa_force_quiet'] = false;
    $dedupId = 900001;

    $beforeOutbox = (int)$pdo->query(
        "SELECT COUNT(*) FROM mail_outbox WHERE context='ticket' AND related_type='ticket' AND related_id={$dedupId}"
    )->fetchColumn();
    $beforeQueue = (int)$pdo->query('SELECT COUNT(*) FROM notification_queue')->fetchColumn();
    $beforeNotif = (int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn();

    notify($event, ['id' => $dedupId], $recipients);

    $after1Outbox = (int)$pdo->query(
        "SELECT COUNT(*) FROM mail_outbox WHERE context='ticket' AND related_type='ticket' AND related_id={$dedupId}"
    )->fetchColumn();
    check('Dedup: first notify writes one mail_outbox row',
          $after1Outbox === $beforeOutbox + 1,
          "before={$beforeOutbox} after={$after1Outbox}");

    notify($event, ['id' => $dedupId], $recipients);

    $after2Outbox = (int)$pdo->query(
        "SELECT COUNT(*) FROM mail_outbox WHERE context='ticket' AND related_type='ticket' AND related_id={$dedupId}"
    )->fetchColumn();
    check('Dedup: second notify does not add a mail_outbox row',
          $after2Outbox === $after1Outbox,
          "after1={$after1Outbox} after2={$after2Outbox}");

    $after2Queue = (int)$pdo->query('SELECT COUNT(*) FROM notification_queue')->fetchColumn();
    check('Dedup: second notify does not enqueue',
          $after2Queue === $beforeQueue,
          "before={$beforeQueue} after2={$after2Queue}");

    $staffCount = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE is_active=1 AND role IN ('admin','manager')")->fetchColumn();
    $after1Notif = (int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn();
    check('Dedup: first notify creates in-app notifications for staff',
          $after1Notif === $beforeNotif + $staffCount,
          "before={$beforeNotif} after={$after1Notif} staff={$staffCount}");

    check('Dedup: second notify does not create in-app notification',
          (int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn() === $after1Notif,
          "after1={$after1Notif}");

    // ---- 2. Quiet hours: acil olmayan bildirim ertelenir, e-posta gönderilmez ----
    $GLOBALS['qa_force_quiet'] = true;
    $quietId = 900002;

    $qBeforeQueue = (int)$pdo->query('SELECT COUNT(*) FROM notification_queue')->fetchColumn();
    $qBeforeOutbox = (int)$pdo->query(
        "SELECT COUNT(*) FROM mail_outbox WHERE context='ticket' AND related_type='ticket' AND related_id={$quietId}"
    )->fetchColumn();

    notify($event, ['id' => $quietId], $recipients);

    $qAfterQueue = (int)$pdo->query('SELECT COUNT(*) FROM notification_queue')->fetchColumn();
    check('Quiet hours: notify enqueues one queue row',
          $qAfterQueue === $qBeforeQueue + 1,
          "before={$qBeforeQueue} after={$qAfterQueue}");

    // next_attempt_at should be 08:00 (today or tomorrow)
    $lastQueue = $pdo->query("SELECT next_attempt_at, status FROM notification_queue ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
    check('Quiet hours: queue row status is queued',
          ($lastQueue['status'] ?? '') === 'queued',
          "status=" . ($lastQueue['status'] ?? 'none'));
    $nextAttempt = (string)($lastQueue['next_attempt_at'] ?? '');
    check('Quiet hours: next_attempt_at is at 08:00',
          strlen($nextAttempt) >= 16 && substr($nextAttempt, 11, 5) === '08:00',
          "next_attempt_at={$nextAttempt}");

    $qAfterOutbox = (int)$pdo->query(
        "SELECT COUNT(*) FROM mail_outbox WHERE context='ticket' AND related_type='ticket' AND related_id={$quietId}"
    )->fetchColumn();
    check('Quiet hours: no email sent (mail_outbox unchanged)',
          $qAfterOutbox === $qBeforeOutbox,
          "before={$qBeforeOutbox} after={$qAfterOutbox}");

    // ---- 3. Queue processing: işlenen satır sent olur ve e-posta yazılır ----
    $GLOBALS['qa_force_quiet'] = false;
    $queueId = 900003;
    $enqId = enqueueNotification($event, ['id' => $queueId], $recipients);
    check('Queue processing: enqueue returns a positive id',
          $enqId > 0,
          "id={$enqId}");

    $pBeforeOutbox = (int)$pdo->query(
        "SELECT COUNT(*) FROM mail_outbox WHERE context='ticket' AND related_type='ticket' AND related_id={$queueId}"
    )->fetchColumn();

    // Exercise the delivery-success path by forcing sendMailWithSettings to succeed.
    $GLOBALS['__qa_force_mail_success'] = true;

    $stats = processNotificationQueue(50);

    check('Queue processing: at least one row processed',
          (int)($stats['processed'] ?? 0) >= 1,
          "processed=" . ($stats['processed'] ?? 0));
    unset($GLOBALS['__qa_force_mail_success']);

    check('Queue processing: at least one row sent',
          (int)($stats['sent'] ?? 0) >= 1,
          "sent=" . ($stats['sent'] ?? 0));

    $rowStatus = (string)$pdo->query("SELECT status FROM notification_queue WHERE id=" . (int)$enqId)->fetchColumn();
    check('Queue processing: processed row status is sent',
          $rowStatus === 'sent',
          "status={$rowStatus}");

    $pAfterOutbox = (int)$pdo->query(
        "SELECT COUNT(*) FROM mail_outbox WHERE context='ticket' AND related_type='ticket' AND related_id={$queueId}"
    )->fetchColumn();
    check('Queue processing: email written to mail_outbox',
          $pAfterOutbox > $pBeforeOutbox,
          "before={$pBeforeOutbox} after={$pAfterOutbox}");


} catch (Throwable $e) {
    echo "[FAIL] Test çalıştırma hatası — " . $e->getMessage() . "\n";
    $failed++;
    $failures[] = 'Test çalıştırma hatası: ' . $e->getMessage();
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

echo "\nSonuç: {$passed} geçti, {$failed} başarısız.\n";
if ($failed > 0) {
    foreach ($failures as $failure) {
        echo " - {$failure}\n";
    }
    exit(1);
}
exit(0);
