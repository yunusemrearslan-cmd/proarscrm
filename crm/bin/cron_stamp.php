<?php
/**
 * Cron sarmalayıcısı için tek satır zaman damgası (CRLF/cron_live.bat kullanır).
 * Saat dilimi config/app.php ile Europe/Istanbul olarak ayarlanır.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    die();
}

require_once dirname(__DIR__) . '/config/app.php';
echo date('Y-m-d H:i:s');
