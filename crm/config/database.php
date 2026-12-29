<?php
/** 
 * Proars CRM - Veritabanı Bağlantı Yapılandırması 
 * PDO ile güvenli MySQL bağlantısı 
 */ 

require_once __DIR__ . '/test_db_guard.php';

// Regression tests and E2E seeds must never run against a non-QA database.
$guardScript = realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
$guardTestsDir = realpath(__DIR__ . '/../tests');
if ($guardScript !== false && $guardTestsDir !== false
    && str_starts_with($guardScript, $guardTestsDir . DIRECTORY_SEPARATOR)) {
    crmRequireTestDatabaseName(getenv('CRM_DB_NAME') ?: '', 'crm/tests/' . basename($guardScript));
}

// Ortam değişkenleri local.php üzerinde önceliklidir (testler, QA sunucusu ve dağıtım).
foreach ([
    'DB_NAME' => 'CRM_DB_NAME',
    'DB_HOST' => 'CRM_DB_HOST',
    'DB_USER' => 'CRM_DB_USER',
    'DB_PASS' => 'CRM_DB_PASS',
] as $constant => $envKey) {
    $value = getenv($envKey);
    if ($value !== false && $value !== '' && !defined($constant)) {
        define($constant, $value);
    }
}
$envDbPort = getenv('CRM_DB_PORT');
if ($envDbPort !== false && $envDbPort !== '' && !defined('DB_PORT')) {
    define('DB_PORT', (int) $envDbPort);
}

// Lokal ayarlar (local.php .gitignore'dadır, prod bilgilerini içermemeli).
// local.php, ortam değişkeni verilmeyen alanlar için varsayılan değerleri sağlar.
if (file_exists(__DIR__ . '/local.php')) {
    require_once __DIR__ . '/local.php';
}

if (!defined('DB_NAME')) {
    die('Hata: Veritabanı adı (CRM_DB_NAME) ortam değişkeninde veya local.php içinde tanımlı değil.');
}
if (!defined('DB_HOST')) {
    die('Hata: Veritabanı hostı (CRM_DB_HOST) ortam değişkeninde veya local.php içinde tanımlı değil.');
}
if (!defined('DB_USER')) {
    die('Hata: Veritabanı kullanıcı (CRM_DB_USER) ortam değişkeninde veya local.php içinde tanımlı değil.');
}
if (!defined('DB_PASS')) {
    die('Hata: Veritabanı şifresi (CRM_DB_PASS) ortam değişkeninde veya local.php içinde tanımlı değil.');
}
if (!defined('DB_CHARSET')) {
    define('DB_CHARSET', 'utf8mb4');
}
if (!defined('DB_PORT')) {
    // Default port; production ortamında bu değeri ortam değişkeniyle yükleyin.
    define('DB_PORT', 3307);
}

/** 
 * PDO bağlantısını oluşturur ve döndürür 
 * @return PDO 
 */ 
function getDBConnection(bool $fresh = false): PDO {
    static $pdo = null;

    if ($pdo === null || $fresh) {
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            DB_HOST,
            (int) DB_PORT,
            DB_NAME,
            DB_CHARSET
        );

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_TIMEOUT            => 5,
            PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES utf8mb4 COLLATE utf8mb4_turkish_ci',
        ];

        try {
            $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
        } catch (PDOException $e) {
            // Prodüksiyonda ayrıntı gösterilmez; loglanır.
            error_log('Veritabanı bağlantı hatası: ' . $e->getMessage());
            // Worker health-check DB hatasini kendi yakalar; diger cagrilar ayni kalir.
            if ($fresh || getenv('CRM_DB_THROW_ON_ERROR') === '1') {
                throw $e;
            }
            die('<div style="text-align:center;margin-top:50px;">Veritabanına bağlanılamadı. Yapı kontrol edin.</div>');
        }
    }

    return $pdo;
}