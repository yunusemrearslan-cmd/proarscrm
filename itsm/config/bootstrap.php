<?php
/**
 * Proars IT SM - Uygulama Önyüklemesi
 *
 * IT SM, CRM'den ayrı bir uygulama olarak çalışır (/itsm/) ancak aynı
 * veritabanını, ayarları ve oturumu kullanır. CRM'de giriş yapan yetkili
 * kullanıcı, CRM menüsündeki "IT SM" bağlantısıyla buraya geçer.
 */

date_default_timezone_set('Europe/Istanbul');
error_reporting(E_ALL);
// display_errors: production php.ini should have this Off; only enable in development
if (getenv('DEVELOPMENT') === '1') {
    ini_set('display_errors', '1');
}

$protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';

define('ITSM_PATH', dirname(__DIR__) . DIRECTORY_SEPARATOR);
define('PROJECT_ROOT', dirname(ITSM_PATH) . DIRECTORY_SEPARATOR);
define('CRM_PATH', PROJECT_ROOT . 'crm' . DIRECTORY_SEPARATOR);

define('ITSM_URL', $protocol . '://' . $host . '/itsm/');
define('CRM_URL', $protocol . '://' . $host . '/crm/');

// CRM yardımcıları BASE_URL / INCLUDES_PATH gibi sabitleri bekler
define('BASE_URL', CRM_URL);
define('BASE_PATH', CRM_PATH);
define('CONFIG_PATH', CRM_PATH . 'config' . DIRECTORY_SEPARATOR);
define('INCLUDES_PATH', CRM_PATH . 'includes' . DIRECTORY_SEPARATOR);
define('UPLOADS_PATH', CRM_PATH . 'uploads' . DIRECTORY_SEPARATOR);
define('UPLOADS_URL', CRM_URL . 'uploads/');
define('ASSETS_URL', CRM_URL . 'assets/');

define('APP_NAME', 'Proars IT SM');
define('APP_SUBTITLE', 'Servis Yönetimi');
define('APP_BRAND', 'Proars IT SM');
define('APP_DESCRIPTION', 'Proars IT SM - Helpdesk, saha servisi ve destek yönetimi');
define('APP_VERSION', '1.0.0');
define('MAX_UPLOAD_SIZE', 5 * 1024 * 1024);
define('ALLOWED_IMAGE_TYPES', ['image/jpeg', 'image/png', 'image/gif', 'image/webp']);
define('ALLOWED_IMAGE_EXTENSIONS', ['jpg', 'jpeg', 'png', 'gif', 'webp']);
define('CURRENCIES', ['TRY' => '₺ Türk Lirası', 'USD' => '$ Amerikan Doları', 'EUR' => '€ Euro', 'GBP' => '£ İngiliz Sterlini']);

require_once CRM_PATH . 'config' . DIRECTORY_SEPARATOR . 'database.php';
require_once CRM_PATH . 'includes' . DIRECTORY_SEPARATOR . 'functions.php';
require_once CRM_PATH . 'includes' . DIRECTORY_SEPARATOR . 'permissions.php';
require_once ITSM_PATH . 'includes' . DIRECTORY_SEPARATOR . 'helpers.php';
require_once ITSM_PATH . 'includes' . DIRECTORY_SEPARATOR . 'sla_engine.php';
require_once ITSM_PATH . 'includes' . DIRECTORY_SEPARATOR . 'module_helpers.php';
require_once ITSM_PATH . 'includes' . DIRECTORY_SEPARATOR . 'ai_client.php';

// CRM'in composer bağımlılıkları (Dompdf, PHPMailer) IT SM için tek yerden yüklenir.
require_once CRM_PATH . 'vendor/autoload.php';
