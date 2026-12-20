<?php
/**
 * Bagli maili silme uctan uca testi: mail -> bagli kayda kopyalanir -> cop kutusuna tasinir.
 * Calisan bir yerel sunucu ve gercek veritabani ister. Test kayitlarini temizler.
 *
 * Kullanim: php crm/tests/email_delete_linked_regression.php [baseUrl]
 *   php crm/tests/email_delete_linked_regression.php http://127.0.0.1:8010/crm/
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'email_module.php';

$baseUrl = rtrim($argv[1] ?? 'http://127.0.0.1:8010/crm/', '/') . '/';
$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pass = 0;
$fail = 0;
$failures = [];
$check = static function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail, &$failures): void {
    if ($ok) { $pass++; echo "[PASS] {$name}\n"; }
    else { $fail++; $failures[] = $name . ($detail !== '' ? ' — ' . $detail : ''); echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
};

$userId = 1;
$customerId = (int)$pdo->query("SELECT id FROM customers ORDER BY id ASC LIMIT 1")->fetchColumn();
if ($customerId <= 0) {
    echo "[SKIP] Test icin musteri kaydi yok.\n";
    exit(2);
}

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

    $payload = http_build_query([
        'ajax' => '1',
        'action' => 'delete',
        'message_id' => $messageId,
        'csrf_token' => 'qa-phase1-token',
    ]);
    $ch = curl_init($baseUrl . 'modules/email/action.php');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIE => 'PHPSESSID=' . $sid,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
    ]);
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    $json = json_decode((string)$raw, true);

    $check('Silme istegi 200 dondu', $status === 200, 'status=' . $status . ' ' . $error);
    $check('Silme yaniti ok=true', is_array($json) && !empty($json['ok']), mb_substr((string)$raw, 0, 200));
    $check('Yanit kopyalama sayisi bildirildi', is_array($json) && (int)($json['copy_count'] ?? 0) === 1, (string)($json['copy_count'] ?? 'yok'));
    $check('Yanit mesajinda kopyalandi bilgisi var', is_array($json) && str_contains((string)($json['message'] ?? ''), 'kopyaland'));

    $folder = (string)$pdo->query('SELECT folder FROM mail_messages WHERE id = ' . (int)$messageId)->fetchColumn();
    $check('Mail cop kutusuna tasindi', $folder === 'trash', 'folder=' . $folder);

    $copy = $pdo->query('SELECT id, subject, entity_type, entity_id FROM mail_copies WHERE source_message_id = ' . (int)$messageId)->fetch(PDO::FETCH_ASSOC);
    $check('Bagli kayda kopya olustu', !empty($copy));
    $copyId = (int)($copy['id'] ?? 0);
    $check('Kopya dogru kayda bagli', $copyId > 0 && $copy['entity_type'] === 'customer' && (int)$copy['entity_id'] === $customerId);

    $copyAtts = $pdo->query('SELECT filename, size_bytes, content, file_path FROM mail_copy_attachments WHERE copy_id = ' . (int)$copyId)->fetchAll(PDO::FETCH_ASSOC);
    $check('Kopyada ek var', count($copyAtts) === 1);
    $check('Kopya eki okunabilir', $copyAtts && emailAttachmentReadContent($copyAtts[0]) === 'eki de kopyalanmali');

    // Mail kutusundaki asil ekin dosyasi hala duruyor mu? (kopya bagimsiz olmali)
    $check('Kopya eki ayri dosyada tutulur', $copyAtts && ($copyAtts[0]['file_path'] ?? '') !== $attachmentFile);
} catch (Throwable $e) {
    $fail++;
    $failures[] = 'Beklenmeyen hata: ' . $e->getMessage();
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
    } catch (Throwable $e) {
        echo "[WARN] Temizlik: " . $e->getMessage() . "\n";
    }
    $sessionFile = rtrim((string)session_save_path(), ';') ?: sys_get_temp_dir();
    @unlink(rtrim($sessionFile, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sid);
}

echo "\nSonuc: {$pass} basarili, {$fail} hatali\n";
if ($failures) echo "Hatalar:\n - " . implode("\n - ", $failures) . "\n";
exit($fail > 0 ? 1 : 0);
