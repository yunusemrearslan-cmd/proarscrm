<?php
/**
 * 115 - Eski e-posta sahipliği tutarsızlıklarını onarır.
 *
 * - Hesabı olan ve geçerli bir sahibi bulunan maillerin user_id değerini
 *   hesabın sahibine eşitler.
 * - Silinmiş hesaba işaret eden (account_id) mailleri hesapsız bırakır;
 *   böylece kayıtlar görünür kalır.
 *
 * Tekrar çalıştırılabilir. Çalıştırma:
 *   php crm/sql/migrate_115_sync_mail_ownership.php [--dry-run]
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/../config/app.php';

$dryRun = in_array('--dry-run', array_slice($argv, 1), true);
$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

try {
    $mismatch = (int)$pdo->query(
        'SELECT COUNT(*) FROM mail_messages m
         JOIN mail_accounts a ON a.id = m.account_id
         WHERE a.user_id IS NOT NULL AND a.user_id > 0 AND m.user_id <> a.user_id'
    )->fetchColumn();
    $orphans = (int)$pdo->query(
        'SELECT COUNT(*) FROM mail_messages m
         LEFT JOIN mail_accounts a ON a.id = m.account_id
         WHERE m.account_id IS NOT NULL AND a.id IS NULL'
    )->fetchColumn();

    if (!$dryRun) {
        $pdo->beginTransaction();
        if ($mismatch > 0) {
            $pdo->exec(
                'UPDATE mail_messages m
                 JOIN mail_accounts a ON a.id = m.account_id
                 SET m.user_id = a.user_id
                 WHERE a.user_id IS NOT NULL AND a.user_id > 0 AND m.user_id <> a.user_id'
            );
        }
        if ($orphans > 0) {
            $pdo->exec(
                'UPDATE mail_messages m
                 LEFT JOIN mail_accounts a ON a.id = m.account_id
                 SET m.account_id = NULL
                 WHERE m.account_id IS NOT NULL AND a.id IS NULL'
            );
        }
        $pdo->commit();
    }

    echo '115 mail sahipligi ' . ($dryRun ? '(dry-run)' : 'tamamlandi')
        . ": esitlenen={$mismatch} hesapsiz_birakilan={$orphans}\n";
} catch (Throwable $e) {
    if (!$dryRun && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, '115 mail sahipligi basarisiz: ' . $e->getMessage() . "\n");
    exit(1);
}
