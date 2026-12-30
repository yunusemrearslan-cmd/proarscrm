<?php
/**
 * Proars CRM - Bildirim özet (digest) modu regresyon testi
 *
 * users.digest_mode = hourly|daily olan kullanıcılar için olayların
 * notification_digest_queue'ya yazıldığını, processNotificationDigests()
 * fonksiyonunun aynı kayda ait olayları tek e-postada grupladığını,
 * saatlik/günlük gönderim aralığının uygulandığını ve acil olayların
 * özeti atlayıp anında gönderildiğini doğrular.
 *
 * Çalıştırma: php crm/tests/notification_digest_regression.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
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

$suffix = bin2hex(random_bytes(4));
$username = "qa_dg_{$suffix}";
$email = "{$username}@example.invalid";
$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 'manager', 1, NOW(), NOW())")
    ->execute([$username, $email, "QaDg{$suffix}", "QA Digest {$suffix}"]);
$userId = (int)$pdo->lastInsertId();
setUserQuietHours($pdo, $userId, 0, 0);

$relId = 960000 + random_int(1, 9999);
$invId = 965000 + random_int(1, 9999);
$recipients = [['email' => $email, 'name' => 'QA Digest', 'user_id' => $userId]];

$cleanup = static function () use ($pdo, $userId, $email): void {
    try {
        $pdo->exec("DELETE FROM notification_digest_queue WHERE user_id = " . (int)$userId);
        $pdo->exec("DELETE FROM notification_queue WHERE event LIKE 'qa_dg_%'");
        $pdo->exec("DELETE FROM notifications WHERE user_id = " . (int)$userId);
        $pdo->exec("DELETE FROM notification_preferences WHERE user_id = " . (int)$userId);
        $pdo->prepare('DELETE FROM mail_outbox WHERE user_id = ? OR to_emails = ?')->execute([(int)$userId, $email]);
        $pdo->exec("DELETE FROM users WHERE id = " . (int)$userId);
    } catch (Throwable $e) {
        // ignore cleanup errors
    }
};

try {
    // ---- 1. digest_mode helpers ----
    setUserDigestMode($pdo, $userId, 'hourly');
    check('setUserDigestMode hourly is read back', userDigestMode($pdo, $userId) === 'hourly');
    setUserDigestMode($pdo, $userId, 'daily');
    check('setUserDigestMode daily is read back', userDigestMode($pdo, $userId) === 'daily');
    setUserDigestMode($pdo, $userId, 'bogus');
    check('invalid digest mode normalizes to none', userDigestMode($pdo, $userId) === 'none', 'mode=' . userDigestMode($pdo, $userId));
    setUserDigestMode($pdo, $userId, 'hourly');

    // ---- 2. notify() queues digest items and does not send immediately ----
    $r1 = notify('ticket.created', ['id' => $relId, 'recipient_ids' => [$userId]], $recipients, true, true);
    check('digest user: first event is counted as digested', (int)($r1['digested'] ?? 0) === 1, json_encode($r1));
    check('digest user: no immediate email sent', (int)($r1['sent'] ?? 0) === 0, json_encode($r1));
    $direct = (int)$pdo->query("SELECT COUNT(*) FROM mail_outbox WHERE to_emails = " . $pdo->quote($email) . " AND context = 'ticket'")->fetchColumn();
    check('digest user: no ticket mail_outbox row yet', $direct === 0, "count={$direct}");

    $r2 = notify('ticket.updated', ['id' => $relId, 'recipient_ids' => [$userId]], $recipients, true, true);
    check('digest user: second event on same record is queued', (int)($r2['digested'] ?? 0) === 1, json_encode($r2));
    $r3 = notify('invoice.paid', ['id' => $invId, 'invoice_no' => 'QA-INV-' . $suffix, 'recipient_ids' => [$userId]], $recipients, true, true);
    check('digest user: event on another record is queued', (int)($r3['digested'] ?? 0) === 1, json_encode($r3));

    $pending = (int)$pdo->query("SELECT COUNT(*) FROM notification_digest_queue WHERE user_id = {$userId} AND sent_at IS NULL")->fetchColumn();
    check('digest queue holds three pending items', $pending === 3, "pending={$pending}");

    // ---- 3. processNotificationDigests sends one grouped e-mail ----
    $captured = [];
    $fakeSender = static function (PDO $db, array $opts) use (&$captured): bool {
        $captured[] = $opts;
        return true;
    };
    $stats = processNotificationDigests(200, $fakeSender);
    check('digest send: one user processed', (int)$stats['users'] === 1, json_encode($stats));
    check('digest send: one e-mail sent', (int)$stats['sent'] === 1, json_encode($stats));
    check('digest send: three items included', (int)$stats['items'] === 3, json_encode($stats));
    check('digest send: one email composed', count($captured) === 1, 'count=' . count($captured));
    $mail = $captured[0] ?? [];
    $body = (string)($mail['body'] ?? '');
    check('digest email: addressed to user', ($mail['to'] ?? '') === $email, (string)($mail['to'] ?? ''));
    check('digest email: subject is digest summary', str_contains((string)($mail['subject'] ?? ''), 'Bildirim Özeti'), (string)($mail['subject'] ?? ''));
    check('digest email: context is digest', ($mail['context'] ?? '') === 'digest', (string)($mail['context'] ?? ''));
    check('digest email: ticket record heading present', str_contains($body, 'Talep #' . $relId), 'heading missing');
    check('digest email: invoice record heading present', str_contains($body, 'Fatura #' . $invId), 'heading missing');
    check('digest email: ticket.created event included', str_contains($body, 'Yeni bilet oluşturuldu: #' . $relId), 'ticket.created missing');
    check('digest email: ticket.updated event included', str_contains($body, 'ticket.updated'), 'ticket.updated missing');
    check('digest email: invoice.paid event included', str_contains($body, 'QA-INV-' . $suffix), 'invoice.paid missing');
    $afterPending = (int)$pdo->query("SELECT COUNT(*) FROM notification_digest_queue WHERE user_id = {$userId} AND sent_at IS NULL")->fetchColumn();
    check('digest items marked sent', $afterPending === 0, "pending={$afterPending}");

    // ---- 4. hourly cadence blocks a second e-mail within the hour ----
    notify('ticket.created', ['id' => $relId, 'recipient_ids' => [$userId]], $recipients, true, true);
    $captured2 = [];
    $stats2 = processNotificationDigests(200, static function (PDO $db, array $opts) use (&$captured2): bool {
        $captured2[] = $opts;
        return true;
    });
    check('hourly digest: second send inside the hour is blocked', (int)$stats2['sent'] === 0 && count($captured2) === 0, json_encode($stats2));
    $stillPending = (int)$pdo->query("SELECT COUNT(*) FROM notification_digest_queue WHERE user_id = {$userId} AND sent_at IS NULL")->fetchColumn();
    check('hourly digest: blocked item stays pending', $stillPending === 1, "pending={$stillPending}");

    $pdo->prepare("UPDATE notification_digest_queue SET sent_at = DATE_SUB(NOW(), INTERVAL 2 HOUR) WHERE user_id = ? AND sent_at IS NOT NULL")->execute([$userId]);
    $stats3 = processNotificationDigests(200, static function (PDO $db, array $opts): bool {
        return true;
    });
    check('hourly digest: send allowed after one hour', (int)$stats3['sent'] === 1, json_encode($stats3));

    // ---- 5. daily cadence requires a full day ----
    setUserDigestMode($pdo, $userId, 'daily');
    notify('invoice.overdue', ['id' => $invId, 'invoice_no' => 'QA-INV-' . $suffix, 'recipient_ids' => [$userId]], $recipients, true, true);
    $stats4 = processNotificationDigests(200, static function (PDO $db, array $opts): bool {
        return true;
    });
    check('daily digest: send inside 24 hours is blocked', (int)$stats4['sent'] === 0, json_encode($stats4));

    $pdo->prepare("UPDATE notification_digest_queue SET sent_at = DATE_SUB(NOW(), INTERVAL 25 HOUR) WHERE user_id = ? AND sent_at IS NOT NULL")->execute([$userId]);
    $dailyCaptured = [];
    $stats5 = processNotificationDigests(200, static function (PDO $db, array $opts) use (&$dailyCaptured): bool {
        $dailyCaptured[] = $opts;
        return true;
    });
    check('daily digest: send allowed after 24 hours', (int)$stats5['sent'] === 1 && count($dailyCaptured) === 1, json_encode($stats5));
    check('daily digest: email includes overdue invoice', str_contains((string)($dailyCaptured[0]['body'] ?? ''), 'QA-INV-' . $suffix));

    // ---- 6. urgent events bypass digest ----
    $beforeSla = (int)$pdo->query("SELECT COUNT(*) FROM notification_digest_queue WHERE user_id = {$userId} AND event = 'sla.breached'")->fetchColumn();
    $rSla = notify('sla.breached', ['id' => $relId, 'recipient_ids' => [$userId]], $recipients, false, false);
    $afterSla = (int)$pdo->query("SELECT COUNT(*) FROM notification_digest_queue WHERE user_id = {$userId} AND event = 'sla.breached'")->fetchColumn();
    check('urgent event is not queued for digest', (int)($rSla['digested'] ?? 0) === 0 && $afterSla === $beforeSla, json_encode($rSla));

    // ---- 7. cron script runs and reports stats ----
    $pdo->prepare("UPDATE notification_digest_queue SET sent_at = DATE_SUB(NOW(), INTERVAL 3 HOUR) WHERE user_id = ? AND sent_at IS NOT NULL")->execute([$userId]);
    notify('ticket.created', ['id' => $relId, 'recipient_ids' => [$userId]], $recipients, false, false);
    $cronPath = __DIR__ . '/../cron/notification_digest.php';
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $pipes = [];
    $proc = proc_open([PHP_BINARY, $cronPath], $descriptors, $pipes, null, getenv());
    if (is_resource($proc)) {
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $rc = proc_close($proc);
    } else {
        $rc = 127;
        $out = '';
        $err = 'proc_open failed';
    }
    check('digest cron exits 0', $rc === 0, "rc={$rc} err={$err}");
    check('digest cron reports one user', (bool)preg_match('/users=1\b/', (string)$out), "out={$out}");
} catch (Throwable $e) {
    echo "[FAIL] Test çalıştırma hatası — " . $e->getMessage() . "\n";
    $failed++;
    $failures[] = 'Test çalıştırma hatası: ' . $e->getMessage();
} finally {
    $cleanup();
}

echo "\nSonuc: {$passed} gecti, {$failed} basarisiz.\n";
if ($failed > 0) {
    foreach ($failures as $f) {
        echo "  Hata: {$f}\n";
    }
    exit(1);
}
exit(0);
