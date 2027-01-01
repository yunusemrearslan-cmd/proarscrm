<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
** Ek dosyalarının kalıcı silmede diskten temizlendiğini doğrular. */
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'email_module.php';

$pdo = getDBConnection();
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];
function t(string $name, bool $cond, string $detail = ''): void {
    global $results;
    if ($cond) { $results['pass']++; echo "[PASS] {$name}\n"; }
    else { $results['fail']++; $results['failures'][] = $name . ($detail !== '' ? ' — ' . $detail : ''); echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

$suffix = bin2hex(random_bytes(4));
$stmt = $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, ?, 'QA Attach', 'admin', 1, NOW(), NOW())");
$stmt->execute(['qa_attach_' . $suffix, 'qa_attach_' . $suffix . '@example.invalid', '$2y$10$4kwRATZITaTr1CvZmR4DZetQr6udGeP4XihlZ/iA9DLQ58KJ8AW7a']);
$userId = (int)$pdo->lastInsertId();

// Temizlik fonksiyonu
function cleanup(PDO $pdo, int $msgId): void {
    qaCleanup($pdo, function (PDO $pdo) use ($msgId) {
        emailDeleteAttachments($pdo, $msgId);
        $pdo->prepare('DELETE FROM mail_links WHERE message_id = ?')->execute([$msgId]);
        $pdo->prepare('DELETE FROM mail_send_queue WHERE message_id = ?')->execute([$msgId]);
        $pdo->prepare('DELETE FROM mail_messages WHERE id = ?')->execute([$msgId]);
    });
}

$msgId = 0;
$filePath = '';
try {
    // 1) Diskte ek içeren bir mesaj oluştur
    $pdo->prepare("INSERT INTO mail_messages (user_id, folder, direction, from_email, subject, body_text, body_html, snippet, send_status, created_at, updated_at) VALUES (?, 'inbox', 'in', 'qa@example.invalid', ?, 'QA', '<p>QA</p>', 'QA', 'none', NOW(), NOW())")
        ->execute([$userId, 'QA-ATTACH-' . $suffix]);
    $msgId = (int)$pdo->lastInsertId();

    // Ek verisini diske yaz
    $relative = emailStoreAttachmentFile('test.txt', 'hello disk attachment');
    t('Ek diske yazıldı', $relative !== '');
    $pdo->prepare("INSERT INTO mail_attachments (message_id, filename, content_type, size_bytes, file_path, created_at) VALUES (?, 'test.txt', 'text/plain', 21, ?, NOW())")
        ->execute([$msgId, $relative]);
    $pdo->prepare('UPDATE mail_messages SET has_attachments = 1 WHERE id = ?')->execute([$msgId]);
    $absolute = emailAttachmentAbsolutePath($relative);
    t('Disk dosyası mevcut', is_file($absolute), $absolute);

    // 2) emailPurgeMessage ile kalıcı sil
    $ok = emailPurgeMessage($pdo, $msgId);
    t('Purge başarılı', $ok);

    // 3) Disk dosyası silinmiş olmalı
    t('Disk dosyası silindi', !is_file($absolute), $absolute);

    // 4) DB kaydı temizlenmiş olmalı
    $left = (int)$pdo->query("SELECT COUNT(*) FROM mail_messages WHERE id = {$msgId}")->fetchColumn();
    t('Mesaj DB\'den silindi', $left === 0);
    $attLeft = (int)$pdo->query("SELECT COUNT(*) FROM mail_attachments WHERE message_id = {$msgId}")->fetchColumn();
    t('Ek DB kaydı silindi', $attLeft === 0);

    // 5) emailCleanupOrphanAttachments güvenlik ağı testi
    // Yeni bir yetim dosya oluştur (DB referansı olmadan)
    $orphanRel = emailStoreAttachmentFile('orphan.txt', 'orphan data');
    $orphanAbs = emailAttachmentAbsolutePath($orphanRel);
    t('Yetim dosya oluşturuldu', is_file($orphanAbs));
    $cleaned = emailCleanupOrphanAttachments($pdo);
    t('Yetim dosya temizlendi', !is_file($orphanAbs) && $cleaned['count'] >= 1);

    // 6) emailBulkAction purge yolu testi
    $pdo->prepare("INSERT INTO mail_messages (user_id, folder, direction, from_email, subject, body_text, body_html, snippet, send_status, created_at, updated_at) VALUES (?, 'trash', 'in', 'qa@example.invalid', ?, 'QA', '<p>QA</p>', 'QA', 'none', NOW(), NOW())")
        ->execute([$userId, 'QA-BULK-' . $suffix]);
    $bulkId = (int)$pdo->lastInsertId();
    $bulkRel = emailStoreAttachmentFile('bulk.txt', 'bulk data');
    $pdo->prepare("INSERT INTO mail_attachments (message_id, filename, content_type, size_bytes, file_path, created_at) VALUES (?, 'bulk.txt', 'text/plain', 9, ?, NOW())")
        ->execute([$bulkId, $bulkRel]);
    $pdo->prepare('UPDATE mail_messages SET has_attachments = 1 WHERE id = ?')->execute([$bulkId]);
    $bulkAbs = emailAttachmentAbsolutePath($bulkRel);
    t('Bulk test dosyası mevcut', is_file($bulkAbs));
    $r = emailBulkAction($pdo, [$bulkId], 'purge', '', $userId, false);
    t('Bulk purge başarılı', !empty($r['ok']));
    t('Bulk disk dosyası silindi', !is_file($bulkAbs));
} catch (Throwable $e) {
    t('İstisnasız tamamlandı', false, $e->getMessage());
} finally {
    if ($msgId > 0) cleanup($pdo, $msgId);
    // bulkId temizliği
    if (isset($bulkId) && $bulkId > 0) {
        emailDeleteAttachments($pdo, $bulkId);
        $pdo->prepare('DELETE FROM mail_messages WHERE id = ?')->execute([$bulkId]);
    }
    // Yetim ek dosyalarini da temizle
    try { emailCleanupOrphanAttachments($pdo); } catch (Throwable $e) {}
    try { $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$userId]); } catch (Throwable $e) {}
}

echo "\nSonuç: {$results['pass']} geçti, {$results['fail']} başarısız.\n";
if ($results['failures']) {
    echo "Başarısız kontroller:\n";
    foreach ($results['failures'] as $f) echo " - {$f}\n";
}
exit($results['fail'] > 0 ? 1 : 0);