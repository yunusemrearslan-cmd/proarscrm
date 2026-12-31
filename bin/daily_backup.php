<?php
/**
 * Proars CRM - daily MariaDB backup with off-PC copy and restore test.
 *
 * Steps:
 *   1. Dump the database to crm/backup/proars_crm_<timestamp>.sql
 *   2. Restore the dump into a temporary database and verify core tables
 *   3. Copy the application files with robocopy to the staging folder (retained under .work)
 *   4. Encrypt the dump and copy it to the off-PC folder, or skip with a warning
 *      when no off-PC path is set (PROARS_OFFSITE_DIR, else the first line of
 *      ~/.proars/offsite.txt)
 *   5. Apply retention to local and off-PC dump files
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
require_once __DIR__ . '/../crm/includes/backup_encrypted_restore.php';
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
    $dir = backupEncryptedRestoreOffsiteDir();
    if ($dir === '') {
        return '';
    }
    // reject C: drives (existing behavior)
    if (preg_match('/^[Cc]:/', $dir)) {
        dailyBackupFail('Offsite path must not be on drive C: ' . $dir);
    }
    // new: if the off-PC directory does not exist, treat as if no
    // off-PC path is set (skip with warning)
    if (!is_dir($dir)) {
        dailyBackupLog('WARN: Off-PC backup folder does not exist: ' . $dir . '; off-PC copy skipped.');
        return '';
    }
    return $dir;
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
// Stream the file line by line to avoid loading the whole dump into memory.
$tmpSanitized = $dumpFile . '.sanitized';
$in = @fopen($dumpFile, 'r');
$out = @fopen($tmpSanitized, 'w');
if ($in === false || $out === false) {
    if (is_resource($in)) { fclose($in); }
    if (is_resource($out)) { fclose($out); }
    @unlink($tmpSanitized);
    dailyBackupFail('Could not open the dump for sanitizing.');
}
$definers = 0;
while (($line = fgets($in)) !== false) {
    $cleaned = preg_replace('/\/\*!5001[37] DEFINER=`[^`]*`@`[^`]*`(?: SQL SECURITY DEFINER )?\*\//', '', $line, -1, $count);
    if ($cleaned === null) {
        fclose($in);
        fclose($out);
        @unlink($tmpSanitized);
        dailyBackupFail('Could not sanitize DEFINER clauses in the dump.');
    }
    $definers += $count;
    fwrite($out, $cleaned);
}
fclose($in);
fclose($out);
if (!@rename($tmpSanitized, $dumpFile)) {
    @unlink($tmpSanitized);
    dailyBackupFail('Could not replace the sanitized dump.');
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
$robocopyRoot = getenv('PROARS_BACKUP_STAGE_ROOT') ?: 'C:\Users\yunemar\backups\crm_daily';
$robocopyStage = $robocopyRoot . DIRECTORY_SEPARATOR . '.work' . DIRECTORY_SEPARATOR . date('Ymd-His');
$robocopyDest = $robocopyStage . DIRECTORY_SEPARATOR . 'files';
if (!is_dir($robocopyStage) && !mkdir($robocopyStage, 0755, true) && !is_dir($robocopyStage)) {
    dailyBackupFail('Cannot create robocopy stage directory: ' . $robocopyStage);
}
// Robocopy excludes 3 folders to prevent recursion and protect system folders.
// Excluded: crm/backup, crm/logs, .git
// These are always excluded; other folders (crm/tmp, crm/storage/tmp) are handled separately.
$robocopyCommand = 'robocopy.exe '
    . escapeshellarg($filesSource) . ' '
    . escapeshellarg($robocopyDest) . ' '
    . '/E /R:1 /W:1 /NFL /NDL /NJH /NJS /NP '
    . '/XD '
    . escapeshellarg("$filesSource\\crm\\backup") . ' '
    . escapeshellarg("$filesSource\\crm\\logs") . ' '
    . escapeshellarg("$filesSource\\.git");
$robocopyOutput = [];
$robocopyExitCode = 0;
exec($robocopyCommand, $robocopyOutput, $robocopyExitCode);
if ($robocopyExitCode >= 8) {
    dailyBackupFail('File copy failed (robocopy code ' . $robocopyExitCode . ').');
}
if (!is_dir($robocopyDest)) {
    dailyBackupFail('Robocopy staging folder is missing: ' . $robocopyDest);
}

// Web files are kept in the robocopy staging folder for retention.
dailyBackupLog('Web files staged: ' . $robocopyDest);

// Retention: keep the newest .work copy and the current stamp; remove older ones.
$workRoot = $robocopyRoot . DIRECTORY_SEPARATOR . '.work';
if (is_dir($workRoot)) {
    $entries = glob($workRoot . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [];
    // Sort by directory name descending so the newest (highest timestamp) comes first.
    rsort($entries, SORT_STRING);
    $currentStamp = basename($robocopyStage);
    $kept = 0;
    foreach ($entries as $entry) {
        $name = basename($entry);
        // Always keep the current stamp and the newest entry.
        if ($name === $currentStamp || $kept === 0) {
            $kept++;
            continue;
        }
        $rmCmd = PHP_OS_FAMILY === 'Windows'
            ? 'rmdir /s /q "' . $entry . '"'
            : 'rm -rf ' . escapeshellarg($entry);
        exec($rmCmd);
    }
}

// Off-PC copy: skip the whole step with a warning when no off-PC path is set.
$offsiteDir = dailyBackupOffsiteDir();
$offsiteName = '';
$expectedHash = '';
$offsiteSkipped = false;
if ($offsiteDir === '') {
    dailyBackupLog('WARN: Offsite path is not set (set PROARS_OFFSITE_DIR or the first line of ~/.proars/offsite.txt); off-PC copy skipped.');
    $offsiteSkipped = true;
} elseif (!is_dir($offsiteDir) && (!@mkdir($offsiteDir, 0755, true) || !is_dir($offsiteDir))) {
    dailyBackupLog('WARN: Off-PC backup folder is unreachable or cannot be created: ' . $offsiteDir . '; off-PC copy skipped.');
    $offsiteSkipped = true;
} elseif (is_dir($offsiteDir) && !is_writable($offsiteDir)) {
    dailyBackupLog('WARN: Off-PC backup folder is not writable: ' . $offsiteDir . '; off-PC copy skipped.');
    $offsiteSkipped = true;
}

if (!$offsiteSkipped) {
    $encKey = (string)appSecret('encryption_key', '');
    if ($encKey === '') {
        dailyBackupFail('encryption_key is missing (set ENCRYPTION_KEY or config/secrets.php).');
    }

    // Stream: gzip the sanitized dump to a temp file, then encrypt with
    // chunked AES-256-GCM (PROARSBAK2) so large dumps do not fill memory.
    $gzFile = $dumpFile . '.gz.tmp';
    $src = @fopen($dumpFile, 'r');
    $gz = @gzopen($gzFile, 'wb9');
    if ($src === false || $gz === false) {
        if (is_resource($src)) { fclose($src); }
        if ($gz !== false) { gzclose($gz); }
        @unlink($gzFile);
        dailyBackupFail('Could not open streams for gzip compression.');
    }
    while (!feof($src)) {
        $chunk = fread($src, 1048576);
        if ($chunk === false) {
            fclose($src);
            gzclose($gz);
            @unlink($gzFile);
            dailyBackupFail('Could not read the dump for compression.');
        }
        if (gzwrite($gz, $chunk) === false) {
            fclose($src);
            gzclose($gz);
            @unlink($gzFile);
            dailyBackupFail('Could not compress the SQL dump.');
        }
    }
    fclose($src);
    gzclose($gz);

    $offsiteName = basename($dumpFile) . '.gz.enc';
    $offsitePath = $offsiteDir . DIRECTORY_SEPARATOR . $offsiteName;
    $offsiteTmp = $offsitePath . '.tmp';
    try {
        $expectedHash = backupFilesEncryptFile($gzFile, $offsiteTmp, $encKey);
    } catch (Throwable $e) {
        @unlink($gzFile);
        @unlink($offsiteTmp);
        dailyBackupFail('Could not encrypt the backup for the off-PC copy: ' . $e->getMessage());
    }
    @unlink($gzFile);
    try {
        backupFilesPublish($offsiteTmp, $offsitePath, $expectedHash);
    } catch (Throwable $e) {
        dailyBackupFail('Off-PC backup copy failed: ' . $e->getMessage());
    }
    dailyBackupLog('Off-PC copy verified: ' . $offsiteName . ' (' . (int)filesize($offsitePath) . ' bytes)');

}

// Retention: 14 days local, for the dump only.
$removedLocal = dailyBackupPrune($backupDir, 'proars_crm_*.sql', 14);

// Retention: 30 days off-PC, for the dump only.
$removedOffsite = 0;
if (!$offsiteSkipped) {
    $removedOffsite = dailyBackupPrune($offsiteDir, 'proars_crm_*.sql.gz.enc', 30);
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
        . ($offsiteSkipped ? 'offsite kopyası atlandı.' : 'offsite kopyaları doğrulandı.'),
    'error' => '',
    'output' => 'Restore test: ' . ($drill['message'] ?? '')
        . ' | Off-PC: ' . ($offsiteSkipped ? 'atlandı' : $offsiteName),
]);
exit(0);
