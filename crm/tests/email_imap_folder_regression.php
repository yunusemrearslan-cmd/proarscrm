<?php
/**
 * IMAP klasor senkronu ve bayrak aktarimi regresyon testi.
 * Sahte IMAP sunucusu ister (tests/fake_imap_server.py, port 9145).
 *
 * Kullanim: php crm/tests/email_imap_folder_regression.php [port]
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'email_module.php';

$port = (int)(getenv('CRM_FAKE_IMAP_PORT') ?: ($argv[1] ?? 9145));
$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pass = 0;
$fail = 0;
$failures = [];
$check = static function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail, &$failures): void {
    if ($ok) { $pass++; echo "[PASS] {$name}\n"; }
    else { $fail++; $failures[] = $name . ($detail !== '' ? ' — ' . $detail : ''); echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
};

$ownerId = (int)$pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
if ($ownerId <= 0) {
    $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, 'x', 'QA Email', 'admin', 1, NOW(), NOW())")
        ->execute(['qa-imap-folder-' . bin2hex(random_bytes(3)), 'qa-imap-folder@example.invalid']);
    $ownerId = (int)$pdo->lastInsertId();
}

$accountId = 0;
try {
    $suffix = bin2hex(random_bytes(4));
    $stmt = $pdo->prepare("INSERT INTO mail_accounts (user_id, name, host, port, encryption, username, password, folder, sent_folder, sync_sent, is_active, created_at, updated_at)
        VALUES (?, ?, '127.0.0.1', ?, 'none', ?, ?, 'INBOX', 'Sent', 1, 1, NOW(), NOW())");
    $stmt->execute([$ownerId, 'QA IMAP ' . $suffix, $port, 'qa@test', 'x']);
    $accountId = (int)$pdo->lastInsertId();
    $account = $pdo->query('SELECT * FROM mail_accounts WHERE id = ' . $accountId)->fetch(PDO::FETCH_ASSOC);

    $started = microtime(true);
    $res = emailSyncAccount($pdo, $account, $ownerId, 30);
    $secs = round(microtime(true) - $started, 1);
    $check('Senkron basarili', !empty($res['ok']), $res['error'] . ' / ' . $res['status']);
    $check('Gelen ve gonderilen klasor mailleri cekildi', (int)$res['new'] === 7, 'new=' . $res['new'] . ' sure=' . $secs . 's');

    $inboxCount = (int)$pdo->query("SELECT COUNT(*) FROM mail_messages WHERE account_id = $accountId AND folder = 'inbox'")->fetchColumn();
    $sentCount = (int)$pdo->query("SELECT COUNT(*) FROM mail_messages WHERE account_id = $accountId AND folder = 'sent'")->fetchColumn();
    $check('Gelen kutusu 6 mail', $inboxCount === 6, 'count=' . $inboxCount);
    $check('Gonderilen klasoru 1 mail', $sentCount === 1, 'count=' . $sentCount);

    $row = $pdo->query("SELECT id, imap_uid, imap_folder, is_read, is_starred, direction, send_status FROM mail_messages WHERE account_id = $accountId AND subject = 'Bozuk charset' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $check('Bayraklar sunucudan alindi (okundu)', $row && (int)$row['is_read'] === 1);
    $check('Okunmamis mail okunmamis kaldi', (int)$pdo->query("SELECT is_read FROM mail_messages WHERE account_id = $accountId AND subject = 'Okunmamis mail'")->fetchColumn() === 0);
    $check('IMAP klasor adi kaydedildi', $row && $row['imap_folder'] === 'INBOX');

    $sentRow = $pdo->query("SELECT id, direction, send_status, imap_folder FROM mail_messages WHERE account_id = $accountId AND subject = 'Gonderilen mail' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $check('Gonderilen mail yonu out', $sentRow && $sentRow['direction'] === 'out' && $sentRow['send_status'] === 'sent');
    $check('Gonderilen IMAP klasoru Sent', $sentRow && $sentRow['imap_folder'] === 'Sent');

    $att = $pdo->query("SELECT a.file_path, a.content FROM mail_attachments a JOIN mail_messages m ON m.id = a.message_id WHERE m.account_id = $accountId LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $check('IMAP eki diskte kaydedildi', $att && trim((string)$att['file_path']) !== '');
    $check('IMAP eki icerigi dogru', $att && emailAttachmentReadContent($att) === 'eck');

    $check('Iki hesap klasoru icin UID kaydedildi', (int)$pdo->query("SELECT last_uid FROM mail_accounts WHERE id = $accountId")->fetchColumn() > 0
        && (int)$pdo->query("SELECT last_sent_uid FROM mail_accounts WHERE id = $accountId")->fetchColumn() > 0);

    $target = $pdo->query("SELECT id, imap_uid FROM mail_messages WHERE account_id = $accountId AND subject = 'Okunmamis mail' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $pushed = emailPushImapFlags($pdo, (int)$target['id'], ['\\Seen'], []);
    $check('Okundu bayragi sunucuya yazildi', $pushed === true);

    $res2 = emailSyncAccount($pdo, $pdo->query('SELECT * FROM mail_accounts WHERE id = ' . $accountId)->fetch(PDO::FETCH_ASSOC), $ownerId, 30);
    $check('Ikinci senkron yeni mail getirmedi', !empty($res2['ok']) && (int)$res2['new'] === 0, 'new=' . ($res2['new'] ?? '?'));
} catch (Throwable $e) {
    $fail++;
    $failures[] = 'Beklenmeyen hata: ' . $e->getMessage();
    echo '[FAIL] Beklenmeyen hata: ' . $e->getMessage() . "\n";
} finally {
    if ($accountId > 0) {
        try {
            $ids = $pdo->query("SELECT id FROM mail_messages WHERE account_id = $accountId")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($ids as $id) emailDeleteAttachments($pdo, (int)$id);
            $pdo->exec("DELETE FROM mail_messages WHERE account_id = $accountId");
            $pdo->exec("DELETE FROM mail_accounts WHERE id = $accountId");
        } catch (Throwable $e) { echo "[WARN] Temizlik: " . $e->getMessage() . "\n"; }
    }
}

echo "\nSonuc: {$pass} basarili, {$fail} hatali\n";
if ($failures) echo "Hatalar:\n - " . implode("\n - ", $failures) . "\n";
exit($fail > 0 ? 1 : 0);
