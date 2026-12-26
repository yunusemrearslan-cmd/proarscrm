<?php
/**
 * Proars CRM - Uygulama Yapılandırması
 * Sabitler, path'ler ve temel ayarlar
 */

// Zaman dilimi
date_default_timezone_set('Europe/Istanbul');
// Regression tests must never run against a non-QA database.
// This guard applies only when the entry script lives under crm/tests.
$guardScript = realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
$guardTestsDir = realpath(__DIR__ . '/../tests');
$guardIsTest = $guardScript !== false && $guardTestsDir !== false
    && str_starts_with($guardScript, $guardTestsDir . DIRECTORY_SEPARATOR)
    && basename($guardScript) !== 'e2e_seed.php';
if ($guardIsTest && (string)getenv('CRM_DB_NAME') !== 'proars_crm_qa' && !str_starts_with((string)getenv('CRM_DB_NAME'), 'proars_crm_qa_')) {
    fwrite(STDERR, "Bu test yalnız QA veritabanında çalışır (CRM_DB_NAME=proars_crm_qa_... veya run_regression.php).\n");
    exit(2);
}

// Error display is opt-in. Errors are always logged server-side.
// Enable browser details with APP_DEBUG=1 or APP_ENV=development/local.
$appDebugValue = getenv('APP_DEBUG');
if ($appDebugValue === false || $appDebugValue === '') {
    $appDebugValue = getenv('CRM_DEBUG');
}
$appDebug = filter_var($appDebugValue === false ? '0' : $appDebugValue, FILTER_VALIDATE_BOOLEAN);
$appEnv = strtolower((string)(getenv('APP_ENV') ?: 'production'));
if (in_array($appEnv, ['local', 'development', 'dev'], true)) {
    $appDebug = true;
}

error_reporting(E_ALL);
ini_set('display_errors', $appDebug ? '1' : '0');
ini_set('display_startup_errors', $appDebug ? '1' : '0');
ini_set('log_errors', '1');

$appLogDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'logs';
if (is_dir($appLogDir) && is_writable($appLogDir)) {
    ini_set('error_log', $appLogDir . DIRECTORY_SEPARATOR . 'application_error_log');
}

// Temel dizin sabitleri
define('BASE_PATH', dirname(__DIR__) . DIRECTORY_SEPARATOR);
define('CONFIG_PATH', BASE_PATH . 'config' . DIRECTORY_SEPARATOR);
define('INCLUDES_PATH', BASE_PATH . 'includes' . DIRECTORY_SEPARATOR);
define('MODULES_PATH', BASE_PATH . 'modules' . DIRECTORY_SEPARATOR);
define('UPLOADS_PATH', BASE_PATH . 'uploads' . DIRECTORY_SEPARATOR);
define('ASSETS_PATH', BASE_PATH . 'assets' . DIRECTORY_SEPARATOR);

// Composer bağımlılıkları (PHPMailer, Dompdf) tek yerden yüklenir.
// vendor/autoload.php Composer tarafından üretilir. Platform uyumsuzluğu
// varsa platform_check.php RuntimeException atar; hata gizlenmez.
$vendorAutoload = BASE_PATH . 'vendor/autoload.php';
if (!file_exists($vendorAutoload)) {
    $vendorAutoload = dirname(BASE_PATH) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
}
require_once $vendorAutoload;

// URL sabitleri (XAMPP için)
$protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
define('BASE_URL', $protocol . '://' . $host . '/crm/');
define('ASSETS_URL', BASE_URL . 'assets/');
define('UPLOADS_URL', BASE_URL . 'uploads/');
// IT SM ayrı uygulama olarak kurulur; CRM'den bu adrese geçilir.
define('ITSM_URL', $protocol . '://' . $host . '/itsm/');

// Uygulama bilgileri
// APP_NAME / APP_SUBTITLE: uygulamanın sabit adı (sayfa başlığı, meta, marka).
// Firma adı bundan bağımsızdır ve settings.company_name alanından gelir.
define('APP_NAME', 'Proars CRM');
define('APP_SUBTITLE', 'IT SM');
define('APP_BRAND', APP_NAME . ' · ' . APP_SUBTITLE);
define('APP_DESCRIPTION', APP_BRAND . ' - Teklif, müşteri ve satış yönetimi');
define('APP_VERSION', '1.0.0');

// Dosya yükleme limitleri
define('MAX_UPLOAD_SIZE', 5 * 1024 * 1024); // 5MB
define('ALLOWED_IMAGE_TYPES', ['image/jpeg', 'image/png', 'image/gif', 'image/webp']);
define('ALLOWED_IMAGE_EXTENSIONS', ['jpg', 'jpeg', 'png', 'gif', 'webp']);

// Para birimi seçenekleri
define('CURRENCIES', [
    'TRY' => '₺ Türk Lirası',
    'USD' => '$ Amerikan Doları',
    'EUR' => '€ Euro',
    'GBP' => '£ İngiliz Sterlini'
]);

// Çekirdek dosyaları yükle
require_once CONFIG_PATH . 'database.php';
require_once INCLUDES_PATH . 'functions.php';
require_once INCLUDES_PATH . 'numbering.php';
require_once INCLUDES_PATH . 'permissions.php';
require_once INCLUDES_PATH . 'soft_delete.php';

// Teklif durumları
try {
    $db = getDBConnection();
    $stmt = $db->query("SELECT * FROM quote_statuses ORDER BY sort_order ASC");
    $statuses = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $quoteStatusesArray = [];
    foreach ($statuses as $st) {
        $quoteStatusesArray[$st['code']] = [
            'label' => $st['label'],
            'badge' => $st['badge'],
            'icon'  => $st['icon']
        ];
    }
    if (empty($quoteStatusesArray)) {
        throw new Exception("Boş tablo");
    }
    define('QUOTE_STATUSES', $quoteStatusesArray);
} catch (Exception $e) {
    define('QUOTE_STATUSES', [
        'pending'   => ['label' => 'Beklemede', 'badge' => 'warning', 'icon' => 'bi-clock'],
        'approved'  => ['label' => 'Onaylandı', 'badge' => 'success', 'icon' => 'bi-check-circle'],
        'rejected'  => ['label' => 'Reddedildi', 'badge' => 'danger', 'icon' => 'bi-x-circle'],
        'cancelled' => ['label' => 'İptal', 'badge' => 'secondary', 'icon' => 'bi-slash-circle'],
        'expired'   => ['label' => 'Süresi Doldu', 'badge' => 'secondary', 'icon' => 'bi-exclamation-triangle']
    ]);
}

// Demo takibi durumları
define('DEMO_STATUSES', [
    'teslim_edildi'  => ['label' => 'Müşteride', 'badge' => 'info', 'icon' => 'bi-box-arrow-up-right'],
    'iade_edildi'    => ['label' => 'İade Edildi', 'badge' => 'secondary', 'icon' => 'bi-arrow-return-left'],
    'satisa_donustu' => ['label' => 'Satışa Dönüştü', 'badge' => 'success', 'icon' => 'bi-check-circle'],
    'kayip'          => ['label' => 'Kayıp', 'badge' => 'danger', 'icon' => 'bi-exclamation-triangle']
]);


if (!function_exists('qaCleanup')) {
    function qaCleanup(PDO $pdo, callable $cleanupFn): void
    {
        try {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
            $cleanupFn($pdo);
        } catch (Throwable $e) {
            fwrite(STDERR, 'Temizlik hatasi: ' . $e->getMessage() . "
");
        } finally {
            try {
                $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
            } catch (Throwable $e) {
                fwrite(STDERR, 'FK restore hatasi: ' . $e->getMessage() . "
");
            }
        }
    }
}
