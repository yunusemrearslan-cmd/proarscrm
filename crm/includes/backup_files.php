<?php
/**
 * Proars CRM - application file archive helpers for the daily backup.
 *
 * backupFilesArchive() zips the application files.
 * backupFilesEncryptFile() encrypts a file into the off-PC copy, in 1 MiB
 * chunks, so a large archive does not sit in memory.
 * backupFilesPublish() moves a finished copy into place and checks its hash.
 *
 * Encrypted file layout (PROARSBAK2):
 *   "PROARSBAK2" then, for each chunk:
 *   4-byte big-endian ciphertext length, 12-byte IV, 16-byte tag, ciphertext
 */
declare(strict_types=1);

if (!function_exists('backupFilesDefaultSource')) {
    /** Folder that holds the application files to archive. */
    function backupFilesDefaultSource(): string
    {
        $env = getenv('PROARS_BACKUP_FILES');
        if (is_string($env) && $env !== '') {
            return rtrim($env, '\\/');
        }
        // The scheduled task runs from the repository.
        return rtrim(dirname(__DIR__, 2), '\\/');
    }

    /**
     * Zip every file under $source, skipping the given relative folders.
     *
     * @param string[] $exclude Relative folders, for example 'crm/logs'.
     *     'crm/backup' and '.git' are always excluded to avoid recursion.
     * @return array{files:int, bytes:int}
     */
    function backupFilesArchive(string $source, string $zipPath, array $exclude = []): array
    {
        if (!is_dir($source)) {
            throw new RuntimeException('Backup source not found: ' . $source);
        }
        $root = rtrim($source, '\\/');
        // Always exclude crm/backup and .git to avoid recursion; other
        // folders (logs, tmp, etc.) are handled by the robocopy step.
        $exclude = array_merge(['crm/backup', '.git'], $exclude);
        $skip = [];
        foreach ($exclude as $dir) {
            $dir = trim(str_replace('\\', '/', (string)$dir), '/');
            if ($dir !== '') {
                $skip[] = $dir;
            }
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Cannot create archive: ' . $zipPath);
        }

        $files = 0;
        $bytes = 0;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($iterator as $file) {
            $path = $file->getPathname();
            if ($path === $zipPath) {
                continue;
            }
            $rel = str_replace('\\', '/', substr($path, strlen($root) + 1));
            foreach ($skip as $dir) {
                if ($rel === $dir || str_starts_with($rel, $dir . '/')) {
                    continue 2;
                }
            }
            if (!$zip->addFile($path, $rel)) {
                $zip->close();
                throw new RuntimeException('Cannot add to archive: ' . $rel);
            }
            $files++;
            $bytes += (int)$file->getSize();
        }

        if (!$zip->close()) {
            throw new RuntimeException('Cannot write archive: ' . $zipPath);
        }
        if ($files === 0) {
            throw new RuntimeException('Archive is empty: ' . $source);
        }
        return ['files' => $files, 'bytes' => $bytes];
    }

    /**
     * Encrypt one file into another with AES-256-GCM, in 1 MiB chunks.
     *
     * @return string SHA-256 of the written file, for the copy check.
     */
    function backupFilesEncryptFile(string $src, string $dst, string $encKey): string
    {
        $in = @fopen($src, 'rb');
        if ($in === false) {
            throw new RuntimeException('Cannot read: ' . $src);
        }
        $out = @fopen($dst, 'wb');
        if ($out === false) {
            fclose($in);
            throw new RuntimeException('Cannot write: ' . $dst);
        }

        $key = hash('sha256', $encKey, true);
        $hash = hash_init('sha256');
        try {
            backupFilesPut($out, 'PROARSBAK2', $hash);
            while (strlen($chunk = fread($in, 1048576)) > 0) {
                $iv = random_bytes(12);
                $tag = '';
                $cipher = openssl_encrypt($chunk, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
                if ($cipher === false) {
                    throw new RuntimeException('Cannot encrypt: ' . $src);
                }
                backupFilesPut($out, pack('N', strlen($cipher)) . $iv . $tag . $cipher, $hash);
            }
            if (!feof($in)) {
                throw new RuntimeException('Cannot read: ' . $src);
            }
        } finally {
            fclose($in);
            fclose($out);
        }
        return hash_final($hash);
    }

    /**
     * Move a finished copy into place, then check its SHA-256.
     *
     * @throws RuntimeException on a failed move or a checksum mismatch.
     */
    function backupFilesPublish(string $tmp, string $dst, string $expectedHash): void
    {
        if (!@rename($tmp, $dst)) {
            @unlink($tmp);
            throw new RuntimeException('Cannot finalize: ' . basename($dst));
        }
        $actual = @hash_file('sha256', $dst);
        if ($actual === false || !hash_equals($expectedHash, $actual)) {
            @unlink($dst);
            throw new RuntimeException('Checksum mismatch: ' . basename($dst));
        }
    }

    /**
     * Write one encrypted block and add it to the running hash.
     *
     * @param resource $out
     * @param HashContext $hash
     */
    function backupFilesPut($out, string $bytes, HashContext $hash): void
    {
        if (fwrite($out, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Cannot write the encrypted copy.');
        }
        hash_update($hash, $bytes);
    }
}
