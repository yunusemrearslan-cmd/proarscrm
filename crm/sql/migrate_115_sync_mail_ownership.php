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

$mismatchWhere = 'a.user_id IS NOT NULL AND a.user_id > 0 AND m.user_id <> a.user_id';
$orphanWhere = 'm.account_id IS NOT NULL AND a.id IS NULL';
$countMismatch = static function (PDO $pdo) use ($mismatchWhere): int {
    return (int)$pdo->query(
        'SELECT COUNT(*) FROM mail_messages m
         JOIN mail_accounts a ON a.id = m.account_id
         WHERE ' . $mismatchWhere
    )->fetchColumn();
};
$countOrphans = static function (PDO $pdo) use ($orphanWhere): int {
    return (int)$pdo->query(
        'SELECT COUNT(*) FROM mail_messages m
         LEFT JOIN mail_accounts a ON a.id = m.account_id
         WHERE ' . $orphanWhere
    )->fetchColumn();
};

try {
    $mismatch = $countMismatch($pdo);
    $orphans = $countOrphans($pdo);

    if (!$dryRun) {
        $pdo->beginTransaction();
        if ($mismatch > 0) {
            $pdo->exec(
                'UPDATE mail_messages m
                 JOIN mail_accounts a ON a.id = m.account_id
                 SET m.user_id = a.user_id
                 WHERE ' . $mismatchWhere
            );
        }
        if ($orphans > 0) {
            $pdo->exec(
                'UPDATE mail_messages m
                 LEFT JOIN mail_accounts a ON a.id = m.account_id
                 SET m.account_id = NULL
                 WHERE ' . $orphanWhere
            );
        }
        $remainingMismatch = $countMismatch($pdo);
        $remainingOrphans = $countOrphans($pdo);
        if ($remainingMismatch > 0 || $remainingOrphans > 0) {
            throw new RuntimeException(
                "tutarlilik dogrulanamadi: esitlenmeyen={$remainingMismatch} hesapsiz_kalan={$remainingOrphans}"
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
