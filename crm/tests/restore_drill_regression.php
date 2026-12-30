<?php
/**
 * Şifreli off-PC yedekten otomatik geri yükleme tatbikatı regresyon testi.
 *
 * Geçici off-PC klasörü, geçici çalışma klasörü ve QA veritabanı kullanır;
 * gerçek off-PC yedeklerine ve gerçek status dosyalarına dokunmaz.
 *
 * Çalıştırma: php crm/tests/run_regression.php restore_drill
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'job_status.php';
require_once INCLUDES_PATH . 'backup_restore_drill.php';
require_once INCLUDES_PATH . 'backup_files.php';
require_once INCLUDES_PATH . 'backup_encrypted_restore.php';

$results = ['pass' => 0, 'fail' => 0, 'failures' => []];

function rd_check(string $name, bool $condition, string $detail = ''): void
{
    global $results;
    if ($condition) {
        $results['pass']++;
        echo "[PASS] {$name}\n";
    } else {
        $results['fail']++;
        $results['failures'][] = $name . ($detail !== '' ? ' — ' . $detail : '');
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

function rd_remove_dir(string $dir): void
{
    backupEncryptedRestoreRemoveDir($dir);
}

function rd_run_php(array $args, array $env, string $outFile, float $timeout = 60.0): array
{
    @unlink($outFile);
    $proc = proc_open(
        array_merge([PHP_BINARY], $args),
        [0 => ['pipe', 'r'], 1 => ['file', $outFile, 'w'], 2 => ['file', $outFile, 'a']],
        $pipes,
        dirname(__DIR__, 2),
        $env
    );
    if (!is_resource($proc)) {
        return [127, ''];
    }
    fclose($pipes[0]);
    $exit = null;
    $deadline = microtime(true) + $timeout;
    while (microtime(true) < $deadline) {
        $status = proc_get_status($proc);
        if (!$status['running']) {
            $exit = (int)$status['exitcode'];
            break;
        }
        usleep(50000);
    }
    if ($exit === null) {
        proc_terminate($proc, 9);
        $exit = 124;
    }
    proc_close($proc);
    return [$exit, is_file($outFile) ? (string)@file_get_contents($outFile) : ''];
}

function rd_write_dump_enc(string $path, string $sql, string $key): void
{
    $gzTmp = $path . '.gz.tmp';
    $src = fopen('php://memory', 'r+');
    fwrite($src, $sql);
    rewind($src);
    $gz = gzopen($gzTmp, 'wb9');
    if ($gz === false) {
        fclose($src);
        throw new RuntimeException('Test dump gzip failed');
    }
    while (!feof($src)) {
        $chunk = fread($src, 1048576);
        if ($chunk === false || $chunk === '') {
            break;
        }
        gzwrite($gz, $chunk);
    }
    fclose($src);
    gzclose($gz);
    backupFilesEncryptFile($gzTmp, $path, $key);
    @unlink($gzTmp);
}

function rd_write_zip(string $zipPath, array $entries): void
{
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Test zip open failed');
    }
    foreach ($entries as $name => $content) {
        $zip->addFromString($name, $content);
    }
    $zip->close();
}

$suffix = bin2hex(random_bytes(4));
$baseDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'crm_restore_drill_qa_' . $suffix;
$offsiteDir = $baseDir . DIRECTORY_SEPARATOR . 'offsite';
$badDumpDir = $baseDir . DIRECTORY_SEPARATOR . 'bad_dump';
$badArchiveDir = $baseDir . DIRECTORY_SEPARATOR . 'bad_archive';
$badZipDir = $baseDir . DIRECTORY_SEPARATOR . 'bad_zip';
$missingArchiveDir = $baseDir . DIRECTORY_SEPARATOR . 'missing_archive';
$badSqlDir = $baseDir . DIRECTORY_SEPARATOR . 'bad_sql';
$workDir = $baseDir . DIRECTORY_SEPARATOR . 'work';
$statusDir = $baseDir . DIRECTORY_SEPARATOR . 'status';
$cliStatusDir = $baseDir . DIRECTORY_SEPARATOR . 'cli_status';
$cliFailStatusDir = $baseDir . DIRECTORY_SEPARATOR . 'cli_fail_status';
$outFile = $baseDir . DIRECTORY_SEPARATOR . 'cli.out';
$key = 'qa-restore-drill-key-' . $suffix;

$savedEnv = [];
foreach (['PROARS_OFFSITE_DIR', 'PROARS_RESTORE_DRILL_DUMP', 'PROARS_RESTORE_DRILL_ARCHIVE', 'PROARS_RESTORE_DRILL_WORK_DIR', 'PROARS_MYSQL_EXE', 'ENCRYPTION_KEY', 'CRM_JOB_STATUS_DIR', 'CRM_JOB_FAILURE_ALERT_THRESHOLD'] as $envName) {
    $savedEnv[$envName] = getenv($envName);
}

try {
    foreach ([$baseDir, $offsiteDir, $badDumpDir, $badArchiveDir, $badZipDir, $missingArchiveDir, $badSqlDir, $workDir, $statusDir, $cliStatusDir, $cliFailStatusDir] as $dir) {
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
    }
    $pdo = getDBConnection();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $mysqlBin = trim((string)(getenv('CRM_MYSQL_BIN') ?: 'C:/xampp/mysql/bin/mysql.exe'));

    // Create a complete dump using mysqldump with all 122 tables from the
    // baseline schema. Fall back to the committed complete dump file when
    // mysqldump is unavailable (e.g. local Windows).
    $mysqldumpBin = trim((string)(getenv('CRM_MYSQLDUMP_BIN') ?: 'mysqldump'));
    if (basename($mysqldumpBin) === $mysqldumpBin) {
        $resolved = trim((string)@shell_exec('command -v ' . escapeshellarg($mysqldumpBin) . ' 2>/dev/null'));
        if ($resolved !== '' && is_file($resolved)) {
            $mysqldumpBin = $resolved;
        } else {
            $resolved = trim((string)@shell_exec('where ' . escapeshellarg($mysqldumpBin) . ' 2>nul'));
            if ($resolved !== '' && is_file((string)preg_split('/\r?\n/', $resolved)[0])) {
                $mysqldumpBin = (string)preg_split('/\r?\n/', $resolved)[0];
            }
        }
    }

    $sql = null;
    if (is_file($mysqldumpBin)) {
        $dbHost = trim((string)(getenv('CRM_DB_HOST') ?: '127.0.0.1'));
        $dbPort = trim((string)(getenv('CRM_DB_PORT') ?: '3306'));
        $dbName = trim((string)(getenv('CRM_DB_NAME') ?: 'proars_crm_qa'));
        $dbUser = trim((string)(getenv('CRM_DB_ADMIN_USER') ?: getenv('CRM_DB_USER') ?: 'root'));
        $dbPass = trim((string)(getenv('CRM_DB_ADMIN_PASS') ?: getenv('CRM_DB_PASS') ?: ''));
        $dumpCmd = escapeshellarg($mysqldumpBin)
            . ' --host=' . escapeshellarg($dbHost)
            . ' --port=' . escapeshellarg($dbPort)
            . ' --user=' . escapeshellarg($dbUser)
            . ' --password=' . escapeshellarg($dbPass)
            . ' --single-transaction --routines --triggers --no-tablespaces'
            . ' ' . escapeshellarg($dbName)
            . ' 2>/dev/null';
        $dumpOutput = @shell_exec($dumpCmd);
        if (is_string($dumpOutput) && trim($dumpOutput) !== '') {
            // Strip view definitions: mysqldump emits views with their original
            // definer, which may not exist in the scratch database. Views are
            // not needed for the restore drill (only base tables are checked).
            $dumpOutput = preg_replace('/\/\*!500[0-9]{2}.*?\*\//s', '', $dumpOutput);
            $dumpOutput = preg_replace('/DROP (?:TABLE|VIEW) IF EXISTS `[^`]+`\s*;\s*(?=CREATE (?:ALGORITHM|VIEW))/s', '', $dumpOutput);
            $dumpOutput = preg_replace('/CREATE (?:ALGORITHM|VIEW|OR REPLACE).*?;/s', '', $dumpOutput);
            $sql = $dumpOutput;
        }
    }
    if ($sql === null) {
        // Fall back to the committed complete dump file if mysqldump is unavailable.
        $committedDump = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'crm' . DIRECTORY_SEPARATOR . 'backup' . DIRECTORY_SEPARATOR . 'proars_crm_2026-12-29_023001.sql';
        if (is_file($committedDump)) {
            $sql = (string)file_get_contents($committedDump);
        } else {
            fwrite(STDERR, "No complete database dump available. mysqldump is required for restore_drill test.\n");
            exit(1);
        }
    }
    $dumpName = 'proars_crm_2026-12-29_023001.sql.gz.enc';
    $archiveName = 'proars_crm_files_2026-12-29_023001.zip.enc';
    rd_write_dump_enc($offsiteDir . DIRECTORY_SEPARATOR . $dumpName, $sql, $key);

    // Use an archive larger than 1 MiB to exercise multi-chunk decryption.
    $largeContent = random_bytes(1048577);
    $zipSource = $baseDir . DIRECTORY_SEPARATOR . 'source_files.zip';
    rd_write_zip($zipSource, [
        'large_file.bin' => $largeContent,
    ]);
    backupFilesEncryptFile($zipSource, $offsiteDir . DIRECTORY_SEPARATOR . $archiveName, $key);

    // Kısa son parça (1-15 bayt) da şifre çözülebilmeli.
    $tinySource = $baseDir . DIRECTORY_SEPARATOR . 'tiny.bin';
    $tinyEnc = $baseDir . DIRECTORY_SEPARATOR . 'tiny.bin.enc';
    $tinyDec = $baseDir . DIRECTORY_SEPARATOR . 'tiny.bin.dec';
    file_put_contents($tinySource, 'abc');
    backupFilesEncryptFile($tinySource, $tinyEnc, $key);
    backupEncryptedRestoreDecryptArchive($tinyEnc, $tinyDec, $key);
    rd_check('Kısa şifreli dosya arşivi parçası şifresi çözülür',
        is_file($tinyDec) && file_get_contents($tinyDec) === 'abc');

    // 1. Tanım ve ilk hatada uyarı
    $defs = jobStatusDefinitions();
    rd_check('Geri yükleme tatbikatı iş tanımı var',
        isset($defs['restore_drill'])
        && ($defs['restore_drill']['task_name'] ?? '') === 'Proars CRM Haftalik Geri Yukleme Testi'
        && (int)($defs['restore_drill']['failure_alert_threshold'] ?? 0) === 1
        && (int)($defs['restore_drill']['max_age_minutes'] ?? 0) > 0
        && in_array('restore_drill', jobStatusCoreKeys(), true),
        json_encode($defs['restore_drill'] ?? null));
    rd_check('Görev bekçisi haftalık geri yükleme görevini izler',
        str_contains((string)file_get_contents(dirname(__DIR__, 2) . '/tools/health/task_watchdog.ps1'), 'Proars CRM Haftalik Geri Yukleme Testi'));
    rd_check('Haftalık görev betiği PHP geri yükleme tatbikatını çağırır',
        str_contains((string)file_get_contents(dirname(__DIR__, 2) . '/tools/backup/restore_drill_weekly.ps1'), 'bin\\restore_drill.php')
        || str_contains((string)file_get_contents(dirname(__DIR__, 2) . '/tools/backup/restore_drill_weekly.ps1'), 'restore_drill.php'));

    putenv('CRM_JOB_STATUS_DIR=' . $statusDir);
    putenv('CRM_JOB_FAILURE_ALERT_THRESHOLD=3');
    $alerts = [];
    $okNotifier = static function (array $record, array $recipients) use (&$alerts): array {
        $alerts[] = ['record' => $record, 'recipients' => $recipients];
        return ['ok' => true, 'error' => ''];
    };
    $errorRecord = static fn(string $msg): array => [
        'status' => 'error',
        'started_at' => date('Y-m-d H:i:s'),
        'finished_at' => date('Y-m-d H:i:s'),
        'duration_s' => 1.0,
        'exit_code' => 1,
        'message' => $msg,
        'error' => $msg,
    ];
    jobStatusRecord('restore_drill', $errorRecord('Geri yükleme tatbikatı başarısız (decrypt_dump): şifre çözülemedi'), $okNotifier);
    $row = jobStatusRead('restore_drill');
    rd_check('Şifre çözme/geri yükleme hatası ilk seferde uyarı gönderir',
        count($alerts) === 1
        && (int)$row['consecutive_failures'] === 1
        && !empty($row['alert_sent_at'])
        && ($alerts[0]['record']['job_key'] ?? '') === 'restore_drill'
        && str_contains((string)($alerts[0]['record']['error'] ?? ''), 'decrypt_dump'),
        json_encode(['row' => $row, 'alerts' => $alerts], JSON_UNESCAPED_UNICODE));
    jobStatusRecord('restore_drill', [
        'status' => 'success', 'started_at' => date('Y-m-d H:i:s'), 'finished_at' => date('Y-m-d H:i:s'),
        'duration_s' => 0.5, 'exit_code' => 0, 'message' => 'Geri yükleme tatbikatı geçti.', 'error' => '',
    ], $okNotifier);
    $row = jobStatusRead('restore_drill');
    rd_check('Başarılı tatbikat uyarı durumunu temizler',
        $row['alert_sent_at'] === null && (int)$row['consecutive_failures'] === 0);

    // 2. Doğrudan fonksiyon: başarılı şifre çözme, geçici DB ve dosya geri yükleme
    $result = backupEncryptedRestoreRun($pdo, [
        'offsite_dir' => $offsiteDir,
        'encKey' => $key,
        'mysql' => $mysqlBin,
        'work_dir' => $workDir,
    ]);
    rd_check('Şifreli off-PC yedekten geçici veritabanı ve dosyalara geri yükleme geçer',
        !empty($result['ok'])
        && (int)$result['tables'] >= 3
        && (int)$result['files'] === 1
        && (int)$result['files_bytes'] === strlen($largeContent)
        && $result['dump_file'] === $dumpName
        && $result['archive_file'] === $archiveName,
        json_encode($result, JSON_UNESCAPED_UNICODE));

    // Byte-for-byte comparison of the large restored file.
    $decryptedZip2 = $baseDir . DIRECTORY_SEPARATOR . 'source_decrypted.zip';
    $extractDir2 = $baseDir . DIRECTORY_SEPARATOR . 'source_extracted';
    if (!is_dir($extractDir2)) {
        mkdir($extractDir2, 0775, true);
    }
    backupEncryptedRestoreDecryptArchive(
        $offsiteDir . DIRECTORY_SEPARATOR . $archiveName,
        $decryptedZip2,
        $key
    );
    $extracted2 = backupEncryptedRestoreExtractZip($decryptedZip2, $extractDir2);
    $restoredContent2 = (string)@file_get_contents($extractDir2 . DIRECTORY_SEPARATOR . 'large_file.bin');
    rd_check('Büyük arşiv (case 2) byte-for-byte geri yüklenir',
        $restoredContent2 === $largeContent
        && (int)$extracted2['files'] === 1
        && (int)$extracted2['bytes'] === strlen($largeContent),
        'original=' . strlen($largeContent) . ' restored=' . strlen($restoredContent2)
        . ' files=' . (int)$extracted2['files'] . ' bytes=' . (int)$extracted2['bytes']);

    $scratchCheck = $pdo->prepare('SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = ?');
    $scratchCheck->execute([(string)($result['scratch_db'] ?? '')]);
    $scratchStillThere = (int)$scratchCheck->fetchColumn();
    rd_check('Geçici veritabanı ve geçici dosya klasörü temizlenir',
        $scratchStillThere === 0 && (glob($workDir . DIRECTORY_SEPARATOR . '*') ?: []) === [],
        'scratch_db=' . ($result['scratch_db'] ?? '') . ' left=' . $scratchStillThere
        . ' work=' . json_encode(glob($workDir . DIRECTORY_SEPARATOR . '*') ?: []));

    // 3. Decryption failure (dump tampered)
    $badDump = (string)file_get_contents($offsiteDir . DIRECTORY_SEPARATOR . $dumpName);
    $badDump[strlen($badDump) - 1] = chr(ord($badDump[strlen($badDump) - 1]) ^ 0xFF);
    file_put_contents($badDumpDir . DIRECTORY_SEPARATOR . $dumpName, $badDump);
    copy($offsiteDir . DIRECTORY_SEPARATOR . $archiveName, $badDumpDir . DIRECTORY_SEPARATOR . $archiveName);
    copy($offsiteDir . DIRECTORY_SEPARATOR . $archiveName, $badArchiveDir . DIRECTORY_SEPARATOR . $archiveName);
    $resultBadDump = backupEncryptedRestoreRun($pdo, [
        'offsite_dir' => $badDumpDir,
        'encKey' => $key,
        'mysql' => $mysqlBin,
        'work_dir' => $workDir,
    ]);
    rd_check('Bozuk şifreli veritabanı yedeği şifre çözme hatası verir',
        empty($resultBadDump['ok'])
        && ($resultBadDump['error_stage'] ?? '') === 'decrypt_dump'
        && str_contains((string)$resultBadDump['message'], 'şifresi çözülemedi')
        && (glob($workDir . DIRECTORY_SEPARATOR . '*') ?: []) === [],
        json_encode($resultBadDump, JSON_UNESCAPED_UNICODE));

    // 4. Decryption failure (archive tampered)
    copy($offsiteDir . DIRECTORY_SEPARATOR . $dumpName, $badArchiveDir . DIRECTORY_SEPARATOR . $dumpName);
    $badArchive = (string)file_get_contents($offsiteDir . DIRECTORY_SEPARATOR . $archiveName);
    $badArchive[strlen($badArchive) - 1] = chr(ord($badArchive[strlen($badArchive) - 1]) ^ 0xFF);
    file_put_contents($badArchiveDir . DIRECTORY_SEPARATOR . $archiveName, $badArchive);
    $resultBadArchive = backupEncryptedRestoreRun($pdo, [
        'offsite_dir' => $badArchiveDir,
        'encKey' => $key,
        'mysql' => $mysqlBin,
        'work_dir' => $workDir,
    ]);
    rd_check('Bozuk şifreli dosya arşivi şifre çözme hatası verir',
        empty($resultBadArchive['ok'])
        && ($resultBadArchive['error_stage'] ?? '') === 'decrypt_archive'
        && str_contains((string)$resultBadArchive['message'], 'Dosya arşivi şifresi çözülemedi')
        && (glob($workDir . DIRECTORY_SEPARATOR . '*') ?: []) === [],
        json_encode($resultBadArchive, JSON_UNESCAPED_UNICODE));

    // 5. Archive is decrypted but not a valid zip
    copy($offsiteDir . DIRECTORY_SEPARATOR . $dumpName, $badZipDir . DIRECTORY_SEPARATOR . $dumpName);
    $notZip = $baseDir . DIRECTORY_SEPARATOR . 'notzip.txt';
    file_put_contents($notZip, 'this is not a zip archive');
    backupFilesEncryptFile($notZip, $badZipDir . DIRECTORY_SEPARATOR . $archiveName, $key);
    $resultBadZip = backupEncryptedRestoreRun($pdo, [
        'offsite_dir' => $badZipDir,
        'encKey' => $key,
        'mysql' => $mysqlBin,
        'work_dir' => $workDir,
    ]);
    rd_check('Çözülen dosya arşivi geçerli zip değilse geri yükleme hatası verir',
        empty($resultBadZip['ok'])
        && ($resultBadZip['error_stage'] ?? '') === 'restore_files'
        && str_contains((string)$resultBadZip['message'], 'Dosya arşivi geri yüklenemedi')
        && (glob($workDir . DIRECTORY_SEPARATOR . '*') ?: []) === [],
        json_encode($resultBadZip, JSON_UNESCAPED_UNICODE));

    // 6. Missing archive is now OK (archive is optional)
    copy($offsiteDir . DIRECTORY_SEPARATOR . $dumpName, $missingArchiveDir . DIRECTORY_SEPARATOR . $dumpName);
    $resultMissing = backupEncryptedRestoreRun($pdo, [
        'offsite_dir' => $missingArchiveDir,
        'encKey' => $key,
        'mysql' => $mysqlBin,
        'work_dir' => $workDir,
    ]);
    rd_check('Off-PC dosya arşivi yoksa tatbikat yine de geçer (arşiv isteğe bağlı)',
        !empty($resultMissing['ok'])
        && ($resultMissing['archive_file'] ?? '') === '',
        json_encode($resultMissing, JSON_UNESCAPED_UNICODE));

    // 7. Decrypted dump is not valid SQL
    rd_write_dump_enc($badSqlDir . DIRECTORY_SEPARATOR . $dumpName, str_repeat('not sql data ', 20), $key);
    copy($offsiteDir . DIRECTORY_SEPARATOR . $archiveName, $badSqlDir . DIRECTORY_SEPARATOR . $archiveName);
    $resultBadSql = backupEncryptedRestoreRun($pdo, [
        'offsite_dir' => $badSqlDir,
        'encKey' => $key,
        'mysql' => $mysqlBin,
        'work_dir' => $workDir,
    ]);
    rd_check('Çözülen veritabanı dökümü geçersizse tatbikat hata verir',
        empty($resultBadSql['ok'])
        && ($resultBadSql['error_stage'] ?? '') === 'dump_validation'
        && str_contains((string)$resultBadSql['message'], 'geçersiz'),
        json_encode($resultBadSql, JSON_UNESCAPED_UNICODE));

    // 8. CLI success path
    $baseEnv = getenv() ?: [];
    $successEnv = array_merge($baseEnv, [
        'PROARS_OFFSITE_DIR' => $offsiteDir,
        'ENCRYPTION_KEY' => $key,
        'PROARS_MYSQL_EXE' => $mysqlBin,
        'PROARS_RESTORE_DRILL_WORK_DIR' => $workDir,
        'CRM_JOB_STATUS_DIR' => $cliStatusDir,
        'CRM_JOB_FAILURE_ALERT_THRESHOLD' => '3',
    ]);
    $repoRoot = dirname(__DIR__, 2);
    [$cliExit, $cliOut] = rd_run_php([$repoRoot . '/bin/restore_drill.php'], $successEnv, $outFile);
    $cliRow = jobStatusRead('restore_drill');
    rd_check('CLI tatbikatı başarıyla çalışır ve iş durumunu kaydeder',
        $cliExit === 0
        && is_array($cliRow)
        && ($cliRow['status'] ?? '') === 'success'
        && (int)($cliRow['exit_code'] ?? -1) === 0
        && str_contains((string)($cliRow['message'] ?? ''), 'geçti')
        && str_contains($cliOut, 'geçti'),
        'exit=' . var_export($cliExit, true) . ' out=' . $cliOut . ' row=' . json_encode($cliRow, JSON_UNESCAPED_UNICODE));

    // 9. CLI failure path: no e-mail in test, verify error status and nonzero exit
    putenv('CRM_JOB_STATUS_DIR=' . $cliFailStatusDir);
    $failEnv = array_merge($baseEnv, [
        'PROARS_OFFSITE_DIR' => $badDumpDir,
        'ENCRYPTION_KEY' => $key,
        'PROARS_MYSQL_EXE' => $mysqlBin,
        'PROARS_RESTORE_DRILL_WORK_DIR' => $workDir,
        'CRM_JOB_STATUS_DIR' => $cliFailStatusDir,
        'CRM_JOB_FAILURE_ALERT_THRESHOLD' => '0',
    ]);
    [$cliFailExit, $cliFailOut] = rd_run_php([$repoRoot . '/bin/restore_drill.php'], $failEnv, $outFile);
    $cliFailRow = jobStatusRead('restore_drill');
    rd_check('CLI tatbikatı şifre çözme hatasında 1 kodu ve hata durumu kaydeder',
        $cliFailExit === 1
        && is_array($cliFailRow)
        && ($cliFailRow['status'] ?? '') === 'error'
        && (int)($cliFailRow['exit_code'] ?? 0) === 1
        && str_contains((string)($cliFailRow['error'] ?? ''), 'decrypt_dump')
        && str_contains((string)($cliFailRow['error'] ?? ''), 'şifre')
        && str_contains($cliFailOut, 'başarısız'),
        'exit=' . var_export($cliFailExit, true) . ' out=' . $cliFailOut . ' row=' . json_encode($cliFailRow, JSON_UNESCAPED_UNICODE));
    // 10. End-to-end: zip larger than 1 MiB, multi-chunk encryption round-trip,
    //     byte-for-byte comparison of restored files.
    $largeOffsiteDir = $baseDir . DIRECTORY_SEPARATOR . 'large_offsite';
    $largeWorkDir = $baseDir . DIRECTORY_SEPARATOR . 'large_work';
    $largeStatusDir = $baseDir . DIRECTORY_SEPARATOR . 'large_status';
    foreach ([$largeOffsiteDir, $largeWorkDir, $largeStatusDir] as $d) {
        if (!is_dir($d)) {
            mkdir($d, 0775, true);
        }
    }
    $largeContent = random_bytes(1048577); // just over 1 MiB
    $smallContent = 'small file content for verification';
    $largeZipSource = $baseDir . DIRECTORY_SEPARATOR . 'large_source.zip';
    rd_write_zip($largeZipSource, [
        'large_file.bin' => $largeContent,
        'small_file.txt' => $smallContent,
        'nested/dir/file.txt' => 'nested content',
    ]);
    $largeDumpName = 'proars_crm_large_001.sql.gz.enc';
    $largeArchiveName = 'proars_crm_large_files_001.zip.enc';
    rd_write_dump_enc($largeOffsiteDir . DIRECTORY_SEPARATOR . $largeDumpName, $sql, $key);
    backupFilesEncryptFile($largeZipSource, $largeOffsiteDir . DIRECTORY_SEPARATOR . $largeArchiveName, $key);

    $largeEnv = array_merge($baseEnv, [
        'PROARS_OFFSITE_DIR' => $largeOffsiteDir,
        'ENCRYPTION_KEY' => $key,
        'PROARS_MYSQL_EXE' => $mysqlBin,
        'PROARS_RESTORE_DRILL_WORK_DIR' => $largeWorkDir,
        'CRM_JOB_STATUS_DIR' => $largeStatusDir,
        'CRM_JOB_FAILURE_ALERT_THRESHOLD' => '3',
    ]);
    [$largeExit, $largeOut] = rd_run_php([$repoRoot . '/bin/restore_drill.php'], $largeEnv, $outFile);
    putenv('CRM_JOB_STATUS_DIR=' . $largeStatusDir);
    $largeRow = jobStatusRead('restore_drill');
    rd_check('CLI tatbikatı büyük zip (>1 MiB) ile başarıyla çalışır',
        $largeExit === 0
        && is_array($largeRow)
        && ($largeRow['status'] ?? '') === 'success',
        'exit=' . var_export($largeExit, true) . ' out=' . $largeOut);

    // Byte-for-byte comparison: independently decrypt and extract.
    $decryptedZip = $baseDir . DIRECTORY_SEPARATOR . 'large_decrypted.zip';
    $extractDir = $baseDir . DIRECTORY_SEPARATOR . 'large_extracted';
    if (!is_dir($extractDir)) {
        mkdir($extractDir, 0775, true);
    }
    backupEncryptedRestoreDecryptArchive(
        $largeOffsiteDir . DIRECTORY_SEPARATOR . $largeArchiveName,
        $decryptedZip,
        $key
    );
    $extracted = backupEncryptedRestoreExtractZip($decryptedZip, $extractDir);
    // Verify every extracted file matches the original zip contents.
    $originalZip = new ZipArchive();
    $zipOpened = $originalZip->open($largeZipSource) === true;
    $allMatch = $zipOpened && (int)$extracted['files'] === $originalZip->numFiles;
    $totalBytes = 0;
    if ($zipOpened) {
        for ($i = 0; $i < $originalZip->numFiles; $i++) {
            $name = $originalZip->getNameIndex($i);
            if ($name === false || substr($name, -1) === '/') {
                continue;
            }
            $origData = $originalZip->getFromIndex($i);
            $extractedPath = $extractDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $name);
            $restoredData = is_file($extractedPath) ? (string)@file_get_contents($extractedPath) : null;
            if ($restoredData !== $origData) {
                $allMatch = false;
            }
            $totalBytes += strlen((string)$origData);
        }
        $originalZip->close();
    }
    $largeFileRestored = (string)@file_get_contents($extractDir . DIRECTORY_SEPARATOR . 'large_file.bin');
    rd_check('Büyük zip (>1 MiB) tüm dosyalar byte-for-byte geri yüklenir',
        $allMatch
        && $largeFileRestored === $largeContent
        && (int)$extracted['files'] === 3
        && (int)$extracted['bytes'] === $totalBytes,
        'allMatch=' . var_export($allMatch, true)
        . ' largeMatch=' . var_export($largeFileRestored === $largeContent, true)
        . ' files=' . (int)$extracted['files'] . ' bytes=' . (int)$extracted['bytes'] . ' totalBytes=' . $totalBytes);

} catch (Throwable $e) {
    echo "[FAIL] Test çalıştırma hatası — " . $e->getMessage() . "\n";
    $results['fail']++;
    $results['failures'][] = 'Test çalıştırma hatası: ' . $e->getMessage();
} finally {
    foreach ($savedEnv as $envName => $oldValue) {
        if ($oldValue === false) {
            putenv($envName);
        } else {
            putenv($envName . '=' . $oldValue);
        }
    }
    rd_remove_dir($baseDir);
}

echo "\nSonuç: {$results['pass']} geçti, {$results['fail']} başarısız.\n";
if ($results['fail'] > 0) {
    foreach ($results['failures'] as $failure) {
        echo " - {$failure}\n";
    }
    exit(1);
}
exit(0);
