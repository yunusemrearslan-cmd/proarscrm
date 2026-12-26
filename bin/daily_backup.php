<?php
/**
 * Proars CRM - daily MariaDB backup with off-PC copy and restore test.
 *
 * Steps:
 *   1. Dump the database to crm/backup/proars_crm_<timestamp>.sql
 *   2. Restore the dump into a temporary database and verify core tables
 *   3. Copy the web files (C:/xampp/htdocs/crm) to crm/backup/web
 *   4. Encrypt the compressed dump and copy it to the OneDrive folder
 *   5. Apply retention to local and off-PC files
 *
 * Usage:
 *   php bin/daily_backup.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "This script can only run from the command line.\n";
    exit(1);
}

require_once __DIR__ . '/../crm/config/app.php';
require_once __DIR__ . '/../crm/includes/backup_restore_drill.php';
require_once __DIR__ . '/../crm/includes/job_status.php';
$jobStatusStartedAt = date('Y-m-d H:i:s');
$jobStatusStartTime = microtime(true);

$backupDir = __DIR__ . '/../crm/backup';
if (!is_dir($backupDir) && !mkdir($backupDir, 0755, true) && !is_dir($backupDir)) {
    $msg = "Cannot create backup directory: $backupDir";
    jobStatusRecord('daily_backup', [
        'status' => 'error', 'started_at' => $jobStatusStartedAt, 'finished_at' => date('Y-m-d H:i:s'),
        'duration_s' => round(microtime(true) - $jobStatusStartTime, 2), 'exit_code' => 1,
        'message' => $msg, 'error' => $msg,
    ]);
    fwrite(STDERR, $msg . "\n");
    exit(1);
}
if (!is_file($backupDir . '/.htaccess')) {
    file_put_contents($backupDir . '/.htaccess', "Require all denied\nDeny from all\n");
}

$logFile = $backupDir . '/backup.log';
function dailyBackupLog(string $message): void
{
    global $logFile;
    $line = date('Y-m-d H:i:s') . ' ' . $message . "\n";
    file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
    echo $line;
}

function dailyBackupFail(string $message): void
{
    global $jobStatusStartedAt, $jobStatusStartTime;
    dailyBackupLog('FAIL: ' . $message);
    jobStatusRecord('daily_backup', [
        'status' => 'error',
        'started_at' => $jobStatusStartedAt,
        'finished_at' => date('Y-m-d H:i:s'),
        'duration_s' => round(microtime(true) - $jobStatusStartTime, 2),
        'exit_code' => 1,
        'message' => $message,
        'error' => $message,
        'output' => $message,
    ]);
    exit(1);
}

function dailyBackupPrune(string $dir, string $pattern, int $days): int
{
    $removed = 0;
    $limit = time() - ($days * 86400);
    foreach (glob($dir . DIRECTORY_SEPARATOR . $pattern) ?: [] as $file) {
        if (is_file($file) && (int)@filemtime($file) < $limit && @unlink($file)) {
            $removed++;
        }
    }
    return $removed;
}

try {
    $pdo = getDBConnection();
} catch (Throwable $e) {
    dailyBackupFail('Database connection failed: ' . $e->getMessage());
}

$dumpBinary = backupRestoreDrillBinary('mysqldump');
if ($dumpBinary === null) {
    dailyBackupFail('mysqldump binary was not found.');
}

$dbHost = (string)(defined('DB_HOST') ? DB_HOST : '127.0.0.1');
$dbPort = (string)(defined('DB_PORT') ? DB_PORT : '3306');
$dbUser = (string)(defined('DB_USER') ? DB_USER : 'root');
$dbPass = (string)(defined('DB_PASS') ? DB_PASS : '');
$dbName = (string)(defined('DB_NAME') ? DB_NAME : '');
if ($dbName === '') {
    $dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
}

$stamp = date('Y-m-d_His');
$dumpFile = $backupDir . '/proars_crm_' . $stamp . '.sql';
$errorFile = $dumpFile . '.err';
dailyBackupLog("Starting backup for $dbName ($dbHost:$dbPort)");

$command = escapeshellarg($dumpBinary)
    . ' --host=' . escapeshellarg($dbHost)
    . ' --port=' . escapeshellarg($dbPort)
    . ' --user=' . escapeshellarg($dbUser)
    . ' --default-character-set=utf8mb4 --single-transaction --skip-lock-tables --routines --events'
    . ' ' . escapeshellarg($dbName)
    . ' > ' . escapeshellarg($dumpFile)
    . ' 2> ' . escapeshellarg($errorFile);

$previousPwd = getenv('MYSQL_PWD');
putenv('MYSQL_PWD=' . $dbPass);
$output = [];
$exitCode = 0;
exec($command, $output, $exitCode);
putenv($previousPwd === false ? 'MYSQL_PWD' : 'MYSQL_PWD=' . $previousPwd);

$errorText = is_file($errorFile) ? trim((string)file_get_contents($errorFile)) : '';
@unlink($errorFile);
$dumpSize = is_file($dumpFile) ? (int)filesize($dumpFile) : 0;

if ($exitCode !== 0 || $dumpSize <= 0) {
    @unlink($dumpFile);
    dailyBackupFail('mysqldump failed (exit ' . $exitCode . '): ' . substr($errorText, 0, 300));
}
$dumpProblem = backupRestoreDrillDumpProblem($dumpFile);
if ($dumpProblem !== '') {
    @unlink($dumpFile);
    dailyBackupFail('Dump validation failed: ' . $dumpProblem);
}
dailyBackupLog("Dump written: " . basename($dumpFile) . " ($dumpSize bytes)");

// Drop root DEFINER clauses so the limited app user can restore the dump.
// Trigger and view clauses differ, but one pattern removes both.
$sql = file_get_contents($dumpFile);
if ($sql === false) {
    dailyBackupFail('Could not read the dump for sanitizing.');
}
$sanitized = preg_replace('/\/\*!5001[37] DEFINER=`[^`]*`@`[^`]*`(?: SQL SECURITY DEFINER )?\*\//', '', $sql, -1, $definers);
if ($sanitized === null || file_put_contents($dumpFile, $sanitized, LOCK_EX) === false) {
    dailyBackupFail('Could not sanitize DEFINER clauses in the dump.');
}
dailyBackupLog('Dump sanitized: definer=' . (int)$definers);

// Restore test into a temporary database, then remove the temporary database.
$drill = backupRestoreDrill($pdo, [
    'backupDir' => $backupDir,
    'file' => $dumpFile,
    'host' => $dbHost,
    'port' => $dbPort,
    'user' => $dbUser,
    'pass' => $dbPass,
]);
if (empty($drill['ok'])) {
    dailyBackupFail('Restore test failed: ' . ($drill['message'] ?? 'unknown error'));
}
dailyBackupLog('Restore test passed: ' . $drill['message']);

// Web file copy: robocopy the web root (C:/xampp/htdocs/crm) into crm/backup/web.
// logs, tmp and storage/tmp are excluded.
$webSrc = 'C:/xampp/htdocs/crm';
$webDir = $backupDir . '/web';
if (!is_dir($webDir) && !mkdir($webDir, 0775, true) && !is_dir($webDir)) {
    dailyBackupFail('Cannot create web copy folder: ' . $webDir);
}
$robocopy = 'Robocopy.exe';
if (!is_file($robocopy)) {
    dailyBackupFail('robocopy binary was not found.');
}
$webArgs = array(
    $robocopy,
    $webSrc,
    $webDir,
    '/E', '/R:1', '/W:1', '/NFL', '/NDL', '/NJH', '/NJS', '/NP',
    '/XD', ($webSrc . '/logs'),
    '/XD', ($webSrc . '/tmp'),
    '/XD', ($webSrc . '/storage/tmp')
);
$webCmd = implode(' ', array_map('escapeshellarg', $webArgs));
exec($webCmd, $webOutput, $webExitCode);
if ($webExitCode >= 8) {
    dailyBackupFail('Web file copy failed (robocopy exit ' . $webExitCode . ').');
}
dailyBackupLog('Web file copy completed: ' . $webDir);

// Off-PC copy: compress, encrypt with the app encryption key, then copy to OneDrive.
$secrets = appSecrets();
$encKey = (string)($secrets['encryption_key'] ?? '');
if ($encKey === '') {
    dailyBackupFail('encryption_key is missing in config/secrets.php.');
}

$gzipData = gzencode($sanitized, 9);
if ($gzipData === false) {
    dailyBackupFail('Could not compress the SQL dump.');
}
$key = hash('sha256', $encKey, true);
$iv = random_bytes(12);
$tag = '';
$cipher = openssl_encrypt($gzipData, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
if ($cipher === false) {
    dailyBackupFail('Could not encrypt the backup for the off-PC copy.');
}
$encrypted = 'PROARSBAK1' . $iv . $tag . $cipher;

$oneDriveRoot = getenv('OneDrive') ?: (getenv('USERPROFILE') . DIRECTORY_SEPARATOR . 'OneDrive');
$offsiteDir = $oneDriveRoot . DIRECTORY_SEPARATOR . 'Proars CRM Backups';
if (!is_dir($offsiteDir) && !mkdir($offsiteDir, 0775, true) && !is_dir($offsiteDir)) {
    dailyBackupFail('Cannot create off-PC backup folder: ' . $offsiteDir);
}
$offsiteName = basename($dumpFile) . '.gz.enc';
$offsitePath = $offsiteDir . DIRECTORY_SEPARATOR . $offsiteName;
$offsiteTmp = $offsitePath . '.tmp';
$written = file_put_contents($offsiteTmp, $encrypted, LOCK_EX);
if ($written !== strlen($encrypted)) {
    @unlink($offsiteTmp);
    dailyBackupFail('Could not write off-PC backup copy.');
}
if (!@rename($offsiteTmp, $offsitePath)) {
    @unlink($offsiteTmp);
    dailyBackupFail('Could not finalize off-PC backup copy.');
}
$expectedHash = hash('sha256', $encrypted);
$actualHash = hash_file('sha256', $offsitePath);
if ($actualHash === false || !hash_equals($expectedHash, $actualHash)) {
    dailyBackupFail('Off-PC backup copy checksum mismatch.');
}
dailyBackupLog('Off-PC copy verified: ' . $offsiteName . ' (' . strlen($encrypted) . ' bytes)');

// Retention: 14 days local, 30 days off-PC.
$removedLocal = dailyBackupPrune($backupDir, 'proars_crm_*.sql', 14);
$removedOffsite = dailyBackupPrune($offsiteDir, 'proars_crm_*.sql.gz.enc', 30);
if ($removedLocal > 0 || $removedOffsite > 0) {
    dailyBackupLog("Retention removed: local=$removedLocal offsite=$removedOffsite");
}

try {
    $result = [
        'ok' => true,
        'file' => basename($dumpFile),
        'size' => $dumpSize,
        'restore_tables' => (int)($drill['tables'] ?? 0),
        'restore_message' => $drill['message'] ?? '',
        'offsite_file' => $offsiteName,
        'offsite_sha256' => $expectedHash,
        'ran_at' => date('Y-m-d H:i:s'),
    ];
    $stmt = $pdo->prepare(
        "INSERT INTO settings (setting_key, setting_value, setting_group, updated_at)
         VALUES ('backup_daily_last', ?, 'system', NOW())
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()"
    );
    $stmt->execute([json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
} catch (Throwable $e) {
    dailyBackupLog('Warning: could not store backup_daily_last setting: ' . $e->getMessage());
}

dailyBackupLog('SUCCESS: daily backup and restore test completed.');
jobStatusRecord('daily_backup', [
    'status' => 'success',
    'started_at' => $jobStatusStartedAt,
    'finished_at' => date('Y-m-d H:i:s'),
    'duration_s' => round(microtime(true) - $jobStatusStartTime, 2),
    'exit_code' => 0,
    'message' => 'Yedek alındı, geri yükleme testi geçti ve OneDrive kopyası doğrulandı.',
    'error' => '',
    'output' => 'Restore test: ' . ($drill['message'] ?? '') . ' | Off-PC: ' . $offsiteName,
]);
exit(0);
