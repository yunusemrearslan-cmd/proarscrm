<?php
/**
 * Proars CRM - Backup restore drill.
 *
 * Restores the newest scheduled backup into a temporary database, checks that
 * the core tables exist, drops the temporary database, and records the result
 * in settings (backup_restore_drill_last) so the health page can show it.
 */

require_once __DIR__ . '/restore_seed.php';

if (!function_exists('backupRestoreDrillBinary')) {

    /**
     * Find a MySQL client binary (mysql or mysqldump).
     */
    function backupRestoreDrillBinary(string $tool): ?string
    {
        $tool = strtolower($tool) === 'mysqldump' ? 'mysqldump' : 'mysql';
        $candidates = [
            'C:/xampp/mysql/bin/' . $tool . '.exe',
            'C:/xampp/mariadb/bin/' . $tool . '.exe',
            'C:/xampp/mysql/bin/' . $tool,
            'C:/xampp/mariadb/bin/' . $tool,
            '/usr/bin/' . $tool,
            '/usr/local/bin/' . $tool,
            '/usr/local/mysql/bin/' . $tool,
        ];

        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        // Resolve bare tool name against PATH (e.g. 'mysql' in CI).
        $resolved = trim((string)@shell_exec('command -v ' . escapeshellarg($tool) . ' 2>/dev/null'));
        if ($resolved !== '' && is_file($resolved)) {
            return $resolved;
        }

        return null;
    }

    /**
     * Check that a file looks like a real SQL dump.
     * Returns an empty string when valid, otherwise the failure reason.
     */
    function backupRestoreDrillDumpProblem(string $file): string
    {
        if (!is_file($file) || !is_readable($file)) {
            return 'Backup file is missing or not readable.';
        }
        if ((int)filesize($file) < 100) {
            return 'Backup file is too small to be a SQL dump.';
        }

        $fh = fopen($file, 'rb');
        if ($fh === false) {
            return 'Backup file could not be opened.';
        }

        $firstLine = '';
        $found = false;
        $tail = '';

        while (!feof($fh)) {
            $chunk = fread($fh, 65536);
            if ($chunk === false) {
                break;
            }
            if ($firstLine === '') {
                $trimmed = ltrim(preg_replace('/^\xEF\xBB\xBF/', '', $chunk));
                $pos = strpos($trimmed, "\n");
                $firstLine = trim($pos === false ? $trimmed : substr($trimmed, 0, $pos));
            }
            if (stripos($tail . $chunk, 'CREATE TABLE') !== false) {
                $found = true;
                break;
            }
            $tail = substr($chunk, -16);
        }
        fclose($fh);

        if (!$found) {
            return 'Backup file is not a valid SQL dump'
                . ($firstLine !== '' ? ': ' . substr($firstLine, 0, 160) : '.');
        }

        return '';
    }

    /**
     * Last lines of command output, flattened for a one-line message.
     */
    function backupRestoreDrillTail(array $lines, int $code): string
    {
        $text = trim(implode(' ', array_slice($lines, -3)));
        if ($text === '') {
            $text = 'mysql exit code ' . $code;
        }
        $text = preg_replace('/\s+/', ' ', $text);

        return substr($text, 0, 300);
    }

    /**
     * Save the last drill result into settings.
     */
    function backupRestoreDrillRecord(PDO $pdo, array $result): void
    {
        $json = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $stmt = $pdo->prepare(
            "INSERT INTO settings (setting_key, setting_value, setting_group, updated_at)
             VALUES ('backup_restore_drill_last', ?, 'system', NOW())
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()"
        );
        $stmt->execute([$json]);
    }

    /**
     * Finish a drill run: set duration, record result, return it.
     */
    function backupRestoreDrillFinish(PDO $pdo, array $result, float $started): array
    {
        $result['duration_s'] = round(microtime(true) - $started, 2);
        try {
            backupRestoreDrillRecord($pdo, $result);
        } catch (Throwable $e) {
            error_log('[backup_restore_drill] Could not store result: ' . $e->getMessage());
        }

        return $result;
    }

    /**
     * Restore the newest backup into a temporary database and check it.
     *
     * @param PDO   $pdo  Connection to the source database (used for checks and recording)
     * @param array $opts backupDir, file, host, port, user, pass, name
     * @return array{ok:bool,file:string,tables:int,source_tables:int,message:string,ran_at:string,duration_s:float,reference?:array<string,int>}
     */
    function backupRestoreDrill(PDO $pdo, array $opts = []): array
    {
        $started = microtime(true);
        $result = [
            'ok' => false,
            'file' => '',
            'tables' => 0,
            'source_tables' => 0,
            'message' => '',
            'ran_at' => date('Y-m-d H:i:s'),
            'duration_s' => 0.0,
        ];

        $backupDir = rtrim((string)($opts['backupDir'] ?? (dirname(__DIR__) . DIRECTORY_SEPARATOR . 'backup')), "/\\");
        $host = (string)($opts['host'] ?? (defined('DB_HOST') ? DB_HOST : '127.0.0.1'));
        $port = (string)($opts['port'] ?? (defined('DB_PORT') ? DB_PORT : '3306'));
        $user = (string)($opts['user'] ?? (defined('DB_USER') ? DB_USER : 'root'));
        $pass = (string)($opts['pass'] ?? (defined('DB_PASS') ? DB_PASS : ''));
        $tempDb = 'proars_restore_drill_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3));
        $mysql = null;
        $tempCreated = false;

        try {
            // 1. Pick the backup file to test.
            $file = (string)($opts['file'] ?? '');
            if ($file === '') {
                $files = glob($backupDir . DIRECTORY_SEPARATOR . '*.sql') ?: [];
                if (!$files) {
                    $result['message'] = 'No backup file found in ' . $backupDir . '.';
                    return backupRestoreDrillFinish($pdo, $result, $started);
                }
                usort($files, function (string $a, string $b): int {
                    return (int)@filemtime($b) <=> (int)@filemtime($a);
                });
                $file = $files[0];
            }
            $result['file'] = basename($file);

            $problem = backupRestoreDrillDumpProblem($file);
            if ($problem !== '') {
                $result['message'] = $problem;
                return backupRestoreDrillFinish($pdo, $result, $started);
            }

            $mysql = backupRestoreDrillBinary('mysql');
            if ($mysql === null) {
                $result['message'] = 'mysql client binary was not found.';
                return backupRestoreDrillFinish($pdo, $result, $started);
            }
            if (!function_exists('exec')) {
                $result['message'] = 'exec() is disabled in this PHP installation.';
                return backupRestoreDrillFinish($pdo, $result, $started);
            }

            $args = ' --host=' . escapeshellarg($host)
                . ' --port=' . escapeshellarg($port)
                . ' --user=' . escapeshellarg($user)
                . ' --default-character-set=utf8mb4';
            $previousPwd = getenv('MYSQL_PWD');
            putenv('MYSQL_PWD=' . $pass);

            try {
                // 2. Create the temporary database.
                $createCmd = escapeshellarg($mysql) . $args . ' -e '
                    . escapeshellarg('CREATE DATABASE `' . $tempDb . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci')
                    . ' 2>&1';
                $out = [];
                $code = 0;
                exec($createCmd, $out, $code);
                if ($code !== 0) {
                    $result['message'] = 'Could not create temporary database: ' . backupRestoreDrillTail($out, $code);
                    return backupRestoreDrillFinish($pdo, $result, $started);
                }
                $tempCreated = true;

                // 3. Restore the dump into the temporary database.
                $restoreCmd = escapeshellarg($mysql) . $args . ' ' . escapeshellarg($tempDb)
                    . ' < ' . escapeshellarg($file) . ' 2>&1';
                $out = [];
                $code = 0;
                exec($restoreCmd, $out, $code);
                if ($code !== 0) {
                    $result['message'] = 'Restore failed: ' . backupRestoreDrillTail($out, $code);
                    return backupRestoreDrillFinish($pdo, $result, $started);
                }

                // 4. Verify the restored schema.
                $tablesStmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ?');
                $tablesStmt->execute([$tempDb]);
                $result['tables'] = (int)$tablesStmt->fetchColumn();

                $coreStmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.tables
                                           WHERE table_schema = ? AND table_name IN ('users','quotes','customers')");
                $coreStmt->execute([$tempDb]);
                $coreTables = (int)$coreStmt->fetchColumn();

                $result['source_tables'] = (int)$pdo->query(
                    'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()'
                )->fetchColumn();

                if ($result['tables'] <= 0) {
                    $result['message'] = 'Restore finished but the temporary database has no tables.';
                    return backupRestoreDrillFinish($pdo, $result, $started);
                }
                if ($coreTables < 3) {
                    $result['message'] = 'Restored database is missing core tables (users, quotes, customers).';
                    return backupRestoreDrillFinish($pdo, $result, $started);
                }

                // 5. Seed and verify the core reference data on the restored copy.
                try {
                    $seedPdo = new PDO(
                        'mysql:host=' . $host . ';port=' . $port . ';dbname=' . $tempDb . ';charset=utf8mb4',
                        $user,
                        $pass,
                        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
                    );
                    $seedResult = restoreSeedDatabase($seedPdo);
                    $reference = $seedResult['totals'];
                } catch (Throwable $e) {
                    $result['message'] = 'Restored database seed failed: ' . $e->getMessage();
                    return backupRestoreDrillFinish($pdo, $result, $started);
                }
                $result['reference'] = $reference;
                if ($reference['app_modules'] < 1 || $reference['quote_statuses'] < 1
                    || $reference['settings'] < 1 || $reference['active_admins'] < 1) {
                    $result['message'] = 'Restored database is missing core reference data'
                        . ' (app_modules=' . $reference['app_modules']
                        . ', quote_statuses=' . $reference['quote_statuses']
                        . ', settings=' . $reference['settings']
                        . ', active_admins=' . $reference['active_admins'] . ').';
                    return backupRestoreDrillFinish($pdo, $result, $started);
                }

                $result['ok'] = true;
                $result['message'] = 'Restore succeeded: ' . $result['tables'] . ' tables restored from ' . $result['file']
                    . ' (core reference data verified).';
                return backupRestoreDrillFinish($pdo, $result, $started);
            } finally {
                if ($tempCreated) {
                    $dropCmd = escapeshellarg($mysql) . $args . ' -e '
                        . escapeshellarg('DROP DATABASE IF EXISTS `' . $tempDb . '`') . ' 2>&1';
                    $dropOut = [];
                    $dropCode = 0;
                    exec($dropCmd, $dropOut, $dropCode);
                }
                putenv($previousPwd === false ? 'MYSQL_PWD' : 'MYSQL_PWD=' . $previousPwd);
            }
        } catch (Throwable $e) {
            $result['ok'] = false;
            $result['message'] = 'Restore drill error: ' . $e->getMessage();
            return backupRestoreDrillFinish($pdo, $result, $started);
        }
    }
}
