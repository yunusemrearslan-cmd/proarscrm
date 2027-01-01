<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * E-posta sayfa açılışı guard regresyon testi.
 *
 * Doğrudan SMTP sunucusu kullanmadan, 5 saniyelik bütçenin sayfa açılışı
 * guard'ını aşmadığını doğrular. emailProcessSendQueueOnPageLoad($pdo, 1, 5)
 * 5 saniyeden kısa sürede döndüğünü kontrol eder.
 *
 * Çalıştırma: php crm/tests/email_page_load_guard_regression.php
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
$createdAccountIds = [];
$msgIds = [];
$userId = 0;
$createdUsername = null;

// Geçici QA kullanıcısı
$createdUsername = 'qa_pageguard_' . $suffix;
$email = $createdUsername . '@example.invalid';
$stmt = $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active) VALUES (?, ?, ?, 'QA Page Guard', 'admin', 1)");
$stmt->execute([$createdUsername, $email, password_hash('Qa!' . $suffix, PASSWORD_DEFAULT)]);
$userId = (int)$pdo->lastInsertId();

// Mail hesabı oluştur
$accStmt = $pdo->prepare("INSERT INTO mail_accounts (user_id, username, password, smtp_host, smtp_port, smtp_encryption, smtp_username, smtp_password, is_active, auth_type) VALUES (?, ?, '', ?, ?, 'none', '', '', 1, 'password')");
$accStmt->execute([$userId, 'qa_pg_' . $suffix, '127.0.0.1', 587]);
$accId = (int)$pdo->lastInsertId();
$createdAccountIds[] = $accId;

// Kuyruğa alınmış mail oluştur
$pdo->prepare("INSERT INTO mail_messages (user_id, account_id, folder, direction, send_status, from_email, to_emails, subject, body_html, body_text, is_read, created_at, updated_at) VALUES (?, ?, 'sent', 'out', 'queued', ?, ?, 'QA Page Guard Test', '<p>test</p>', 'test', 1, NOW(), NOW())")
    ->execute([$userId, $accId, 'qa_pg_' . $suffix . '@example.invalid', 'qa-recipient@example.invalid']);
$msgId = (int)$pdo->lastInsertId();
$msgIds[] = $msgId;

// Kuyruğa al ve send_after'ı geçmişe çek
emailQueueSend($pdo, $msgId, $accId, $userId, null, 'new');
$pdo->prepare("UPDATE mail_send_queue SET send_after = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE message_id = ?")->execute([$msgId]);

// Sayfa açılışı guard testi: 5 saniyeden kısa sürede dönmeli
$start = microtime(true);
$result = emailProcessSendQueueOnPageLoad($pdo, 1, 5);
$elapsed = microtime(true) - $start;

t('Sayfa açılışı 5 saniyeden kısa sürede döner', $elapsed < 5.0, 'geçen=' . round($elapsed, 2) . 's');
t('Sayfa açılışı kilit alır (null dönmez)', is_array($result), json_encode($result));

// Mail gönderilemedi (SMTP yok) veya kuyrukta kalmalı
$status = (string)$pdo->query("SELECT send_status FROM mail_messages WHERE id = {$msgId}")->fetchColumn();
t('Mail gönderilemedi veya kuyrukta (SMTP yok/timeout)', in_array($status, ['queued', 'failed'], true), $status);

// Temizlik
$msgIn = implode(',', $msgIds ?: [0]);
$accIn = implode(',', $createdAccountIds ?: [0]);
try { $pdo->exec("DELETE FROM mail_send_queue WHERE message_id IN ($msgIn) OR account_id IN ($accIn)"); } catch (Throwable $ignored) {}
try { $pdo->exec("DELETE FROM mail_messages WHERE id IN ($msgIn) OR account_id IN ($accIn)"); } catch (Throwable $ignored) {}
try { $pdo->exec("DELETE FROM mail_outbox WHERE user_id = " . (int)$userId); } catch (Throwable $ignored) {}
try { $pdo->exec("DELETE FROM mail_accounts WHERE id IN ($accIn)"); } catch (Throwable $ignored) {}
try { $pdo->exec('DELETE FROM users WHERE id = ' . (int)$userId); } catch (Throwable $ignored) {}

echo "\nSonuç: {$results['pass']} geçti, {$results['fail']} başarısız.\n";
if ($results['fail'] > 0) {
    foreach ($results['failures'] as $f) echo " - {$f}\n";
    exit(1);
}
exit(0);
