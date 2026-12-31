<?php
/**
 * End-to-end restore_drill test for multi-chunk PROARSBAK2 archive > 1 MiB.
 *
 * Builds an encrypted off-PC backup containing a PROARSBAK2 archive larger
 * than 1 MiB, runs bin/restore_drill.php, and verifies that every restored
 * file matches the original byte-for-byte.
 *
 * Kullanım: php crm/tests/run_regression.php restore_drill_large_archive
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'backup_restore_drill.php';
require_once INCLUDES_PATH . 'backup_files.php';
require_once INCLUDES_PATH . 'backup_encrypted_restore.php';

$results = ['pass' => 0, 'fail' => 0, 'failures' => []];

function rdla_check(string $name, bool $condition, string $detail = ''): void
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

function rdla_run_php(array $args, array $env, string $outFile, float $timeout = 120.0): array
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

function rdla_write_zip(string $zipPath, array $entries): void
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

function rdla_write_dump_enc(string $path, string $sql, string $key): void
{
    $gzTmp = $path . '.gz.tmp';
    $gzip = gzencode($sql, 9);
    if ($gzip === false || file_put_contents($gzTmp, $gzip) === false) {
        throw new RuntimeException('Test dump gzip failed');
    }
    try {
        backupFilesEncryptFile($gzTmp, $path, $key);
    } finally {
        @unlink($gzTmp);
    }
}

$suffix = bin2hex(random_bytes(4));
$baseDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'crm_restore_large_qa_' . $suffix;
$offsiteDir = $baseDir . DIRECTORY_SEPARATOR . 'offsite';
$workDir = $baseDir . DIRECTORY_SEPARATOR . 'work';
$statusDir = $baseDir . DIRECTORY_SEPARATOR . 'status';
$outFile = $baseDir . DIRECTORY_SEPARATOR . 'cli.out';
$key = 'qa-restore-large-key-' . $suffix;

$savedEnv = [];
foreach (['PROARS_OFFSITE_DIR', 'PROARS_RESTORE_DRILL_WORK_DIR', 'PROARS_MYSQL_EXE', 'ENCRYPTION_KEY', 'CRM_JOB_STATUS_DIR', 'CRM_JOB_FAILURE_ALERT_THRESHOLD'] as $envName) {
    $savedEnv[$envName] = getenv($envName);
}

try {
    foreach ([$baseDir, $offsiteDir, $workDir, $statusDir] as $dir) {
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

    // Build a SQL dump from mysqldump or fall back to committed dump.
    $mysqldumpBin = trim((string)(getenv('CRM_MYSQLDUMP_BIN') ?: ''));
    if ($mysqldumpBin === '' || !is_file($mysqldumpBin)) {
        $mysqldumpBin = backupRestoreDrillBinary('mysqldump') ?? '';
    }
    $sql = null;
    if ($mysqldumpBin !== '') {
        $dbHost = defined('DB_HOST') ? (string)DB_HOST : '127.0.0.1';
        $dbPort = defined('DB_PORT') ? (string)DB_PORT : '3306';
        $dbUser = defined('DB_USER') ? (string)DB_USER : 'root';
        $dbPass = defined('DB_PASS') ? (string)DB_PASS : '';
        $dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
        $views = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'VIEW'")->fetchAll(PDO::FETCH_COLUMN);
        $dumpCmd = escapeshellarg($mysqldumpBin)
            . ' --host=' . escapeshellarg($dbHost)
            . ' --port=' . escapeshellarg($dbPort)
            . ' --user=' . escapeshellarg($dbUser)
            . ' --password=' . escapeshellarg($dbPass)
            . ' --single-transaction --skip-triggers --skip-routines --no-tablespaces';
        foreach ($views as $view) {
            $dumpCmd .= ' ' . escapeshellarg('--ignore-table=' . $dbName . '.' . $view);
        }
        $dumpCmd .= ' ' . escapeshellarg($dbName) . ' 2>/dev/null';
        $dumpOutput = @shell_exec($dumpCmd);
        if (is_string($dumpOutput) && trim($dumpOutput) !== '') {
            $sql = $dumpOutput;
        }
    }
    if ($sql === null) {
        $committedDump = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'crm' . DIRECTORY_SEPARATOR . 'backup' . DIRECTORY_SEPARATOR . 'proars_crm_2026-12-29_023001.sql';
        if (is_file($committedDump)) {
            $sql = (string)file_get_contents($committedDump);
        } else {
            fwrite(STDERR, "No complete database dump available.\n");
            exit(1);
        }
    }

    // Build a multi-chunk PROARSBAK2 archive larger than 1 MiB.
    $largeContent = random_bytes(1048577); // > 1 MiB
    $smallContent = 'small file content for verification';
    $nestedContent = 'nested content';
    $zipSource = $baseDir . DIRECTORY_SEPARATOR . 'source_files.zip';
    rdla_write_zip($zipSource, [
        'large_file.bin' => $largeContent,
        'small_file.txt' => $smallContent,
        'nested/dir/file.txt' => $nestedContent,
    ]);
    $dumpName = 'proars_crm_large_001.sql.gz.enc';
    $archiveName = 'proars_crm_large_files_001.zip.enc';
    rdla_write_dump_enc($offsiteDir . DIRECTORY_SEPARATOR . $dumpName, $sql, $key);
    backupFilesEncryptFile($zipSource, $offsiteDir . DIRECTORY_SEPARATOR . $archiveName, $key);

    // Run bin/restore_drill.php end-to-end.
    $baseEnv = getenv() ?: [];
    $runEnv = array_merge($baseEnv, [
        'PROARS_OFFSITE_DIR' => $offsiteDir,
        'ENCRYPTION_KEY' => $key,
        'PROARS_MYSQL_EXE' => $mysqlBin,
        'PROARS_RESTORE_DRILL_WORK_DIR' => $workDir,
        'CRM_JOB_STATUS_DIR' => $statusDir,
        'CRM_JOB_FAILURE_ALERT_THRESHOLD' => '3',
    ]);
    $repoRoot = dirname(__DIR__, 2);
    [$cliExit, $cliOut] = rdla_run_php([$repoRoot . '/bin/restore_drill.php'], $runEnv, $outFile);
    rdla_check('CLI tatbikatı başarıyla çalışır', $cliExit === 0, 'exit=' . var_export($cliExit, true) . ' out=' . $cliOut);

    // Independently decrypt the archive (PROARSBAK2) and compare byte-for-byte.
    $decryptedZip = $baseDir . DIRECTORY_SEPARATOR . 'decrypted.zip';
    $extractDir = $baseDir . DIRECTORY_SEPARATOR . 'extracted';
    if (!is_dir($extractDir)) {
        mkdir($extractDir, 0775, true);
    }
    $decryptedBytes = backupEncryptedRestoreDecryptArchive(
        $offsiteDir . DIRECTORY_SEPARATOR . $archiveName,
        $decryptedZip,
        $key
    );
    rdla_check('Arşiv şifresi çözülebilir', is_file($decryptedZip) && $decryptedBytes > 1048576, 'bytes=' . $decryptedBytes);

    $extracted = backupEncryptedRestoreExtractZip($decryptedZip, $extractDir);
    rdla_check('Arşiv açılır', (int)$extracted['files'] === 3, 'files=' . (int)$extracted['files']);

    // Byte-for-byte comparison against the original zip contents.
    $originalZip = new ZipArchive();
    $opened = $originalZip->open($zipSource) === true;
    rdla_check('Orijinal zip açılabilir', $opened);

    $allMatch = $opened && (int)$extracted['files'] === $originalZip->numFiles;
    $totalBytes = 0;
    if ($opened) {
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
    rdla_check('Büyük dosya byte-for-byte eşleşir', $largeFileRestored === $largeContent, 'orig=' . strlen($largeContent) . ' restored=' . strlen($largeFileRestored));
    rdla_check('Tüm dosyalar byte-for-byte eşleşir', $allMatch && (int)$extracted['bytes'] === $totalBytes,
        'allMatch=' . var_export($allMatch, true) . ' bytes=' . (int)$extracted['bytes'] . ' totalBytes=' . $totalBytes);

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