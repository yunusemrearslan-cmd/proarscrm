<?php
/**
 * Proars CRM - Ürün görselleri yükleme/silme yardımcıları
 * Tek resim alanı (products.image) ana resim olarak korunur; tüm resimler
 * product_images tablosunda tutulur.
 */

define('PRODUCT_MAX_IMAGES', 5);

if (!function_exists('productUploadImageFile')) {
    /**
     * Tek bir yüklenmiş görseli doğrular ve uploads/products içine kaydeder.
     *
     * @return array{ok:bool,file:?string,error:?string}
     */
    function productUploadImageFile(array $file): array
    {
        $errorCode = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($errorCode !== UPLOAD_ERR_OK) {
            if ($errorCode === UPLOAD_ERR_INI_SIZE || $errorCode === UPLOAD_ERR_FORM_SIZE) {
                return ['ok' => false, 'file' => null, 'error' => 'Dosya boyutu en fazla 5MB olabilir.'];
            }
            return ['ok' => false, 'file' => null, 'error' => 'Dosya yüklenemedi.'];
        }

        $originalName = (string)($file['name'] ?? '');
        $size = (int)($file['size'] ?? 0);
        if ($size <= 0 || $size > MAX_UPLOAD_SIZE) {
            return ['ok' => false, 'file' => null, 'error' => 'Dosya boyutu en fazla 5MB olabilir: ' . $originalName];
        }

        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (!in_array($extension, ALLOWED_IMAGE_EXTENSIONS, true)) {
            return ['ok' => false, 'file' => null, 'error' => 'Sadece JPG, PNG, GIF veya WEBP görseller yüklenebilir: ' . $originalName];
        }

        $tmpName = (string)($file['tmp_name'] ?? '');
        if ($tmpName === '' || !is_uploaded_file($tmpName)) {
            return ['ok' => false, 'file' => null, 'error' => 'Dosya yüklenemedi.'];
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($tmpName);
        $imageInfo = @getimagesize($tmpName);
        if (!in_array($mimeType, ALLOWED_IMAGE_TYPES, true) || $imageInfo === false) {
            return ['ok' => false, 'file' => null, 'error' => 'Geçersiz görsel dosyası: ' . $originalName];
        }

        $dir = UPLOADS_PATH . 'products' . DIRECTORY_SEPARATOR;
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            return ['ok' => false, 'file' => null, 'error' => 'Görsel klasörü oluşturulamadı.'];
        }

        // Güvenli adlandırma: özgün ad kullanılmaz.
        $newName = 'img_' . uniqid('', true) . '.' . $extension;
        if (!move_uploaded_file($tmpName, $dir . $newName)) {
            return ['ok' => false, 'file' => null, 'error' => 'Dosya kaydedilemedi: ' . $originalName];
        }
        @chmod($dir . $newName, 0644);

        return ['ok' => true, 'file' => $newName, 'error' => null];
    }
}

if (!function_exists('productDeleteImageFile')) {
    /** uploads/products altındaki bir görsel dosyasını güvenle siler. */
    function productDeleteImageFile(?string $fileName): void
    {
        if ($fileName === null || $fileName === '') {
            return;
        }
        $baseDir = realpath(UPLOADS_PATH . 'products');
        if ($baseDir === false) {
            return;
        }
        $safeName = basename($fileName);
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

if (!function_exists('productGetImages')) {
    /**
     * Ürüne ait görselleri sırayla döndürür.
     * Tablo yoksa eski products.image alanından tek kayıt döndürür.
     *
     * @return array<int,array{id:?int,file_name:string}>
     */
    function productGetImages(PDO $pdo, int $productId): array
    {
        $images = [];
        try {
            $stmt = $pdo->prepare(
                "SELECT id, file_name FROM product_images WHERE product_id = ? ORDER BY sort_order ASC, id ASC"
            );
            $stmt->execute([$productId]);
            foreach ($stmt->fetchAll() as $row) {
                $images[] = ['id' => (int)$row['id'], 'file_name' => (string)$row['file_name']];
            }
        } catch (Throwable $e) {
            $images = [];
        }

        if (empty($images)) {
            try {
                $stmt = $pdo->prepare("SELECT image FROM products WHERE id = ?");
                $stmt->execute([$productId]);
                $legacy = (string)($stmt->fetchColumn() ?: '');
                if ($legacy !== '') {
                    $images[] = ['id' => null, 'file_name' => $legacy];
                }
            } catch (Throwable $e) {
                // yoksay
            }
        }

        return $images;
    }
}

if (!function_exists('productNormalizeUploads')) {
    /**
     * $_FILES['images'] (çoklu) ve varsa eski $_FILES['image'] (tekli)
     * girdilerini tek diziye çevirir. Boş girdiler atlanır.
     *
     * @return array<int,array{name:string,type:string,tmp_name:string,error:int,size:int}>
     */
    function productNormalizeUploads(): array
    {
        $files = [];

        if (!empty($_FILES['images']) && is_array($_FILES['images']['name'] ?? null)) {
            $names = $_FILES['images']['name'];
            foreach ($names as $key => $name) {
                $error = (int)($_FILES['images']['error'][$key] ?? UPLOAD_ERR_NO_FILE);
                if ($error === UPLOAD_ERR_NO_FILE && (string)$name === '') {
                    continue;
                }
                $files[] = [
                    'name'     => (string)$name,
                    'type'     => (string)($_FILES['images']['type'][$key] ?? ''),
                    'tmp_name' => (string)($_FILES['images']['tmp_name'][$key] ?? ''),
                    'error'    => $error,
                    'size'     => (int)($_FILES['images']['size'][$key] ?? 0),
                ];
            }
        }

        if (!empty($_FILES['image']['name']) && is_array($_FILES['image'])
            && (int)($_FILES['image']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $files[] = [
                'name'     => (string)$_FILES['image']['name'],
                'type'     => (string)($_FILES['image']['type'] ?? ''),
                'tmp_name' => (string)($_FILES['image']['tmp_name'] ?? ''),
                'error'    => (int)($_FILES['image']['error'] ?? UPLOAD_ERR_NO_FILE),
                'size'     => (int)($_FILES['image']['size'] ?? 0),
            ];
        }

        return $files;
    }
}
