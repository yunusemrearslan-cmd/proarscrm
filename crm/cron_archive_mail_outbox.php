<?php
/**
 * Cron job: Mail outbox archival
 *
 * Bu script her ayın ilk günü çalıştırılmalıdır (cron: 0 2 1 * *).
 * 90 günden eski mail_outbox kayıtlarını mail_outbox_archive tablosuna taşır.
 *
 * Çalıştırma:
 *   CRM_DB_HOST=127.0.0.1 CRM_DB_PORT=3307 CRM_DB_NAME=proars_crm CRM_DB_USER=proars_app CRM_DB_PASS=... php crm/cron_archive_mail_outbox.php
 */

// CLI giriş noktası
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    die("Bu script sadece komut satırı (CLI) ile çalıştırılabilir.\n");
}

// Proars CRM bootstrap
require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/includes/functions.php';

// PDO bağlantısı
try {
    $pdo = new PDO("mysql:host=".DB_HOST.";port=".DB_PORT.";dbname=".DB_NAME, DB_USER, DB_PASS);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die("Veritabanı bağlantısı kurulamadı: " . $e->getMessage() . "\n");
}

// Retention policy: 90 gün
$retentionDays = 90;
$cutoffDate = date('Y-m-d H:i:s', strtotime("-{$retentionDays} days"));

error_log("[mail_archive] Retention: {$retentionDays} gün, cutoff: {$cutoffDate}");

try {
    $pdo->beginTransaction();

    // 1. Eski kayıtları archive tablosuna kopyala
    $insertSql = "INSERT INTO mail_outbox_archive
        (id, to_emails, cc_emails, subject, body, status, error_message, context, related_type, related_id, user_id, created_at, resent_at, archived_at)
        SELECT id, to_emails, cc_emails, subject, body, status, error_message, context, related_type, related_id, user_id, created_at, resent_at, NOW()
        FROM mail_outbox
        WHERE created_at < :cutoff
        ON DUPLICATE KEY UPDATE archived_at = NOW()";
    $insertStmt = $pdo->prepare($insertSql);
    $insertStmt->execute([':cutoff' => $cutoffDate]);
    $archivedCount = $insertStmt->rowCount();

    error_log("[mail_archive] {$archivedCount} kayıt arşivlendi.");

    // 2. Arşivlenen kayıtları mail_outbox'tan sil
    $deleteSql = "DELETE FROM mail_outbox WHERE created_at < :cutoff";
    $deleteStmt = $pdo->prepare($deleteSql);
    $deleteStmt->execute([':cutoff' => $cutoffDate]);
    $deletedCount = $deleteStmt->rowCount();

    error_log("[mail_archive] {$deletedCount} kayıt mail_outbox'tan silindi.");

    $pdo->commit();

    echo "Mail outbox arşivleme tamamlandı.\n";
    echo "Arşivlenen: {$archivedCount}\n";
    echo "Silinen: {$deletedCount}\n";
    echo "Cutoff tarihi: {$cutoffDate}\n";
    exit(0);

} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("[mail_archive] Hata: " . $e->getMessage());
    echo "Hata: " . $e->getMessage() . "\n";
    exit(1);
}
