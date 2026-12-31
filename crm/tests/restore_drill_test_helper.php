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
     * Build a SQL dump from the current QA schema with views and DEFINER comments.
     * Triggers and routines are omitted so only view stripping is exercised.
     */
    function restoreDrillTestDatabaseDump(PDO $pdo): ?string
    {
        $mysqldumpBin = trim((string)(getenv('CRM_MYSQLDUMP_BIN') ?: ''));
        if ($mysqldumpBin === '' || !is_file($mysqldumpBin)) {
            $mysqlBin = trim((string)(getenv('CRM_MYSQL_BIN') ?: ''));
            $candidate = $mysqlBin !== ''
                ? dirname($mysqlBin) . DIRECTORY_SEPARATOR . (PHP_OS_FAMILY === 'Windows' ? 'mysqldump.exe' : 'mysqldump')
                : '';
            if ($candidate !== '' && is_file($candidate)) {
                $mysqldumpBin = $candidate;
            } else {
                $mysqldumpBin = backupRestoreDrillBinary('mysqldump') ?? '';
            }
        }
        if ($mysqldumpBin === '') {
            return null;
        }
        $dbHost = defined('DB_HOST') ? (string)DB_HOST : '127.0.0.1';
        $dbPort = defined('DB_PORT') ? (string)DB_PORT : '3306';
        $dbUser = defined('DB_USER') ? (string)DB_USER : 'root';
        $dbPass = defined('DB_PASS') ? (string)DB_PASS : '';
        $dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
        $env = getenv() ?: [];
        $env['MYSQL_PWD'] = $dbPass;
        $cmd = [
            $mysqldumpBin,
            '--host=' . $dbHost,
            '--port=' . $dbPort,
            '--user=' . $dbUser,
            '--single-transaction',
            '--skip-triggers',
            '--skip-routines',
            '--no-tablespaces',
            '--default-character-set=utf8mb4',
            $dbName,
        ];
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        if (!is_resource($proc)) {
            return null;
        }
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        return $code === 0 && is_string($out) && trim($out) !== '' ? $out : null;
    }
}

if (!function_exists('restoreDrillTestBaselineDump')) {
    /**
     * Read the static complete baseline dump used by restore drill tests.
     */
    function restoreDrillTestBaselineDump(): string
    {
        $path = __DIR__ . DIRECTORY_SEPARATOR . 'fixtures' . DIRECTORY_SEPARATOR . 'restore_drill_baseline.sql';
        $sql = @file_get_contents($path);
        if (!is_string($sql) || trim($sql) === '') {
            throw new RuntimeException('Restore drill baseline dump missing: ' . $path);
        }
        return $sql;
    }
}
