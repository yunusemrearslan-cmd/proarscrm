<?php
/**
 * Proars CRM - encrypted off-PC backup restore drill (CLI).
 *
 * Decrypts the newest off-PC database dump and file archive, restores the
 * dump into a scratch database, extracts the files into a scratch folder,
 * verifies both, records the restore_drill job status, and removes both
 * scratch targets.
 *
 * A decryption or restore failure records an error and sends a failure alert
 * to the active admin/manager users (first failure threshold = 1).
 *
 * Usage:
 *   php bin/restore_drill.php
 *
 * Environment overrides:
 *   PROARS_OFFSITE_DIR       Off-PC folder (else first line of ~/.proars/offsite.txt)
 *   PROARS_RESTORE_DRILL_DUMP, PROARS_RESTORE_DRILL_ARCHIVE, PROARS_RESTORE_DRILL_WORK_DIR
 *   PROARS_MYSQL_EXE / CRM_MYSQL_BIN  MySQL client path
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "CLI only\n";
    exit(1);
}

require_once __DIR__ . '/../crm/config/app.php';
require_once INCLUDES_PATH . 'job_status.php';
require_once INCLUDES_PATH . 'backup_restore_drill.php';
require_once INCLUDES_PATH . 'backup_encrypted_restore.php';

$startedAt = date('Y-m-d H:i:s');
$startedTs = microtime(true);

$recordFailure = static function (string $message, string $output = '') use ($startedAt, $startedTs): void {
    $finishedAt = date('Y-m-d H:i:s');
    $duration = round(microtime(true) - $startedTs, 2);
    fwrite(STDERR, $message . "\n");
    jobStatusRecord('restore_drill', [
        'status' => 'error',
        'started_at' => $startedAt,
        'finished_at' => $finishedAt,
        'duration_s' => $duration,
        'exit_code' => 1,
        'message' => $message,
        'error' => $message,
        'output' => $output !== '' ? $output : $message,
    ]);
    $GLOBALS['crm_job_exit_code'] = 1;
    exit(1);
};

try {
    $pdo = getDBConnection();
} catch (Throwable $e) {
    $recordFailure('Geri yükleme tatbikatı veritabanı bağlantısı kurulamadı: ' . $e->getMessage());
}

$options = [];
$dumpOverride = trim((string)getenv('PROARS_RESTORE_DRILL_DUMP'));
if ($dumpOverride !== '') {
    $options['dump_file'] = $dumpOverride;
}
$archiveOverride = trim((string)getenv('PROARS_RESTORE_DRILL_ARCHIVE'));
if ($archiveOverride !== '') {
    $options['archive_file'] = $archiveOverride;
}
$workOverride = trim((string)getenv('PROARS_RESTORE_DRILL_WORK_DIR'));
if ($workOverride !== '') {
    $options['work_dir'] = $workOverride;
}

try {
    $result = backupEncryptedRestoreRun($pdo, $options);
} catch (Throwable $e) {
    $recordFailure('Geri yükleme tatbikatı hatası: ' . $e->getMessage());
}

try {
    backupRestoreDrillRecord($pdo, $result);
} catch (Throwable $e) {
    error_log('[restore_drill] Sonuç ayarlara yazılamadı: ' . $e->getMessage());
}

$finishedAt = date('Y-m-d H:i:s');
$duration = round(microtime(true) - $startedTs, 2);
$output = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: $result['message'];

if (!empty($result['ok'])) {
    echo $result['message'] . "\n";
    jobStatusRecord('restore_drill', [
        'status' => 'success',
        'started_at' => $startedAt,
        'finished_at' => $finishedAt,
        'duration_s' => $duration,
        'exit_code' => 0,
        'message' => (string)$result['message'],
        'error' => '',
        'output' => $output,
    ]);
    $GLOBALS['crm_job_exit_code'] = 0;
    exit(0);
}

$stage = (string)($result['error_stage'] ?? '');
$message = 'Geri yükleme tatbikatı başarısız' . ($stage !== '' ? ' (' . $stage . ')' : '') . ': ' . (string)$result['message'];
fwrite(STDERR, $message . "\n");
jobStatusRecord('restore_drill', [
    'status' => 'error',
    'started_at' => $startedAt,
    'finished_at' => $finishedAt,
    'duration_s' => $duration,
    'exit_code' => 1,
    'message' => $message,
    'error' => $message,
    'output' => $output,
]);
$GLOBALS['crm_job_exit_code'] = 1;
exit(1);
