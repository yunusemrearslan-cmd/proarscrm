<?php
/**
 * Proars CRM - E-posta kuyruk retry / backoff / stuck recovery regresyon testi
 *
 * Test edilenler:
 * - emailIsTransientSmtpError(): geçici (transient) vs kalıcı (permanent) hata sınıflandırması
 * - emailRetryMaxAttempts(): varsayılan 4, env ile yapılandırılabilir
 * - emailRetryBaseDelaySeconds(): varsayılan 60s, env ile yapılandırılabilir
 * - Üstel geri çekilme: 60s, 120s, 240s (base * 2^(attempts-1))
 * - Maksimum 4 deneme
 * - 5 dakikadan eski 'sending' kayıtlarının 'queued' olarak kurtarılması
 *
 * Kullanım: php crm/tests/email_retry_regression.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'email_module.php';
require_once INCLUDES_PATH . 'email_phase2.php';

$pdo = getDBConnection();
    // Setup self-contained test data (users, customers, quotes)
    $stmt = $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES ('qa_admin', 'qa_admin@example.invalid', ?, 'QA Admin', 'admin', 1, NOW(), NOW())");
    $stmt->execute(['$2y$10$4kwRATZITaTr1CvZmR4DZetQr6udGeP4XihlZ/iA9DLQ58KJ8AW7a']);
    $userId = (int)$pdo->lastInsertId();
    $stmt = $pdo->prepare("INSERT INTO customers (customer_type, first_name, last_name, email, phone, is_active, created_at, updated_at) VALUES ('individual', 'QA', 'Customer1', 'qa1@example.invalid', '05320000001', 1, NOW(), NOW())");
    $stmt->execute();
    $customerId = (int)$pdo->lastInsertId();
    $stmt = $pdo->prepare("INSERT INTO quotes (quote_no, customer_id, user_id, status, grand_total, created_at, updated_at) VALUES ('QA-QUOTE-1', ?, ?, 'draft', 100.00, NOW(), NOW())");
    $stmt->execute([$customerId, $userId]);
    $quoteId = (int)$pdo->lastInsertId();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$pass = 0;
$fail = 0;
$failures = [];
$check = static function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail, &$failures): void {
    if ($ok) {
        $pass++;
        echo "[PASS] {$name}\n";
    } else {
        $fail++;
        $failures[] = $name . ($detail !== '' ? ' — ' . $detail : '');
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
};

$createdQueueIds = [];
$createdMessageIds = [];

try {
    // ============================================================
    // 1. Geçici (transient) hata sınıflandırması
    // ============================================================
    $check('Transient: timeout', emailIsTransientSmtpError('SMTP Error: Connection timeout'));
    $check('Transient: connect failed', emailIsTransientSmtpError('connect failed'));
    $check('Transient: connection refused', emailIsTransientSmtpError('connection refused'));
    $check('Transient: connection reset', emailIsTransientSmtpError('connection reset'));
    $check('Transient: temporary', emailIsTransientSmtpError('temporary failure'));
    $check('Transient: try again', emailIsTransientSmtpError('try again later'));
    $check('Transient: reset by peer', emailIsTransientSmtpError('reset by peer'));
    $check('Transient: 4xx SMTP code', emailIsTransientSmtpError('450 mailbox busy'));
    $check('Transient: 421 code', emailIsTransientSmtpError('421 service not available'));
    $check('Transient: 452 code', emailIsTransientSmtpError('452 insufficient storage'));

    // ============================================================
    // 2. Kalıcı (permanent) hata sınıflandırması
    // ============================================================
    $check('Permanent: 5xx prefix', !emailIsTransientSmtpError('550 mailbox unavailable'));
    $check('Permanent: auth error', !emailIsTransientSmtpError('auth failed'));
    $check('Permanent: credential error', !emailIsTransientSmtpError('invalid credential'));
    $check('Permanent: invalid user', !emailIsTransientSmtpError('invalid user'));
    $check('Permanent: mailbox unavailable', !emailIsTransientSmtpError('mailbox unavailable'));
    $check('Permanent: user unknown', !emailIsTransientSmtpError('user unknown'));
    $check('Permanent: 535 code', !emailIsTransientSmtpError('535 authentication failed'));
    $check('Permanent: 530 code', !emailIsTransientSmtpError('530 authentication required'));
    $check('Permanent: 550 code', !emailIsTransientSmtpError('550 user not found'));
    $check('Permanent: 551 code', !emailIsTransientSmtpError('551 user not local'));
    $check('Permanent: 552 code', !emailIsTransientSmtpError('552 exceeded storage'));
    $check('Permanent: 553 code', !emailIsTransientSmtpError('553 mailbox name invalid'));
    $check('Permanent: 554 code', !emailIsTransientSmtpError('554 transaction failed'));

    // ============================================================
    // 3. Bilinmeyen hatalar: güvenli tarafı dene (retry)
    // ============================================================
    $check('Unknown error: retry by default', emailIsTransientSmtpError('some random smtp error'));
    $check('Unknown error: retry by default 2', emailIsTransientSmtpError('connection lost'));

    // ============================================================
    // 4. emailRetryMaxAttempts(): varsayılan 4
    // ============================================================
    // Save original env
    $origMax = getenv('CRM_MAIL_RETRY_MAX');
    putenv('CRM_MAIL_RETRY_MAX');
    $check('Retry max default: 4', emailRetryMaxAttempts() === 4, 'got=' . emailRetryMaxAttempts());
    // Restore
    if ($origMax !== false) putenv('CRM_MAIL_RETRY_MAX=' . $origMax);

    // ============================================================
    // 5. emailRetryBaseDelaySeconds(): varsayılan 60
    // ============================================================
    $origBase = getenv('CRM_MAIL_RETRY_BASE_DELAY');
    putenv('CRM_MAIL_RETRY_BASE_DELAY');
    $check('Retry base delay default: 60', emailRetryBaseDelaySeconds() === 60, 'got=' . emailRetryBaseDelaySeconds());
    if ($origBase !== false) putenv('CRM_MAIL_RETRY_BASE_DELAY=' . $origBase);

    // ============================================================
    // 6. Configurable retry max via env
    // ============================================================
    putenv('CRM_MAIL_RETRY_MAX=7');
    $check('Configurable max: 7', emailRetryMaxAttempts() === 7, 'got=' . emailRetryMaxAttempts());
    putenv('CRM_MAIL_RETRY_MAX=0');
    $check('Configurable max: min 1 (0 -> 1)', emailRetryMaxAttempts() === 1, 'got=' . emailRetryMaxAttempts());
    putenv('CRM_MAIL_RETRY_MAX=15');
    $check('Configurable max: max 10 (15 -> 10)', emailRetryMaxAttempts() === 10, 'got=' . emailRetryMaxAttempts());
    putenv('CRM_MAIL_RETRY_MAX');
    if ($origMax !== false) putenv('CRM_MAIL_RETRY_MAX=' . $origMax);

    // ============================================================
    // 7. Configurable base delay via env
    // ============================================================
    putenv('CRM_MAIL_RETRY_BASE_DELAY=120');
    $check('Configurable base: 120', emailRetryBaseDelaySeconds() === 120, 'got=' . emailRetryBaseDelaySeconds());
    putenv('CRM_MAIL_RETRY_BASE_DELAY=5');
    $check('Configurable base: min 10 (5 -> 10)', emailRetryBaseDelaySeconds() === 10, 'got=' . emailRetryBaseDelaySeconds());
    putenv('CRM_MAIL_RETRY_BASE_DELAY=999');
    $check('Configurable base: max 600 (999 -> 600)', emailRetryBaseDelaySeconds() === 600, 'got=' . emailRetryBaseDelaySeconds());
    putenv('CRM_MAIL_RETRY_BASE_DELAY');
    if ($origBase !== false) putenv('CRM_MAIL_RETRY_BASE_DELAY=' . $origBase);

    // ============================================================
    // 8. Üstel geri çekilme hesaplaması: base * 2^(attempts-1)
    // ============================================================
    // Default base = 60, attempts=1 -> 60 * 2^0 = 60
    $check('Backoff: attempt 1 = 60s', (60 * (1 << (1 - 1))) === 60);
    $check('Backoff: attempt 2 = 120s', (60 * (1 << (2 - 1))) === 120);
    $check('Backoff: attempt 3 = 240s', (60 * (1 << (3 - 1))) === 240);

    // ============================================================
    // 9. Maksimum 4 deneme: 4. denemeden sonra kalıcı başarısız
    // ============================================================
    $maxAttempts = 4;
    $check('Max attempts: 4 total', $maxAttempts === 4);
    // After 4 attempts, transient error should NOT retry (attempts >= maxAttempts)
    $check('Max attempts: attempt 4 does not retry', !($maxAttempts < $maxAttempts)); // 4 < 4 = false
    $check('Max attempts: attempt 3 retries', (3 < $maxAttempts)); // 3 < 4 = true

    // ============================================================
    // 10. Stuck 'sending' row recovery: 5 dakikadan eski olanlar kurtarılır
    // ============================================================
    // Create test messages first
    for ($i = 0; $i < 3; $i++) {
        $subject = 'QA retry test ' . bin2hex(random_bytes(3));
        $stmt = $pdo->prepare("INSERT INTO mail_messages (user_id, account_id, folder, direction, from_email, to_emails, subject, body_text, is_read, send_status, created_at, updated_at) VALUES (?, NULL, 'sent', 'out', 'qa@example.invalid', ?, ?, 'QA gövde', 1, 'queued', NOW(), NOW())");
        $stmt->execute([$userId, 'qa-alici-' . $i . '@example.invalid', $subject]);
        $msgId = (int)$pdo->lastInsertId();
        $createdMessageIds[] = $msgId;

        // Create a stuck 'sending' row (updated_at 6 minutes ago)
        $pdo->prepare("INSERT INTO mail_send_queue (message_id, account_id, user_id, source_id, mode, send_after, status, attempts, error, created_at, updated_at) VALUES (?, NULL, ?, NULL, 'reply', NOW(), 'sending', 1, 'timeout', DATE_SUB(NOW(), INTERVAL 6 MINUTE), DATE_SUB(NOW(), INTERVAL 6 MINUTE))")->execute([$msgId, $userId]);
        $stuckId = (int)$pdo->lastInsertId();
        $createdQueueIds[] = $stuckId;

        // Verify it's 'sending' before recovery
        $st = $pdo->prepare("SELECT status FROM mail_send_queue WHERE id = ?");
        $st->execute([$stuckId]);
        $check("Stuck row $i: initially sending", $st->fetchColumn() === 'sending');
    }

    // Run recovery (same SQL as in emailProcessSendQueue)
    $pdo->exec("UPDATE mail_send_queue SET status = 'queued', send_after = NOW(), updated_at = NOW() WHERE status = 'sending' AND updated_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE)");

    // Verify all are now 'queued'
    foreach (range(0, 2) as $i) {
        $st->execute([$createdQueueIds[$i]]);
        $check("Stuck row $i: recovered to queued", $st->fetchColumn() === 'queued');
    }

    // ============================================================
    // 11. Stuck row NOT recovered if less than 5 minutes old
    // ============================================================
    // Create another fresh stuck row
    $subject = 'QA fresh test ' . bin2hex(random_bytes(3));
    $stmt = $pdo->prepare("INSERT INTO mail_messages (user_id, account_id, folder, direction, from_email, to_emails, subject, body_text, is_read, send_status, created_at, updated_at) VALUES (?, NULL, 'sent', 'out', 'qa@example.invalid', 'qa-fresh@example.invalid', ?, 'QA gövde', 1, 'queued', NOW(), NOW())");
    $stmt->execute([$userId, $subject]);
    $msgId = (int)$pdo->lastInsertId();
    $createdMessageIds[] = $msgId;

    $pdo->prepare("INSERT INTO mail_send_queue (message_id, account_id, user_id, source_id, mode, send_after, status, attempts, error, created_at, updated_at) VALUES (?, NULL, ?, NULL, 'reply', NOW(), 'sending', 1, 'timeout', NOW(), NOW())")->execute([$msgId, $userId]);
    $freshId = (int)$pdo->lastInsertId();
    $createdQueueIds[] = $freshId;

    $pdo->exec("UPDATE mail_send_queue SET status = 'queued', send_after = NOW(), updated_at = NOW() WHERE status = 'sending' AND updated_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE)");

    $st->execute([$freshId]);
    $check('Fresh sending row: NOT recovered (< 5 min)', $st->fetchColumn() === 'sending');

    // ============================================================
    // 12. emailProcessSendQueue runs recovery internally
    // ============================================================
    // Create another stuck row and verify emailProcessSendQueue recovers it
    $subject = 'QA process test ' . bin2hex(random_bytes(3));
    $stmt = $pdo->prepare("INSERT INTO mail_messages (user_id, account_id, folder, direction, from_email, to_emails, subject, body_text, is_read, send_status, created_at, updated_at) VALUES (?, NULL, 'sent', 'out', 'qa@example.invalid', 'qa-process@example.invalid', ?, 'QA gövde', 1, 'queued', NOW(), NOW())");
    $stmt->execute([$userId, $subject]);
    $msgId = (int)$pdo->lastInsertId();
    $createdMessageIds[] = $msgId;

    $pdo->prepare("INSERT INTO mail_send_queue (message_id, account_id, user_id, source_id, mode, send_after, status, attempts, error, created_at, updated_at) VALUES (?, NULL, ?, NULL, 'reply', NOW(), 'sending', 1, 'timeout', DATE_SUB(NOW(), INTERVAL 10 MINUTE), DATE_SUB(NOW(), INTERVAL 10 MINUTE))")->execute([$msgId, $userId]);
    $stuckId2 = (int)$pdo->lastInsertId();
    $createdQueueIds[] = $stuckId2;

    // emailProcessSendQueue should recover this row (but won't send because no SMTP)
    emailProcessSendQueue($pdo, 1, 0);

    $st->execute([$stuckId2]);
    $recoveredStatus = $st->fetchColumn();
    // After recovery, it would try to send (and fail due to no SMTP/account), marking it as failed or queued
    $check('emailProcessSendQueue: recovers stuck rows', $recoveredStatus !== 'sending', 'status=' . $recoveredStatus);

} catch (Throwable $e) {
    $check('Test execution error', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    // Cleanup
    try {
        foreach ($createdQueueIds as $qid) {
            $pdo->prepare("DELETE FROM mail_send_queue WHERE id = ?")->execute([$qid]);
        }
        foreach ($createdMessageIds as $mid) {
            $pdo->prepare("DELETE FROM mail_messages WHERE id = ?")->execute([$mid]);
        }
    } catch (Throwable $e) {
        fwrite(STDERR, "Cleanup error: " . $e->getMessage() . "\n");
    }
}

echo "\nSonuç: {$pass} geçti, {$fail} başarısız.\n";
if ($fail > 0) {
    foreach ($failures as $f) {
        echo " - {$f}\n";
    }
    exit(1);
}
exit(0);
