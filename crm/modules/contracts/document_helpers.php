<?php
/**
 * Proars CRM - Sözleşme ek belge/dosya yükleme, silme ve listeleme yardımcıları
 */

define('CONTRACT_DOCUMENT_MAX_SIZE', 10 * 1024 * 1024); // 10MB
define('CONTRACT_DOCUMENT_FOLDER', 'contract_documents');

if (!function_exists('contractDocumentAllowedTypes')) {
    /**
     * Uzantı başına izin verilen MIME türleri.
     *
     * @return array<string,array<int,string>>
     */
    function contractDocumentAllowedTypes(): array
    {
        return [
            'pdf'  => ['application/pdf'],
            'doc'  => ['application/msword', 'application/CDFV2', 'application/x-ole-storage'],
            'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
            'xls'  => ['application/vnd.ms-excel', 'application/CDFV2', 'application/x-ole-storage'],
            'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
            'png'  => ['image/png'],
            'jpg'  => ['image/jpeg'],
            'jpeg' => ['image/jpeg'],
            'zip'  => ['application/zip', 'application/x-zip-compressed'],
        ];
    }
}

if (!function_exists('contractDocumentUploadDir')) {
    /** uploads/contract_documents klasörünü döndürür, yoksa oluşturur. */
    function contractDocumentUploadDir(): string
    {
        $dir = UPLOADS_PATH . CONTRACT_DOCUMENT_FOLDER . DIRECTORY_SEPARATOR;
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        return $dir;
    }
}

if (!function_exists('contractDocumentSanitizeName')) {
    /** Orijinal dosya adını yol bileşenlerinden ve kontrol karakterlerinden temizler. */
    function contractDocumentSanitizeName(string $name): string
    {
        $name = str_replace("\0", '', $name);
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? $name;
        $name = trim($name);
        if ($name === '' || $name === '.' || $name === '..') {
            return 'belge';
        }
        if (mb_strlen($name, 'UTF-8') > 200) {
            $ext = pathinfo($name, PATHINFO_EXTENSION);
            $base = mb_substr($name, 0, 190, 'UTF-8');
            $name = $ext !== '' ? $base . '.' . $ext : $base;
        }

        return $name;
    }
}

if (!function_exists('contractNormalizeDocumentUploads')) {
    /**
     * $_FILES['documents'] (çoklu) girdisini tek diziye çevirir.
     *
     * @return array<int,array{name:string,type:string,tmp_name:string,error:int,size:int}>
     */
    function contractNormalizeDocumentUploads(): array
    {
        $files = [];
        if (empty($_FILES['documents']) || !is_array($_FILES['documents']['name'] ?? null)) {
            return $files;
        }

        foreach ($_FILES['documents']['name'] as $key => $name) {
            $error = (int)($_FILES['documents']['error'][$key] ?? UPLOAD_ERR_NO_FILE);
            if ($error === UPLOAD_ERR_NO_FILE && (string)$name === '') {
                continue;
            }
            $files[] = [
                'name'     => (string)$name,
                'type'     => (string)($_FILES['documents']['type'][$key] ?? ''),
                'tmp_name' => (string)($_FILES['documents']['tmp_name'][$key] ?? ''),
                'error'    => $error,
                'size'     => (int)($_FILES['documents']['size'][$key] ?? 0),
            ];
        }

        return $files;
    }
}

if (!function_exists('contractUploadDocumentFile')) {
    /**
     * Tek bir yüklenmiş belgeyi doğrular ve uploads/contract_documents içine kaydeder.
     *
     * @return array{ok:bool,stored_name:?string,original_name:?string,mime_type:?string,file_size:?int,error:?string}
     */
    function contractUploadDocumentFile(array $file): array
    {
        $fail = static fn(string $msg): array => [
            'ok' => false, 'stored_name' => null, 'original_name' => null,
            'mime_type' => null, 'file_size' => null, 'error' => $msg,
        ];

        $errorCode = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($errorCode !== UPLOAD_ERR_OK) {
            if ($errorCode === UPLOAD_ERR_INI_SIZE || $errorCode === UPLOAD_ERR_FORM_SIZE) {
                return $fail('Dosya boyutu en fazla 10MB olabilir.');
            }
            return $fail('Dosya yüklenemedi.');
        }

        $originalName = contractDocumentSanitizeName((string)($file['name'] ?? ''));
        $size = (int)($file['size'] ?? 0);
        if ($size <= 0 || $size > CONTRACT_DOCUMENT_MAX_SIZE) {
            return $fail('Dosya boyutu en fazla 10MB olabilir: ' . $originalName);
        }

        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $allowedTypes = contractDocumentAllowedTypes();
        if ($extension === '' || !isset($allowedTypes[$extension])) {
            return $fail('Bu dosya türü desteklenmiyor (PDF, DOC, DOCX, XLS, XLSX, PNG, JPG, ZIP): ' . $originalName);
        }

        $tmpName = (string)($file['tmp_name'] ?? '');
        if ($tmpName === '' || !is_uploaded_file($tmpName)) {
            return $fail('Dosya yüklenemedi.');
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mimeType = (string)$finfo->file($tmpName);
        if (!in_array($mimeType, $allowedTypes[$extension], true)) {
            return $fail('Dosya içeriği uzantısıyla uyuşmuyor: ' . $originalName);
        }

        if (in_array($extension, ['png', 'jpg', 'jpeg'], true)) {
            $imageInfo = @getimagesize($tmpName);
            if ($imageInfo === false) {
                return $fail('Geçersiz görsel dosyası: ' . $originalName);
            }
        }

        $dir = contractDocumentUploadDir();
        if (!is_dir($dir)) {
            return $fail('Belge klasörü oluşturulamadı.');
        }

        // Güvenli adlandırma: orijinal ad yalnızca veritabanında saklanır.
        $storedName = 'doc_' . uniqid('', true) . '.' . $extension;
        if (!move_uploaded_file($tmpName, $dir . $storedName)) {
            return $fail('Dosya kaydedilemedi: ' . $originalName);
        }
        @chmod($dir . $storedName, 0644);

        return [
            'ok'            => true,
            'stored_name'   => $storedName,
            'original_name' => $originalName,
            'mime_type'     => $mimeType,
            'file_size'     => $size,
            'error'         => null,
        ];
    }
}

if (!function_exists('contractDeleteDocumentFile')) {
    /** uploads/contract_documents altındaki bir dosyayı güvenle siler. */
    function contractDeleteDocumentFile(?string $storedName): void
    {
        if ($storedName === null || $storedName === '') {
            return;
        }
        $baseDir = realpath(UPLOADS_PATH . CONTRACT_DOCUMENT_FOLDER);
        if ($baseDir === false) {
            return;
        }
        $safeName = basename($storedName);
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

if (!function_exists('contractGetDocuments')) {
    /**
     * Sözleşmeye ait belgeleri yeniden eskiye döndürür. Tablo yoksa boş dizi.
     *
     * @return array<int,array<string,mixed>>
     */
    function contractGetDocuments(PDO $pdo, int $contractId): array
    {
        try {
            $stmt = $pdo->prepare(
                'SELECT id, contract_id, original_name, stored_name, mime_type, file_size, uploaded_by, created_at
                   FROM contract_documents WHERE contract_id = ? ORDER BY id DESC'
            );
            $stmt->execute([$contractId]);

            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('contractFormatFileSize')) {
    function contractFormatFileSize(int $bytes): string
    {
        if ($bytes >= 1024 * 1024) {
            return number_format($bytes / (1024 * 1024), 1, ',', '.') . ' MB';
        }
        if ($bytes >= 1024) {
            return number_format($bytes / 1024, 0, ',', '.') . ' KB';
        }

        return $bytes . ' B';
    }
}
