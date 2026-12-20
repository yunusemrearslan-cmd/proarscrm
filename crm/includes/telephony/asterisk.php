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
            $errno = 0;
            $errstr = '';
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
            $started = false;
            while (!feof($fp)) {
                $line = fgets($fp, 4096);
                if ($line === false) {
                    break;
                }
                $trim = rtrim($line, "\r\n");
                if ($trim === '') {
                    if ($started) {
                        break;
                    }
                    continue;
                }
                if (str_contains($trim, ':')) {
                    $started = true;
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
                $msg .= $k . ': ' . str_replace(["\r", "\n"], ' ', (string)$v) . "\r\n";
            }
            $msg .= "\r\n";
            fwrite($fp, $msg);
            $blocks = [];
            $first = $this->amiReadBlock($fp);
            $blocks[] = $first;
            $ok = stripos($first, 'Response: Success') !== false;
            $error = $ok ? null : 'AMI yanıtı başarısız (' . $action . ').';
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
            return ['ok' => $ok, 'blocks' => $blocks, 'error' => $error];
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
            $error = $ok ? null : ('ARI yanıtı: HTTP ' . $code . (is_array($data) && isset($data['message']) ? ' - ' . $data['message'] : ''));
            return ['ok' => $ok, 'code' => $code, 'data' => $data, 'error' => $error];
        }

        private function cleanChannel(?string $channelId): string
        {
            return preg_replace('/[^A-Za-z0-9._\-]/', '', (string)$channelId);
        }

        private function cleanTarget(string $target): string
        {
            return preg_replace('/[^0-9*#+]/', '', $target);
        }

        public function testConnection(): array
        {
            if ($this->amiHost() === '' || (string)($this->cfg['ami_user'] ?? '') === '' || $this->amiSecret === '') {
                return ['ok' => false, 'message' => 'AMI kullanıcı/şifre tanımlı değil.'];
            }
            $ami = $this->amiAction('Ping');
            $amiOk = $ami['ok'];
            $ari = $this->ari('GET', '/ari/asterisk/info');
            $ariOk = $ari['ok'];
            if ($amiOk && $ariOk) {
                return ['ok' => true, 'message' => 'AMI ve ARI bağlantısı başarılı (' . $this->amiHost() . ').'];
            }
            $parts = [];
            $parts[] = 'AMI: ' . ($amiOk ? 'bağlı' : ($ami['error'] ?? 'bağlanamadı'));
            $parts[] = 'ARI: ' . ($ariOk ? 'bağlı' : ($ari['error'] ?? 'bağlanamadı'));
            return ['ok' => false, 'message' => implode(' · ', $parts)];
        }

        public function originate(string $extension, string $target, string $callerId, array $vars = []): array
        {
            $ext = preg_replace('/[^0-9A-Za-z_\-]/', '', $extension);
            $dest = $this->cleanTarget($target);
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
            foreach ($vars as $k => $v) {
                $key = preg_replace('/[^A-Za-z0-9_]/', '', (string)$k);
                if ($key !== '') {
                    $fields['Variable'] = $key . '=' . str_replace(["\r", "\n", ','], ' ', (string)$v);
                }
            }
            $res = $this->amiAction('Originate', $fields);
            if (!$res['ok']) {
                return ['ok' => false, 'channel_id' => null, 'error' => $res['error']];
            }
            return ['ok' => true, 'channel_id' => null, 'error' => null];
        }

        public function hangup(?string $channelId): array
        {
            $ch = $this->cleanChannel($channelId);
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
            $ch = $this->cleanChannel($channelId);
            if ($ch === '') {
                return ['ok' => false, 'error' => 'Kanal kimliği yok.'];
            }
            $res = $this->ari($hold ? 'POST' : 'DELETE', '/ari/channels/' . rawurlencode($ch) . '/hold');
            return ['ok' => $res['ok'], 'error' => $res['error']];
        }

        public function mute(?string $channelId, bool $mute): array
        {
            $ch = $this->cleanChannel($channelId);
            if ($ch === '') {
                return ['ok' => false, 'error' => 'Kanal kimliği yok.'];
            }
            $res = $this->ari($mute ? 'POST' : 'DELETE', '/ari/channels/' . rawurlencode($ch) . '/mute');
            return ['ok' => $res['ok'], 'error' => $res['error']];
        }

        public function sendDTMF(?string $channelId, string $digits): array
        {
            $ch = $this->cleanChannel($channelId);
            $digits = preg_replace('/[^0-9*#A-D]/', '', strtoupper($digits));
            if ($ch === '' || $digits === '') {
                return ['ok' => false, 'error' => 'Kanal veya tuş bilgisi yok.'];
            }
            $res = $this->ari('POST', '/ari/channels/' . rawurlencode($ch) . '/dtmf', ['dtmf' => substr($digits, 0, 32)]);
            return ['ok' => $res['ok'], 'error' => $res['error']];
        }

        public function blindTransfer(?string $channelId, string $target): array
        {
            $ch = $this->cleanChannel($channelId);
            $dest = $this->cleanTarget($target);
            if ($ch === '' || $dest === '') {
                return ['ok' => false, 'error' => 'Kanal veya hedef eksik.'];
            }
            $res = $this->ari('POST', '/ari/channels/' . rawurlencode($ch) . '/redirect', ['endpoint' => 'PJSIP/' . $dest]);
            return ['ok' => $res['ok'], 'error' => $res['error']];
        }

        public function attendedTransferInit(?string $channelId, string $target, array $vars = []): array
        {
            $dest = $this->cleanTarget($target);
            if ($dest === '') {
                return ['ok' => false, 'channel_id' => null, 'error' => 'Danışma hedefi eksik.'];
            }
            $res = $this->ari('POST', '/ari/channels', [
                'endpoint' => 'PJSIP/' . $dest,
                'app' => 'proars-calls',
                'appArgs' => 'consult',
                'callerId' => (string)($this->cfg['caller_id'] ?? '') ?: 'Proars',
            ]);
            if (!$res['ok']) {
                return ['ok' => false, 'channel_id' => null, 'error' => $res['error']];
            }
            return ['ok' => true, 'channel_id' => (string)($res['data']['id'] ?? ''), 'error' => null];
        }

        public function attendedTransferComplete(?string $channelId, ?string $consultChannelId, string $target): array
        {
            $ch = $this->cleanChannel($channelId);
            $dest = $this->cleanTarget($target);
            if ($ch === '' || $dest === '') {
                return ['ok' => false, 'error' => 'Kanal veya hedef eksik.'];
            }
            $res = $this->ari('POST', '/ari/channels/' . rawurlencode($ch) . '/redirect', ['endpoint' => 'PJSIP/' . $dest]);
            $consult = $this->cleanChannel($consultChannelId);
            if ($consult !== '') {
                $this->ari('DELETE', '/ari/channels/' . rawurlencode($consult));
            }
            return ['ok' => $res['ok'], 'error' => $res['error']];
        }

        public function attendedTransferCancel(?string $consultChannelId): array
        {
            $consult = $this->cleanChannel($consultChannelId);
            if ($consult === '') {
                return ['ok' => true, 'error' => null];
            }
            $res = $this->ari('DELETE', '/ari/channels/' . rawurlencode($consult));
            return ['ok' => $res['ok'] || $res['code'] === 404, 'error' => $res['error']];
        }

        public function addCall(?string $channelId, string $target, array $vars = []): array
        {
            $ch = $this->cleanChannel($channelId);
            $dest = $this->cleanTarget($target);
            if ($ch === '' || $dest === '') {
                return ['ok' => false, 'channel_id' => null, 'bridge_id' => null, 'error' => 'Kanal veya hedef eksik.'];
            }
            $bridge = $this->ari('POST', '/ari/bridges', ['type' => 'mixing', 'name' => 'proars-' . $ch]);
            if (!$bridge['ok']) {
                return ['ok' => false, 'channel_id' => null, 'bridge_id' => null, 'error' => $bridge['error']];
            }
            $bridgeId = (string)($bridge['data']['id'] ?? '');
            if ($bridgeId === '') {
                return ['ok' => false, 'channel_id' => null, 'bridge_id' => null, 'error' => 'Köprü oluşturulamadı.'];
            }
            $this->ari('POST', '/ari/bridges/' . rawurlencode($bridgeId) . '/addChannel', ['channel' => $ch]);
            $new = $this->ari('POST', '/ari/channels', [
                'endpoint' => 'PJSIP/' . $dest,
                'app' => 'proars-calls',
                'appArgs' => 'bridge:' . $bridgeId,
                'callerId' => (string)($this->cfg['caller_id'] ?? '') ?: 'Proars',
            ]);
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
            if (!$res['ok']) {
                return ['ok' => false, 'channels' => [], 'error' => $res['error']];
            }
            return ['ok' => true, 'channels' => is_array($res['data']) ? $res['data'] : [], 'error' => null];
        }

        public function pollEvents(int $waitSeconds = 2): array
        {
            $res = $this->amiAction('Ping', [], max(1, min(10, $waitSeconds)));
            if (!$res['ok']) {
                return [];
            }
            $events = [];
            foreach ($res['blocks'] as $block) {
                $fields = [];
                foreach (explode("\n", $block) as $line) {
                    $pos = strpos($line, ':');
                    if ($pos !== false) {
                        $fields[trim(substr($line, 0, $pos))] = trim(substr($line, $pos + 1));
                    }
                }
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
