<?php
/**
 * Proars CRM / IT SM - Santral olay işçisi (CLI)
 * Asterisk AMI/ARI olaylarını tek kalıcı bağlantı üzerinden dinler, gelen arama /
 * cevaplama / kapanma / originate sonuçlarını calls tablosuna işler.
 * Tek örnek kilidi ve çöken işçiden kalan çağrılar için kurtarma çalıştırır.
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
$log = static function (string $msg): void {
    echo '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL;
};

$logDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'logs';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0775, true);
}
$lockPath = $logDir . DIRECTORY_SEPARATOR . 'telephony_worker.lock';
$lockFp = @fopen($lockPath, 'c');
if ($lockFp === false || !flock($lockFp, LOCK_EX | LOCK_NB)) {
    $log('Başka bir çağrı işçisi zaten çalışıyor. Bu örnek sonlandırılıyor.');
    exit(0);
}
ftruncate($lockFp, 0);
fwrite($lockFp, (string)getmypid() . ' ' . date('c'));
fflush($lockFp);

$pdo = getDBConnection();
$log('Çağrı işçisi başladı. PID: ' . getmypid() . ' Aralık: ' . $interval . ' sn' . ($once ? ' (tek tur)' : ''));

$provider = null;
$providerSig = '';
$lastRecovery = 0;
$recoveryInterval = 30;

try {
    while (true) {
        $settings = telephonySettings(true);
        $isAsterisk = ($settings['provider'] ?? 'mock') === 'asterisk';
        $enabled = ($settings['enabled'] ?? '1') === '1';
        if (!$isAsterisk || !$enabled) {
            if ($provider !== null) {
                $provider->close();
                $provider = null;
                $providerSig = '';
            }
            // Mock sağlayıcıda santral olayı yoktur; yine de eski/asılı mock çağrılar kurtarılır.
            if (!$isAsterisk && ($once || (time() - $lastRecovery) >= $recoveryInterval)) {
                $lastRecovery = time();
                try {
                    $recovered = callsRecoverStale($pdo, telephonyProvider($settings), 60);
                    if ($recovered > 0) {
                        $log('Kurtarma: ' . $recovered . ' yarım kalmış çağrı kapatıldı.');
                    }
                } catch (Throwable $e) {
                    $log('Kurtarma hatası: ' . $e->getMessage());
                }
            }
            if ($once) {
                $log(!$isAsterisk ? 'Sağlayıcı mock; işlenecek santral olayı yok.' : 'Santral bağlantısı devre dışı.');
                break;
            }
            sleep($interval);
            continue;
        }

        $sig = sha1(json_encode([
            $settings['ami_host'] ?? '', $settings['ami_port'] ?? '', $settings['ami_user'] ?? '',
            $settings['ami_secret'] ?? '', $settings['ari_url'] ?? '', $settings['ari_user'] ?? '',
            $settings['ari_secret'] ?? '', $settings['ws_url'] ?? '', $settings['context'] ?? '',
            $settings['caller_id'] ?? '',
        ]));
        if ($provider === null || $sig !== $providerSig) {
            if ($provider !== null) {
                $provider->close();
            }
            $provider = telephonyProvider($settings);
            $providerSig = $sig;
            $lastRecovery = 0;
        }

        $startedAt = microtime(true);
        try {
            $events = $provider->pollEvents(max(1, min(2, $interval)));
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
            $provider->close();
            $provider = null;
            $providerSig = '';
        }

        if ($provider !== null && ($once || (time() - $lastRecovery) >= $recoveryInterval)) {
            $lastRecovery = time();
            try {
                $recovered = callsRecoverStale($pdo, $provider, 60);
                if ($recovered > 0) {
                    $log('Kurtarma: ' . $recovered . ' yarım kalmış çağrı kapatıldı.');
                }
            } catch (Throwable $e) {
                $log('Kurtarma hatası: ' . $e->getMessage());
            }
        }

        if ($once) {
            break;
        }
        $elapsed = microtime(true) - $startedAt;
        $wait = $interval - $elapsed;
        if ($wait > 0) {
            usleep((int)($wait * 1000000));
        }
    }
} finally {
    if ($provider !== null) {
        $provider->close();
    }
    flock($lockFp, LOCK_UN);
    fclose($lockFp);
}
