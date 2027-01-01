<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Bagli maili silme uctan uca testi: mail -> bagli kayda kopyalanir -> cop kutusuna tasinir.
 * Calisan bir yerel sunucu ve gercek veritabani ister. Test kayitlarini temizler.
 *
 * Kullanim: php crm/tests/email_delete_linked_regression.php [baseUrl]
 *   php crm/tests/email_delete_linked_regression.php http://127.0.0.1:8010/crm/
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'email_module.php';
require_once __DIR__ . '/qa_http_helper.php';

$baseUrl = rtrim($argv[1] ?? (getenv('CRM_TEST_BASE_URL') ?: 'http://127.0.0.1:8010/crm/'), '/') . '/';
$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
// Clear any leftover qa_admin from previous runs.
try { qa_cleanup_qa_rows($pdo); } catch (Throwable $e) { }
// Guarantee cleanup runs even on fatal errors.
register_shutdown_function(static function () use ($pdo, &$userId, &$copyId, &$messageId, &$createdCustomerId, &$attachmentFile): void {
    try {
        if (isset($copyId) && $copyId > 0) {
            $rows = $pdo->query('SELECT file_path FROM mail_copy_attachments WHERE copy_id = ' . (int)$copyId)->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) emailDeleteAttachmentFile($r['file_path'] ?? null);
            $pdo->exec('DELETE FROM mail_copy_attachments WHERE copy_id = ' . (int)$copyId);
            $pdo->exec('DELETE FROM mail_copies WHERE id = ' . (int)$copyId);
        }
        if (isset($messageId) && $messageId > 0) {
            emailDeleteAttachments($pdo, $messageId);
            $pdo->exec('DELETE FROM mail_links WHERE message_id = ' . (int)$messageId);
            $pdo->exec('DELETE FROM mail_messages WHERE id = ' . (int)$messageId);
        }
        if (isset($createdCustomerId) && $createdCustomerId > 0) {
            $pdo->exec('DELETE FROM customers WHERE id = ' . (int)$createdCustomerId);
        }
        if ($pdo->inTransaction()) { $pdo->commit(); }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        if (isset($userId) && $userId > 0) {
            $pdo->exec('DELETE FROM users WHERE id = ' . (int)$userId);
        }
        $pdo->exec("DELETE FROM users WHERE username = 'qa_admin' OR email = 'qa_admin@example.invalid'");
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        qa_cleanup_qa_rows($pdo);
    } catch (Throwable $e) {
    }
});
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];

$userId = qa_seed_admin($pdo);
$customerId = 0;
$createdCustomerId = 0;

// Oturum dosyasi olustur (sunucu ile ayni session.save_path).
$sid = 'qa' . bin2hex(random_bytes(5));
session_id($sid);
session_start();
$_SESSION['user_id'] = $userId;
$_SESSION['user_role'] = 'admin';
$_SESSION['username'] = 'qa-phase1';
$_SESSION['full_name'] = 'QA Phase 1';
$_SESSION['csrf_token'] = 'qa-phase1-token';
session_write_close();

$messageId = 0;
$copyId = 0;
$attachmentFile = '';

try {
    $suffix = bin2hex(random_bytes(4));
    $pdo->prepare("INSERT INTO customers (customer_type, company_name, email, is_active, created_at, updated_at) VALUES ('corporate', ?, ?, 1, NOW(), NOW())")
        ->execute(['QA Bagli Silme ' . $suffix, 'qa-bagli-' . $suffix . '@example.invalid']);
    $customerId = (int)$pdo->lastInsertId();
    $createdCustomerId = $customerId;
    $subject = 'QA bagli silme ' . bin2hex(random_bytes(3));
    $stmt = $pdo->prepare("INSERT INTO mail_messages (account_id, user_id, folder, direction, from_email, from_name, to_emails, subject, body_text, body_html, snippet, is_read, send_status, received_at, created_at, updated_at)
        VALUES (NULL, ?, 'inbox', 'in', 'qa@example.invalid', 'QA', 'review@example.invalid', ?, 'Bagli silme testi', '<p>Bagli silme testi</p>', 'Bagli silme testi', 1, 'none', NOW(), NOW(), NOW())");
    $stmt->execute([$userId, $subject]);
    $messageId = (int)$pdo->lastInsertId();

    $attId = emailAddAttachment($pdo, $messageId, 'silme-testi.txt', 'text/plain', 'eki de kopyalanmali');
    $attRow = $pdo->query('SELECT file_path FROM mail_attachments WHERE id = ' . (int)$attId)->fetch(PDO::FETCH_ASSOC);
    $attachmentFile = (string)($attRow['file_path'] ?? '');

    $pdo->prepare('INSERT INTO mail_links (message_id, entity_type, entity_id, created_by, created_at) VALUES (?, ?, ?, ?, NOW())')
        ->execute([$messageId, 'customer', $customerId, $userId]);

    $http = new QaHttpClient($baseUrl, false, 'PHPSESSID=' . $sid);
    $status = 0;
    $raw = '';
    $error = '';
    $json = null;
    try {
        $res = $http->request('POST', 'modules/email/action.php', [
            'ajax' => '1',
            'action' => 'delete',
            'message_id' => $messageId,
            'csrf_token' => 'qa-phase1-token',
        ]);
        $status = $res['status'];
        $raw = $res['body'];
        $json = json_decode($raw, true);
    } catch (RuntimeException $e) {
        $error = $e->getMessage();
    }

    qa_http_check('Silme istegi 200 dondu', $status === 200, 'status=' . $status . ' ' . $error);
    qa_http_check('Silme yaniti ok=true', is_array($json) && !empty($json['ok']), mb_substr((string)$raw, 0, 200));
    qa_http_check('Yanit kopyalama sayisi bildirildi', is_array($json) && (int)($json['copy_count'] ?? 0) === 1, (string)($json['copy_count'] ?? 'yok'));
    qa_http_check('Yanit mesajinda kopyalandi bilgisi var', is_array($json) && str_contains((string)($json['message'] ?? ''), 'kopyaland'));

    $folder = (string)$pdo->query('SELECT folder FROM mail_messages WHERE id = ' . (int)$messageId)->fetchColumn();
    qa_http_check('Mail cop kutusuna tasindi', $folder === 'trash', 'folder=' . $folder);

    $copy = $pdo->query('SELECT id, subject, entity_type, entity_id FROM mail_copies WHERE source_message_id = ' . (int)$messageId)->fetch(PDO::FETCH_ASSOC);
    qa_http_check('Bagli kayda kopya olustu', !empty($copy));
    $copyId = (int)($copy['id'] ?? 0);
    qa_http_check('Kopya dogru kayda bagli', $copyId > 0 && $copy['entity_type'] === 'customer' && (int)$copy['entity_id'] === $customerId);

    $copyAtts = $pdo->query('SELECT filename, size_bytes, content, file_path FROM mail_copy_attachments WHERE copy_id = ' . (int)$copyId)->fetchAll(PDO::FETCH_ASSOC);
    qa_http_check('Kopyada ek var', count($copyAtts) === 1);
    qa_http_check('Kopya eki okunabilir', $copyAtts && emailAttachmentReadContent($copyAtts[0]) === 'eki de kopyalanmali');

    // Mail kutusundaki asil ekin dosyasi hala duruyor mu? (kopya bagimsiz olmali)
    qa_http_check('Kopya eki ayri dosyada tutulur', $copyAtts && ($copyAtts[0]['file_path'] ?? '') !== $attachmentFile);
} catch (Throwable $e) {
    $results['fail']++;
    $results['failures'][] = 'Beklenmeyen hata: ' . $e->getMessage();
    echo '[FAIL] Beklenmeyen hata: ' . $e->getMessage() . "\n";
} finally {
    try {
        if ($copyId > 0) {
            $rows = $pdo->query('SELECT file_path FROM mail_copy_attachments WHERE copy_id = ' . (int)$copyId)->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) emailDeleteAttachmentFile($r['file_path'] ?? null);
            $pdo->exec('DELETE FROM mail_copy_attachments WHERE copy_id = ' . (int)$copyId);
            $pdo->exec('DELETE FROM mail_copies WHERE id = ' . (int)$copyId);
        }
        if ($messageId > 0) {
            emailDeleteAttachments($pdo, $messageId);
            $pdo->exec('DELETE FROM mail_links WHERE message_id = ' . (int)$messageId);
            $pdo->exec('DELETE FROM mail_messages WHERE id = ' . (int)$messageId);
        }
        if ($createdCustomerId > 0) {
            $pdo->exec('DELETE FROM mail_copy_attachments WHERE copy_id IN (SELECT id FROM mail_copies WHERE entity_type = \'customer\' AND entity_id = ' . (int)$createdCustomerId . ')');
            $pdo->exec('DELETE FROM mail_copies WHERE entity_type = \'customer\' AND entity_id = ' . (int)$createdCustomerId);
            $pdo->exec('DELETE FROM mail_links WHERE entity_type = \'customer\' AND entity_id = ' . (int)$createdCustomerId);
            $pdo->exec('DELETE FROM customers WHERE id = ' . (int)$createdCustomerId);
        }
    } catch (Throwable $e) {
        echo "[WARN] Temizlik: " . $e->getMessage() . "\n";
    }
    try {
        if ($pdo->inTransaction()) {
            $pdo->commit();
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        if ($userId > 0) {
            $pdo->exec('DELETE FROM users WHERE id = ' . (int)$userId);
        }
        $pdo->exec("DELETE FROM users WHERE username = 'qa_admin' OR email = 'qa_admin@example.invalid'");
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        qa_cleanup_qa_rows($pdo);
    } catch (Throwable $e) {
        echo "[WARN] QA temizlik: " . $e->getMessage() . "\n";
    }
    $sessionFile = rtrim((string)session_save_path(), ';') ?: sys_get_temp_dir();
    @unlink(rtrim($sessionFile, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sid);
}

echo "\nSonuc: {$results['pass']} basarili, {$results['fail']} hatali\n";
if ($results['failures']) echo "Hatalar:\n - " . implode("\n - ", $results['failures']) . "\n";
exit($results['fail'] > 0 ? 1 : 0);
