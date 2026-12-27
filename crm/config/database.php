<?php
/** 
 * Proars CRM - Veritabanı Bağlantı Yapılandırması 
 * PDO ile güvenli MySQL bağlantısı 
 */ 

// Regression tests must never run against a non-QA database.
$guardScript = realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
$guardTestsDir = realpath(__DIR__ . '/../tests');
if ($guardScript !== false && $guardTestsDir !== false
    && str_starts_with($guardScript, $guardTestsDir . DIRECTORY_SEPARATOR)
    && basename($guardScript) !== 'e2e_seed.php') {
    $guardDbName = (string)getenv('CRM_DB_NAME');
    if ($guardDbName !== 'proars_crm_qa' && !str_starts_with($guardDbName, 'proars_crm_qa_')) {
        fwrite(STDERR, "Bu test yalnız QA veritabanında çalışır (CRM_DB_NAME=proars_crm_qa_... veya run_regression.php).\n");
        exit(2);
    }
}

// Lokal ayarlar önce yüklenir (local.php .gitignore'dadır, prod bilgilerini içermemeli).
// Canlı kurulumda local.php proars_crm veritabanını seçer; CRM_DB_NAME gerekmez.
if (file_exists(__DIR__ . '/local.php')) {
    require_once __DIR__ . '/local.php';
}

// Veritabanı adı local.php'de tanımlı değilse ortam değişkeninden gelir.
// Varsayılan QA veritabanı yoktur; eksikse bağlantı kurulmaz.
$envDbName = getenv('CRM_DB_NAME');
if (!defined('DB_NAME') && $envDbName !== false && $envDbName !== '') {
    define('DB_NAME', $envDbName);
}

if (!defined('DB_NAME')) {
    die('Hata: Veritabanı adı (CRM_DB_NAME) ortam değişkeninde veya local.php içinde tanımlı değil.');
}

// Ortam değişkenleri (CRM_DB_* ) veya local.php'den alınan değerler kullanılır.
// Production'da default değerler hiçbir zaman bırakılmaz; eksikse hata verilir.

if (!defined('DB_HOST')) {
    $host = getenv('CRM_DB_HOST');
    if ($host === false) {
        die('Hata: Veritabanı hostı (CRM_DB_HOST) ortam değişkeninde tanımlı değil ve local.php içinde yer almıyor.');
    }
    define('DB_HOST', $host);
}

if (!defined('DB_USER')) {
    $user = getenv('CRM_DB_USER');
    if ($user === false) {
        die('Hata: Veritabanı kullanıcı (CRM_DB_USER) ortam değişkeninde tanımlı değil ve local.php içinde yer Almıyor.');
    }
    define('DB_USER', $user);
}

// CRM_DB_PASS zorunlu; hiçbir dosyada düz metin kalmamalı.
if (!defined('DB_PASS')) {
    $pass = getenv('CRM_DB_PASS');
    if ($pass === false) {
        die('Hata: Veritabanı şifresi (CRM_DB_PASS) ortam değişkeninde tanımlı değil.');
    }
    define('DB_PASS', $pass);
}

if (!defined('DB_CHARSET')) {
    define('DB_CHARSET', 'utf8mb4');
}

if (!defined('DB_PORT')) {
    $port = getenv('CRM_DB_PORT');
    if ($port !== false) {
        define('DB_PORT', (int) $port);
    } else {
        // Default port; production ortamında bu değeri ortam değişkeniyle yükleyin.
        define('DB_PORT', 3307);
    }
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