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
require_once INCLUDES_PATH . 'job_status.php';

$startedAt = date('Y-m-d H:i:s');
$startedTs = microtime(true);

// PDO bağlantısı
try {
    $pdo = new PDO("mysql:host=".DB_HOST.";port=".DB_PORT.";dbname=".DB_NAME, DB_USER, DB_PASS);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    $message = "Veritabanı bağlantısı kurulamadı: " . $e->getMessage();
    jobStatusRecord('live_mail_archive', [
        'status' => 'error',
        'started_at' => $startedAt,
        'finished_at' => date('Y-m-d H:i:s'),
        'duration_s' => round(microtime(true) - $startedTs, 2),
        'exit_code' => 1,
        'message' => $message,
        'error' => $message,
        'output' => $message,
    ]);
    $GLOBALS['crm_job_exit_code'] = 1;
    die($message . "\n");
}

// Retention policy: 90 gün
$retentionDays = 90;
$cutoffDate = date('Y-m-d H:i:s', strtotime("-{$retentionDays} days"));

error_log("[mail_archive] Retention: {$retentionDays} gün, cutoff: {$cutoffDate}");

try {
    $pdo->beginTransaction();

    // Old-schema compatibility: only include resent_at when it exists in both tables.
    // Value compatibility: mail_outbox allows NULL body/context and statuses beyond
    // the archive enum (queued, test); normalize them so the insert never corrupts rows.
    $colStmt = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'resent_at' AND TABLE_NAME IN ('mail_outbox', 'mail_outbox_archive')");
    $hasResentAt = ((int)$colStmt->fetchColumn() === 2);

    $cols = 'id, to_emails, cc_emails, subject, body, status, error_message, context, related_type, related_id, user_id, created_at';
    $sel = "id, to_emails, cc_emails, subject, COALESCE(body, ''), CASE WHEN status IN ('sent', 'failed', 'skipped') THEN status ELSE 'skipped' END, error_message, COALESCE(context, ''), related_type, related_id, user_id, created_at";
    if ($hasResentAt) {
        $cols .= ', resent_at';
        $sel .= ', resent_at';
    }
    $cols .= ', archived_at';
    $insertSql = "INSERT INTO mail_outbox_archive ({$cols}) SELECT {$sel}, NOW() FROM mail_outbox WHERE created_at < :cutoff ON DUPLICATE KEY UPDATE archived_at = NOW()";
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

    jobStatusRecord('live_mail_archive', [
        'status' => 'success',
        'started_at' => $startedAt,
        'finished_at' => date('Y-m-d H:i:s'),
        'duration_s' => round(microtime(true) - $startedTs, 2),
        'exit_code' => 0,
        'message' => "Mail outbox arşivleme tamamlandı: {$archivedCount} arşivlendi, {$deletedCount} silindi.",
        'error' => '',
        'output' => "Arşivlenen: {$archivedCount}\nSilinen: {$deletedCount}\nCutoff: {$cutoffDate}",
    ]);
    $GLOBALS['crm_job_exit_code'] = 0;
    exit(0);

} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $message = "Mail outbox arşivleme hatası: " . $e->getMessage();
    error_log("[mail_archive] Hata: " . $e->getMessage());
    echo "Hata: " . $e->getMessage() . "\n";
    jobStatusRecord('live_mail_archive', [
        'status' => 'error',
        'started_at' => $startedAt,
        'finished_at' => date('Y-m-d H:i:s'),
        'duration_s' => round(microtime(true) - $startedTs, 2),
        'exit_code' => 1,
        'message' => $message,
        'error' => $e->getMessage(),
        'output' => $message,
    ]);
    $GLOBALS['crm_job_exit_code'] = 1;
    exit(1);
}
