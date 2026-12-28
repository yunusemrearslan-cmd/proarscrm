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

    $after1Queue = (int)$pdo->query('SELECT COUNT(*) FROM notification_queue')->fetchColumn();

    notify($event, ['id' => $dedupId], $recipients);

    $after2Outbox = (int)$pdo->query(
        "SELECT COUNT(*) FROM mail_outbox WHERE context='ticket' AND related_type='ticket' AND related_id={$dedupId}"
    )->fetchColumn();
    check('Dedup: second notify does not add a mail_outbox row',
          $after2Outbox === $after1Outbox,
          "after1={$after1Outbox} after2={$after2Outbox}");

    $after2Queue = (int)$pdo->query('SELECT COUNT(*) FROM notification_queue')->fetchColumn();
    check('Dedup: second notify does not enqueue an additional row',
          $after2Queue === $after1Queue,
          "after1={$after1Queue} after2={$after2Queue}");

    $after1Notif = (int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn();
    check('Dedup: first notify creates no in-app notifications (no resolvable recipient)',
          $after1Notif === $beforeNotif,
          "before={$beforeNotif} after={$after1Notif}");

    check('Dedup: second notify does not create in-app notification',
          (int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn() === $after1Notif,
          "after1={$after1Notif}");

    // ---- 1b. Dedup: digest olayı (e-posta atlar) için kuyruk işaretiyle tekrar engellenir ----
    $digestId = 900005;
    $pdo->exec("DELETE FROM notification_queue WHERE related_id = {$digestId}");
    $digestBeforeQueue = (int)$pdo->query('SELECT COUNT(*) FROM notification_queue')->fetchColumn();
    $r1 = notify('customer.created', ['id' => $digestId, 'name' => 'Digest Test'], $recipients, true, true);
    $digestAfterQueue = (int)$pdo->query('SELECT COUNT(*) FROM notification_queue')->fetchColumn();
    check('Digest dedup: first notify records a queue marker',
          $digestAfterQueue === $digestBeforeQueue + 1,
          "before={$digestBeforeQueue} after={$digestAfterQueue}");
    check('Digest dedup: first notify is not deduped',
          is_array($r1) && empty($r1['deduped']),
          'result=' . json_encode($r1));

    $r2 = notify('customer.created', ['id' => $digestId, 'name' => 'Digest Test'], $recipients, true, true);
    check('Digest dedup: second notify is deduped',
          is_array($r2) && !empty($r2['deduped']),
          'result=' . json_encode($r2));

    $pdo->exec("DELETE FROM notification_queue WHERE related_id = {$digestId}");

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

    // Exercise the delivery-success path via a local fake SMTP server.
    // Save and set SMTP settings to point at the fake server.
    $savedSettings = [];
    foreach (['smtp_host', 'smtp_port', 'smtp_encryption', 'mail_from_email'] as $k) {
        $v = $pdo->query("SELECT setting_value FROM settings WHERE setting_key = " . $pdo->quote($k) . " LIMIT 1")->fetchColumn();
        $savedSettings[$k] = $v === false ? null : (string)$v;
    }
    $upsert = $pdo->prepare("INSERT INTO settings (setting_key, setting_value, setting_group) VALUES (?, ?, 'mail') ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
    $upsert->execute(['smtp_host', '127.0.0.1']);
    $upsert->execute(['smtp_port', '1025']);
    $upsert->execute(['smtp_encryption', '']);
    $upsert->execute(['mail_from_email', 'qa@example.test']);

    // Start fake SMTP server (try python3 then python).
    $pyBin = null;
    foreach (['python3', 'python'] as $cand) {
        if (function_exists('exec')) {
            @exec(escapeshellarg($cand) . ' --version 2>&1', $o, $rc);
            if ($rc === 0) { $pyBin = $cand; break; }
        }
    }
    if ($pyBin === null) {
        $pyBin = 'python';
    }
    $smtpProc = proc_open($pyBin . ' ' . escapeshellarg(__DIR__ . '/fake_smtp_server.py') . ' 1025',
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    // Wait for server to be ready.
    usleep(500000);
    // Guard against a hung server: terminate after 30 seconds.
    $smtpDeadline = microtime(true) + 30;

    $stats = processNotificationQueue(50);

    // Stop fake SMTP server (respect timeout).
    if (is_resource($smtpProc)) {
        if (microtime(true) > $smtpDeadline) {
            proc_terminate($smtpProc, 9);
        } else {
            proc_terminate($smtpProc);
        }
        proc_close($smtpProc);
    }

    // Restore SMTP settings.
    foreach ($savedSettings as $k => $v) {
        if ($v === null) {
            $pdo->prepare('DELETE FROM settings WHERE setting_key = ?')->execute([$k]);
        } else {
            $upsert->execute([$k, $v]);
        }
    }

    check('Queue processing: at least one row processed',
          (int)($stats['processed'] ?? 0) >= 1,
          "processed=" . ($stats['processed'] ?? 0));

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
