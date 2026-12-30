<?php
/**
 * Proars CRM - daily MariaDB backup with off-PC copy and restore test.
 *
 * Steps:
 *   1. Dump the database to crm/backup/proars_crm_<timestamp>.sql
 *   2. Restore the dump into a temporary database and verify core tables
 *   3. Copy the application files with robocopy to the staging folder, then archive that folder to crm/backup/proars_crm_files_<timestamp>.zip
 *   4. Encrypt the dump and the file archive, then copy both to the off-PC folder
 *      (PROARS_OFFSITE_DIR, else the first line of ~/.proars/offsite.txt)
 *   5. Apply retention to local and off-PC dump and archive files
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
require_once __DIR__ . '/../crm/includes/restore_seed.php';
require_once __DIR__ . '/../crm/includes/backup_restore_drill.php';
require_once __DIR__ . '/../crm/includes/backup_files.php';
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

function dailyBackupOffsiteDir(): string
{
    $dir = trim((string)getenv('PROARS_OFFSITE_DIR'));
    if ($dir === '') {
        $home = getenv('USERPROFILE') ?: getenv('HOME');
        $cfg = (string)$home . DIRECTORY_SEPARATOR . '.proars' . DIRECTORY_SEPARATOR . 'offsite.txt';
        if (is_file($cfg)) {
            $lines = file($cfg, FILE_IGNORE_NEW_LINES);
            if ($lines !== false && isset($lines[0]) && trim((string)$lines[0]) !== '') {
                $dir = trim((string)$lines[0]);
            }
        }
    }
    if ($dir === '') {
        return '';
    }
    if (preg_match('/^[Cc]:/', $dir)) {
        dailyBackupFail('Offsite path must not be on drive C: ' . $dir);
    }
    return rtrim($dir, '\/');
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

// Keep core reference data in the backup source before dumping.
try {
    $seedResult = restoreSeedDatabase($pdo);
} catch (Throwable $e) {
    dailyBackupFail('Reference data seed failed: ' . $e->getMessage());
}
$seedTotals = $seedResult['totals'];
if ($seedTotals['app_modules'] < 1 || $seedTotals['quote_statuses'] < 1
    || $seedTotals['settings'] < 1 || $seedTotals['active_admins'] < 1) {
    dailyBackupFail('Backup source is missing core reference data.');
}
dailyBackupLog('Reference data ensured: app_modules=' . $seedTotals['app_modules']
    . ', quote_statuses=' . $seedTotals['quote_statuses']
    . ', settings=' . $seedTotals['settings']
    . ', active_admins=' . $seedTotals['active_admins']);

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
$dumpSize = (int)filesize($dumpFile);
dailyBackupLog('Dump sanitized: definer=' . (int)$definers . " ($dumpSize bytes)");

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

$filesSource = backupFilesDefaultSource();

// Copy the web files with robocopy into the staging folder first.
$robocopyRoot = 'C:\Users\yunemar\backups\crm_daily';
$robocopyStage = $robocopyRoot . DIRECTORY_SEPARATOR . '.work' . DIRECTORY_SEPARATOR . date('Ymd-His');
$robocopyDest = $robocopyStage . DIRECTORY_SEPARATOR . 'files';
if (!is_dir($robocopyStage) && !mkdir($robocopyStage, 0755, true) && !is_dir($robocopyStage)) {
    dailyBackupFail('Cannot create robocopy stage directory: ' . $robocopyStage);
}
$robocopyCommand = 'robocopy.exe '
    . escapeshellarg($filesSource) . ' '
    . escapeshellarg($robocopyDest) . ' '
    . '/E /R:1 /W:1 /NFL /NDL /NJH /NJS /NP '
    . '/XD '
    . escapeshellarg("$filesSource\crm\backup") . ' '
    . escapeshellarg("$filesSource\crm\logs") . ' '
    . escapeshellarg("$filesSource\crm\tmp") . ' '
    . escapeshellarg("$filesSource\crm\storage\tmp") . ' '
    . escapeshellarg("$filesSource\.git");
$robocopyOutput = [];
$robocopyExitCode = 0;
exec($robocopyCommand, $robocopyOutput, $robocopyExitCode);
if ($robocopyExitCode >= 8) {
    dailyBackupFail('File copy failed (robocopy code ' . $robocopyExitCode . ').');
}
if (!is_dir($robocopyDest)) {
    dailyBackupFail('Robocopy staging folder is missing: ' . $robocopyDest);
}

// File archive, using the robocopy staging folder as the source.
$filesZip = $backupDir . '/proars_crm_files_' . $stamp . '.zip';
dailyBackupLog('File archive source: ' . $robocopyDest);
try {
    $archive = backupFilesArchive($robocopyDest, $filesZip);
} catch (Throwable $e) {
    @unlink($filesZip);
    dailyBackupFail('File archive failed: ' . $e->getMessage());
}
dailyBackupLog('File archive written: ' . basename($filesZip) . ' (' . $archive['files'] . ' files, ' . $archive['bytes'] . ' bytes)');

// Off-PC copy: skip the whole step with a warning when no offsite path is set.
$offsiteDir = dailyBackupOffsiteDir();
$offsiteSkipped = $offsiteDir === '';
$offsiteName = '';
$expectedHash = '';
$filesOffsiteName = '';
$filesHash = '';
if ($offsiteSkipped) {
    dailyBackupLog('WARN: Offsite path is not set (set PROARS_OFFSITE_DIR or the first line of ~/.proars/offsite.txt); off-PC copy skipped.');
} else {
    $encKey = appEncryptionKey();
    if ($encKey === '') {
        dailyBackupFail('encryption_key is missing (set ENCRYPTION_KEY or config/secrets.php).');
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
    $expectedHash = hash('sha256', $encrypted);
    try {
        backupFilesPublish($offsiteTmp, $offsitePath, $expectedHash);
    } catch (Throwable $e) {
        dailyBackupFail('Off-PC backup copy failed: ' . $e->getMessage());
    }
    dailyBackupLog('Off-PC copy verified: ' . $offsiteName . ' (' . strlen($encrypted) . ' bytes)');

    // Off-PC copy of the file archive.
    $filesOffsiteName = basename($filesZip) . '.enc';
    $filesOffsitePath = $offsiteDir . DIRECTORY_SEPARATOR . $filesOffsiteName;
    $filesOffsiteTmp = $filesOffsitePath . '.tmp';
    try {
        $filesHash = backupFilesEncryptFile($filesZip, $filesOffsiteTmp, $encKey);
    } catch (Throwable $e) {
        @unlink($filesOffsiteTmp);
        dailyBackupFail('Could not encrypt the file archive: ' . $e->getMessage());
    }
    try {
        backupFilesPublish($filesOffsiteTmp, $filesOffsitePath, $filesHash);
    } catch (Throwable $e) {
        dailyBackupFail('Off-PC file archive copy failed: ' . $e->getMessage());
    }
    dailyBackupLog('Off-PC file archive verified: ' . $filesOffsiteName . ' (' . (int)filesize($filesOffsitePath) . ' bytes)');
}

// Retention: 14 days local, for the dump and the file archive.
$removedLocal = dailyBackupPrune($backupDir, 'proars_crm_*.sql', 14)
    + dailyBackupPrune($backupDir, 'proars_crm_files_*.zip', 14);

// Retention: 30 days off-PC, for the dump and the file archive.
$removedOffsite = 0;
if (!$offsiteSkipped) {
    $removedOffsite = dailyBackupPrune($offsiteDir, 'proars_crm_*.sql.gz.enc', 30)
        + dailyBackupPrune($offsiteDir, 'proars_crm_files_*.zip.enc', 30);
}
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
        'files_file' => basename($filesZip),
        'files_count' => (int)$archive['files'],
        'files_bytes' => (int)$archive['bytes'],
        'files_offsite_file' => $filesOffsiteName,
        'files_offsite_sha256' => $filesHash,
        'offsite_skipped' => $offsiteSkipped,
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
    'message' => 'Yedek alındı (veritabanı + dosyalar), geri yükleme testi geçti ve '
        . ($offsiteSkipped ? 'offsite kopyası atlandı (konum tanımlı değil).' : 'offsite kopyaları doğrulandı.'),
    'error' => '',
    'output' => 'Restore test: ' . ($drill['message'] ?? '')
        . ' | Off-PC: ' . ($offsiteSkipped ? 'atlandı' : $offsiteName . ' + ' . $filesOffsiteName),
]);
exit(0);
