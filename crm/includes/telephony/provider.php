<?php
/**
 * Proars CRM / IT SM - Santral (Telephony) sağlayıcı arayüzü ve fabrika
 *
 * Sağlayıcıdan bağımsız arayüz. Referans uygulama Asterisk/FreePBX (AMI + ARI),
 * test ve santral yokken MockTelephonyProvider kullanılır.
 */

if (!interface_exists('TelephonyProvider')) {
    interface TelephonyProvider
    {
        public function name(): string;

        /** @return array{ok:bool,message:string} */
        public function testConnection(): array;

        /** Arama başlatır: dahili modunda ajanı arar, trunk modunda hedefi PJSIP trunk üzerinden arar. @return array{ok:bool,channel_id:?string,error:?string} */
        public function originate(string $extension, string $target, string $callerId, array $vars = []): array;

        /** @return array{ok:bool,error:?string} */
        public function hangup(?string $channelId): array;

        /** @return array{ok:bool,error:?string} */
        public function hold(?string $channelId, bool $hold): array;

        /** @return array{ok:bool,error:?string} */
        public function mute(?string $channelId, bool $mute): array;

        /** @return array{ok:bool,error:?string} */
        public function sendDTMF(?string $channelId, string $digits): array;

        /** @return array{ok:bool,error:?string} */
        public function blindTransfer(?string $channelId, string $target): array;

        /** Danışmalı aktarım için danışma araması başlatır. @return array{ok:bool,channel_id:?string,bridge_id:?string,error:?string} */
        public function attendedTransferInit(?string $channelId, string $target, array $vars = []): array;

        /** @return array{ok:bool,error:?string} */
        public function attendedTransferComplete(?string $channelId, ?string $consultChannelId, string $target, array $context = []): array;

        /** @return array{ok:bool,error:?string} */
        public function attendedTransferCancel(?string $consultChannelId, array $context = []): array;

        /** Görüşmeye üçüncü katılımcı ekler. @return array{ok:bool,channel_id:?string,bridge_id:?string,error:?string} */
        public function addCall(?string $channelId, string $target, array $vars = []): array;

        /** @return array{ok:bool,channels:array,error:?string} */
        public function listActive(): array;

        /** Santral olaylarını normalize edilmiş diziler olarak döndürür. */
        public function pollEvents(int $waitSeconds = 2): array;

        /** Kalıcı olay bağlantılarını kapatır. */
        public function close(): void;
    }
}

if (!function_exists('telephonySettings')) {
    /** Santral ayarları (settings tablosu, grup telephony). Şifreler şifreli saklanır. */
    function telephonySettings(bool $fresh = false): array
    {
        static $cache = null;
        if ($cache !== null && !$fresh) {
            return $cache;
        }
        $defaults = [
            'provider' => 'mock',
            'enabled' => '1',
            'ami_host' => 'cloud.proars.com.tr',
            'ami_port' => '5038',
            'ami_user' => '',
            'ami_secret' => '',
            'ari_url' => 'http://cloud.proars.com.tr:8088',
            'ari_user' => '',
            'ari_secret' => '',
            'ws_url' => 'wss://cloud.proars.com.tr:8089/ws',
            'caller_id' => '',
            'context' => 'from-internal',
            'inbound_extensions' => '',
            'trunk_name' => '',
            'trunk_host' => '',
            'trunk_user' => '',
            'trunk_secret' => '',
            'trunk_prefix' => '',
        ];
        $values = [];
        try {
            $stmt = getDBConnection()->query("SELECT setting_key, setting_value FROM settings WHERE setting_group = 'telephony'");
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (str_starts_with((string)$row['setting_key'], 'telephony_')) {
                    $values[(string)$row['setting_key']] = (string)($row['setting_value'] ?? '');
                }
            }
        } catch (Throwable $e) {
            $values = [];
        }
        # Environment variable overrides (for local testing without changing DB)
        $envAmiHost = getenv('CRM_AMI_HOST') ?: '';
        $envAriUrl = getenv('CRM_ARI_URL') ?: '';
        $envWsUrl = getenv('CRM_WS_URL') ?: '';
        if ($envAmiHost !== '') {
            $values['telephony_ami_host'] = $envAmiHost;
        }
        if ($envAriUrl !== '') {
            $values['telephony_ari_url'] = $envAriUrl;
        }
        if ($envWsUrl !== '') {
            $values['telephony_ws_url'] = $envWsUrl;
        }
        $out = [];
        foreach ($defaults as $key => $default) {
            $out[$key] = array_key_exists('telephony_' . $key, $values) && $values['telephony_' . $key] !== ''
                ? $values['telephony_' . $key]
                : $default;
        }
        return $cache = $out;
    }
}

if (!function_exists('telephonyTrunkName')) {
    /** PJSIP trunk uç nokta adını güvenli karakterlere temizler. */
    function telephonyTrunkName(string $value): string
    {
        return preg_replace('/[^0-9A-Za-z_\-]/', '', trim($value)) ?? '';
    }
}

if (!function_exists('telephonySecret')) {
    /** Şifreli ayarı çözer; çözülemezse boş döner. */
    function telephonySecret(string $key): string
    {
        $settings = telephonySettings(true);
        $raw = (string)($settings[$key] ?? '');
        if ($raw === '') {
            return '';
        }
        try {
            $plain = function_exists('secretDecrypt') ? secretDecrypt($raw) : $raw;
            return is_string($plain) ? $plain : '';
        } catch (Throwable $e) {
            return '';
        }
    }
}

if (!function_exists('telephonyProvider')) {
    function telephonyProvider(?array $settings = null, ?string $amiSecret = null, ?string $ariSecret = null): TelephonyProvider
    {
        require_once __DIR__ . '/transport.php';
        require_once __DIR__ . '/mock.php';
        require_once __DIR__ . '/asterisk.php';
        $settings = $settings ?? telephonySettings(true);
        if (($settings['provider'] ?? 'mock') === 'asterisk') {
            $amiSecret = $amiSecret ?? telephonySecret('ami_secret');
            $ariSecret = $ariSecret ?? telephonySecret('ari_secret');
            return new AsteriskTelephonyProvider($settings, $amiSecret, $ariSecret);
        }
        return new MockTelephonyProvider();
    }
}

if (!function_exists('telephonyUserExtension')) {
    function telephonyUserExtension(int $userId): string
    {
        try {
            $stmt = getDBConnection()->prepare('SELECT extension FROM user_telephony WHERE user_id = ? LIMIT 1');
            $stmt->execute([$userId]);
            return (string)($stmt->fetchColumn() ?: '');
        } catch (Throwable $e) {
            return '';
        }
    }
}
