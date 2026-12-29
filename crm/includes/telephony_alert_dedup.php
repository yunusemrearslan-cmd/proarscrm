<?php
/**
 * Proars CRM - Santral uyarı tekilleştirme (alert deduplication)
 *
 * Uzun süren kesintilerde her cron döngüsünde tekrar uyarı göndermeyi
 * engeller. Bir kesinti sırasında yalnızca bir uyarı gönderilir;
 * toparlanma olduğunda bir "toparlanma" bildirimi gönderilir.
 */
declare(strict_types=1);

if (!function_exists('telephonyAlertDedupFile')) {
    function telephonyAlertDedupFile(): string
    {
        $envPath = getenv('PROARS_TELEPHONY_ALERT_DEDUP_FILE');
        if ($envPath !== false && trim($envPath) !== '') {
            return trim($envPath);
        }
        return BASE_PATH . 'logs' . DIRECTORY_SEPARATOR . 'telephony_alert_dedup.json';
    }
}

if (!function_exists('telephonyAlertDedupRead')) {
    /**
     * @return array{outage_active:bool,last_alert_at:?int,last_recovery_at:?int,outage_started_at:?int}
     */
    function telephonyAlertDedupRead(): array
    {
        $path = telephonyAlertDedupFile();
        $default = [
            'outage_active' => false,
            'last_alert_at' => null,
            'last_recovery_at' => null,
            'outage_started_at' => null,
        ];
        if (!is_file($path)) {
            return $default;
        }
        $raw = @file_get_contents($path);
        if ($raw === false || trim($raw) === '') {
            return $default;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return $default;
        }
        return array_merge($default, $data);
    }
}

if (!function_exists('telephonyAlertDedupWrite')) {
    function telephonyAlertDedupWrite(array $state): void
    {
        $path = telephonyAlertDedupFile();
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        @file_put_contents($path, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    }
}

if (!function_exists('telephonyAlertShouldSend')) {
    /**
     * Uyarı gönderilip gönderilmeyeceğini belirler.
     * Kesinti sırasında yalnızca ilk uyarı gönderilir.
     *
     * @return array{send:bool,type:string,message:string}
     */
    function telephonyAlertShouldSend(bool $telephonyOk): array
    {
        $state = telephonyAlertDedupRead();
        $now = time();

        if (!$telephonyOk) {
            if (!$state['outage_active']) {
                // New outage - send alert
                $state['outage_active'] = true;
                $state['outage_started_at'] = $now;
                $state['last_alert_at'] = $now;
                telephonyAlertDedupWrite($state);
                return [
                    'send' => true,
                    'type' => 'outage',
                    'message' => 'Santral kesintisi başladı. Yöneticilere bildirildi.',
                ];
            }
            // Ongoing outage - don't send duplicate
            return [
                'send' => false,
                'type' => 'outage',
                'message' => 'Kesinti devam ediyor (önceki uyarı gönderildi).',
            ];
        }

        // Telephony is OK
        if ($state['outage_active']) {
            // Recovery
            $state['outage_active'] = false;
            $state['last_recovery_at'] = $now;
            $duration = $state['outage_started_at'] ? ($now - $state['outage_started_at']) : 0;
            telephonyAlertDedupWrite($state);
            return [
                'send' => true,
                'type' => 'recovery',
                'message' => 'Santral toparlandı. Kesinti süresi: ' . $duration . ' sn.',
            ];
        }

        return [
            'send' => false,
            'type' => 'ok',
            'message' => 'Santral sağlıklı.',
        ];
    }
}