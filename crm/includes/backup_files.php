<?php
/**
 * Proars CRM - application file archive helpers for the daily backup.
 *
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
