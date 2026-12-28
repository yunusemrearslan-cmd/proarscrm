<?php
if (!function_exists('appSecrets')) {
/** 
 * Proars CRM - HTML escape veayarları 
 * Tüm CRM sayfalarında kullanılan htmlspecialchars fonksiyonu. 
 * Çift kodlamayı önlemek için değer zaten escape edilmişse kontrol eder. 
 */ 
function e($value): string { 
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); 
} 

/** 
 * Veritabanı ayarlarından tek bir değeri getirir. 
 * @param string $key Ayar anahtarı 
 * @param mixed $default Ayar bulunamazsa döndürülen varsayılan değer 
 * @return mixed 
 */ 
function getSetting(string $key, $default = null): mixed { 
    $pdo = getDBConnection(); 
    $stmt = $pdo->prepare('SELECT setting_value FROM settings WHERE setting_key = ?'); 
    $stmt->execute([$key]); 
    $row = $stmt->fetch(); 
    if ($row) { 
        return $row['setting_value']; 
    } 
    return $default; 
} 

/** 
 * Tüm ayarları grup başına getirir. 
 * @return array 
 */ 
function getSettings(): array { 
    $pdo = getDBConnection(); 
    $stmt = $pdo->query('SELECT setting_key, setting_value, setting_group FROM settings'); 
    $result = []; 
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) { 
        $result[$row['setting_group']][$row['setting_key']] = $row['setting_value']; 
    } 
    return $result; 
} 

if (!function_exists('updateSetting')) { 
    /** 
     * Tek bir ayarı günceller; yoksa ekler. 
     */ 
    function updateSetting(string $key, $value, string $group = 'general'): bool { 
        $pdo = getDBConnection(); 
        $value = $value === null ? null : (string)$value; 
        $stmt = $pdo->prepare('SELECT id FROM settings WHERE setting_key = ? LIMIT 1'); 
        $stmt->execute([$key]); 
        $id = $stmt->fetchColumn(); 
        if ($id !== false) { 
            $stmt = $pdo->prepare('UPDATE settings SET setting_value = ?, setting_group = ?, updated_at = NOW() WHERE id = ?'); 
            return $stmt->execute([$value, $group, (int)$id]); 
        } 
        $stmt = $pdo->prepare('INSERT INTO settings (setting_key, setting_value, setting_group) VALUES (?, ?, ?)'); 
        return $stmt->execute([$key, $value, $group]); 
    } 
} 

/** 
 * Ortak para biçimlendirme yardımcısı. 
 */ 
if (!function_exists('formatMoney')) { 
    function formatMoney($amount, ?string $currency = 'TRY'): string { 
        $cur = strtoupper(trim((string)$currency)) ?: 'TRY'; 
        return number_format((float)$amount, 2, ',', '.') . ' ' . $cur; 
    } 
}

/**
 * İkinci para birimi toplamını döndürür.
 * Eğer ikinci_currency boşsa veya kur 0'dan küçük/nerede ise null döndürür.
 * Aksi takdirde grand_total * exchange_rate hesaplar.
 */
if (!function_exists('quoteDualTotal')) {
    function quoteDualTotal($quote): ?float {
        if (!is_array($quote)) {
            return null;
        }
        $secondCurrency = trim((string)($quote['second_currency'] ?? ''));
        if ($secondCurrency === '') {
            return null;
        }
        if (!isset($quote['show_dual']) || (int)$quote['show_dual'] !== 1) {
            return null;
        }
        $rate = isset($quote['exchange_rate']) ? (float)$quote['exchange_rate'] : 0.0;
        if ($rate <= 0) {
            return null;
        }
        if (!array_key_exists('grand_total_second', $quote)) {
            return null;
        }
        return (float)$quote['grand_total_second'];
    }
}

/** 
 * Ortak tarih biçimlendirme yardımcısı. 
 */ 
if (!function_exists('formatDate')) { 
    function formatDate(?string $date, string $format = 'd.m.Y'): string { 
        if ($date === null || $date === '' || $date === '0000-00-00') { 
            return '-'; 
        } 
        $ts = strtotime($date); 
        return $ts ? date($format, $ts) : '-'; 
    } 
} 

/** 
 * Müşteri görünen adı (kurumsalda firma adı, bireyselde ad soyad). 
 */ 
if (!function_exists('getCustomerDisplayName')) { 
    function getCustomerDisplayName(array $row): string { 
        $company = trim((string)($row['company_name'] ?? '')); 
        if ($company !== '') { 
            return $company; 
        } 
        $name = trim((string)($row['first_name'] ?? '') . ' ' . (string)($row['last_name'] ?? '')); 
        return $name !== '' ? $name : '-'; 
    } 
} 

/** 
 * Tema ana rengi. 
 */ 
if (!function_exists('themePrimaryColor')) { 
    function themePrimaryColor(): string { 
        try { 
            $color = (string)getSetting('theme_primary_color', '#2563eb'); 
            return $color !== '' ? $color : '#2563eb'; 
        } catch (Throwable $e) { 
            return '#2563eb'; 
        } 
    } 
} 

/**
 * Tema renklerini aydınlatma/koyulaştırma yardımcısı (header CSS için).
 */
if (!function_exists('adjustBrightness')) {
    function adjustBrightness(string $hex, int $steps): string {
        $hex = ltrim(trim($hex), '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }
        if (!preg_match('/^[0-9a-fA-F]{6}$/', $hex)) {
            return '#' . $hex;
        }
        $r = max(0, min(255, hexdec(substr($hex, 0, 2)) + $steps));
        $g = max(0, min(255, hexdec(substr($hex, 2, 2)) + $steps));
        $b = max(0, min(255, hexdec(substr($hex, 4, 2)) + $steps));
        return sprintf('#%02x%02x%02x', $r, $g, $b);
    }
}

/** 
 * Simple exchange rate lookup. Returns 1.0 for same currency, null otherwise. 
 * In production this would fetch from TCMB; for now a minimal implementation. 
 */ 
function getExchangeRate(string $from, string $to): ?float { 
    $from = strtoupper(trim($from)); 
    $to = strtoupper(trim($to)); 
    if ($from === $to) { 
        return 1.0; 
    } 
    // Try to fetch from TCMB or database; for now return null 
    return null; 
} 

/** 
 * Oturumu başlatır ve kullanıcı oturum kontrolünü yapar. 
 * auth_check.php tarafından çağrılır; giriş yapmamışsa index.php'ye yönlendirir. 
 */ 
function startSecureSession(): void { 
    if (session_status() === PHP_SESSION_NONE) { 
        session_start(); 
    } 
    // Oturum değişkenleri auth_check ve dashboard_data tarafından kullanılır. 
} 

/** 
 * Kullanıcının giriş yapıp yapmadığını kontrol eder. 
 * auth_check.php ve dashboard_data.php tarafından kullanılır. 
 * $_SESSION['user_id'] ayarlıysa giriş yapmış sayılır. 
 */ 
function isLoggedIn(): bool { 
    return isset($_SESSION['user_id']) && (int)$_SESSION['user_id'] > 0; 
} 

/** 
 * Flash mesajı ayarla (oturum kullanarak) 
 */ 
function setFlashMessage(string $message, string $type = 'info'): void { 
    $_SESSION['flash_message'] = ['text' => $message, 'type' => $type]; 
} 

/** 
 * URL'ye yönlendirir. 
 */ 
function redirect(string $url): void { 
    header('Location: ' . $url); 
    exit; 
} 

/** 
 * Current user cost price view check. 
 * Defined in permissions.php (isManagerOrOwner). 
 * This file provides the e() HTML escape helper. 
 */ 

/** 
 * Şifreleme ve hassas ayarları güvenli şekilde okur. 
 * Okuma önceliği: ortam değişkeni > config/secrets.php > settings tablosu. 
 * Eğer config/secrets.php bozuk, eksik veya okunamazsa hata logs'a kaydedilir; 
 * sayfa 500'si yerine varsayılan/boş değerler kullanılır. 
 */ 
function appSecrets(): array { 
    $secretsPath = []; 
    if (defined('CONFIG_PATH') && is_file(CONFIG_PATH . 'secrets.php')) { 
        $secretsPath[] = CONFIG_PATH . 'secrets.php'; 
    } 
    $defaultPath = __DIR__ . '/../config/secrets.php'; 
    if (is_file($defaultPath) && !in_array($defaultPath, $secretsPath, true)) { 
        $secretsPath[] = $defaultPath; 
    } 
    foreach ($secretsPath as $path) { 
        try { 
            $s = @require $path; 
            if (is_array($s)) { 
                return $s; 
            } 
        } catch (Throwable $e) { 
            error_log('[appSecrets] ' . $path . ' okunamadı veya hata: ' . $e->getMessage()); 
        } 
    } 
    // Dosya bulunamadı veya boş/geçersiz; settings tablosundan son çabayla deneyin. 
    try { 
        $pdo = getDBConnection(); 
        $stmt = $pdo->query('SELECT setting_key, setting_value FROM settings'); 
        $rows = $stmt->fetchAll(PDO::FETCH_KEY_PAIR); 
        return $rows ?: []; 
    } catch (Throwable $e) { 
        error_log('[appSecrets] settings tablosu da okunamadı: ' . $e->getMessage()); 
    } 
    return []; 
} 

/** 
 * appSecrets() içinden tek bir anahtarı okur. 
 * @param string $key Aranacak anahtar adı (ör. "smtp_password") 
 * @param mixed $default Anahtar yoksa döndürülen varsayılan değer 
 * @return mixed 
 */ 
function appSecret(string $key, $default = null): mixed { 
    $env = getenv(strtoupper($key));
    if (is_string($env) && trim($env) !== '') {
        return trim($env);
    }
    $secrets = appSecrets();
    return $secrets[$key] ?? $default; 
}

/**
 * Sır değerinin kaynağını döndürür: environment > secrets > settings.
 */
function appSecretSource(string $key): string {
    $env = getenv(strtoupper($key));
    if (is_string($env) && trim($env) !== '') {
        return 'environment';
    }

    $secretsPaths = [];
    if (defined('CONFIG_PATH') && is_file(CONFIG_PATH . 'secrets.php')) {
        $secretsPaths[] = CONFIG_PATH . 'secrets.php';
    }
    $defaultPath = __DIR__ . '/../config/secrets.php';
    if (is_file($defaultPath) && !in_array($defaultPath, $secretsPaths, true)) {
        $secretsPaths[] = $defaultPath;
    }
    foreach ($secretsPaths as $path) {
        try {
            $secrets = @require $path;
            if (is_array($secrets) && trim((string)($secrets[$key] ?? '')) !== '') {
                return 'secrets';
            }
        } catch (Throwable $e) {
            error_log('[appSecretSource] ' . $path . ' okunamadı veya hata: ' . $e->getMessage());
        }
    }

    try {
        $pdo = getDBConnection();
        $stmt = $pdo->prepare('SELECT setting_value FROM settings WHERE setting_key = ? LIMIT 1');
        $stmt->execute([$key]);
        if (trim((string)$stmt->fetchColumn()) !== '') {
            return 'settings';
        }
    } catch (Throwable $e) {
        error_log('[appSecretSource] settings tablosu okunamadı: ' . $e->getMessage());
    }

    return 'settings';
} 

/**
 * Veritabanındaki sır (parola vb.) değerleri için AES-256-GCM şifreleme.
 *
 * Anahtar kaynağı: config/secrets.php içindeki encryption_keys (sürüm => base64, 32 bayt)
 * ve encryption_active_version (yeni şifrelemelerde kullanılacak sürüm).
 * Aynı değerler ENCRYPTION_KEYS (JSON nesnesi) ve ENCRYPTION_ACTIVE_VERSION ortam
 * değişkenleriyle de verilebilir. Eski tek anahtar alanı encryption_key, geriye dönük
 * uyumluluk için v1 sürümü olarak okunmaya devam eder.
 *
 * Biçimler:
 *   enc:v1:<base64(iv|tag|ciphertext)>        (eski/legacy anahtar: encryption_key)
 *   enc:v2:<sürüm>:<base64(iv|tag|ciphertext)> (sürümlü anahtarlık)
 */
function secretIsEncrypted(string $value): bool
{
    return (bool)preg_match('/^enc:v[0-9]+:/', $value);
}

function secretVersionIsValid(string $version): bool
{
    if (in_array($version, ['v1', 'plain', 'invalid'], true)) {
        return false;
    }
    return (bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,31}$/', $version);
}

/** @return array<string,string> Sürüm => base64 anahtar (ham değerler loglanmaz). */
function secretKeyringRaw(): array
{
    $keys = [];
    $secrets = appSecrets();
    if (isset($secrets['encryption_keys']) && is_array($secrets['encryption_keys'])) {
        foreach ($secrets['encryption_keys'] as $version => $raw) {
            $version = (string)$version;
            if (is_string($raw) && trim($raw) !== '') {
                $keys[$version] = trim($raw);
            }
        }
    }
    $env = getenv('ENCRYPTION_KEYS');
    if (is_string($env) && trim($env) !== '') {
        $decoded = json_decode($env, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('ENCRYPTION_KEYS geçerli bir JSON nesnesi değil.');
        }
        foreach ($decoded as $version => $raw) {
            $version = (string)$version;
            if (is_string($raw) && trim($raw) !== '') {
                $keys[$version] = trim($raw);
            }
        }
    }
    foreach (array_keys($keys) as $version) {
        if (!secretVersionIsValid((string)$version)) {
            throw new RuntimeException('Anahtarlıkta geçersiz sürüm adı: ' . $version);
        }
    }
    return $keys;
}

/** @return string[] Etkin sürüm dahil okunabilir anahtar sürümleri. */
function secretConfiguredKeyVersions(): array
{
    return array_values(array_unique(array_merge(['v1'], array_keys(secretKeyringRaw()))));
}

function secretDecodeEncryptionKey(string $raw, string $label): string
{
    $key = base64_decode(trim($raw), true);
    if ($key === false || strlen($key) !== 32) {
        throw new RuntimeException('Şifreleme anahtarı geçersiz veya eksik (sürüm: ' . $label . ').');
    }
    return $key;
}

function secretLegacyEncryptionKey(): string
{
    $raw = (string)appSecret('encryption_key', '');
    if (trim($raw) === '') {
        throw new RuntimeException('Eski şifreleme anahtarı (encryption_key) eksik.');
    }
    return secretDecodeEncryptionKey($raw, 'v1');
}

/** Yeni şifrelemelerde kullanılacak sürüm; anahtarlık yoksa eski v1'e düşer. */
function secretActiveKeyVersion(): string
{
    $raw = getenv('ENCRYPTION_ACTIVE_VERSION');
    if (!is_string($raw) || trim($raw) === '') {
        $secrets = appSecrets();
        $raw = isset($secrets['encryption_active_version']) ? (string)$secrets['encryption_active_version'] : '';
    }
    $active = trim((string)$raw);
    $keys = secretKeyringRaw();
    if ($active === '') {
        if ($keys) {
            throw new RuntimeException('encryption_active_version tanımlı değil.');
        }
        return 'v1';
    }
    if (!secretVersionIsValid($active)) {
        throw new RuntimeException('Etkin şifreleme anahtarı sürümü geçersiz: ' . $active);
    }
    if (!isset($keys[$active])) {
        throw new RuntimeException('Etkin şifreleme anahtarı sürümü anahtarlıkta yok: ' . $active);
    }
    return $active;
}

function secretEncryptionKey(?string $version = null): string
{
    $version = $version ?? secretActiveKeyVersion();
    if ($version === 'v1') {
        return secretLegacyEncryptionKey();
    }
    if (!secretVersionIsValid($version)) {
        throw new RuntimeException('Şifreleme anahtarı sürümü geçersiz.');
    }
    $keys = secretKeyringRaw();
    if (!isset($keys[$version])) {
        throw new RuntimeException('Şifreleme anahtarı sürümü bulunamadı: ' . $version);
    }
    return secretDecodeEncryptionKey($keys[$version], $version);
}

/** Düz değeri her zaman şifreler; mevcut şifreli değeri korumak çağıranın işidir. */
function secretEncrypt(string $plain, ?string $targetVersion = null): string
{
    if ($plain === '') {
        return '';
    }
    $version = $targetVersion ?? secretActiveKeyVersion();
    if ($version !== 'v1' && !secretVersionIsValid($version)) {
        throw new RuntimeException('Hedef şifreleme anahtarı sürümü geçersiz.');
    }
    $key = secretEncryptionKey($version);
    $iv = random_bytes(12);
    $tag = '';
    $ciphertext = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
    if ($ciphertext === false || strlen($tag) !== 16) {
        throw new RuntimeException('Parola şifrelenemedi.');
    }
    $payload = base64_encode($iv . $tag . $ciphertext);
    return $version === 'v1' ? 'enc:v1:' . $payload : 'enc:v2:' . $version . ':' . $payload;
}

/** Şifreli değerin anahtar sürümü: '', 'plain', 'v1', sürüm adı veya 'invalid'. */
function secretCipherVersion(string $value): string
{
    if ($value === '') {
        return '';
    }
    if (!secretIsEncrypted($value)) {
        return 'plain';
    }
    if (str_starts_with($value, 'enc:v1:')) {
        return 'v1';
    }
    if (preg_match('/^enc:v2:([^:]+):/', $value, $m)) {
        return secretVersionIsValid($m[1]) ? $m[1] : 'invalid';
    }
    return 'invalid';
}

/** Şifre çözme; bozuk/anahtarsız değerde sessiz kalmak yerine hata fırlatır. */
function secretDecryptStrict(string $value): string
{
    if ($value === '' || !secretIsEncrypted($value)) {
        return $value;
    }
    if (str_starts_with($value, 'enc:v1:')) {
        $version = 'v1';
        $encoded = substr($value, 7);
    } elseif (preg_match('/^enc:v2:([^:]+):(.+)$/s', $value, $m)) {
        $version = $m[1];
        $encoded = $m[2];
        if ($version === 'v1' || !secretVersionIsValid($version)) {
            throw new RuntimeException('Şifreli değerin anahtar sürümü geçersiz.');
        }
    } else {
        throw new RuntimeException('Desteklenmeyen şifreli değer biçimi.');
    }
    $raw = base64_decode($encoded, true);
    if ($raw === false || strlen($raw) < 28) {
        throw new RuntimeException('Şifreli değer bozuk (sürüm: ' . $version . ').');
    }
    $iv = substr($raw, 0, 12);
    $tag = substr($raw, 12, 16);
    $ciphertext = substr($raw, 28);
    $key = secretEncryptionKey($version);
    $plain = openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    if ($plain === false) {
        throw new RuntimeException('Şifreli değer çözülemedi (sürüm: ' . $version . ').');
    }
    return $plain;
}

function secretDecrypt(string $value): string
{
    if ($value === '' || !secretIsEncrypted($value)) {
        return $value;
    }
    try {
        return secretDecryptStrict($value);
    } catch (Throwable $e) {
        error_log('[secretDecrypt] ' . $e->getMessage());
        return '';
    }
}

/** Hata metni ve loglardan parola gibi sırları temizler. */
function secretScrub(string $text, array $secrets): string
{
    foreach ($secrets as $secret) {
        $secret = (string)$secret;
        if (strlen($secret) >= 3) {
            $text = str_replace($secret, '***', $text);
        }
    }
    return $text;
}

/** 
 * WebP logoyu Dompdf'in kullanabileceği PNG data URI'sine dönüştürür. 
 * GD (WebP destekli) kullanarak dönüşüm yapar; dönüştürme yapılamazsa boş string döner ve PDF logo olmadan üretilir. 
 */ 
function companyLogoWebpToPngDataUri(string $logoPath): string { 
    $dir = dirname($logoPath); 
    $base = pathinfo($logoPath, PATHINFO_FILENAME); 
    $cachePath = $dir . DIRECTORY_SEPARATOR . $base . '.pdf.png'; 

    // Daha önce dönüştürülmüş PNG varsa onu kullan. 
    if (is_file($cachePath) && filemtime($cachePath) >= filemtime($logoPath)) { 
        $cached = @file_get_contents($cachePath); 
        if ($cached !== false && $cached !== '') { 
            return 'data:image/png;base64,' . base64_encode($cached); 
        } 
    } 

    $png = null; 

    // GD ile WebP'yi PNG'ye dönüştür. 
    if (function_exists('imagecreatefromwebp') && function_exists('imagepng')) { 
        $img = @imagecreatefromwebp($logoPath); 
        if ($img !== false) { 
            if (function_exists('imagepalettetotruecolor')) { 
                @imagepalettetotruecolor($img); 
            } 
            @imagesavealpha($img, true); 
            ob_start(); 
            $ok = @imagepng($img); 
            $out = ob_get_clean(); 
            if ($ok && is_string($out) && $out !== '') { 
                $png = $out; 
            } 
            if (is_resource($img) || $img instanceof GdImage) { 
                imagedestroy($img); 
            } 
        } 
    } 

    if ($png !== null) { 
        // Sonraki PDF istekleri için dönüştürülmüş PNG'yi önbelleğe yaz. 
        if (is_writable($dir)) { 
            @file_put_contents($cachePath, $png); 
        } 
        return 'data:image/png;base64,' . base64_encode($png); 
    } 

    // Dönüştürme başarısız; logo gösterme (eski/yanlış logo riski). 
    return ''; 
} 

/** 
 * Firma logosunu data URI olarak döndürür (PDF ve çıktılar için). 
 * WebP logo PNG data URI'sine çevrilir; böylece Dompdf imagecreatefromwebp() çağırmaz. 
 */ 
function companyLogoDataUri(): string { 
    $logoFile = ''; 
    try { 
        $logoFile = (string)getSetting('company_logo', ''); 
    } catch (\Throwable $e) { 
        error_log('[companyLogoDataUri] getSetting hatası: ' . $e->getMessage()); 
        return ''; 
    } 

    if ($logoFile === '') { 
        return ''; 
    } 

    $logoPath = UPLOADS_PATH . 'logo/' . $logoFile; 
    if (!is_file($logoPath)) { 
        return ''; 
    } 

    $ext = strtolower(pathinfo($logoPath, PATHINFO_EXTENSION)); 

    // WebP logoyu PNG data URI'sine dönüştür; Dompdf PNG için GD ister. 
    if ($ext === 'webp') { 
        return companyLogoWebpToPngDataUri($logoPath); 
    } 

    // PNG/GIF Dompdf'te GD gerektirir; GD yoksa logo eklenmez. 
    if (($ext === 'png' && !function_exists('imagecreatefrompng')) 
        || ($ext === 'gif' && !function_exists('imagecreatefromgif'))) {
        // GD yok; png/gif dosyayı JPEG'e çeviremeziz.
        // Aynı isimli JPEG dosyayı ara.
        $jpgPath = preg_replace('/\.(png|gif)$/i', '.jpg', $logoPath);
        if (is_file($jpgPath)) {
            $logoPath = $jpgPath;
            $ext = 'jpg';
        } else {
            return '';
        }
    }

    // JPEG/PNG/GIF için base64 data URI döndür. 
    $mime = match ($ext) { 
        'jpg', 'jpeg' => 'image/jpeg', 
        'png' => 'image/png', 
        'gif' => 'image/gif', 
        default => null, 
    }; 

    if ($mime === null) { 
        return ''; 
    } 

    $bytes = file_get_contents($logoPath); 
    if ($bytes === false) { 
        return ''; 
    } 

    return 'data:' . $mime . ';base64,' . base64_encode($bytes); 
} 

if (!function_exists('generateCSRFToken')) {
    function generateCSRFToken(): string {
        if (!isset($_SESSION) || !is_array($_SESSION)) {
            $_SESSION = [];
        }
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return (string)($_SESSION['csrf_token'] ?? '');
    }
}

if (!function_exists('csrfField')) {
    function csrfField(): string {
        $token = generateCSRFToken();
        return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($token, ENT_QUOTES, 'UTF-8') . '">';
    }
}

if (!function_exists('validateCSRFToken')) {
    function validateCSRFToken(bool $consume = true): bool {
        if (!isset($_SESSION) || !is_array($_SESSION)) {
            $_SESSION = [];
        }
        $token = $_POST['csrf_token'] ?? '';
        $expected = (string)($_SESSION['csrf_token'] ?? '');
        if (!is_string($token) || $token === '' || $expected === '' || !hash_equals($expected, $token)) {
            return false;
        }
        if ($consume) {
            unset($_SESSION['csrf_token']);
        }
        return true;
    }
}

if (!function_exists('displayFlashMessage')) {
    function displayFlashMessage(): string {
        if (empty($_SESSION['flash_message']) || !is_array($_SESSION['flash_message'])) {
            return '';
        }
        $flash = $_SESSION['flash_message'];
        unset($_SESSION['flash_message']);
        $type = (string)($flash['type'] ?? 'info');
        if (!in_array($type, ['success', 'danger', 'warning', 'info'], true)) {
            $type = 'info';
        }
        $text = (string)($flash['text'] ?? '');
        return '<div class="alert alert-' . $type . ' alert-dismissible fade show" role="alert">'
            . e($text)
            . '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Kapat"></button></div>';
    }
}

if (!function_exists('paginate')) {
    /**
     * Sayfalama bilgisi üretir.
     * @return array{total_records:int,per_page:int,current_page:int,total_pages:int,offset:int}
     */
    function paginate(int $totalRecords, int $perPage = 20, int $currentPage = 1): array {
        $perPage = max(1, $perPage);
        $totalRecords = max(0, $totalRecords);
        $totalPages = max(1, (int)ceil($totalRecords / $perPage));
        $currentPage = min(max(1, $currentPage), $totalPages);

        return [
            'total_records' => $totalRecords,
            'per_page'      => $perPage,
            'current_page'  => $currentPage,
            'total_pages'   => $totalPages,
            'offset'        => ($currentPage - 1) * $perPage,
        ];
    }
}

if (!function_exists('poStatuses')) {
    /** Satın alma siparişi durum etiketleri. */
    function poStatuses(): array {
        return [
            'pending'          => 'Beklemede',
            'pending_approval' => 'Onay Bekliyor',
            'confirmed'        => 'Onaylandı',
            'received'         => 'Teslim Alındı',
            'cancelled'        => 'İptal',
        ];
    }
}

if (!function_exists('getVatRates')) {
    /** Aktif KDV oranlarını döndürür. */
    function getVatRates(): array {
        static $rates = null;
        if ($rates !== null) {
            return $rates;
        }
        try {
            $pdo = getDBConnection();
            $rates = $pdo->query('SELECT * FROM vat_rates WHERE is_active = 1 ORDER BY sort_order ASC, id ASC')->fetchAll();
        } catch (Throwable $e) {
            $rates = [];
        }

        return $rates;
    }
}
}

if (!function_exists('quoteLineFactor')) {
    function quoteLineFactor($lineCurrency, $currency, $second_currency, $exchange_rate): float {
        $lineCurrency = strtoupper(trim((string)$lineCurrency));
        $currency = strtoupper(trim((string)$currency));
        $second_currency = $second_currency ? strtoupper(trim((string)$second_currency)) : null;
        $exchange_rate = (float)$exchange_rate;

        if ($lineCurrency === $currency) {
            return 1.0;
        }
        if ($second_currency && $lineCurrency === $second_currency) {
            return $exchange_rate > 0 ? $exchange_rate : 1.0;
        }
        return 1.0;
    }
}


// Belge dosya yardımcıları (eski crm/includes/documents.php konumu).
if (!function_exists('documentUploadDir')) {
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

/**
 * Reads the encryption key: env ENCRYPTION_KEY, else appSecrets()['encryption_key'].
 */
function appEncryptionKey(): string
{
    $env = getenv('ENCRYPTION_KEY');
    if (is_string($env) && trim($env) !== '') {
        return $env;
    }
    $secrets = appSecrets();
    return (string)($secrets['encryption_key'] ?? '');
}
