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
 *   --lock-file=PATH  kilit dosyasını değiştirir (test yalıtımı)
 *   --offline         santral ağına çıkmadan mock sağlayıcıyla çalışır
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
$offline = in_array('--offline', $argv, true);
$lockFileArg = '';
$interval = 3;
$recoveryInterval = 30;
foreach (array_slice($argv, 1) as $arg) {
    $arg = (string)$arg;
    if (preg_match('/^--interval=(\d+)$/', $arg, $m)) {
        $interval = max(1, min(60, (int)$m[1]));
    } elseif (preg_match('/^--lock-file=(.+)$/', $arg, $m)) {
        $lockFileArg = trim($m[1]);
    } elseif (preg_match('/^--recovery-interval=(\d+)$/', $arg, $m)) {
        $recoveryInterval = max(1, min(3600, (int)$m[1]));
    }
}
$log = static function (string $msg): void {
    echo '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL;
};

$logDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'logs';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0775, true);
}
$lockPath = $lockFileArg !== '' ? $lockFileArg : $logDir . DIRECTORY_SEPARATOR . 'telephony_worker.lock';
$lockDir = dirname($lockPath);
if (!is_dir($lockDir)) {
    @mkdir($lockDir, 0775, true);
}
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
$lastProviderError = '';
$lastProviderErrorAt = 0;
$providerErrorRepeatSeconds = 60;
$logProviderError = static function (string $message) use ($log, &$lastProviderError, &$lastProviderErrorAt, $providerErrorRepeatSeconds): void {
    $now = time();
    if ($message === $lastProviderError && ($now - $lastProviderErrorAt) < $providerErrorRepeatSeconds) {
        return;
    }
    $log($message);
    $lastProviderError = $message;
    $lastProviderErrorAt = $now;
};

$closeProvider = static function () use (&$provider, &$providerSig): void {
    if ($provider !== null) {
        $provider->close();
        $provider = null;
        $providerSig = '';
    }
};
$isConnectionLost = static function (Throwable $e): bool {
    $code = 0;
    if ($e instanceof PDOException && isset($e->errorInfo[1])) {
        $code = (int)$e->errorInfo[1];
    }
    if (in_array($code, [2006, 2013, 2014, 1053], true)) {
        return true;
    }
    $message = strtolower($e->getMessage());
    foreach ([
        'gone away',
        'lost connection',
        'no connection to the server',
        'error while sending query packet',
        'broken pipe',
        'packets out of order',
    ] as $needle) {
        if (str_contains($message, $needle)) {
            return true;
        }
    }
    return false;
};
$reconnectDb = static function () use (&$pdo, $log): bool {
    try {
        $pdo = null;
        $pdo = getDBConnection(true);
        $log('Veritabanı bağlantısı yenilendi.');
        return true;
    } catch (Throwable $e) {
        $pdo = null;
        $log('Veritabanı bağlantısı yenilenemedi: ' . $e->getMessage());
        return false;
    }
};
$ensureDb = static function () use (&$pdo, $log, $isConnectionLost, $reconnectDb): void {
    try {
        if (!($pdo instanceof PDO)) {
            $reconnectDb();
            return;
        }
        $pdo->query('SELECT 1');
    } catch (Throwable $e) {
        if ($isConnectionLost($e)) {
            $log('Veritabanı bağlantısı koptu: ' . $e->getMessage());
            $reconnectDb();
        }
    }
};
$runRecovery = static function (TelephonyProvider $recoveryProvider) use (&$pdo, $log, $isConnectionLost, $reconnectDb): void {
    for ($attempt = 0; $attempt < 2; $attempt++) {
        try {
            $recovered = callsRecoverStale($pdo, $recoveryProvider, 60);
            if ($recovered > 0) {
                $log('Kurtarma: ' . $recovered . ' yarım kalmış çağrı kapatıldı.');
            }
            return;
        } catch (Throwable $e) {
            if ($attempt === 0 && $isConnectionLost($e)) {
                $log('Veritabanı bağlantısı koptu: ' . $e->getMessage());
                if ($reconnectDb()) {
                    continue;
                }
            }
            $log('Kurtarma hatası: ' . $e->getMessage());
            return;
        }
    }
};
$settingsSig = static function (array $settings): string {
    return sha1(json_encode([
        $settings['ami_host'] ?? '', $settings['ami_port'] ?? '', $settings['ami_user'] ?? '',
        $settings['ami_secret'] ?? '', $settings['ari_url'] ?? '', $settings['ari_user'] ?? '',
        $settings['ari_secret'] ?? '', $settings['ws_url'] ?? '', $settings['context'] ?? '',
        $settings['caller_id'] ?? '', $settings['trunk_name'] ?? '', $settings['trunk_prefix'] ?? '',
        $settings['trunk_host'] ?? '', $settings['trunk_user'] ?? '',
    ]));
};

try {
    while (true) {
        $ensureDb();
        $settings = telephonySettings(true);
        if ($offline) {
            $settings['provider'] = 'mock';
            $settings['enabled'] = '1';
        }
        $isAsterisk = ($settings['provider'] ?? 'mock') === 'asterisk';
        $enabled = ($settings['enabled'] ?? '1') === '1';
        if (!$isAsterisk || !$enabled) {
            $closeProvider();
            // Mock sağlayıcıda santral olayı yoktur; yine de eski/asılı mock çağrılar kurtarılır.
            if (!$isAsterisk && ($once || (time() - $lastRecovery) >= $recoveryInterval)) {
                $lastRecovery = time();
                $runRecovery(telephonyProvider($settings));
            }
            if ($once) {
                $log(!$isAsterisk ? 'Sağlayıcı mock; işlenecek santral olayı yok.' : 'Santral bağlantısı devre dışı.');
                break;
            }
            sleep($interval);
            continue;
        }

        $sig = $settingsSig($settings);
        if ($provider === null || $sig !== $providerSig) {
            $closeProvider();
            $provider = telephonyProvider($settings);
            $providerSig = $sig;
            $lastRecovery = 0;
            $lastProviderError = '';
            $lastProviderErrorAt = 0;
        }

        $startedAt = microtime(true);
        try {
            $events = $provider->pollEvents(max(1, min(2, $interval)));
            $pollError = method_exists($provider, 'lastPollError') ? $provider->lastPollError() : null;
            if (is_string($pollError) && trim($pollError) !== '') {
                $logProviderError('Santral bağlantı hatası: ' . trim($pollError));
            } else {
                $lastProviderError = '';
                $lastProviderErrorAt = 0;
            }
            foreach ($events as $event) {
                try {
                    $callId = callsProcessProviderEvent($pdo, $event);
                    if ($callId) {
                        $log('Olay işlendi: ' . ($event['type'] ?? '?') . ' → çağrı #' . $callId);
                    }
                } catch (Throwable $e) {
                    if ($isConnectionLost($e) && $reconnectDb()) {
                        try {
                            $callId = callsProcessProviderEvent($pdo, $event);
                            if ($callId) {
                                $log('Olay işlendi: ' . ($event['type'] ?? '?') . ' → çağrı #' . $callId);
                            }
                            continue;
                        } catch (Throwable $retryError) {
                            $e = $retryError;
                        }
                    }
                    $log('Olay işleme hatası: ' . $e->getMessage());
                }
            }
        } catch (Throwable $e) {
            $logProviderError('Santral hatası: ' . $e->getMessage());
            $closeProvider();
        }

        if ($provider !== null && ($once || (time() - $lastRecovery) >= $recoveryInterval)) {
            $lastRecovery = time();
            $runRecovery($provider);
        }

        if ($once) {
            break;
        }
        $wait = $interval - (microtime(true) - $startedAt);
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
