<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * E-posta 1. faz regresyon testi (eklerin diskte tutulmasi, kopya, IMAP bayrak yardimcilari).
 * IMAP sunucusuna ihtiyac duymaz. Test kayitlarini temizler.
 *
 * Kullanim: php crm/tests/email_phase1_regression.php
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'email_module.php';

$pdo = getDBConnection();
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

$createdMessageIds = [];
$createdCopyIds = [];
$createdUserIds = [];
$suffix = bin2hex(random_bytes(4));
$stmt = $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, ?, 'QA Phase1', 'admin', 1, NOW(), NOW())");
$stmt->execute(['qa_phase1_' . $suffix, 'qa_phase1_' . $suffix . '@example.invalid', '$2y$10$4kwRATZITaTr1CvZmR4DZetQr6udGeP4XihlZ/iA9DLQ58KJ8AW7a']);
$userId = (int)$pdo->lastInsertId();
$createdUserIds[] = $userId;

try {
    // 1. Buyuk ek diske yazilir, DB'de yol tutulur.
    $stmt = $pdo->prepare("INSERT INTO mail_messages (account_id, user_id, folder, direction, from_email, subject, body_text, is_read, send_status, created_at, updated_at)
        VALUES (NULL, ?, 'drafts', 'out', 'qa@example.invalid', ?, 'ek testi', 1, 'none', NOW(), NOW())");
    $stmt->execute([$userId, 'QA ek testi ' . bin2hex(random_bytes(3))]);
    $msgId = (int)$pdo->lastInsertId();
    $createdMessageIds[] = $msgId;

    $payload = random_bytes(2 * 1024 * 1024); // 2 MB > eski 900 KB siniri
    $attId = emailAddAttachment($pdo, $msgId, 'buyuk-test.bin', 'application/octet-stream', $payload);
    $check('2 MB ek kaydedildi', $attId > 0, 'attId=' . $attId);

    $row = $pdo->prepare('SELECT id, filename, size_bytes, content, file_path FROM mail_attachments WHERE id = ?');
    $row->execute([$attId]);
    $att = $row->fetch(PDO::FETCH_ASSOC) ?: [];
    $check('Ek DB satirinda file_path var', trim((string)($att['file_path'] ?? '')) !== '', (string)($att['file_path'] ?? ''));
    $check('Ek icerigi DB blob degil (dosyada)', ($att['content'] ?? null) === null);
    $check('Ek boyutu 2 MB', (int)($att['size_bytes'] ?? 0) === strlen($payload));
    $check('Ek icerigi aynen okunur', hash('sha256', emailAttachmentReadContent($att)) === hash('sha256', $payload));

    $abs = emailAttachmentAbsolutePath((string)$att['file_path']);
    $check('Ek dosyasi diskte var', is_file($abs), $abs);

    // 2. Bagli kayda kopya (buyuk ek dahil)
    $msgStmt = $pdo->prepare('SELECT * FROM mail_messages WHERE id = ?');
    $msgStmt->execute([$msgId]);
    $msg = $msgStmt->fetch(PDO::FETCH_ASSOC);
    $copyId = emailCopyMessageToEntity($pdo, $msg, 'customer', 1, $userId);
    $createdCopyIds[] = $copyId;
    $check('Bagli kayda mail kopyasi olustu', $copyId > 0);
    $cpAtt = $pdo->prepare('SELECT id, size_bytes, content, file_path FROM mail_copy_attachments WHERE copy_id = ?');
    $cpAtt->execute([$copyId]);
    $copyAtt = $cpAtt->fetch(PDO::FETCH_ASSOC) ?: [];
    $check('Kopyada ek satiri var', !empty($copyAtt));
    $check('Kopya eki diskte tutulur', trim((string)($copyAtt['file_path'] ?? '')) !== '' && is_file(emailAttachmentAbsolutePath((string)$copyAtt['file_path'])));
    $check('Kopya eki 2 MB', (int)($copyAtt['size_bytes'] ?? 0) === strlen($payload));

    // 3. Ek silme dosyayi da temizler
    emailDeleteAttachments($pdo, $msgId, [$attId]);
    $check('Ek DB satiri silindi', !(bool)$pdo->query('SELECT COUNT(*) FROM mail_attachments WHERE id = ' . (int)$attId)->fetchColumn());
    $check('Ek dosyasi diskten silindi', !is_file($abs), $abs);
    $check('has_attachments guncellendi', (int)$pdo->query('SELECT has_attachments FROM mail_messages WHERE id = ' . (int)$msgId)->fetchColumn() === 0);

    // 4. IMAP olmayan mesaj icin bayrak yazimi false doner (cokme yok)
    $check('IMAP olmayan mesajda bayrak yazimi guvenli', emailPushImapFlags($pdo, $msgId, ['\\Seen'], []) === false);

    // 5. Yeni normal boyutlu ek de diskte
    $smallId = emailAddAttachment($pdo, $msgId, 'kucuk.txt', 'text/plain', 'merhaba');
    $check('Kucuk ek kaydedildi', $smallId > 0);
    $small = $pdo->query('SELECT content, file_path FROM mail_attachments WHERE id = ' . (int)$smallId)->fetch(PDO::FETCH_ASSOC);
    $check('Kucuk ek icerigi okunur', emailAttachmentReadContent($small) === 'merhaba');

    // 6. Senkron ayar kolonlari mevcut
    $cols = $pdo->query('SHOW COLUMNS FROM mail_accounts')->fetchAll(PDO::FETCH_COLUMN);
    foreach (['sent_folder', 'sync_sent', 'last_sent_uid', 'sent_uidvalidity'] as $c) {
        $check('mail_accounts.' . $c . ' kolonu var', in_array($c, $cols, true));
    }
    $mcols = $pdo->query('SHOW COLUMNS FROM mail_messages')->fetchAll(PDO::FETCH_COLUMN);
    $check('mail_messages.imap_folder kolonu var', in_array('imap_folder', $mcols, true));
} catch (Throwable $e) {
    $fail++;
    $failures[] = 'Beklenmeyen hata: ' . $e->getMessage();
    echo '[FAIL] Beklenmeyen hata: ' . $e->getMessage() . "\n";
} finally {
    foreach ($createdCopyIds as $cid) {
        try {
            $rows = $pdo->query('SELECT file_path FROM mail_copy_attachments WHERE copy_id = ' . (int)$cid)->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) emailDeleteAttachmentFile($r['file_path'] ?? null);
            $pdo->exec('DELETE FROM mail_copy_attachments WHERE copy_id = ' . (int)$cid);
            $pdo->exec('DELETE FROM mail_copies WHERE id = ' . (int)$cid);
        } catch (Throwable $e) {}
    }
    foreach ($createdMessageIds as $mid) {
        try {
            emailDeleteAttachments($pdo, (int)$mid);
            $pdo->exec('DELETE FROM mail_links WHERE message_id = ' . (int)$mid);
            $pdo->exec('DELETE FROM mail_messages WHERE id = ' . (int)$mid);
        } catch (Throwable $e) {}
    }
    // Yetim ek dosyalarini da temizle
    try { emailCleanupOrphanAttachments($pdo); } catch (Throwable $e) {}
    if ($createdUserIds) {
        $in = implode(',', array_map('intval', $createdUserIds));
        try { $pdo->exec("DELETE FROM users WHERE id IN ($in)"); } catch (Throwable $e) {}
    }
}

echo "\nSonuc: {$pass} basarili, {$fail} hatali\n";
if ($failures) {
    echo "Hatalar:\n - " . implode("\n - ", $failures) . "\n";
}
exit($fail > 0 ? 1 : 0);
