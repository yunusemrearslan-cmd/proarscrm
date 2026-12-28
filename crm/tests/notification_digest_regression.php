<?php
/**
 * Proars CRM - Bildirim özeti (digest) cron regresyon testi
 *
 * notification_digest.php cron'unun düşük öncelikli (digest) olayları
 * kullanıcı başına tek e-postada topladığını ve bildirimleri digest_sent=1
 * olarak işaretlediğini doğrular.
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

// ---- Clean up leftover data from prior runs for a deterministic baseline ----
$pdo->exec("DELETE FROM mail_outbox WHERE context = 'notification_digest'");
$pdo->exec("DELETE FROM notifications WHERE is_read = 0 AND digest_sent = 0 AND event IN ('customer.created', 'order.updated', 'ticket.updated', 'contract.created', 'contract.updated')");

// ---- Create a test user with daily digest frequency ----
$suffix = bin2hex(random_bytes(4));
$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, digest_frequency, created_at, updated_at) VALUES (?, ?, ?, ?, 'user', 1, 'daily', NOW(), NOW())")
    ->execute(["qa_digest_{$suffix}", "qa_digest_{$suffix}@example.invalid", "QaDigest{$suffix}", "QA Digest {$suffix}"]);
$userId = (int)$pdo->lastInsertId();

try {
    // Seed digest-event notifications for this user only (customer.created, order.updated)
    // Non-digest event (invoice.paid) should NOT be batched
    $pdo->prepare("INSERT INTO notifications (user_id, event, title, is_read, digest_sent, created_at) VALUES (?, 'customer.created', 'Customer created', 0, 0, NOW())")
        ->execute([$userId]);
    $notif1 = (int)$pdo->lastInsertId();

    $pdo->prepare("INSERT INTO notifications (user_id, event, title, is_read, digest_sent, created_at) VALUES (?, 'order.updated', 'Order updated', 0, 0, NOW())")
        ->execute([$userId]);
    $notif2 = (int)$pdo->lastInsertId();

    $pdo->prepare("INSERT INTO notifications (user_id, event, title, is_read, digest_sent, created_at) VALUES (?, 'invoice.paid', 'Invoice paid', 0, 0, NOW())")
        ->execute([$userId]);
    $notif3 = (int)$pdo->lastInsertId();

    $cronPath = __DIR__ . '/../cron/notification_digest.php';

    $beforeMail = (int)$pdo->query("SELECT COUNT(*) FROM mail_outbox WHERE context = 'notification_digest'")->fetchColumn();

    $env = getenv();
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = proc_open([PHP_BINARY, $cronPath], $descriptors, $pipes, null, $env);
    if (is_resource($proc)) {
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $rc = proc_close($proc);
    } else {
        $rc = 127;
    }
    check('digest cron exits 0', $rc === 0, "rc={$rc}");

    // Verify exactly one digest email was sent per user (via mail_outbox, even if skipped)
    $afterMail = (int)$pdo->query("SELECT COUNT(*) FROM mail_outbox WHERE context = 'notification_digest'")->fetchColumn();
    check('digest: exactly one email sent per user', $afterMail === $beforeMail + 1, "before={$beforeMail} after={$afterMail}");

    // Verify digest notifications marked sent
    $notif1Sent = (string)$pdo->query("SELECT digest_sent FROM notifications WHERE id = {$notif1}")->fetchColumn();
    $notif2Sent = (string)$pdo->query("SELECT digest_sent FROM notifications WHERE id = {$notif2}")->fetchColumn();
    check('digest: customer.created marked digest_sent=1', $notif1Sent === '1', "sent={$notif1Sent}");
    check('digest: order.updated marked digest_sent=1', $notif2Sent === '1', "sent={$notif2Sent}");

    // Verify non-digest notification NOT marked
    $notif3Sent = (string)$pdo->query("SELECT digest_sent FROM notifications WHERE id = {$notif3}")->fetchColumn();
    check('digest: invoice.paid (non-digest) not marked digest_sent', $notif3Sent === '0', "digest_sent={$notif3Sent}");
} catch (Throwable $e) {
    echo "[FAIL] Test çalıştırma hatası — " . $e->getMessage() . "\n";
    $failed++;
    $failures[] = 'Test çalıştırma hatası: ' . $e->getMessage();
} finally {
    try {
        $pdo->exec("DELETE FROM mail_outbox WHERE context = 'notification_digest'");
        $pdo->exec("DELETE FROM notifications WHERE user_id = " . (int)$userId);
        $pdo->exec("DELETE FROM users WHERE id = " . (int)$userId);
    } catch (Throwable $e) {
        // ignore
    }
}

echo "\nSonuc: {$passed} gecti, {$failed} basarisiz.\n";
exit($failed > 0 ? 1 : 0);
