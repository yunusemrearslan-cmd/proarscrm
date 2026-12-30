<?php
/**
 * Proars CRM - encrypted off-PC backup restore drill helpers.
 *
 * Reads the encrypted off-PC dump (PROARSBAK1: gzip + AES-256-GCM) and the
 * encrypted application file archive (PROARSBAK2: chunked AES-256-GCM),
 * restores them into a scratch database and scratch folder, verifies the
 * restored tables and files, then removes both scratch targets.
 */
declare(strict_types=1);

require_once __DIR__ . '/backup_restore_drill.php';

if (!function_exists('backupEncryptedRestoreOffsiteDir')) {

    function backupEncryptedRestoreOffsiteDir(?string $override = null): string
    {
        $dir = trim((string)($override ?? getenv('PROARS_OFFSITE_DIR')));
        if ($dir === '') {
            $home = (string)(getenv('USERPROFILE') ?: getenv('HOME') ?: '');
            $cfg = rtrim($home, "\\/") . DIRECTORY_SEPARATOR . '.proars' . DIRECTORY_SEPARATOR . 'offsite.txt';
            if ($home !== '' && is_file($cfg)) {
                $lines = file($cfg, FILE_IGNORE_NEW_LINES);
                if ($lines !== false && isset($lines[0]) && trim((string)$lines[0]) !== '') {
                    $dir = trim((string)$lines[0]);
                }
            }
        }
        return rtrim($dir, "\\/");
    }

    function backupEncryptedRestoreLatest(string $dir, string $pattern): ?string
    {
        if ($dir === '' || !is_dir($dir)) {
            return null;
        }
        $files = glob(rtrim($dir, "\\/") . DIRECTORY_SEPARATOR . $pattern) ?: [];
        $files = array_values(array_filter($files, 'is_file'));
        if (!$files) {
            return null;
        }
        usort($files, static function (string $a, string $b): int {
            $byTime = (int)@filemtime($b) <=> (int)@filemtime($a);
            return $byTime !== 0 ? $byTime : strcmp($b, $a);
        });
        return $files[0];
    }

    function backupEncryptedRestoreReadExact($fh, int $length): string
    {
        $buffer = '';
        while (strlen($buffer) < $length) {
            $chunk = fread($fh, $length - strlen($buffer));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $buffer .= $chunk;
        }
        return $buffer;
    }

    /**
     * Decrypt an off-PC database dump (PROARSBAK1) into a plain SQL file.
     *
     * @throws RuntimeException when the key is missing, the header is wrong, decryption fails or gzip is invalid.
     */
    function backupEncryptedRestoreDecryptDump(string $src, string $dst, string $encKey): int
    {
        if ($encKey === '') {
            throw new RuntimeException('Şifreleme anahtarı yok (ENCRYPTION_KEY veya config/secrets.php).');
        }
        $raw = @file_get_contents($src);
        if ($raw === false) {
            throw new RuntimeException('Şifreli veritabanı yedeği okunamadı: ' . basename($src));
        }
        // Support both PROARSBAK1 (single-shot) and PROARSBAK2 (chunked) formats.
        if (strlen($raw) < 20 || !in_array(substr($raw, 0, 10), ['PROARSBAK1', 'PROARSBAK2'])) {
            throw new RuntimeException('Şifreli veritabanı yedeği başlığı geçersiz: ' . basename($src));
        }
        if (substr($raw, 0, 10) === 'PROARSBAK2') {
            // Chunked format: decrypt to temp gz and gunzip.
            $gzTmp = $dst . '.gz.tmp';
            try {
                backupEncryptedRestoreDecryptArchive($src, $gzTmp, $encKey);
            } catch (Throwable $e) {
                @unlink($gzTmp);
                throw $e;
            }
            $in = @gzopen($gzTmp, 'rb');
            $out = @fopen($dst, 'wb');
            if ($in === false || $out === false) {
                if ($in !== false) { gzclose($in); }
                if ($out !== false) { fclose($out); }
                @unlink($gzTmp);
                throw new RuntimeException('Çözülen veritabanı dökümü yazılamadı.');
            }
            $bytes = 0;
            while (!gzeof($in)) {
                $chunk = gzread($in, 1048576);
                if ($chunk === false) {
                    gzclose($in);
                    fclose($out);
                    @unlink($gzTmp);
                    throw new RuntimeException('Veritabanı yedeği gzip verisi açılamadı.');
                }
                if ($chunk === '') {
                    break;
                }
                $written = fwrite($out, $chunk);
                if ($written === false || $written !== strlen($chunk)) {
                    gzclose($in);
                    fclose($out);
                    @unlink($gzTmp);
                    throw new RuntimeException('Çözülen veritabanı dökümü yazılamadı.');
                }
                $bytes += $written;
            }
            gzclose($in);
            fclose($out);
            @unlink($gzTmp);
            return $bytes;
        } else {
            // Single-shot PROARSBAK1 format.
            $iv = substr($raw, 10, 12);
            $tag = substr($raw, 22, 16);
            $cipher = substr($raw, 38);
            $key2 = hash('sha256', $encKey, true);
            $gzip = openssl_decrypt($cipher, 'aes-256-gcm', $key2, OPENSSL_RAW_DATA, $iv, $tag);
            if ($gzip === false) {
                throw new RuntimeException('Veritabanı yedeğinin şifresi çözülemedi (anahtar yanlış veya dosya bozuk).');
            }
            $sql = @gzdecode($gzip);
            if ($sql === false) {
                throw new RuntimeException('Veritabanı yedeği gzip verisi açılamadı.');
            }
            if (@file_put_contents($dst, $sql, LOCK_EX) === false) {
                throw new RuntimeException('Çözülen veritabanı dökümü yazılamadı.');
            }
            return strlen($sql);
        }
    }

    /**
     * Decrypt a chunked off-PC file archive (PROARSBAK2) into a plain zip file.
     *
     * @throws RuntimeException on a bad header, invalid chunk or failed authentication.
     */
    function backupEncryptedRestoreDecryptArchive(string $src, string $dst, string $encKey): int
    {
        if ($encKey === '') {
            throw new RuntimeException('Şifreleme anahtarı yok (ENCRYPTION_KEY veya config/secrets.php).');
        }
        $in = @fopen($src, 'rb');
        if ($in === false) {
            throw new RuntimeException('Şifreli dosya arşivi okunamadı: ' . basename($src));
        }
        $out = @fopen($dst, 'wb');
        if ($out === false) {
            fclose($in);
            throw new RuntimeException('Çözülen dosya arşivi yazılamadı.');
        }
        try {
            $header = backupEncryptedRestoreReadExact($in, 10);
            if ($header !== 'PROARSBAK2') {
                throw new RuntimeException('Şifreli dosya arşivi başlığı geçersiz: ' . basename($src));
            }
            $key = hash('sha256', $encKey, true);
            $chunks = 0;
            $bytes = 0;
            while (true) {
                $lenRaw = backupEncryptedRestoreReadExact($in, 4);
                if ($lenRaw === '') {
                    break;
                }
                if (strlen($lenRaw) !== 4) {
                    throw new RuntimeException('Dosya arşivi şifreli verisi eksik.');
                }
                $unpacked = unpack('Nlen', $lenRaw);
                $len = (int)($unpacked['len'] ?? 0);
                if ($len < 1 || $len > 1048576) {
                    throw new RuntimeException('Dosya arşivi şifreli parça uzunluğu geçersiz.');
                }
                $iv = backupEncryptedRestoreReadExact($in, 12);
                $tag = backupEncryptedRestoreReadExact($in, 16);
                $cipher = backupEncryptedRestoreReadExact($in, $len);
                if (strlen($iv) !== 12 || strlen($tag) !== 16 || strlen($cipher) !== $len) {
                    throw new RuntimeException('Dosya arşivi şifreli parçası eksik.');
                }
                $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
                if ($plain === false) {
                    throw new RuntimeException('Dosya arşivinin şifresi çözülemedi (anahtar yanlış veya dosya bozuk).');
                }
                $written = fwrite($out, $plain);
                if ($written === false || $written !== strlen($plain)) {
                    throw new RuntimeException('Çözülen dosya arşivi yazılamadı.');
                }
                $chunks++;
                $bytes += strlen($plain);
            }
            if ($chunks === 0 || $bytes === 0) {
                throw new RuntimeException('Dosya arşivi boş veya şifreli veri içermiyor.');
            }
            return $bytes;
        } finally {
            fclose($in);
            fclose($out);
        }
    }

    /**
     * Extract a zip file into a scratch folder. Rejects paths outside the target folder.
     *
     * @return array{files:int,bytes:int}
     */
    function backupEncryptedRestoreExtractZip(string $zipPath, string $destDir): array
    {
        $zip = new ZipArchive();
        $opened = $zip->open($zipPath);
        if ($opened !== true) {
            throw new RuntimeException('Dosya arşivi açılamadı (ZipArchive kod ' . (string)$opened . ').');
        }
        $root = rtrim($destDir, "\\/");
        try {
            if (!is_dir($root) && !mkdir($root, 0750, true) && !is_dir($root)) {
                throw new RuntimeException('Geçici dosya klasörü oluşturulamadı.');
            }
            $files = 0;
            $bytes = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string)$zip->getNameIndex($i);
                $norm = str_replace('\\', '/', $name);
                if ($norm === '' || str_starts_with($norm, '/') || preg_match('/^[A-Za-z]:/', $norm)) {
                    throw new RuntimeException('Dosya arşivinde güvenli olmayan yol var: ' . $name);
                }
                if (in_array('..', explode('/', $norm), true)) {
                    throw new RuntimeException('Dosya arşivinde güvenli olmayan yol var: ' . $name);
                }
                if (str_ends_with($norm, '/')) {
                    continue;
                }
                $target = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $norm);
                $parent = dirname($target);
                if (!is_dir($parent) && !mkdir($parent, 0750, true) && !is_dir($parent)) {
                    throw new RuntimeException('Dosya klasörü oluşturulamadı: ' . $norm);
                }
                $stream = $zip->getStream($name);
                if ($stream === false) {
                    throw new RuntimeException('Arşiv dosyası okunamadı: ' . $name);
                }
                $out = @fopen($target, 'wb');
                if ($out === false) {
                    fclose($stream);
                    throw new RuntimeException('Arşiv dosyası yazılamadı: ' . $name);
                }
                $copied = stream_copy_to_stream($stream, $out);
                fclose($stream);
                fclose($out);
                if ($copied === false) {
                    throw new RuntimeException('Arşiv dosyası kopyalanamadı: ' . $name);
                }
                $files++;
                $bytes += (int)$copied;
            }
            if ($files === 0) {
                throw new RuntimeException('Dosya arşivi boş veya dosya içermiyor.');
            }
            return ['files' => $files, 'bytes' => $bytes];
        } finally {
            $zip->close();
        }
    }

    function backupEncryptedRestoreRemoveDir(string $dir): void
    {
        if ($dir === '' || !is_dir($dir)) {
            return;
        }
        try {
            $items = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($items as $item) {
                if ($item->isDir() && !$item->isLink()) {
                    @rmdir($item->getPathname());
                } else {
                    @unlink($item->getPathname());
                }
            }
        } catch (Throwable $e) {
            // Best-effort cleanup.
        }
        @rmdir($dir);
    }

    function backupEncryptedRestoreMysqlBinary(array $opts = []): ?string
    {
        $candidates = [
            (string)($opts['mysql'] ?? ''),
            (string)(getenv('PROARS_MYSQL_EXE') ?: ''),
            (string)(getenv('CRM_MYSQL_BIN') ?: ''),
        ];
        foreach ($candidates as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '') {
                continue;
            }
            if (is_file($candidate)) {
                return $candidate;
            }
            // Resolve bare names against PATH (e.g. 'mysql' in CI).
            if (basename($candidate) === $candidate) {
                $resolved = trim((string)@shell_exec('command -v ' . escapeshellarg($candidate) . ' 2>/dev/null'));
                if ($resolved !== '' && is_file($resolved)) {
                    return $resolved;
                }
                $resolved = trim((string)@shell_exec('where ' . escapeshellarg($candidate) . ' 2>nul'));
                if ($resolved !== '' && is_file($resolved)) {
                    return (string)preg_split('/\r?\n/', $resolved)[0];
                }
            }
        }
        $fallback = backupRestoreDrillBinary('mysql');
        if ($fallback !== null && is_file($fallback)) {
            return $fallback;
        }
        return null;
    }

    function backupEncryptedRestoreFinish(array $result, float $started): array
    {
        $result['duration_s'] = round(microtime(true) - $started, 2);
        return $result;
    }

    /**
     * Run the complete drill: decrypt off-PC backups, restore into a scratch
     * database and folder, verify them, then remove both scratch targets.
     *
     * @param array{
     *   offsite_dir?:string, offsiteDir?:string, dump_file?:string, archive_file?:string,
     *   encKey?:string, enc_key?:string, mysql?:string, host?:string, port?:string,
     *   user?:string, pass?:string, work_dir?:string, workDir?:string
     * } $opts
     * @return array{ok:bool,message:string,error_stage:string,dump_file:string,archive_file:string,tables:int,source_tables:int,files:int,files_bytes:int,scratch_db:string,ran_at:string,duration_s:float}
     */
    function backupEncryptedRestoreRun(PDO $pdo, array $opts = []): array
    {
        $started = microtime(true);
        $result = [
            'ok' => false,
            'message' => '',
            'error_stage' => '',
            'dump_file' => '',
            'archive_file' => '',
            'tables' => 0,
            'source_tables' => 0,
            'files' => 0,
            'files_bytes' => 0,
            'scratch_db' => '',
            'ran_at' => date('Y-m-d H:i:s'),
            'duration_s' => 0.0,
        ];
        $offsiteDir = backupEncryptedRestoreOffsiteDir(
            array_key_exists('offsite_dir', $opts) ? (string)$opts['offsite_dir']
                : (array_key_exists('offsiteDir', $opts) ? (string)$opts['offsiteDir'] : null)
        );
        $host = (string)($opts['host'] ?? (defined('DB_HOST') ? DB_HOST : '127.0.0.1'));
        $port = (string)($opts['port'] ?? (defined('DB_PORT') ? DB_PORT : '3306'));
        $user = (string)($opts['user'] ?? (getenv('CRM_DB_ADMIN_USER') ?: (defined('DB_USER') ? DB_USER : 'root')));
        $pass = (string)($opts['pass'] ?? (getenv('CRM_DB_ADMIN_PASS') ?: (defined('DB_PASS') ? DB_PASS : '')));
        $mysql = backupEncryptedRestoreMysqlBinary($opts);
        $workParent = trim((string)($opts['work_dir'] ?? $opts['workDir'] ?? sys_get_temp_dir()));
        if ($workParent === '') {
            $workParent = sys_get_temp_dir();
        }
        $stamp = date('Ymd_His') . '_' . bin2hex(random_bytes(3));
        $scratchDb = 'proars_restore_drill_' . $stamp;
        $scratchRoot = rtrim($workParent, "\\/") . DIRECTORY_SEPARATOR . 'proars_restore_drill_' . $stamp;
        $result['scratch_db'] = $scratchDb;
        $tempCreated = false;
        $previousPwd = false;
        $pwdChanged = false;
        $mysqlArgs = '';

        try {
            if (!is_dir($workParent) && !mkdir($workParent, 0700, true) && !is_dir($workParent)) {
                $result['error_stage'] = 'restore_files';
                $result['message'] = 'Geçici çalışma klasörü oluşturulamadı.';
                return backupEncryptedRestoreFinish($result, $started);
            }
            if (!mkdir($scratchRoot, 0700, true) && !is_dir($scratchRoot)) {
                $result['error_stage'] = 'restore_files';
                $result['message'] = 'Geçici geri yükleme klasörü oluşturulamadı.';
                return backupEncryptedRestoreFinish($result, $started);
            }
            if ($offsiteDir === '' || !is_dir($offsiteDir)) {
                $result['error_stage'] = 'find_backup';
                $result['message'] = 'Off-PC yedek klasörü bulunamadı.';
                return backupEncryptedRestoreFinish($result, $started);
            }

            $dumpEnc = array_key_exists('dump_file', $opts)
                ? trim((string)$opts['dump_file'])
                : (string)(backupEncryptedRestoreLatest($offsiteDir, 'proars_crm_*.sql.gz.enc') ?? '');
            $archiveEnc = array_key_exists('archive_file', $opts)
                ? trim((string)$opts['archive_file'])
                : (string)(backupEncryptedRestoreLatest($offsiteDir, 'proars_crm_files_*.zip.enc') ?? '');
            if ($dumpEnc === '' || !is_file($dumpEnc)) {
                $result['error_stage'] = 'find_backup';
                $result['message'] = 'Off-PC şifreli veritabanı yedeği bulunamadı.';
                return backupEncryptedRestoreFinish($result, $started);
            }
            // File archive is optional (daily backup no longer creates it).
            if ($archiveEnc !== '' && !is_file($archiveEnc)) {
                $archiveEnc = '';
            }
            $result['dump_file'] = basename($dumpEnc);
            if ($archiveEnc !== '') {
                $result['archive_file'] = basename($archiveEnc);
            }

            $encKey = trim((string)($opts['encKey'] ?? $opts['enc_key'] ?? appEncryptionKey()));
            $dumpPlain = $scratchRoot . DIRECTORY_SEPARATOR . 'dump.sql';
            try {
                backupEncryptedRestoreDecryptDump($dumpEnc, $dumpPlain, $encKey);
            } catch (Throwable $e) {
                $result['error_stage'] = 'decrypt_dump';
                $result['message'] = 'Veritabanı yedeği şifresi çözülemedi.';
                return backupEncryptedRestoreFinish($result, $started);
            }

            $dumpProblem = backupRestoreDrillDumpProblem($dumpPlain);
            if ($dumpProblem !== '') {
                $result['error_stage'] = 'dump_validation';
                $result['message'] = 'Çözülen veritabanı yedeği geçersiz: ' . $dumpProblem;
                return backupEncryptedRestoreFinish($result, $started);
            }

            // File archive is optional; only decrypt/extract if present.
            if ($archiveEnc !== '') {
                $zipPlain = $scratchRoot . DIRECTORY_SEPARATOR . 'files.zip';
                try {
                    backupEncryptedRestoreDecryptArchive($archiveEnc, $zipPlain, $encKey);
                } catch (Throwable $e) {
                    $result['error_stage'] = 'decrypt_archive';
                    $result['message'] = 'Dosya arşivi şifresi çözülemedi.';
                    return backupEncryptedRestoreFinish($result, $started);
                }

                $filesDir = $scratchRoot . DIRECTORY_SEPARATOR . 'files';
                try {
                    $extracted = backupEncryptedRestoreExtractZip($zipPlain, $filesDir);
                } catch (Throwable $e) {
                    $result['error_stage'] = 'restore_files';
                    $result['message'] = 'Dosya arşivi geri yüklenemedi.';
                    return backupEncryptedRestoreFinish($result, $started);
                }
                $result['files'] = (int)$extracted['files'];
                $result['files_bytes'] = (int)$extracted['bytes'];
            }

            if ($mysql === null || trim($mysql) === '' || !is_file($mysql)) {
                $result['error_stage'] = 'restore_db';
                $result['message'] = 'mysql istemci programı bulunamadı.';
                return backupEncryptedRestoreFinish($result, $started);
            }
            if (!function_exists('exec')) {
                $result['error_stage'] = 'restore_db';
                $result['message'] = 'exec() bu PHP kurulumunda kapalı.';
                return backupEncryptedRestoreFinish($result, $started);
            }

            $mysqlArgs = ' --host=' . escapeshellarg($host)
                . ' --port=' . escapeshellarg($port)
                . ' --user=' . escapeshellarg($user)
                . ' --default-character-set=utf8mb4';
            $previousPwd = getenv('MYSQL_PWD');
            $pwdChanged = true;
            putenv('MYSQL_PWD=' . $pass);

            $out = [];
            $code = 0;
            exec(
                escapeshellarg($mysql) . $mysqlArgs . ' -e '
                . escapeshellarg('CREATE DATABASE `' . $scratchDb . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci') . ' 2>&1',
                $out,
                $code
            );
            if ($code !== 0) {
                $result['error_stage'] = 'restore_db';
                $result['message'] = 'Geçici veritabanı oluşturulamadı.';
                return backupEncryptedRestoreFinish($result, $started);
            }
            $tempCreated = true;

            $dumpSql = @file_get_contents($dumpPlain);
            if ($dumpSql === false) {
                $result['error_stage'] = 'restore_db';
                $result['message'] = 'Çözülen döküm okunamadı.';
                return backupEncryptedRestoreFinish($result, $started);
            }
            // Strip view definitions: mysqldump emits views with their original
            // definer, which may not exist in the scratch database. Views are
            // not needed for the restore drill (only base tables are checked).
            $dumpSql = preg_replace('/^DROP TABLE IF EXISTS `[^`]+`;(?:
?
)+CREATE (?:ALGORITHM|VIEW)[^;]*;/mi', '', $dumpSql);
            $dumpSql = preg_replace('/^CREATE (?:ALGORITHM|VIEW)[^;]*;/mi', '', $dumpSql);
            // Write the decrypted dump to a temp file and execute it via the MySQL
            // client binary.  PDO::exec() with multi-statements is unreliable on
            // MySQL 8.0, so the CLI client is the safer transport.
            $dumpTemp = $scratchRoot . DIRECTORY_SEPARATOR . 'restore.sql';
            if (@file_put_contents($dumpTemp, $dumpSql, LOCK_EX) === false) {
                $result['error_stage'] = 'restore_db';
                $result['message'] = 'Çözülen döküm geçici dosyaya yazılamadı.';
                return backupEncryptedRestoreFinish($result, $started);
            }
            $code = 0;
            $out = [];
            $descriptors = [
                0 => ['pipe', 'r'],  // stdin
                1 => ['pipe', 'w'],  // stdout
                2 => ['pipe', 'w'],  // stderr
            ];
            $proc = proc_open(
                escapeshellarg($mysql) . $mysqlArgs . ' --force ' . escapeshellarg($scratchDb),
                $descriptors,
                $pipes,
                null,
                null
            );
            if (!is_resource($proc)) {
                $result['error_stage'] = 'restore_db';
                $result['message'] = 'MySQL CLI could not be started.';
                return backupEncryptedRestoreFinish($result, $started);
            }
            fwrite($pipes[0], (string)file_get_contents($dumpTemp));
            fclose($pipes[0]);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($proc);
            if ($code !== 0) {
                $result['error_stage'] = 'restore_db';
                $result['message'] = 'Veritabanı geri yüklenemedi.';
                return backupEncryptedRestoreFinish($result, $started);
            }
            // Count restored tables via PDO.
            $scratchPdo = null;
            try {
                $dsn = 'mysql:host=' . $host . ';port=' . $port . ';dbname=' . $scratchDb . ';charset=utf8mb4';
                $scratchPdo = new PDO($dsn, $user, $pass, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_TIMEOUT => 30,
                ]);
                $result['tables'] = (int)$scratchPdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();
                $coreStmt = $scratchPdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('users','quotes','customers')");
                $presentCore = array_map('strval', $coreStmt->fetchAll(PDO::FETCH_COLUMN));
            } catch (Throwable $e) {
                $result['tables'] = 0;
                $presentCore = [];
            }
            $missingCore = array_values(array_diff(['users', 'quotes', 'customers'], $presentCore));

            try {
                $result['source_tables'] = (int)$pdo->query(
                    'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()'
                )->fetchColumn();
            } catch (Throwable $e) {
                $result['source_tables'] = 0;
            }
            if ($result['tables'] <= 0) {
                $result['error_stage'] = 'restore_db';
                $result['message'] = 'Geri yükleme bitti ancak geçici veritabanında tablo yok.';
                return backupEncryptedRestoreFinish($result, $started);
            }
            if ($missingCore !== []) {
                $result['error_stage'] = 'restore_db';
                $result['message'] = implode('; ', array_map(
                    static fn(string $t): string => $t . ' tablo eksik',
                    $missingCore
                ));
                return backupEncryptedRestoreFinish($result, $started);
            }

            $result['ok'] = true;
            if ($archiveEnc !== '') {
                $result['message'] = sprintf(
                    'Geri yükleme tatbikatı geçti: %d tablo, %d dosya (%d bayt) şifreli off-PC yedeklerinden geri yüklendi.',
                    $result['tables'],
                    $result['files'],
                    $result['files_bytes']
                );
            } else {
                $result['message'] = sprintf(
                    'Geri yükleme tatbikatı geçti: %d tablo şifreli off-PC yedeklerinden geri yüklendi.',
                    $result['tables']
                );
            }
            return backupEncryptedRestoreFinish($result, $started);
        } catch (Throwable $e) {
            $result['ok'] = false;
            $result['error_stage'] = $result['error_stage'] !== '' ? $result['error_stage'] : 'unexpected';
            $result['message'] = 'Geri yükleme tatbikatı hatası.';
            return backupEncryptedRestoreFinish($result, $started);
        } finally {
            if ($tempCreated && $mysql !== null && trim($mysql) !== '' && is_file($mysql)) {
                $dropOut = [];
                $dropCode = 0;
                exec(
                    escapeshellarg($mysql) . $mysqlArgs . ' -e '
                    . escapeshellarg('DROP DATABASE IF EXISTS `' . $scratchDb . '`') . ' 2>&1',
                    $dropOut,
                    $dropCode
                );
            }
            if ($pwdChanged) {
                putenv($previousPwd === false ? 'MYSQL_PWD' : 'MYSQL_PWD=' . $previousPwd);
            }
            backupEncryptedRestoreRemoveDir($scratchRoot);
        }
    }
}
