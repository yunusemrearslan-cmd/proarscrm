<?php
/**
 * Proars CRM / IT SM - Santral olay işçisi (CLI)
 * Asterisk AMI/ARI olaylarını tek kalıcı bağlantı üzerinden dinler, gelen arama /
 * cevaplama / kapanma / originate sonuçlarını calls tablosuna işler.
 * Tek örnek kilidi ve çöken işçiden kalan çağrılar için kurtarma çalıştırır.
 * Asterisk kurtarması başarılı AMI/ARI aktif kanal sorgusu ister; mock ve
 * --offline modda kurtarma santral bağlantısı olmadan çalışır.
 *
 * Kullanım:
 *   php crm/bin/telephony_worker.php            (sürekli)
 *   php crm/bin/telephony_worker.php --once     (tek tur)
 *   php crm/bin/telephony_worker.php --interval=3
 *   --lock-file=PATH  kilit dosyasını değiştirir (test yalıtımı)
 *   --health-file=PATH sağlık durum dosyasını değiştirir (test yalıtımı)
 *   --health-check     çalışan işçinin kilit, veritabanı ve AMI/ARI durumunu kontrol eder
 *   --outer-timeout=SN  health-check için dış süre sınırı (varsayılan 25 sn)
 *   --offline         santral ağına çıkmadan mock sağlayıcıyla çalışır
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "This script can only run from the command line.\n";
    exit(1);
}
putenv('CRM_DB_THROW_ON_ERROR=1');
$healthCheck = in_array('--health-check', $argv, true);
require_once __DIR__ . '/../includes/cli_timeout.php';
require_once __DIR__ . '/../includes/telephony_circuit_breaker.php';
if ($healthCheck) {
    $outerTimeoutExplicit = cliOuterTimeoutIsExplicit($argv, 'PROARS_TELEPHONY_HEALTH_OUTER_TIMEOUT_SEC');
    $outerTimeout = cliOuterTimeoutFromArgs($argv, 'PROARS_TELEPHONY_HEALTH_OUTER_TIMEOUT_SEC', 25.0);
    if (!$outerTimeoutExplicit && getenv('PROARS_CLI_OUTER_TIMEOUT_CHILD') !== '1') {
        $outerTimeout = cliLoadAwareTimeout($outerTimeout, 3.0, 'PROARS_CLI_LOAD_FACTOR');
    }
    cliRunWithOuterTimeout('Santral health-check', $outerTimeout, 'health_timeout');
    // Sağlık kontrolü canlı veritabanını local.php'den alır; testler CRM_HEALTH_CHECK_DB_NAME ile QA veritabanını verir.
    $healthDbName = getenv('CRM_HEALTH_CHECK_DB_NAME');
    if ($healthDbName !== false && $healthDbName !== '') {
        putenv('CRM_DB_NAME=' . $healthDbName);
    } else {
        putenv('CRM_DB_NAME');
    }
}
require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'calls.php';

$once = in_array('--once', $argv, true);
$offline = in_array('--offline', $argv, true);
$lockFileArg = '';
$healthFileArg = '';
$interval = 3;
$recoveryInterval = 30;
foreach (array_slice($argv, 1) as $arg) {
    $arg = (string)$arg;
    if (preg_match('/^--interval=(\d+)$/', $arg, $m)) {
        $interval = max(1, min(60, (int)$m[1]));
    } elseif (preg_match('/^--lock-file=(.+)$/', $arg, $m)) {
        $lockFileArg = trim($m[1]);
    } elseif (preg_match('/^--health-file=(.+)$/', $arg, $m)) {
        $healthFileArg = trim($m[1]);
    }
}
$log = static function (string $msg): void {
    echo '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL;
};

$logDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'logs';
$lockPath = $lockFileArg !== '' ? $lockFileArg : $logDir . DIRECTORY_SEPARATOR . 'telephony_worker.lock';
$healthPath = $healthFileArg !== '' ? $healthFileArg : $logDir . DIRECTORY_SEPARATOR . 'telephony_worker_health.json';
foreach ([$lockPath, $healthPath] as $path) {
    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
}
$sanitizeHealthText = static function (string $text): string {
    $text = preg_replace('/\b(password|passwd|secret|token)\s*[=:]\s*\S+/i', '$1=[gizli]', $text) ?? $text;
    return mb_substr(trim($text), 0, 500, 'UTF-8');
};
$writeWorkerHealth = static function (array $state) use ($healthPath): bool {
    $state['updated_at'] = date('c');
    $state['updated_ts'] = time();
    $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT);
    if ($json === false) {
        return false;
    }
    $tmp = $healthPath . '.tmp.' . getmypid();
    if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
        return false;
    }
    return @rename($tmp, $healthPath);
};
$readWorkerHealth = static function () use ($healthPath): ?array {
    if (!is_file($healthPath)) {
        return null;
    }
    $data = json_decode((string)@file_get_contents($healthPath), true);
    return is_array($data) ? $data : null;
};
$readLockPid = static function () use ($lockPath): ?int {
    $rawOwner = @file_get_contents($lockPath);
    if (is_string($rawOwner) && preg_match('/^\s*(\d+)\b/', $rawOwner, $m)) {
        return (int)$m[1];
    }
    return null;
};

if ($healthCheck) {
    $issues = [];
    $addIssue = static function (string $code, string $message) use (&$issues): void {
        $issues[] = ['code' => $code, 'message' => $message];
    };
    $pendingTelephonyIssue = '';
    $teleIssueAdded = false;
    $healthRecord = $readWorkerHealth();
    $lockRunning = false;
    $lockPid = null;
    $healthAge = null;
    $checkFp = @fopen($lockPath, 'c');
    if ($checkFp === false) {
        $addIssue('lock_open_failed', 'Kilit dosyası açılamadı: ' . $lockPath);
    } elseif (flock($checkFp, LOCK_EX | LOCK_NB)) {
        flock($checkFp, LOCK_UN);
        fclose($checkFp);
        $addIssue('lock_empty', 'Çağrı işçisi çalışmıyor (kilit boş).');
    } else {
        $lockRunning = true;
        $lockPid = $readLockPid();
        fclose($checkFp);
        if ($healthRecord === null) {
            $addIssue('health_record_missing', 'Sağlık kaydı bulunamadı (' . $healthPath . ').');
        } else {
            $lockPid ??= !empty($healthRecord['pid']) ? (int)$healthRecord['pid'] : null;
            $updatedTs = (int)($healthRecord['updated_ts'] ?? strtotime((string)($healthRecord['updated_at'] ?? '')));
            $nowTs = time();
            $maxAge = max(30, (int)($healthRecord['interval_seconds'] ?? $interval) * 4);
            if ($updatedTs <= 0) {
                $addIssue('health_record_invalid', 'Sağlık kaydı güncel değil.');
            } elseif ($updatedTs > $nowTs + 60) {
                $addIssue('health_record_future', 'Sağlık kaydı ileri tarihli (' . ($updatedTs - $nowTs) . ' sn); makine saati kontrol edin.');
            } else {
                $healthAge = max(0, $nowTs - $updatedTs);
                if ($healthAge > $maxAge) {
                    $addIssue('health_record_stale', 'Sağlık kaydı güncel değil (' . $healthAge . ' sn).');
                }
            }
            foreach ((array)($healthRecord['issues'] ?? []) as $issue) {
                $issueMsg = is_array($issue) ? $sanitizeHealthText((string)($issue['message'] ?? '')) : '';
                if ($issueMsg === '') {
                    continue;
                }
                if (is_array($issue) && ($issue['code'] ?? '') === 'telephony') {
                    $pendingTelephonyIssue = $issueMsg;
                } else {
                    $issueCode = is_array($issue) ? strtolower((string)($issue['code'] ?? '')) : '';
                    if ($issueCode === 'db') {
                        $issueCode = 'db_unavailable';
                    } elseif ($issueCode !== '') {
                        $issueCode = 'worker_' . (preg_replace('/[^a-z0-9_]+/', '_', $issueCode) ?: 'issue');
                    } else {
                        $issueCode = 'worker_issue';
                    }
                    $addIssue($issueCode, $issueMsg);
                }
            }
        }
    }
    $dbLine = 'sağlıklı';
    try {
        getDBConnection(true)->query('SELECT 1');
    } catch (Throwable $e) {
        $dbError = $sanitizeHealthText($e->getMessage()) ?: 'Bilinmeyen veritabanı hatası.';
        $dbLine = 'hata — ' . $dbError;
        $addIssue('db_unavailable', 'Veritabanı bağlantısı kurulamadı: ' . $dbError);
    }
    $teleLine = 'mock (kontrol atlandı)';
    $checkSettings = telephonySettings(true);
    $checkProviderName = (string)($checkSettings['provider'] ?? 'mock');
    if ($checkProviderName === 'asterisk' && ($checkSettings['enabled'] ?? '1') !== '1') {
        $teleLine = 'devre dışı (kontrol atlandı)';
    } elseif ($checkProviderName === 'asterisk') {
        $teleError = null;
        try {
            $checkProvider = telephonyProvider($checkSettings);
            try {
                $checkResult = $checkProvider->testConnection();
            } finally {
                $checkProvider->close();
            }
            if (!empty($checkResult['ok'])) {
                $teleLine = 'asterisk — bağlı';
            } else {
                $teleError = $sanitizeHealthText((string)($checkResult['message'] ?? ''));
            }
        } catch (Throwable $e) {
            $teleError = $sanitizeHealthText($e->getMessage());
        }
        if ($teleError) {
            $teleLine = 'asterisk — hata — ' . $teleError;
            $addIssue('telephony_unavailable', 'AMI/ARI erişimi başarısız: ' . $teleError);
            $teleIssueAdded = true;
            // Record failure in circuit breaker
            $cb = new TelephonyCircuitBreaker('telephony', 5, 60);
            $cb->recordFailure();
            if ($cb->isOpen()) {
                $addIssue('circuit_breaker_open', 'Santral devre kesici açık; ' . $cb->getFailureCount() . ' ardışık başarısızlık.');
            }
        } else {
            // Record success in circuit breaker
            $cb = new TelephonyCircuitBreaker('telephony', 5, 60);
            $cb->recordSuccess();
        }
    }
    if (!$teleIssueAdded && $pendingTelephonyIssue !== '') {
        $addIssue('telephony_unavailable', $pendingTelephonyIssue);
    }
    echo 'Çağrı İşçisi Sağlık Kontrolü' . PHP_EOL;
    echo 'Zaman: ' . date('c') . PHP_EOL;
    echo 'Kilit: ' . ($lockRunning ? 'çalışıyor' . ($lockPid !== null ? ' (PID: ' . $lockPid . ')' : '') : 'sorunlu') . PHP_EOL;
    if ($healthAge !== null) {
        echo 'Sağlık kaydı: ' . $healthAge . ' sn önce güncellendi' . PHP_EOL;
    } elseif ($healthRecord !== null) {
        echo 'Sağlık kaydı: mevcut' . PHP_EOL;
    }
    echo 'Veritabanı: ' . $dbLine . PHP_EOL;
    echo 'AMI/ARI: ' . $teleLine . PHP_EOL;
    foreach ($issues as $issue) {
        echo 'Uyarı: ' . $issue['message'] . PHP_EOL;
        echo 'Kod: ' . $issue['code'] . PHP_EOL;
    }
    echo 'Sonuç: ' . (empty($issues) ? 'sağlıklı' : 'sorun var') . PHP_EOL;
    exit(empty($issues) ? 0 : 1);
}

$lockFp = @fopen($lockPath, 'c');
if ($lockFp === false) {
    $log('Uyarı: Kilit dosyası açılamadı: ' . $lockPath);
    exit(1);
}
if (!flock($lockFp, LOCK_EX | LOCK_NB)) {
    $ownerPid = $readLockPid();
    $owner = $ownerPid !== null ? ' PID: ' . $ownerPid : '';
    $log('Uyarı: Başka bir çağrı işçisi zaten çalışıyor. Bu örnek sonlandırılıyor.' . $owner);
    fclose($lockFp);
    exit(0);
}
ftruncate($lockFp, 0);
fwrite($lockFp, (string)getmypid() . ' ' . date('c'));
fflush($lockFp);

$pdo = null;
$dbOk = false;
$dbError = null;
$log('Çağrı işçisi başladı. PID: ' . getmypid() . ' Aralık: ' . $interval . ' sn' . ($once ? ' (tek tur)' : ''));

$provider = null;
$providerSig = '';
$lastRecovery = 0;
$teleOk = true;
$teleError = null;
$teleMode = 'mock';
$lastLog = ['message' => '', 'at' => 0];
$logThrottled = static function (string $message) use ($log, &$lastLog): void {
    $now = time();
    if ($message === $lastLog['message'] && ($now - $lastLog['at']) < 60) {
        return;
    }
    $lastLog = ['message' => $message, 'at' => $now];
    $log($message);
};
$resetLogThrottle = static function () use (&$lastLog): void {
    $lastLog = ['message' => '', 'at' => 0];
};
$writeRuntimeHealth = static function () use ($writeWorkerHealth, &$pdo, &$dbOk, &$dbError, &$teleOk, &$teleError, &$teleMode, $interval, $recoveryInterval, $offline): void {
    $issues = [];
    $dbConnectionId = null;
    if ($dbOk && $pdo instanceof PDO) {
        try {
            $dbConnectionId = (int)$pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
        } catch (Throwable $e) {
            $dbConnectionId = null;
        }
    }
    if (!$dbOk) {
        $issues[] = ['code' => 'db', 'message' => 'Veritabanı bağlantısı kullanılamıyor' . ($dbError ? ': ' . $dbError : '.')];
    }
    if (!$teleOk) {
        $issues[] = ['code' => 'telephony', 'message' => 'AMI/ARI erişimi başarısız' . ($teleError ? ': ' . $teleError : '.')];
    }
    $writeWorkerHealth([
        'status' => empty($issues) ? 'healthy' : 'warning',
        'pid' => getmypid(),
        'interval_seconds' => $interval,
        'recovery_interval_seconds' => $recoveryInterval,
        'offline' => $offline,
        'database' => ['ok' => $dbOk, 'error' => $dbError, 'connection_id' => $dbConnectionId],
        'telephony' => ['ok' => $teleOk, 'mode' => $teleMode, 'error' => $teleError],
        'lock' => ['ok' => true],
        'issues' => $issues,
    ]);
};
$closeProvider = static function () use (&$provider, &$providerSig): void {
    if ($provider !== null) {
        $provider->close();
        $provider = null;
        $providerSig = '';
    }
};
$isConnectionLost = static function (Throwable $e): bool {
    $message = strtolower($e->getMessage());
    return str_contains($message, 'gone away')
        || str_contains($message, 'lost connection')
        || str_contains($message, 'broken pipe');
};
$connectDb = static function (?Throwable $cause = null) use (&$pdo, $log, &$dbOk, &$dbError, $sanitizeHealthText): bool {
    if ($cause !== null) {
        $log('Veritabanı bağlantısı koptu: ' . $cause->getMessage());
    }
    try {
        $pdo = getDBConnection(true);
        $dbOk = true;
        $dbError = null;
        $log('Veritabanı bağlantısı kuruldu.');
        return true;
    } catch (Throwable $e) {
        $pdo = null;
        $dbOk = false;
        $dbError = $sanitizeHealthText($e->getMessage()) ?: 'Veritabanı bağlantısı kurulamadı.';
        $log('Veritabanı bağlantısı kurulamadı: ' . $e->getMessage());
        return false;
    }
};
$ensureDb = static function () use (&$pdo, $connectDb, $isConnectionLost, &$dbOk, &$dbError, $sanitizeHealthText): void {
    if (!($pdo instanceof PDO)) {
        $connectDb();
        return;
    }
    try {
        $pdo->query('SELECT 1');
        $dbOk = true;
        $dbError = null;
    } catch (Throwable $e) {
        if ($isConnectionLost($e)) {
            $connectDb($e);
        } else {
            $dbOk = false;
            $dbError = $sanitizeHealthText($e->getMessage()) ?: 'Veritabanı sorgusu başarısız.';
        }
    }
};
$retryDb = static function (callable $fn) use (&$pdo, $connectDb, $isConnectionLost): mixed {
    try {
        return $fn($pdo);
    } catch (Throwable $e) {
        if (!$isConnectionLost($e) || !$connectDb($e)) {
            throw $e;
        }
        return $fn($pdo);
    }
};
$runRecovery = static function (TelephonyProvider $recoveryProvider) use ($log, $retryDb): void {
    try {
        $recovered = $retryDb(static fn(PDO $pdo): int => callsRecoverStale($pdo, $recoveryProvider, 60));
        if ($recovered > 0) {
            $log('Kurtarma: ' . $recovered . ' yarım kalmış çağrı kapatıldı.');
        }
    } catch (Throwable $e) {
        $log('Kurtarma hatası: ' . $e->getMessage());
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
        if (!$dbOk) {
            $logThrottled('Sağlık uyarısı: Veritabanı bağlantısı kullanılamıyor' . ($dbError ? ': ' . $dbError : '.'));
            $writeRuntimeHealth();
            if ($once) {
                $log('Veritabanı bağlantısı yok; işlem yapılmadı.');
                break;
            }
            sleep($interval);
            continue;
        }
        $settings = telephonySettings(true);
        if ($offline) {
            $settings['provider'] = 'mock';
            $settings['enabled'] = '1';
        }
        $isAsterisk = ($settings['provider'] ?? 'mock') === 'asterisk';
        $enabled = ($settings['enabled'] ?? '1') === '1';
        if (!$isAsterisk || !$enabled) {
            $closeProvider();
            $teleOk = true;
            $teleError = null;
            $teleMode = !$isAsterisk ? 'mock' : 'disabled';
            // Mock sağlayıcıda santral olayı yoktur; yine de eski/asılı mock çağrılar kurtarılır.
            if (!$isAsterisk && ($once || (time() - $lastRecovery) >= $recoveryInterval)) {
                $lastRecovery = time();
                $runRecovery(telephonyProvider($settings));
            }
            $writeRuntimeHealth();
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
            $teleMode = 'asterisk';
            $teleOk = true;
            $teleError = null;
            $lastRecovery = 0;
            $resetLogThrottle();
        }

        $startedAt = microtime(true);
        try {
            $events = $provider->pollEvents(max(1, min(2, $interval)));
            $pollError = method_exists($provider, 'lastPollError') ? $provider->lastPollError() : null;
            if (is_string($pollError) && trim($pollError) !== '') {
                $teleOk = false;
                $teleError = $sanitizeHealthText((string)$pollError);
                $logThrottled('Santral bağlantı hatası: ' . trim($pollError));
            } else {
                $teleOk = true;
                $teleError = null;
                $resetLogThrottle();
            }
            foreach ($events as $event) {
                try {
                    $callId = $retryDb(static fn(PDO $pdo): ?int => callsProcessProviderEvent($pdo, $event));
                    if ($callId) {
                        $log('Olay işlendi: ' . ($event['type'] ?? '?') . ' → çağrı #' . $callId);
                    }
                } catch (Throwable $e) {
                    $log('Olay işleme hatası: ' . $e->getMessage());
                }
            }
        } catch (Throwable $e) {
            $teleOk = false;
            $teleError = $sanitizeHealthText($e->getMessage());
            $logThrottled('Santral hatası: ' . $e->getMessage());
            $closeProvider();
        }

        if ($provider !== null && ($once || (time() - $lastRecovery) >= $recoveryInterval)) {
            $lastRecovery = time();
            $runRecovery($provider);
        }

        $writeRuntimeHealth();
        if ($once) {
            break;
        }
        $wait = $interval - (microtime(true) - $startedAt);
        if ($wait > 0) {
            usleep((int)($wait * 1000000));
        }
    }
} finally {
    $closeProvider();
    flock($lockFp, LOCK_UN);
    fclose($lockFp);
}
