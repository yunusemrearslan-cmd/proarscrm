<?php
/**
 * Proars CRM - Belge dosya yardımcıları
 */

if (!function_exists('documentUploadDir')) {
    /** uploads/documents klasörünü döndürür, yoksa oluşturur. */
    function documentUploadDir(): string
    {
        $dir = UPLOADS_PATH . 'documents' . DIRECTORY_SEPARATOR;
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        return $dir;
    }
}

if (!function_exists('documentSaveBytes')) {
    /** Belge içeriğini uploads/documents altına güvenli adla yazar. */
    function documentSaveBytes(string $fileName, string $bytes): bool
    {
        $safeName = basename(str_replace('\\', '/', $fileName));
        if ($safeName === '' || $safeName === '.' || $safeName === '..') {
            return false;
        }

        $dir = documentUploadDir();
        if (!is_dir($dir)) {
            return false;
        }

        $path = $dir . $safeName;
        if (file_put_contents($path, $bytes, LOCK_EX) === false) {
            return false;
        }
        @chmod($path, 0644);

        return true;
    }
}

if (!function_exists('documentReadBytes')) {
    /** uploads/documents altındaki belgeyi güvenle okur. */
    function documentReadBytes(string $fileName): string|false
    {
        $baseDir = realpath(UPLOADS_PATH . 'documents');
        if ($baseDir === false) {
            return false;
        }
        $safeName = basename(str_replace('\\', '/', $fileName));
        if ($safeName === '' || $safeName === '.' || $safeName === '..') {
            return false;
        }
        $filePath = realpath($baseDir . DIRECTORY_SEPARATOR . $safeName);
        if ($filePath === false
            || !str_starts_with($filePath, $baseDir . DIRECTORY_SEPARATOR)
            || !is_file($filePath)) {
            return false;
        }

        return file_get_contents($filePath);
    }
}

if (!function_exists('documentDelete')) {
    /** uploads/documents altındaki bir dosyayı güvenle siler. */
    function documentDelete(?string $fileName): void
    {
        if ($fileName === null || $fileName === '') {
            return;
        }
        $baseDir = realpath(UPLOADS_PATH . 'documents');
        if ($baseDir === false) {
            return;
        }
        $safeName = basename(str_replace('\\', '/', $fileName));
        if ($safeName === '' || $safeName === '.' || $safeName === '..') {
            return;
        }
        $filePath = realpath($baseDir . DIRECTORY_SEPARATOR . $safeName);
        if ($filePath === false
            || !str_starts_with($filePath, $baseDir . DIRECTORY_SEPARATOR)
            || !is_file($filePath)) {
            return;
        }
        @unlink($filePath);
    }
}
