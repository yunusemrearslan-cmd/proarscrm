<?php
/**
 * AsteriskTelephonyProvider - Asterisk/FreePBX referans sağlayıcısı.
 * AMI (TCP): dahiliyi arama (Originate) ve olay akışı.
 * ARI (REST): kanal kontrolü (bekletme, sessiz, DTMF, aktarma, üçlü görüşme).
 * Şifreler ayarlardan çözülmüş olarak gelir; loglanmaz ve ekrana yazılmaz.
 */
require_once __DIR__ . '/provider.php';

if (!class_exists('AsteriskTelephonyProvider')) {
    class AsteriskTelephonyProvider implements TelephonyProvider
    {
        private array $cfg;
        private string $amiSecret;
        private string $ariSecret;

        public function __construct(array $settings, string $amiSecret, string $ariSecret)
        {
            $this->cfg = $settings;
            $this->amiSecret = $amiSecret;
            $this->ariSecret = $ariSecret;
        }

        public function name(): string
        {
            return 'asterisk';
        }

        private function amiHost(): string
        {
            return trim((string)($this->cfg['ami_host'] ?? 'cloud.proars.com.tr')) ?: 'cloud.proars.com.tr';
        }

        private function amiPort(): int
        {
            return max(1, min(65535, (int)($this->cfg['ami_port'] ?? 5038) ?: 5038));
        }

        /** @return resource|false */
        private function amiConnect(bool $events)
        {
            $fp = @stream_socket_client('tcp://' . $this->amiHost() . ':' . $this->amiPort(), $errno, $errstr, 3);
            if (!$fp) {
                return false;
            }
            stream_set_timeout($fp, 3);
            $this->amiReadBlock($fp);
            $login = "Action: Login\r\nUsername: " . str_replace(["\r", "\n"], '', (string)($this->cfg['ami_user'] ?? ''))
                . "\r\nSecret: " . str_replace(["\r", "\n"], '', $this->amiSecret)
                . "\r\nEvents: " . ($events ? 'on' : 'off') . "\r\n\r\n";
            fwrite($fp, $login);
            $response = $this->amiReadBlock($fp);
            if (stripos($response, 'Response: Success') === false) {
                fclose($fp);
                return false;
            }
            return $fp;
        }

        private function amiReadBlock($fp): string
        {
            $block = '';
            while (!feof($fp)) {
                $line = fgets($fp, 4096);
                if ($line === false) {
                    break;
                }
                $trim = rtrim($line, "\r\n");
                if ($trim === '') {
                    if ($block !== '') {
                        break;
                    }
                    continue;
                }
                if (str_contains($trim, ':')) {
                    $block .= $trim . "\n";
                }
            }
            return $block;
        }

        /** @return array{ok:bool,blocks:array<int,string>,error:?string} */
        private function amiAction(string $action, array $fields = [], int $eventWait = 0): array
        {
            $fp = $this->amiConnect($eventWait > 0);
            if ($fp === false) {
                return ['ok' => false, 'blocks' => [], 'error' => 'AMI bağlantısı kurulamadı (' . $this->amiHost() . ':' . $this->amiPort() . ').'];
            }
            $actionId = 'proars-' . bin2hex(random_bytes(4));
            $msg = 'Action: ' . $action . "\r\nActionID: " . $actionId . "\r\n";
            foreach ($fields as $k => $v) {
                foreach (is_array($v) ? $v : [$v] as $item) {
                    $msg .= $k . ': ' . str_replace(["\r", "\n"], ' ', (string)$item) . "\r\n";
                }
            }
            $msg .= "\r\n";
            fwrite($fp, $msg);
            $blocks = [$this->amiReadBlock($fp)];
            $ok = stripos($blocks[0], 'Response: Success') !== false;
            if ($eventWait > 0) {
                $deadline = microtime(true) + $eventWait;
                stream_set_timeout($fp, 1);
                while (microtime(true) < $deadline && !feof($fp)) {
                    $block = $this->amiReadBlock($fp);
                    if ($block !== '' && stripos($block, 'Event:') !== false) {
                        $blocks[] = $block;
                    }
                }
            }
            @fwrite($fp, "Action: Logoff\r\n\r\n");
            fclose($fp);
            return ['ok' => $ok, 'blocks' => $blocks, 'error' => $ok ? null : 'AMI yanıtı başarısız (' . $action . ').'];
        }

        private function ariUrl(): string
        {
            return rtrim((string)($this->cfg['ari_url'] ?? ''), '/');
        }

        /** @return array{ok:bool,code:int,data:mixed,error:?string} */
        private function ari(string $method, string $path, ?array $body = null): array
        {
            $base = $this->ariUrl();
            if ($base === '' || !function_exists('curl_init')) {
                return ['ok' => false, 'code' => 0, 'data' => null, 'error' => 'ARI adresi tanımlı değil veya curl yok.'];
            }
            $ch = curl_init($base . $path);
            $opts = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_TIMEOUT => 5,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
                CURLOPT_USERPWD => (string)($this->cfg['ari_user'] ?? '') . ':' . $this->ariSecret,
                CURLOPT_HTTPHEADER => ['Accept: application/json'],
            ];
            if ($body !== null) {
                $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE);
                $opts[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
            }
            curl_setopt_array($ch, $opts);
            $raw = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            if ($raw === false) {
                return ['ok' => false, 'code' => 0, 'data' => null, 'error' => 'ARI bağlantı hatası: ' . $err];
            }
            $data = $raw !== '' ? json_decode($raw, true) : null;
            $ok = $code >= 200 && $code < 300;
            return ['ok' => $ok, 'code' => $code, 'data' => $data, 'error' => $ok ? null : ('ARI yanıtı: HTTP ' . $code . (is_array($data) && isset($data['message']) ? ' - ' . $data['message'] : ''))];
        }

        private function cleanId(?string $value, string $pattern): string
        {
            return preg_replace($pattern, '', (string)$value);
        }

        private function parseAmiBlock(string $block): array
        {
            $fields = [];
            foreach (explode("\n", $block) as $line) {
                $pos = strpos($line, ':');
                if ($pos !== false) {
                    $fields[trim(substr($line, 0, $pos))] = trim(substr($line, $pos + 1));
                }
            }
            return $fields;
        }

        private function ariChannel(string $target, string $appArgs): array
        {
            return $this->ari('POST', '/ari/channels', [
                'endpoint' => 'PJSIP/' . $this->cleanId($target, '/[^0-9*#+]/'),
                'app' => 'proars-calls',
                'appArgs' => $appArgs,
                'callerId' => (string)($this->cfg['caller_id'] ?? '') ?: 'Proars',
            ]);
        }

        public function testConnection(): array
        {
            if ($this->amiHost() === '' || (string)($this->cfg['ami_user'] ?? '') === '' || $this->amiSecret === '') {
                return ['ok' => false, 'message' => 'AMI kullanıcı/şifre tanımlı değil.'];
            }
            $ami = $this->amiAction('Ping');
            $ari = $this->ari('GET', '/ari/asterisk/info');
            if ($ami['ok'] && $ari['ok']) {
                return ['ok' => true, 'message' => 'AMI ve ARI bağlantısı başarılı (' . $this->amiHost() . ').'];
            }
            $parts = [];
            $parts[] = 'AMI: ' . ($ami['ok'] ? 'bağlı' : ($ami['error'] ?? 'bağlanamadı'));
            $parts[] = 'ARI: ' . ($ari['ok'] ? 'bağlı' : ($ari['error'] ?? 'bağlanamadı'));
            return ['ok' => false, 'message' => implode(' · ', $parts)];
        }

        public function originate(string $extension, string $target, string $callerId, array $vars = []): array
        {
            $ext = $this->cleanId($extension, '/[^0-9A-Za-z_\-]/');
            $dest = $this->cleanId($target, '/[^0-9*#+]/');
            if ($ext === '' || $dest === '') {
                return ['ok' => false, 'channel_id' => null, 'error' => 'Dahili veya hedef numara eksik.'];
            }
            $fields = [
                'Channel' => 'PJSIP/' . $ext,
                'Context' => (string)($this->cfg['context'] ?? 'from-internal'),
                'Exten' => $dest,
                'Priority' => '1',
                'CallerID' => $callerId !== '' ? $callerId : $ext,
                'Async' => 'true',
            ];
            if (!empty($vars)) {
                $fields['Variable'] = [];
                foreach ($vars as $k => $v) {
                    $key = preg_replace('/[^A-Za-z0-9_]/', '', (string)$k);
                    if ($key !== '') {
                        $fields['Variable'][] = $key . '=' . str_replace(["\r", "\n", ','], ' ', (string)$v);
                    }
                }
            }
            $res = $this->amiAction('Originate', $fields);
            return $res['ok'] ? ['ok' => true, 'channel_id' => null, 'error' => null] : ['ok' => false, 'channel_id' => null, 'error' => $res['error']];
        }

        public function hangup(?string $channelId): array
        {
            $ch = $this->cleanId($channelId, '/[^A-Za-z0-9._\-]/');
            if ($ch === '') {
                return ['ok' => false, 'error' => 'Kanal kimliği yok.'];
            }
            $ari = $this->ari('DELETE', '/ari/channels/' . rawurlencode($ch));
            if ($ari['ok'] || $ari['code'] === 404) {
                return ['ok' => true, 'error' => null];
            }
            $ami = $this->amiAction('Hangup', ['Channel' => $ch]);
            return ['ok' => $ami['ok'], 'error' => $ami['error']];
        }

        public function hold(?string $channelId, bool $hold): array
        {
            $ch = $this->cleanId($channelId, '/[^A-Za-z0-9._\-]/');
            if ($ch === '') {
                return ['ok' => false, 'error' => 'Kanal kimliği yok.'];
            }
            $res = $this->ari(($hold ? 'POST' : 'DELETE'), '/ari/channels/' . rawurlencode($ch) . '/hold');
            return ['ok' => $res['ok'], 'error' => $res['error']];
        }

        public function mute(?string $channelId, bool $mute): array
        {
            $ch = $this->cleanId($channelId, '/[^A-Za-z0-9._\-]/');
            if ($ch === '') {
                return ['ok' => false, 'error' => 'Kanal kimliği yok.'];
            }
            $res = $this->ari(($mute ? 'POST' : 'DELETE'), '/ari/channels/' . rawurlencode($ch) . '/mute');
            return ['ok' => $res['ok'], 'error' => $res['error']];
        }

        public function sendDTMF(?string $channelId, string $digits): array
        {
            $ch = $this->cleanId($channelId, '/[^A-Za-z0-9._\-]/');
            $digits = $this->cleanId(strtoupper($digits), '/[^0-9*#A-D]/');
            if ($ch === '' || $digits === '') {
                return ['ok' => false, 'error' => 'Kanal veya tuş bilgisi yok.'];
            }
            $res = $this->ari('POST', '/ari/channels/' . rawurlencode($ch) . '/dtmf', ['dtmf' => substr($digits, 0, 32)]);
            return ['ok' => $res['ok'], 'error' => $res['error']];
        }

        public function blindTransfer(?string $channelId, string $target): array
        {
            $ch = $this->cleanId($channelId, '/[^A-Za-z0-9._\-]/');
            $dest = $this->cleanId($target, '/[^0-9*#+]/');
            if ($ch === '' || $dest === '') {
                return ['ok' => false, 'error' => 'Kanal veya hedef eksik.'];
            }
            $res = $this->ari('POST', '/ari/channels/' . rawurlencode($ch) . '/redirect', ['endpoint' => 'PJSIP/' . $dest]);
            return ['ok' => $res['ok'], 'error' => $res['error']];
        }

        public function attendedTransferInit(?string $channelId, string $target, array $vars = []): array
        {
            $dest = $this->cleanId($target, '/[^0-9*#+]/');
            if ($dest === '') {
                return ['ok' => false, 'channel_id' => null, 'error' => 'Danışma hedefi eksik.'];
            }
            $res = $this->ariChannel($dest, 'consult');
            if (!$res['ok']) {
                return ['ok' => false, 'channel_id' => null, 'error' => $res['error']];
            }
            return ['ok' => true, 'channel_id' => (string)($res['data']['id'] ?? ''), 'error' => null];
        }

        public function attendedTransferComplete(?string $channelId, ?string $consultChannelId, string $target): array
        {
            $ch = $this->cleanId($channelId, '/[^A-Za-z0-9._\-]/');
            $dest = $this->cleanId($target, '/[^0-9*#+]/');
            if ($ch === '' || $dest === '') {
                return ['ok' => false, 'error' => 'Kanal veya hedef eksik.'];
            }
            $res = $this->ari('POST', '/ari/channels/' . rawurlencode($ch) . '/redirect', ['endpoint' => 'PJSIP/' . $dest]);
            $consult = $this->cleanId($consultChannelId, '/[^A-Za-z0-9._\-]/');
            if ($consult !== '') {
                $this->ari('DELETE', '/ari/channels/' . rawurlencode($consult));
            }
            return ['ok' => $res['ok'], 'error' => $res['error']];
        }

        public function attendedTransferCancel(?string $consultChannelId): array
        {
            $consult = $this->cleanId($consultChannelId, '/[^A-Za-z0-9._\-]/');
            if ($consult === '') {
                return ['ok' => false, 'error' => 'Danışma kanalı yok.'];
            }
            $res = $this->ari('DELETE', '/ari/channels/' . rawurlencode($consult));
            return ['ok' => $res['ok'], 'error' => $res['error']];
        }

        public function addCall(?string $channelId, string $target, array $vars = []): array
        {
            $ch = $this->cleanId($channelId, '/[^A-Za-z0-9._\-]/');
            $dest = $this->cleanId($target, '/[^0-9*#+]/');
            if ($ch === '' || $dest === '') {
                return ['ok' => false, 'channel_id' => null, 'bridge_id' => null, 'error' => 'Kanal veya hedef eksik.'];
            }
            $bridge = $this->ari('POST', '/ari/bridges', ['type' => 'mixing']);
            $bridgeId = (string)($bridge['data']['id'] ?? '');
            if ($bridgeId === '') {
                return ['ok' => false, 'channel_id' => null, 'bridge_id' => null, 'error' => 'Köprü oluşturulamadı.'];
            }
            $this->ari('POST', '/ari/bridges/' . rawurlencode($bridgeId) . '/addChannel', ['channel' => $ch]);
            $new = $this->ariChannel($dest, 'bridge:' . $bridgeId);
            if (!$new['ok']) {
                return ['ok' => false, 'channel_id' => null, 'bridge_id' => $bridgeId, 'error' => $new['error']];
            }
            $newId = (string)($new['data']['id'] ?? '');
            if ($newId !== '') {
                $this->ari('POST', '/ari/bridges/' . rawurlencode($bridgeId) . '/addChannel', ['channel' => $newId]);
            }
            return ['ok' => true, 'channel_id' => $newId, 'bridge_id' => $bridgeId, 'error' => null];
        }

        public function listActive(): array
        {
            $res = $this->ari('GET', '/ari/channels');
            return ['ok' => $res['ok'], 'channels' => is_array($res['data']) ? $res['data'] : [], 'error' => $res['error']];
        }

        public function pollEvents(int $waitSeconds = 2): array
        {
            $res = $this->amiAction('Ping', [], max(1, min(10, $waitSeconds)));
            if (!$res['ok']) {
                return [];
            }
            $events = [];
            foreach ($res['blocks'] as $block) {
                $fields = $this->parseAmiBlock($block);
                $eventName = strtolower((string)($fields['Event'] ?? ''));
                if ($eventName === 'newchannel') {
                    $channel = (string)($fields['Channel'] ?? '');
                    $context = (string)($fields['Context'] ?? '');
                    if ($channel === '' || !str_contains($context, 'from-')) {
                        continue;
                    }
                    $events[] = [
                        'type' => 'incoming',
                        'channel_id' => $channel,
                        'number' => (string)($fields['CallerIDNum'] ?? $fields['CallerID'] ?? ''),
                        'extension' => (string)($fields['Exten'] ?? ''),
                    ];
                } elseif ($eventName === 'hangup') {
                    $events[] = ['type' => 'hangup', 'channel_id' => (string)($fields['Channel'] ?? '')];
                } elseif ($eventName === 'bridgeenter') {
                    $events[] = ['type' => 'answered', 'channel_id' => (string)($fields['Channel'] ?? '')];
                }
            }
            return $events;
        }
    }
}
