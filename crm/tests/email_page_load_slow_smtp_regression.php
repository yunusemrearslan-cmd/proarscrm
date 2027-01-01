<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
** E-posta sayfa açılışı guard regresyon testi (yavaş SMTP mock).\n *
 * Yavaş bir SMTP sunucusu simüle eder ve emailProcessSendQueueOnPageLoad'un
 * 5 saniyelik bütçeyi aşmadığını doğrular.
 *
 * Çalıştırma: php crm/tests/email_page_load_slow_smtp_regression.php
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'email_module.php';
require_once INCLUDES_PATH . 'email_phase2.php';

$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$results = ['pass' => 0, 'fail' => 0, 'failures' => []];

function t(string $name, bool $cond, string $detail = ''): void
{
    global $results;
    if ($cond) {
        $results['pass']++;
        echo "[PASS] {$name}\n";
    } else {
        $results['fail']++;
        $results['failures'][] = $name . ($detail !== '' ? ' — ' . $detail : '');
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

$suffix = bin2hex(random_bytes(4));
$slowReadyFile = sys_get_temp_dir() . '/qa_slowsmtp_' . $suffix . '.ready';
@unlink($slowReadyFile);
$createdAccountIds = [];
$msgIds = [];
$userId = 0;
$createdUsername = null;
$serverProc = null;

// Yavaş SMTP sunucusunu başlat
$serverScript = __DIR__ . '/slow_smtp_server.php';
$serverCmd = 'php ' . escapeshellarg($serverScript) . ' ' . escapeshellarg($slowReadyFile) . ' 10';
$serverProc = proc_open($serverCmd, [
    0 => ['pipe', 'r'],
    1 => ['pipe', 'w'],
    2 => ['pipe', 'w'],
], $pipes);
if (!is_resource($serverProc)) {
    echo "FAIL: slow SMTP server could not be started\n";
    exit(1);
}
// Wait for ready file with chosen port.
$port = 0;
for ($i = 0; $i < 50; $i++) {
    if (is_file($slowReadyFile)) {
        $val = trim((string)@file_get_contents($slowReadyFile));
        if ($val !== '' && ctype_digit($val)) { $port = (int)$val; break; }
    }
    usleep(100000);
}
if ($port <= 0) {
    echo "FAIL: slow SMTP server did not report port\n";
    exit(1);
}

// Geçici QA kullanıcısı
$createdUsername = 'qa_slowsmtp_' . $suffix;
$email = $createdUsername . '@example.invalid';
$stmt = $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active) VALUES (?, ?, ?, 'QA Slow SMTP', 'admin', 1)");
$stmt->execute([$createdUsername, $email, password_hash('Qa!' . $suffix, PASSWORD_DEFAULT)]);
$userId = (int)$pdo->lastInsertId();

// Mail hesabı oluştur (yavaş SMTP sunucusuna işaret eder)
$accStmt = $pdo->prepare("INSERT INTO mail_accounts (user_id, username, password, smtp_host, smtp_port, smtp_encryption, smtp_username, smtp_password, is_active, auth_type) VALUES (?, ?, '', ?, ?, 'none', '', '', 1, 'password')");
$accStmt->execute([$userId, 'qa_slow_' . $suffix, '127.0.0.1', $port]);
$accId = (int)$pdo->lastInsertId();
$createdAccountIds[] = $accId;

// Kuyruğa alınmış mail oluştur
$pdo->prepare("INSERT INTO mail_messages (user_id, account_id, folder, direction, send_status, from_email, to_emails, subject, body_html, body_text, is_read, created_at, updated_at) VALUES (?, ?, 'sent', 'out', 'queued', ?, ?, 'QA Slow SMTP Test', '<p>test</p>', 'test', 1, NOW(), NOW())")
    ->execute([$userId, $accId, 'qa_slow_' . $suffix . '@example.invalid', 'qa-recipient@example.invalid']);
$msgId = (int)$pdo->lastInsertId();
$msgIds[] = $msgId;

// Kuyruğa al ve send_after'ı geçmişe çek
emailQueueSend($pdo, $msgId, $accId, $userId, null, 'new');
$pdo->prepare("UPDATE mail_send_queue SET send_after = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE message_id = ?")->execute([$msgId]);

// Sayfa açılışı guard testi: 5 saniyeden kısa sürede dönmeli
$start = microtime(true);
$result = emailProcessSendQueueOnPageLoad($pdo, 1, 5);
$elapsed = microtime(true) - $start;

t('Sayfa açılışı 5 saniyeden kısa sürede döner (yavaş SMTP)', $elapsed < 5.0, 'geçen=' . round($elapsed, 2) . 's');
t('Sayfa açılışı kilit alır (null dönmez)', is_array($result), json_encode($result));

// Mail gönderilemedi (SMTP timeout) veya kuyrukta kalmalı
$status = (string)$pdo->query("SELECT send_status FROM mail_messages WHERE id = {$msgId}")->fetchColumn();
t('Mail gönderilemedi veya kuyrukta (SMTP timeout)', in_array($status, ['queued', 'failed'], true), $status);

// Cleanup: test verilerini sil
foreach ($msgIds as $m) {
    try { $pdo->prepare("DELETE FROM mail_send_queue WHERE message_id = ?")->execute([$m]); } catch (Throwable $e) {}
    try { $pdo->prepare("DELETE FROM mail_messages WHERE id = ?")->execute([$m]); } catch (Throwable $e) {}
}
try { $pdo->prepare("DELETE FROM mail_outbox WHERE user_id = ?")->execute([$userId]); } catch (Throwable $e) {}
foreach ($createdAccountIds as $a) {
    try { $pdo->prepare("DELETE FROM mail_outbox WHERE user_id = ?")->execute([$userId]); } catch (Throwable $e) {}
    try { $pdo->prepare("DELETE FROM mail_send_queue WHERE account_id = ?")->execute([$a]); } catch (Throwable $e) {}
    try { $pdo->prepare("DELETE FROM mail_messages WHERE account_id = ?")->execute([$a]); } catch (Throwable $e) {}
    try { $pdo->prepare("DELETE FROM mail_accounts WHERE id = ?")->execute([$a]); } catch (Throwable $e) {}
}
if ($userId > 0) {
    try { $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$userId]); } catch (Throwable $e) {}
}

// Sunucuyu kapat
if (is_resource($serverProc)) {
    proc_terminate($serverProc);
    proc_close($serverProc);
}
@unlink($slowReadyFile);

echo "\nSonuç: {$results['pass']} geçti, {$results['fail']} başarısız.\n";
if ($results['fail'] > 0) {
    foreach ($results['failures'] as $f) echo " - {$f}\n";
    exit(1);
}
exit(0);
