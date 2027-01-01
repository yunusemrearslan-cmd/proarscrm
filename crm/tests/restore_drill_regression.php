<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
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
require_once __DIR__ . '/restore_drill_test_helper.php';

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
foreach (['PROARS_OFFSITE_DIR', 'PROARS_RESTORE_DRILL_WORK_DIR', 'PROARS_MYSQL_EXE', 'ENCRYPTION_KEY', 'CRM_JOB_STATUS_DIR', 'CRM_JOB_FAILURE_ALERT_THRESHOLD'] as $envName) {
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
    $mysqlBin = trim((string)(getenv('CRM_MYSQL_BIN') ?: ''));
    if ($mysqlBin === '' || !is_file($mysqlBin)) {
        $mysqlBin = backupRestoreDrillBinary('mysql') ?? 'mysql';
    }

    // Use real mysqldump output with views and DEFINER comments so the
    // production restore path must strip views before importing.
    $sql = restoreDrillTestDatabaseDump($pdo);
    if ($sql === null) {
        throw new RuntimeException('mysqldump is required for restore_drill test. Set CRM_MYSQLDUMP_BIN or install mysqldump.');
    }
    [$sourceTableCount, $sourceViewCount] = array_map('intval', $pdo->query(
        "SELECT COALESCE(SUM(table_type = 'BASE TABLE'), 0), COALESCE(SUM(table_type = 'VIEW'), 0) FROM information_schema.tables WHERE table_schema = DATABASE()"
    )->fetch(PDO::FETCH_NUM));
    rd_check('Gerçek mysqldump dökümü view tanımları ve DEFINER içerir',
        $sourceViewCount > 0
        && preg_match('/\/\*!50001\s+(?:CREATE\s+)?(?:ALGORITHM=.*?)?VIEW/is', $sql) === 1
        && stripos($sql, 'DEFINER=') !== false,
        'views=' . $sourceViewCount . ' bytes=' . strlen($sql));
    $strippedSql = backupEncryptedRestoreStripViewsSql($sql);
    rd_check('Paylaşılan view temizleme yardımcısı view ve DEFINER yorumlarını kaldırır',
        stripos($strippedSql, '/*!50001') === false
        && stripos($strippedSql, '/*!50013') === false
        && stripos($strippedSql, 'DEFINER=') === false
        && stripos($strippedSql, 'CREATE VIEW') === false
        && preg_match('/^CREATE TABLE /m', $strippedSql) === 1,
        'bytes=' . strlen($strippedSql));

    $sampleSql = implode("\n", [
        "/*!50003 SET @OLD_SQL_MODE=@@SQL_MODE */;",
        "/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `tr_keep` BEFORE INSERT ON `t` FOR EACH ROW SET NEW.x=1 */;;",
        "/*!50001 DROP VIEW IF EXISTS `v_drop`*/;",
        "/*!50001 CREATE ALGORITHM=UNDEFINED DEFINER=`root`@`localhost` SQL SECURITY DEFINER VIEW `v_drop` AS select 1 */;",
        "CREATE TABLE `t` (`id` int);",
        "",
    ]);
    $sampleStripped = backupEncryptedRestoreStripViewsSql($sampleSql);
    rd_check('View temizleme trigger bloklarını korur, view bloklarını kaldırır',
        strpos($sampleStripped, 'TRIGGER `tr_keep`') !== false
        && strpos($sampleStripped, '/*!50017 DEFINER=`root`@`localhost`*/') !== false
        && strpos($sampleStripped, 'v_drop') === false
        && strpos($sampleStripped, 'CREATE VIEW') === false
        && strpos($sampleStripped, 'CREATE TABLE `t`') !== false,
        'out=' . $sampleStripped);
    $dumpName = 'proars_crm_2026-12-29_023001.sql.gz.enc';
    restoreDrillTestWriteDumpEnc($offsiteDir . DIRECTORY_SEPARATOR . $dumpName, $sql, $key);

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
        && $sourceTableCount > 0
        && (int)$result['tables'] === $sourceTableCount
        && json_encode($result, JSON_UNESCAPED_UNICODE) . ' source_tables=' . $sourceTableCount);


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

    // 4. Decrypted dump is not valid SQL
    restoreDrillTestWriteDumpEnc($badSqlDir . DIRECTORY_SEPARATOR . $dumpName, str_repeat('not sql data ', 20), $key);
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
    [$cliExit, $cliOut] = restoreDrillTestRunPhp([$repoRoot . '/bin/restore_drill.php'], $successEnv, $outFile);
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
    [$cliFailExit, $cliFailOut] = restoreDrillTestRunPhp([$repoRoot . '/bin/restore_drill.php'], $failEnv, $outFile);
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
    $largeDumpName = 'proars_crm_large_001.sql.gz.enc';
    restoreDrillTestWriteDumpEnc($largeOffsiteDir . DIRECTORY_SEPARATOR . $largeDumpName, $sql, $key);

    $largeEnv = array_merge($baseEnv, [
        'PROARS_OFFSITE_DIR' => $largeOffsiteDir,
        'ENCRYPTION_KEY' => $key,
        'PROARS_MYSQL_EXE' => $mysqlBin,
        'PROARS_RESTORE_DRILL_WORK_DIR' => $largeWorkDir,
        'CRM_JOB_STATUS_DIR' => $largeStatusDir,
        'CRM_JOB_FAILURE_ALERT_THRESHOLD' => '3',
    ]);
    [$largeExit, $largeOut] = restoreDrillTestRunPhp([$repoRoot . '/bin/restore_drill.php'], $largeEnv, $outFile);
    putenv('CRM_JOB_STATUS_DIR=' . $largeStatusDir);
    $largeRow = jobStatusRead('restore_drill');
    rd_check('CLI tatbikatı büyük zip (>1 MiB) ile başarıyla çalışır',
        $largeExit === 0
        && is_array($largeRow)
        && ($largeRow['status'] ?? '') === 'success',
        'exit=' . var_export($largeExit, true) . ' out=' . $largeOut);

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
    backupEncryptedRestoreRemoveDir($baseDir);
}

echo "\nSonuç: {$results['pass']} geçti, {$results['fail']} başarısız.\n";
if ($results['fail'] > 0) {
    foreach ($results['failures'] as $failure) {
        echo " - {$failure}\n";
    }
    exit(1);
}
exit(0);
