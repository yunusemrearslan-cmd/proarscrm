<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - Bildirim teslimat kontrolleri regresyon testi
 *
 * 1. Öncelikli kuyruk: yüksek öncelikli satır düşük öncelikliden önce işlenir.
 * 2. Bildirim test modu: CRM_NOTIFICATION_TEST_MODE=1 iken e-posta SMTP'ye
 *    gitmez, mail_outbox'a status='test' yazılır ve akış başarılı sayılır.
 * 3. Tercih önbelleği: aynı istekte tekrar okunur, setNotificationPreference
 *    önbelleği temizler.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'notifications.php';
require_once INCLUDES_PATH . 'mailer.php';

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
$email = "qa_dc_{$suffix}@example.invalid";
$username = "qa_dc_{$suffix}";
$relId = 950000 + random_int(1, 9999);

$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 'manager', 1, NOW(), NOW())")
    ->execute([$username, $email, "QaDc{$suffix}", "QA DC {$suffix}"]);
$userId = (int)$pdo->lastInsertId();

$cleanup = static function () use ($pdo, $userId, $email): void {
    try {
        try { $pdo->exec("DELETE FROM notification_queue WHERE event LIKE 'qa_dc_%'"); } catch (Throwable $e) {}
        try { $pdo->exec("DELETE FROM notifications WHERE user_id = " . (int)$userId); } catch (Throwable $e) {}
        try { $pdo->exec("DELETE FROM notification_preferences WHERE user_id = " . (int)$userId); } catch (Throwable $e) {}
        $pdo->prepare("DELETE FROM mail_outbox WHERE to_emails = ? OR context = 'qa_dc_testmode'")->execute([$email]);
        try { $pdo->exec("DELETE FROM users WHERE id = " . (int)$userId); } catch (Throwable $e) {}
    } catch (Throwable $e) {
        // ignore cleanup errors
    }
};

$savedTestMode = getenv('CRM_NOTIFICATION_TEST_MODE');
$savedCrmTestMode = getenv('CRM_TEST_MODE');

try {
    // ---- 1. Priority mapping and ordering ----
    check('urgent event gets highest priority', notificationPriority('sla.breached') === 2);
    check('business event gets medium priority', notificationPriority('ticket.created') === 1);
    check('other event gets default priority', notificationPriority('custom.event') === 0);

    $emailOnly = [['email' => $email, 'name' => 'QA DC']];
    $highId = enqueueNotification("qa_dc_{$suffix}_high", ['id' => $relId], $emailOnly, null, $relId, null, notificationPriority('sla.breached'));
    $lowId = enqueueNotification("qa_dc_{$suffix}_low", ['id' => $relId], $emailOnly, null, $relId, null, notificationPriority('custom.event'));
    $highPri = (int)$pdo->query("SELECT priority FROM notification_queue WHERE id = " . (int)$highId)->fetchColumn();
    $lowPri = (int)$pdo->query("SELECT priority FROM notification_queue WHERE id = " . (int)$lowId)->fetchColumn();
    check('enqueue stores priority value', $highPri === 2 && $lowPri === 0, "high={$highPri} low={$lowPri}");

    $stats = processNotificationQueue(1);
    $highStatus = (string)$pdo->query("SELECT status FROM notification_queue WHERE id = " . (int)$highId)->fetchColumn();
    $lowStatus = (string)$pdo->query("SELECT status FROM notification_queue WHERE id = " . (int)$lowId)->fetchColumn();
    check('queue processes one row', (int)$stats['processed'] === 1, json_encode($stats));
    check('highest priority row is processed first', $highStatus !== 'queued' && $highStatus !== 'processing', "status={$highStatus}");
    check('lower priority row waits', $lowStatus === 'queued', "status={$lowStatus}");

    // ---- 2. Notification test mode ----
    putenv('CRM_NOTIFICATION_TEST_MODE=1');
    $ok = sendMailWithSettings($pdo, [
        'to' => $email,
        'subject' => 'QA DC test mode ' . $suffix,
        'body' => '<p>test mode</p>',
        'context' => 'qa_dc_testmode',
    ]);
    check('test mode send reports success', $ok === true);
    $testRow = $pdo->query("SELECT status, subject FROM mail_outbox WHERE context = 'qa_dc_testmode' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    check('test mode writes mail_outbox status test', is_array($testRow) && ($testRow['status'] ?? '') === 'test', json_encode($testRow));

    // End-to-end: notify -> test mode -> one outbox row, sent=1.
    putenv('CRM_TEST_MODE=1');
    $nRes = notify('ticket.created', ['id' => $relId], $emailOnly, false, false);
    $outRow = $pdo->query("SELECT status FROM mail_outbox WHERE to_emails = " . $pdo->quote($email) . " AND context = 'ticket' ORDER BY id DESC LIMIT 1")->fetchColumn();
    check('notify uses test mode and counts as sent', (int)($nRes['sent'] ?? 0) === 1, json_encode($nRes));
    check('notify test mode outbox row has status test', $outRow === 'test', 'status=' . var_export($outRow, true));

    // Queue retry path also succeeds in test mode.
    $qId = enqueueNotification("qa_dc_{$suffix}_flow", ['id' => $relId], $emailOnly, null, $relId);
    $qStats = processNotificationQueue(50);
    $qStatus = (string)$pdo->query("SELECT status FROM notification_queue WHERE id = " . (int)$qId)->fetchColumn();
    check('queue flow delivers in test mode', (int)$qStats['sent'] >= 1 && $qStatus === 'sent', json_encode(['stats' => $qStats, 'status' => $qStatus]));

    // ---- 3. Preference cache and invalidation ----
    setNotificationPreference($pdo, $userId, 'ticket.created', false);
    check('cached preference reads false', notificationPreferenceEnabled($pdo, $userId, 'ticket.created') === false);
    $pdo->prepare('UPDATE notification_preferences SET enabled = 1 WHERE user_id = ? AND event = ?')->execute([$userId, 'ticket.created']);
    check('second read in same request uses cache', notificationPreferenceEnabled($pdo, $userId, 'ticket.created') === false);
    setNotificationPreference($pdo, $userId, 'ticket.created', true);
    check('setNotificationPreference clears cache', notificationPreferenceEnabled($pdo, $userId, 'ticket.created') === true);
} catch (Throwable $e) {
    echo "[FAIL] Test çalıştırma hatası — " . $e->getMessage() . "\n";
    $failed++;
    $failures[] = 'Test çalıştırma hatası: ' . $e->getMessage();
} finally {
    if ($savedTestMode === false) {
        putenv('CRM_NOTIFICATION_TEST_MODE');
    } else {
        putenv('CRM_NOTIFICATION_TEST_MODE=' . $savedTestMode);
    }
    if ($savedCrmTestMode === false) {
        putenv('CRM_TEST_MODE');
    } else {
        putenv('CRM_TEST_MODE=' . $savedCrmTestMode);
    }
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
