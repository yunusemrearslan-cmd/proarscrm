<?php
/**
 * Shared helpers for restore drill regression tests.
 */
declare(strict_types=1);

if (!function_exists('restoreDrillTestRunPhp')) {
    function restoreDrillTestRunPhp(array $args, array $env, string $outFile, float $timeout = 60.0): array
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
}

if (!function_exists('restoreDrillTestWriteZip')) {
    function restoreDrillTestWriteZip(string $zipPath, array $entries): void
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
}

if (!function_exists('restoreDrillTestWriteDumpEnc')) {
    function restoreDrillTestWriteDumpEnc(string $path, string $sql, string $key): void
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
}

if (!function_exists('restoreDrillTestDatabaseDump')) {
    /**
     * Build a SQL dump from the current QA schema without views, triggers or
     * routines so it has no definers. Fall back to a committed dump file.
     */
    function restoreDrillTestDatabaseDump(PDO $pdo, string $fallbackFile): ?string
    {
        $mysqldumpBin = trim((string)(getenv('CRM_MYSQLDUMP_BIN') ?: ''));
        if ($mysqldumpBin === '' || !is_file($mysqldumpBin)) {
            $mysqldumpBin = backupRestoreDrillBinary('mysqldump') ?? '';
        }
        if ($mysqldumpBin !== '') {
            $dbHost = defined('DB_HOST') ? (string)DB_HOST : '127.0.0.1';
            $dbPort = defined('DB_PORT') ? (string)DB_PORT : '3306';
            $dbUser = defined('DB_USER') ? (string)DB_USER : 'root';
            $dbPass = defined('DB_PASS') ? (string)DB_PASS : '';
            $dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
            $tables = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
            if ($tables) {
                // Pass only base table names so mysqldump never emits views.
                $dumpCmd = escapeshellarg($mysqldumpBin)
                    . ' --host=' . escapeshellarg($dbHost)
                    . ' --port=' . escapeshellarg($dbPort)
                    . ' --user=' . escapeshellarg($dbUser)
                    . ' --password=' . escapeshellarg($dbPass)
                    . ' --single-transaction --skip-triggers --skip-routines --no-tablespaces'
                    . ' ' . escapeshellarg($dbName);
                foreach ($tables as $table) {
                    $dumpCmd .= ' ' . escapeshellarg((string)$table);
                }
                $dumpCmd .= ' 2>/dev/null';
                $dumpOutput = @shell_exec($dumpCmd);
                if (is_string($dumpOutput) && trim($dumpOutput) !== '') {
                    return $dumpOutput;
                }
            }
        }
        if (is_file($fallbackFile)) {
            $fallback = file_get_contents($fallbackFile);
            if (is_string($fallback) && $fallback !== '') {
                return $fallback;
            }
        }
        return null;
    }
}
