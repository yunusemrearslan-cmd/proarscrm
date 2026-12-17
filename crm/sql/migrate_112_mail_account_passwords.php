<?php
/**
 * 112 - mail_accounts IMAP/SMTP parolalarını encryption_key ile şifreler.
 *
 * Düz metin (eski) kayıtları AES-256-GCM ile enc:v1:... biçimine çevirir.
 * Zaten şifreli kayıtlara dokunmaz; tekrar çalıştırılabilir.
 *
 * Çalıştırma: php crm/sql/migrate_112_mail_account_passwords.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/../config/app.php';

$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$convertedPassword = 0;
$convertedSmtp = 0;

$pdo->beginTransaction();
try {
    $rows = $pdo->query('SELECT id, password, smtp_password FROM mail_accounts ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $upd = $pdo->prepare('UPDATE mail_accounts SET password = ?, smtp_password = ?, updated_at = NOW() WHERE id = ?');
    foreach ($rows as $row) {
        $oldPass = (string)($row['password'] ?? '');
        $oldSmtp = (string)($row['smtp_password'] ?? '');
        $newPass = $oldPass;
        $newSmtp = $oldSmtp;
        if ($oldPass !== '' && !secretIsEncrypted($oldPass)) {
            $newPass = secretEncrypt($oldPass);
            $convertedPassword++;
        }
        if ($oldSmtp !== '' && !secretIsEncrypted($oldSmtp)) {
            $newSmtp = secretEncrypt($oldSmtp);
            $convertedSmtp++;
        }
        if ($newPass !== $oldPass || $newSmtp !== $oldSmtp) {
            $upd->execute([$newPass, $newSmtp, (int)$row['id']]);
        }
    }
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . "\n");
    exit(1);
}
echo "mail_accounts password encryption: converted_password={$convertedPassword} converted_smtp={$convertedSmtp}\n";
