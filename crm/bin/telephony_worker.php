<?php
/**
 * Proars CRM / IT SM - Santral olay işçisi (CLI)
 * Asterisk AMI olaylarını dinler, gelen arama / cevaplama / kapanma durumlarını
 * calls tablosuna işler. Windows Görev Zamanlayıcı veya cron ile çalıştırılır.
 *
 * Kullanım:
 *   php crm/bin/telephony_worker.php            (sürekli)
 *   php crm/bin/telephony_worker.php --once     (tek tur)
 *   php crm/bin/telephony_worker.php --interval=3
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "This script can only run from the command line.\n";
    exit(1);
}
require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'calls.php';

$once = in_array('--once', $argv, true);
$interval = 3;
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--interval=(\d+)$/', (string)$arg, $m)) {
        $interval = max(1, min(60, (int)$m[1]));
    }
}
$pdo = getDBConnection();
$log = static function (string $msg): void {
    echo '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL;
};
$log('Çağrı işçisi başladı. Aralık: ' . $interval . ' sn' . ($once ? ' (tek tur)' : ''));

while (true) {
    $settings = telephonySettings(true);
    if (($settings['provider'] ?? 'mock') !== 'asterisk') {
        if ($once) {
            $log('Sağlayıcı mock; işlenecek santral olayı yok.');
            break;
        }
    } elseif (($settings['enabled'] ?? '1') !== '1') {
        if ($once) {
            $log('Santral bağlantısı devre dışı.');
            break;
        }
    } else {
        try {
            $provider = telephonyProvider($settings);
            $events = $provider->pollEvents(2);
            foreach ($events as $event) {
                try {
                    $callId = callsProcessProviderEvent($pdo, $event);
                    if ($callId) {
                        $log('Olay işlendi: ' . ($event['type'] ?? '?') . ' → çağrı #' . $callId);
                    }
                } catch (Throwable $e) {
                    $log('Olay işleme hatası: ' . $e->getMessage());
                }
            }
        } catch (Throwable $e) {
            $log('Santral hatası: ' . $e->getMessage());
        }
        if ($once) {
            break;
        }
    }
    sleep($interval);
}
