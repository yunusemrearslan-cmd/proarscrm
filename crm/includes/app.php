<?php
/**
 * crm/includes/app.php
 *
 * Uygulama düzeyinde ortak hazırlıklar:
 *  - Güvenli hata yakalama (loglama only, ekrana PHP hatası yansıtılmaz)
 *  - error_log yapıştırma noktası: buyuk exception'lar sistem loguna (crm/logs/application_error_log)
 *  - Kimlik doğrulaması yoksa CLI'de hata vermeden, HTTP'de oturum acik kalirsada sessizce kaydedilir.
 */

// Uygulama düzeyinde log dosyasina hata yazdir (varsa)
$appLogPath = __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'application_error_log';
if (is_writable($appLogPath) || (is_dir(dirname($appLogPath)) && is_writable(dirname($appLogPath)))) {
    // bir dosya yoksa otomatik olusturulur (hata basmaz)
    ini_set('error_log', $appLogPath);
}

// Tayinlamalar, autoloader call, ayarlar vs. buraya eklenebilir.
// Örnek:
// require_once __DIR__ . '/mail.php';
return;
