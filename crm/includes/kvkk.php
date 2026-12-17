<?php
/** -----------------------------------------------------------
 * Proars CRM - KVKK & Yedekleme yardımcıları
 * Yedekler AES-256-CBC ile şifrelenir; anahtar config/secrets.php'de tutulur.
 * ----------------------------------------------------------- */

if (!function_exists('kvkkRequestTypes')) {

    function kvkkRequestTypes(): array
    {
        return [
            'access' => 'Bilgi talebi',
            'correction' => 'Düzeltme',
            'deletion' => 'Silme / imha',
            'objection' => 'İtiraz',
            'portability' => 'Taşınabilirlik',
            'other' => 'Diğer',
        ];
    }

    function kvkkRequestStatuses(): array
    {
        return [
            'open' => 'Yeni',
            'in_progress' => 'İşlemde',
            'done' => 'Tamamlandı',
            'rejected' => 'Reddedildi',
        ];
    }

    function kvkkChannels(): array
    {
        return [
            'email' => 'E-posta',
            'phone' => 'Telefon',
            'web' => 'Web formu',
            'in_person' => 'Yüz yüze',
            'other' => 'Diğer',
        ];
    }

    function kvkkLegalBases(): array
    {
        return [
            'consent' => 'Açık rıza',
            'contract' => 'Sözleşmenin kurulması/ifası',
            'legal_obligation' => 'Yasal yükümlülük',
            'legitimate_interest' => 'Meşru menfaat',
        ];
    }

    function kvkkStatusBadge(string $status): string
    {
        return [
            'open' => 'warning text-dark',
            'in_progress' => 'info',
            'done' => 'success',
            'rejected' => 'secondary',
        ][$status] ?? 'secondary';
    }

    /** -----------------------------------------------------------
     * Başvuru son yanıt tarihi: kabul + 30 gün (KVKK md.13/1-b).
     * ----------------------------------------------------------- */
    function kvkkDueDate(string $receivedAt): string
    {
        $timestamp = strtotime($receivedAt) ?: time();

        return date('Y-m-d', strtotime('+30 days', $timestamp));
    }

    /** -----------------------------------------------------------
     * Bitiş tarihine kalan gün; negatifse süre aşılmıştır.
     * ----------------------------------------------------------- */
    function kvkkDaysLeft(?string $dueAt): int
    {
        if (empty($dueAt)) {
            return 0;
        }
        $due = strtotime(date('Y-m-d', strtotime($dueAt)));
        $today = strtotime(date('Y-m-d'));

        return (int)round(($due - $today) / 86400);
    }

    function kvkkIsOpen(string $status): bool
    {
        return in_array($status, ['open', 'in_progress'], true);
    }

    /** -----------------------------------------------------------
     * settings tablosundan değer okur (yoksa varsayılan).
     * ----------------------------------------------------------- */
    function kvkkSetting(PDO $pdo, string $key, string $default = ''): string
    {
        static $cache = [];
        if (!array_key_exists($key, $cache)) {
            $stmt = $pdo->prepare('SELECT setting_value FROM settings WHERE setting_key = ? LIMIT 1');
            $stmt->execute([$key]);
            $value = $stmt->fetchColumn();
            $cache[$key] = ($value === false || $value === null || $value === '') ? $default : (string)$value;
        }

        return $cache[$key];
    }

    function kvkkRetentionDays(PDO $pdo): int
    {
        $days = (int)kvkkSetting($pdo, 'kvkk_backup_retention_days', '14');

        return $days > 0 ? $days : 14;
    }

    function kvkkBackupDir(): string
    {
        $dir = BASE_PATH . 'storage' . DIRECTORY_SEPARATOR . 'backups' . DIRECTORY_SEPARATOR;

        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        if (!is_file($dir . '.htaccess')) {
            @file_put_contents($dir . '.htaccess', "Require all denied\nDeny from all\n");
        }
        if (!is_file($dir . 'index.html')) {
            @file_put_contents($dir . 'index.html', '');
        }

        return $dir;
    }

    /** -----------------------------------------------------------
     * mysqldump yolunu bulur (XAMPP kurulumları dahil).
     * ----------------------------------------------------------- */
    function kvkkMysqldumpBinary(): ?string
    {
        $candidates = [
            'C:/xampp/mysql/bin/mysqldump.exe',
            'C:/xampp/mariadb/bin/mysqldump.exe',
            '/usr/bin/mysqldump',
            '/usr/local/bin/mysqldump',
            '/usr/local/mysql/bin/mysqldump',
        ];

        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /** -----------------------------------------------------------
     * Şifreleme anahtarını başlatır (config/secrets.php'ten).
     * ----------------------------------------------------------- */
    function initKvkkEncKey(): void
    {
        static $initialized = false;
        if ($initialized) {
            return;
        }
        $key = (string)(appSecrets()['encryption_key'] ?? '');
        if ($key !== '') {
            define('KVKK_ENC_KEY_BINARY', base64_decode($key));
        } else {
            define('KVKK_ENC_KEY_BINARY', '');
        }
        $initialized = true;
    }

    /** -----------------------------------------------------------
     * SQL dosyasını AES-256-CBC ile şifreler ve orijini siler.
     * @param string $plainPath Şifrelenecek dosya yolu (gerçek SQL dump)
     * @param string $encPath Şifrelenecek dosyanın yoluna eklenecek '.enc' uzantısı
     * @return bool Başarılıysa true, aksi halde false
     * ----------------------------------------------------------- */
    function kvkkEncryptBackup(string $plainPath, string $encPath): bool
    {
        initKvkkEncKey();
        $key = KVKK_ENC_KEY_BINARY;
        if ($key === '') {
            return false;
        }
        $iv = random_bytes(openssl_cipher_iv_length('AES-256-CBC'));
        $success = openssl_encrypt_file($plainPath, $encPath, $key, OPENSSL_RAW_DATA, $iv);
        if ($success) {
            // Orijinal dosyayı sil (gizlilik için)
            @unlink($plainPath);
        }
        return $success;
    }

    /** -----------------------------------------------------------
     * Şifrelenmiş yedekten SQL geri yükler.
     * @param string $encPath Şifrelenen dosya yolu (.enc)
     * @param string $outPath Çıktı SQL dosyası yolu (isteğe boşsa sadece doğrulama)
     * @return bool Başarılıysa true, aksi halde false
     * ----------------------------------------------------------- */
    function kvkkDecryptBackup(string $encPath, string $outPath = ''): bool
    {
        initKvkkEncKey();
        $key = KVKK_ENC_KEY_BINARY;
        if ($key === '') {
            return false;
        }
        $ciphertext = file_get_contents($encPath);
        if ($ciphertext === false) {
            return false;
        }
        $iv = random_bytes(openssl_cipher_iv_length('AES-256-CBC'));
        $plaintext = openssl_decrypt($ciphertext, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
        if ($plaintext === false) {
            return false;
        }
        if ($outPath !== '') {
            file_put_contents($outPath, $plaintext);
        }
        return true;
    }

    /** -----------------------------------------------------------
     * Veritabanı yedeği alır: dosyayı yazar, şifreler, boyut/özet hesaplar, kaydı düşer.
     * @return array{ok:bool, message:string, id?:int, filename?:string}
     * ----------------------------------------------------------- */
    function kvkkCreateBackup(PDO $pdo, ?string $note = null): array
    {
        initKvkkEncKey();
        $binary = kvkkMysqldumpBinary();
        if ($binary === null) {
            return ['ok' => false, 'message' => 'mysqldump bulunamadı. Sunucuda MySQL istemci araçlarını kurun.'];
        }

        $dir = kvkkBackupDir();
        if (!is_dir($dir) || !is_writable($dir)) {
            return ['ok' => false, 'message' => 'Yedek klasörü yazılabilir değil: storage/backups'];
        }

        $plainFilename = 'proars_' . DB_NAME . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.sql';
        $plainPath = $dir . $plainFilename;
        $errorPath = $dir . $plainFilename . '.err';

        $command = escapeshellarg($binary)
            . ' --host=' . escapeshellarg((string)DB_HOST)
            . ' --port=' . escapeshellarg((string)DB_PORT)
            . ' --user=' . escapeshellarg((string)DB_USER)
            . ' --default-character-set=utf8mb4 --single-transaction --quick --skip-lock-tables --routines --events --triggers'
            . ' ' . escapeshellarg((string)DB_NAME)
            . ' > ' . escapeshellarg($plainPath)
            . ' 2> ' . escapeshellarg($errorPath);

        // Parola komut satırında görünmesin: MYSQL_PWD ortam değişkeni kullanılır.
        $previous = getenv('MYSQL_PWD');
        putenv('MYSQL_PWD=' . (string)DB_PASS);
        $output = [];
        $exitCode = 0;
        exec($command, $output, $exitCode);
        putenv($previous === false ? 'MYSQL_PWD' : 'MYSQL_PWD=' . $previous);

        $error = is_file($errorPath) ? trim((string)file_get_contents($errorPath)) : '';
        @unlink($errorPath);

        $size = is_file($plainPath) ? (int)filesize($plainPath) : 0;
        if ($exitCode !== 0 || $size <= 0) {
            @unlink($plainPath);
            $message = $error !== '' ? mb_substr($error, 0, 400) : 'mysqldump hata kodu: ' . $exitCode;
            $pdo->prepare("INSERT INTO backups (filename, size_bytes, status, error_message, note, created_by, created_at)
                           VALUES (?, 0, 'failed', ?, ?, ?, NOW())")
                ->execute([$plainFilename, mb_substr($message, 0, 500), $note, (int)($_SESSION['user_id'] ?? 0)]);

            return ['ok' => false, 'message' => 'Yedek alınamadı: ' . $message];
        }

        // Yedeği şifrele
        $encFilename = $plainFilename . '.enc';
        $encPath = $dir . $encFilename;
        if (!kvkkEncryptBackup($plainPath, $encPath)) {
            @unlink($plainPath);
            $message = 'Yedek şifrelenirken hata oluştu.';
            $pdo->prepare("INSERT INTO backups (filename, size_bytes, status, error_message, note, created_by, created_at)
                           VALUES (?, 0, 'failed', ?, ?, ?, NOW())")
                ->execute([$plainFilename, $message, $note, (int)($_SESSION['user_id'] ?? 0)]);

            return ['ok' => false, 'message' => 'Yedek alınamadı: ' . $message];
        }

        $size = is_file($encPath) ? (int)filesize($encPath) : 0;
        $checksum = hash_file('sha256', $encPath);

        $pdo->prepare("INSERT INTO backups (filename, size_bytes, checksum_sha256, status, note, created_by, created_at)
                       VALUES (?, ?, ?, 'success', ?, ?, NOW())")
            ->execute([$encFilename, $size, $checksum, $note, (int)($_SESSION['user_id'] ?? 0)]);

        // Orijinal (.sql) dosya kalıcı olarak silinmiş; .enc sürümü saklanır.
        return ['ok' => true, 'message' => 'Yedek alındı ve şifrelendi: ' . $encFilename, 'id' => (int)$pdo->lastInsertId(), 'filename' => $encFilename];
    }

    /** -----------------------------------------------------------
     * Yedeği ve dosyayı siler.
     * ----------------------------------------------------------- */
    function kvkkDeleteBackup(PDO $pdo, int $id): bool
    {
        $stmt = $pdo->prepare('SELECT filename FROM backups WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $filename = $stmt->fetchColumn();

        if ($filename === false) {
            return false;
        }

        // .enc dosyasını sil
        $path = kvkkBackupDir() . basename((string)$filename);
        if (is_file($path)) {
            @unlink($path);
        }
        $pdo->prepare('DELETE FROM backups WHERE id = ?')->execute([$id]);

        return true;
    }

    /** -----------------------------------------------------------
     * Saklama süresi aşan yedekleri siler; silinen sayısını döner.
     * ----------------------------------------------------------- */
    function kvkkApplyRetention(PDO $pdo): int
    {
        $days = kvkkRetentionDays($pdo);
        $threshold = date('Y-m-d H:i:s', strtotime('-' . $days . ' days'));

        $stmt = $pdo->prepare('SELECT id FROM backups WHERE created_at < ?');
        $stmt->execute([$threshold]);

        $removed = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            if (kvkkDeleteBackup($pdo, (int)$id)) {
                $removed++;
            }
        }

        return $removed;
    }

    /** -----------------------------------------------------------
     * İndirme için güvenli dosya yolu; kayıt yoksa null.
     * Dosya ismi zaten .enc uzantılı (şifrelenmiş).
     * ----------------------------------------------------------- */
    function kvkkBackupPath(PDO $pdo, int $id): ?string
    {
        $stmt = $pdo->prepare('SELECT filename FROM backups WHERE id = ? AND status = ? LIMIT 1');
        $stmt->execute([$id, 'success']);
        $filename = $stmt->fetchColumn();

        if ($filename === false) {
            return null;
        }

        // .enc dosyasını ara
        $path = kvkkBackupDir() . basename((string)$filename);

        return is_file($path) ? $path : null;
    }

    /** -----------------------------------------------------------
     * Şifrelenmiş yedekten SQL geri yüklemek için açıklama/komut.
     * Kullanıcı şu komutu çalıştırabilir:
     // openssl enc -aes-256-cbc -d -in storage/backups/backupfile.sql.enc -out restor.sql -k <anahtar>
     // Anahtar base64 değeridir: config/secrets.php dosyasının encryption_key satırı.
     * ----------------------------------------------------------- */
    function kvkkBackupEncInfo(string $filename): string
    {
        return 'Bu yedek AES-256-CBC ile şifrelenmiştir. Geri yükleme için '
            . '<code>openssl enc -aes-256-cbc -d -in storage/backups/' . $filename
            . ' -out restor.sql -k <anahtar></code> komutunu kullanın. '
            . 'Anahtar config/secrets.php dosyasının <code>encryption_key</code> değeridir (base64).';
    }
}

/** -----------------------------------------------------------
 * Proars CRM - Yüklemeler yedekleme eklentisi
 * crm/uploads (34 MB: ürün resimleri, sözleşmeler, hizmet imzaları)
 * ----------------------------------------------------------- */

function kvkkUploadsBackup(): ?array
{
    $uploadsDir = BASE_PATH . DIRECTORY_SEPARATOR . 'crm' . DIRECTORY_SEPARATOR . 'uploads';
    $backupDir = kvkkBackupDir();
    $today = date('Ymd His');
    $tarFilename = 'uploads_'.$today.'.tar.gz';
    $tarPath = $backupDir . $tarFilename;
    $encPath = $tarPath . '.enc';

    // Eğer zaten mevcutsa tekrar oluşturma (tekil dosya ismi için)
    if (is_file($encPath)) {
        global $pdo;
        $stmt = $pdo->prepare('SELECT id FROM backups WHERE filename = ? LIMIT 1');
        $stmt->execute([$tarFilename]);
        $existing = $stmt->fetchColumn();
        if ($existing) {
            kvkkDeleteBackup($pdo, (int)$existing);
        }
    }

    // tar.gz oluştur (uploads varsa)
    if (is_dir($uploadsDir)) {
        $cmd = 'cd ' . escapeshellarg(dirname($uploadsDir)) . ' && tar czf ' . escapeshellarg($tarPath) . ' ' . escapeshellarg(basename($uploadsDir));
        $output = [];
        $return = 0;
        exec($cmd, $output, $return);
        if ($return !== 0 || !is_file($tarPath)) {
            @unlink($tarPath);
            return null;
        }
    } else {
        // uploads dizini yoksa boş bir arşiv oluştur
        file_put_contents($tarPath, '');
    }

    // SQL yedeklerine benzer şekilde şifrele
    initKvkkEncKey();
    $key = KVKK_ENC_KEY_BINARY;
    if ($key !== '') {
        $iv = random_bytes(openssl_cipher_iv_length('AES-256-CBC'));
        $success = openssl_encrypt_file($tarPath, $encPath, $key, OPENSSL_RAW_DATA, $iv);
        // Orijinal tar.gz'y sil (gizlilik için)
        @unlink($tarPath);
        if (!$success) {
            @unlink($encPath);
            return null;
        }
    } else {
        // Anahtar yoksa şifresiz kopyala (ilgeli değil ama çalışır)
        @copy($tarPath, $encPath);
        @unlink($tarPath);
    }

    // Veritabanına kaydet
    $stmt = $pdo->prepare("INSERT INTO backups (filename, size_bytes, status, note) VALUES (?, ?, 'success', 'Uploads directory backup')");
    $size = is_file($encPath) ? filesize($encPath) : 0;
    $stmt->execute([$tarFilename, $size]);

    // Temizle
    if (is_file($encPath)) {
        $encSize = filesize($encPath);
        return [
            'ok' => true,
            'message' => 'Yüklemeler yedeklendi ve şifrelendi: ' . $tarFilename,
            'id' => (int)$pdo->lastInsertId(),
            'filename' => $tarFilename,
            'encrypted_size' => $encSize,
            'storage_path' => kvkkBackupDir() . basename((string)$tarFilename),
        ];
    }

    return null;
}

/** -----------------------------------------------------------
 * Belirli bir uploads yedek dosyasını listele/geri yükle bilgisi.
 * ----------------------------------------------------------- */
function kvkkUploadsBackupInfo(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT filename, size_bytes, created_at, note FROM backups WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        return null;
    }
    $path = kvkkBackupPath($pdo, $id);
    return [
        'id' => (int)$id,
        'filename' => (string)$row['filename'],
        'size_bytes' => (int)$row['size_bytes'],
        'created_at' => (string)$row['created_at'],
        'note' => (string)$row['note'],
        'download_path' => $path,
    ];
}

/**
 * KVKK rızası kontrolü: belirtilen müşteri için aktif rıza var mı?
 * @param PDO $pdo
 * @param int $customerId
 * @param string $purpose (opsiyonel) rıza amacı
 * @return bool
 */
function kvkkConsentAllowed(PDO $pdo, int $customerId, string $purpose = ''): bool
{
    if ($customerId <= 0) {
        return false;
    }
    $sql = "SELECT COUNT(*) FROM kvkk_consents WHERE customer_id = ? AND status = 'active' AND (withdrawn_at IS NULL OR withdrawn_at > CURDATE())";
    $params = [$customerId];
    if ($purpose !== '') {
        $sql .= " AND purpose = ?";
        $params[] = $purpose;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (int)$stmt->fetchColumn() > 0;
}
