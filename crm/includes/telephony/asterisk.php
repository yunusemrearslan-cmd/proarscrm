<?php
/**
 * AsteriskTelephonyProvider - Asterisk/FreePBX referans sağlayıcısı.
 * AMI (TCP): Originate, kalıcı olay akışı, kapanma/cevaplama olayları.
 * ARI (HTTP + WebSocket): kanal kontrolü, StasisStart + dial + köprü ile
 * danışmalı aktarma ve üçlü görüşme.
 * Taşıma katmanı enjekte edilebilir; testler ağ olmadan çalışır.
 */
require_once __DIR__ . '/provider.php';
require_once __DIR__ . '/transport.php';

if (!class_exists('AsteriskTelephonyProvider')) {
    class AsteriskTelephonyProvider implements TelephonyProvider
    {
        private array $cfg;
        private string $amiSecret;
        private string $ariSecret;
        private AmiConnectorInterface $amiConnector;
        private AriHttpClientInterface $ariHttp;
        private AriEventConnectorInterface $ariEventConnector;

        /** @var AmiConnectionInterface|null */
        private $amiEventConn = null;
        /** @var AriEventClientInterface|null */
        private $ariEventConn = null;
        /** @var array<string,array<string,string>> */
        private array $pendingInbound = [];
        /** @var array<string,bool> */
        private array $inboundEmitted = [];
        /** @var array<string,array<string,string>> */
        private array $pendingAri = [];
        private ?string $lastPollError = null;
        private ?string $lastAmiError = null;
        private ?string $lastAriError = null;

        public function __construct(
            array $settings,
            string $amiSecret,
            string $ariSecret,
            ?AmiConnectorInterface $amiConnector = null,
            ?AriHttpClientInterface $ariHttp = null,
            ?AriEventConnectorInterface $ariEventConnector = null
        ) {
            $this->cfg = $settings;
            $this->amiSecret = $amiSecret;
            $this->ariSecret = $ariSecret;
            $this->amiConnector = $amiConnector ?? new SocketAmiConnector();
            $this->ariHttp = $ariHttp ?? new CurlAriHttpClient();
            $this->ariEventConnector = $ariEventConnector ?? new WebSocketAriEventConnector();
        }

        public function __destruct()
        {
            $this->close();
        }

        public function close(): void
        {
            if ($this->amiEventConn !== null) {
                $this->amiEventConn->close();
                $this->amiEventConn = null;
            }
            if ($this->ariEventConn !== null) {
                $this->ariEventConn->close();
                $this->ariEventConn = null;
            }
        }

        public function name(): string
        {
            return 'asterisk';
        }

        public function lastPollError(): ?string
        {
            return $this->lastPollError;
        }

        private function refreshPollError(): void
        {
            $errors = [];
            if ($this->amiEventConn === null && $this->lastAmiError !== null && $this->lastAmiError !== '') {
                $errors[] = $this->lastAmiError;
            }
            if ($this->ariEventConn === null && $this->lastAriError !== null && $this->lastAriError !== '') {
                $errors[] = $this->lastAriError;
            }
            $this->lastPollError = $errors ? implode(' ', array_values(array_unique($errors))) : null;
        }

        private function amiHost(): string
        {
            return trim((string)($this->cfg['ami_host'] ?? 'cloud.proars.com.tr')) ?: 'cloud.proars.com.tr';
        }

        private function amiPort(): int
        {
            return max(1, min(65535, (int)($this->cfg['ami_port'] ?? 5038) ?: 5038));
        }

        private function cleanId(?string $value, string $pattern): string
        {
            return preg_replace($pattern, '', (string)$value) ?? '';
        }

        private function channelId(?string $value): string
        {
            return $this->cleanId($value, '/[^A-Za-z0-9._\-]/');
        }

        private function dialTarget(?string $value): string
        {
            return $this->cleanId($value, '/[^0-9*#+]/');
        }

        private function abortAriPending(array $pending): void
        {
            if ($pending['mode'] !== 'consult' || $pending['bridge'] === '' || $pending['agent'] === '') {
                return;
            }
            $bridge = rawurlencode($pending['bridge']);
            $this->ari('DELETE', '/ari/bridges/' . $bridge . '/removeChannel', ['channel' => $pending['agent']]);
            if ($pending['customer'] !== '') {
                $this->ariRestoreAgentBridge($pending['customer'], $pending['agent']);
            }
            $this->ari('DELETE', '/ari/bridges/' . $bridge);
        }

        /** @return array<string,string> */
        private function parseAmiBlock(string $block): array
        {
            $fields = [];
            foreach (explode("\n", $block) as $line) {
                $pos = strpos($line, ':');
                if ($pos !== false) {
                    $fields[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
                }
            }
            return $fields;
        }

        /** AMI bağlantısı açar ve giriş yapar. @return array{0:?AmiConnectionInterface,1:?string} */
        private function amiOpen(bool $events, float $timeout = 3.0): array
        {
            $conn = null;
            try {
                $conn = $this->amiConnector->connect($this->amiHost(), $this->amiPort(), $timeout);
            } catch (Throwable $e) {
                $conn = null;
            }
            if ($conn === null) {
                return [null, 'AMI bağlantısı kurulamadı (' . $this->amiHost() . ':' . $this->amiPort() . ').'];
            }
            $login = "Action: Login\r\nUsername: " . str_replace(["\r", "\n"], '', (string)($this->cfg['ami_user'] ?? ''))
                . "\r\nSecret: " . str_replace(["\r", "\n"], '', $this->amiSecret)
                . "\r\nEvents: " . ($events ? 'on' : 'off') . "\r\n\r\n";
            if (!$conn->write($login)) {
                $conn->close();
                return [null, 'AMI giriş isteği gönderilemedi.'];
            }
            $deadline = microtime(true) + max(1.0, $timeout);
            while (microtime(true) < $deadline) {
                try {
                    $block = $conn->readBlock(max(0.1, $deadline - microtime(true)));
                } catch (Throwable $e) {
                    $conn->close();
                    return [null, 'AMI bağlantısı giriş sırasında kapandı.'];
                }
                if ($block === null) {
                    continue;
                }
                $fields = $this->parseAmiBlock($block);
                if (!isset($fields['response'])) {
                    continue;
                }
                if (strcasecmp($fields['response'], 'Success') === 0) {
                    return [$conn, null];
                }
                $msg = $fields['message'] ?? 'AMI girişi reddedildi.';
                $conn->close();
                return [null, 'AMI girişi başarısız: ' . $msg];
            }
            $conn->close();
            return [null, 'AMI girişi zaman aşımına uğradı.'];
        }

        private function amiBuildAction(string $action, string $actionId, array $fields): string
        {
            $msg = 'Action: ' . $action . "\r\nActionID: " . $actionId . "\r\n";
            foreach ($fields as $k => $v) {
                foreach (is_array($v) ? $v : [$v] as $item) {
                    $msg .= $k . ': ' . str_replace(["\r", "\n"], ' ', (string)$item) . "\r\n";
                }
            }
            return $msg . "\r\n";
        }

        /** @return array{ok:bool,action_id:string,message:string,error:?string} */
        private function amiAction(string $action, array $fields = []): array
        {
            $actionId = 'proars-' . bin2hex(random_bytes(6));
            [$conn, $connErr] = $this->amiOpen(false, 3.0);
            if ($conn === null) {
                return ['ok' => false, 'action_id' => $actionId, 'message' => '', 'error' => $connErr ?? 'AMI bağlantısı kurulamadı.'];
            }
            $ok = false;
            $message = '';
            $error = null;
            try {
                if (!$conn->write($this->amiBuildAction($action, $actionId, $fields))) {
                    $error = 'AMI isteği gönderilemedi.';
                } else {
                    $deadline = microtime(true) + 3.0;
                    while (microtime(true) < $deadline) {
                        $block = $conn->readBlock(max(0.1, $deadline - microtime(true)));
                        if ($block === null) {
                            continue;
                        }
                        $f = $this->parseAmiBlock($block);
                        if (!isset($f['response'])) {
                            continue;
                        }
                        $ok = strcasecmp($f['response'], 'Success') === 0;
                        $message = (string)($f['message'] ?? '');
                        if (!$ok) {
                            $error = 'AMI yanıtı başarısız (' . $action . ')' . ($message !== '' ? ': ' . $message : '.');
                        }
                        break;
                    }
                    if (!$ok && $error === null) {
                        $error = 'AMI yanıtı zaman aşımına uğradı (' . $action . ').';
                    }
                }
            } catch (Throwable $e) {
                $error = $error ?? ('AMI bağlantı hatası: ' . $e->getMessage());
            }
            $conn->close();
            return ['ok' => $ok, 'action_id' => $actionId, 'message' => $message, 'error' => $error];
        }

        private function ariUrl(): string
        {
            return rtrim((string)($this->cfg['ari_url'] ?? ''), '/');
        }

        /** @return array{ok:bool,code:int,data:mixed,error:?string} */
        private function ari(string $method, string $path, ?array $body = null): array
        {
            $base = $this->ariUrl();
            if ($base === '') {
                return ['ok' => false, 'code' => 0, 'data' => null, 'error' => 'ARI adresi tanımlı değil.'];
            }
            try {
                return $this->ariHttp->request($method, $base . $path, (string)($this->cfg['ari_user'] ?? ''), $this->ariSecret, $body);
            } catch (Throwable $e) {
                return ['ok' => false, 'code' => 0, 'data' => null, 'error' => 'ARI bağlantı hatası: ' . $e->getMessage()];
            }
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

        private function trunkName(): string
        {
            return telephonyTrunkName((string)($this->cfg['trunk_name'] ?? ''));
        }

        public function originate(string $extension, string $target, string $callerId, array $vars = []): array
        {
            $ext = $this->cleanId($extension, '/[^0-9A-Za-z_\-]/');
            $dest = $this->dialTarget($target);
            $trunk = $this->trunkName();
            if ($dest === '' || ($trunk === '' && $ext === '')) {
                return ['ok' => false, 'channel_id' => null, 'uniqueid' => null, 'action_id' => null, 'error' => $trunk === '' ? 'Dahili veya hedef numara eksik.' : 'Hedef numara eksik.'];
            }
            $prefix = $this->cleanId((string)($this->cfg['trunk_prefix'] ?? ''), '/[^0-9*#+]/');
            $actionId = 'proars-orig-' . bin2hex(random_bytes(6));
            if ($trunk !== '') {
                // Trunk modu: context/Exten yok; hedef PJSIP/<trunk>/<onek><hedef> kanaliyla aranir.
                // Dial uygulamasi: ajan varsa once ajan aranir (Dial), yoksa cevaplanan kanal acik kalir (Wait).
                $dialNumber = $prefix . $dest;
                $trunkChannel = 'PJSIP/' . $trunk . '/' . $dialNumber;
                if ($ext !== '') {
                    $channelBase = 'PJSIP/' . $ext;
                    $fields = [
                        'Channel' => $channelBase,
                        'CallerID' => $callerId !== '' ? $callerId : $ext,
                        'Application' => 'Dial',
                        'Data' => $trunkChannel . ',30',
                        'Async' => 'true',
                        'Account' => $actionId,
                    ];
                } else {
                    $channelBase = 'PJSIP/' . $trunk;
                    $fields = [
                        'Channel' => $trunkChannel,
                        'CallerID' => $callerId !== '' ? $callerId : $dialNumber,
                        'Application' => 'Wait',
                        'Data' => '3600',
                        'Async' => 'true',
                        'Account' => $actionId,
                    ];
                }
            } else {
                // Dahili modu (geriye dönük): önce ajan dahili aranır, bağlam hedefi dış hatta yönlendirir.
                $dialNumber = $prefix . $dest;
                $channelBase = 'PJSIP/' . $ext;
                $fields = [
                    'Channel' => $channelBase,
                    'Context' => (string)($this->cfg['context'] ?? 'from-internal'),
                    'Exten' => $dialNumber,
                    'Priority' => '1',
                    'CallerID' => $callerId !== '' ? $callerId : $ext,
                    'Async' => 'true',
                    'Account' => $actionId,
                ];
            }
            if (!empty($vars)) {
                $fields['Variable'] = [];
                foreach ($vars as $k => $v) {
                    $key = preg_replace('/[^A-Za-z0-9_]/', '', (string)$k);
                    if ($key !== '') {
                        $fields['Variable'][] = $key . '=' . str_replace(["\r", "\n", ','], ' ', (string)$v);
                    }
                }
            }
            [$conn, $connErr] = $this->amiOpen(true, 3.0);
            if ($conn === null) {
                return ['ok' => false, 'channel_id' => null, 'uniqueid' => null, 'action_id' => null, 'error' => $connErr ?? 'AMI bağlantısı kurulamadı.'];
            }
            $channel = null;
            $uniqueid = null;
            $linkedid = null;
            $error = null;
            $responseOk = false;
            try {
                if (!$conn->write($this->amiBuildAction('Originate', $actionId, $fields))) {
                    $error = 'Originate isteği gönderilemedi.';
                } else {
                    $waitMs = max(50, min(3000, (int)($this->cfg['originate_wait_ms'] ?? 1200)));
                    $deadline = microtime(true) + ($waitMs / 1000);
                    while (microtime(true) < $deadline) {
                        $block = $conn->readBlock(max(0.05, min(0.5, $deadline - microtime(true))));
                        if ($block === null) {
                            continue;
                        }
                        $f = $this->parseAmiBlock($block);
                        if (!$responseOk && isset($f['response'])) {
                            $responseOk = strcasecmp($f['response'], 'Success') === 0;
                            if (!$responseOk) {
                                $msg = (string)($f['message'] ?? 'Originate reddedildi.');
                                $error = 'Originate başarısız: ' . $msg;
                            }
                            continue;
                        }
                        $event = strtolower((string)($f['event'] ?? ''));
                        if ($event === 'originateresponse') {
                            $eventAction = (string)($f['actionid'] ?? '');
                            if ($eventAction !== '' && $eventAction !== $actionId) {
                                continue;
                            }
                            $resp = strtolower((string)($f['response'] ?? ''));
                            $ch = (string)($f['channel'] ?? '');
                            if ($ch !== '') {
                                $channel = $ch;
                            }
                            if (!empty($f['uniqueid'])) {
                                $uniqueid = (string)$f['uniqueid'];
                            }
                            if (!empty($f['linkedid'])) {
                                $linkedid = (string)$f['linkedid'];
                            }
                            if ($resp === 'failure') {
                                $reason = (string)($f['reason'] ?? '');
                                $error = 'Originate başarısız' . ($reason !== '' ? ' (Reason: ' . $reason . ')' : '') . ($ch !== '' ? ' · Kanal: ' . $ch : '');
                                break;
                            }
                        } elseif ($event === 'newchannel' && $channel === null) {
                            $ch = (string)($f['channel'] ?? '');
                            $eventAccount = trim((string)($f['accountcode'] ?? ''));
                            if ($eventAccount === $actionId && $ch !== '' && str_starts_with($ch, $channelBase . '-')) {
                                $channel = $ch;
                                if (!empty($f['uniqueid'])) {
                                    $uniqueid = (string)$f['uniqueid'];
                                }
                                if (!empty($f['linkedid'])) {
                                    $linkedid = (string)$f['linkedid'];
                                }
                            }
                        }
                    }
                    if ($error === null && !$responseOk) {
                        $error = 'AMI yanıtı zaman aşımına uğradı (Originate).';
                    }
                }
            } catch (Throwable $e) {
                if (!$responseOk && $error === null) {
                    $error = 'AMI bağlantı hatası: ' . $e->getMessage();
                }
            }
            $conn->close();
            if ($error !== null) {
                return ['ok' => false, 'channel_id' => $channel, 'uniqueid' => $uniqueid, 'action_id' => $actionId, 'error' => $error];
            }
            return ['ok' => true, 'channel_id' => $channel, 'uniqueid' => $uniqueid, 'linkedid' => $linkedid, 'action_id' => $actionId, 'error' => null];
        }

        public function hangup(?string $channelId): array
        {
            $ch = $this->channelId($channelId);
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
            $ch = $this->channelId($channelId);
            if ($ch === '') {
                return ['ok' => false, 'error' => 'Kanal kimliği yok.'];
            }
            $res = $this->ari(($hold ? 'POST' : 'DELETE'), '/ari/channels/' . rawurlencode($ch) . '/hold');
            return ['ok' => $res['ok'], 'error' => $res['error']];
        }

        public function mute(?string $channelId, bool $mute): array
        {
            $ch = $this->channelId($channelId);
            if ($ch === '') {
                return ['ok' => false, 'error' => 'Kanal kimliği yok.'];
            }
            $res = $this->ari(($mute ? 'POST' : 'DELETE'), '/ari/channels/' . rawurlencode($ch) . '/mute');
            return ['ok' => $res['ok'], 'error' => $res['error']];
        }

        public function sendDTMF(?string $channelId, string $digits): array
        {
            $ch = $this->channelId($channelId);
            $digits = $this->cleanId(strtoupper($digits), '/[^0-9*#A-D]/');
            if ($ch === '' || $digits === '') {
                return ['ok' => false, 'error' => 'Kanal veya tuş bilgisi yok.'];
            }
            $res = $this->ari('POST', '/ari/channels/' . rawurlencode($ch) . '/dtmf', ['dtmf' => substr($digits, 0, 32)]);
            return ['ok' => $res['ok'], 'error' => $res['error']];
        }

        public function blindTransfer(?string $channelId, string $target): array
        {
            $ch = $this->channelId($channelId);
            $dest = $this->dialTarget($target);
            if ($ch === '' || $dest === '') {
                return ['ok' => false, 'error' => 'Kanal veya hedef eksik.'];
            }
            $res = $this->ari('POST', '/ari/channels/' . rawurlencode($ch) . '/redirect', ['endpoint' => 'PJSIP/' . $dest]);
            return ['ok' => $res['ok'], 'error' => $res['error']];
        }

        public function attendedTransferInit(?string $channelId, string $target, array $vars = []): array
        {
            $dest = $this->dialTarget($target);
            $customer = $this->channelId((string)($vars['customer_channel'] ?? $channelId));
            $agent = $this->channelId((string)($vars['agent_channel'] ?? $channelId));
            $callId = (int)($vars['call_id'] ?? 0);
            if ($dest === '' || $customer === '' || $agent === '') {
                return ['ok' => false, 'channel_id' => null, 'bridge_id' => null, 'error' => 'Danışma hedefi veya kanal bilgisi eksik.'];
            }
            $bridge = $this->ari('POST', '/ari/bridges', ['type' => 'mixing']);
            $bridgeId = (string)($bridge['data']['id'] ?? '');
            if (!$bridge['ok'] || $bridgeId === '') {
                return ['ok' => false, 'channel_id' => null, 'bridge_id' => null, 'error' => $bridge['error'] ?? 'Danışma köprüsü oluşturulamadı.'];
            }
            $addAgent = $this->ari('POST', '/ari/bridges/' . rawurlencode($bridgeId) . '/addChannel', ['channel' => $agent]);
            if (!$addAgent['ok']) {
                $this->ari('DELETE', '/ari/bridges/' . rawurlencode($bridgeId));
                return ['ok' => false, 'channel_id' => null, 'bridge_id' => null, 'error' => $addAgent['error'] ?? 'Ajan kanalı danışma köprüsüne alınamadı.'];
            }
            $args = 'consult|' . $bridgeId . '|' . $customer . '|' . $agent . '|' . $dest . '|' . $callId;
            $new = $this->ari('POST', '/ari/channels', [
                'app' => 'proars-calls',
                'appArgs' => $args,
                'callerId' => (string)($this->cfg['caller_id'] ?? '') ?: 'Proars',
            ]);
            if (!$new['ok']) {
                $this->ari('DELETE', '/ari/bridges/' . rawurlencode($bridgeId) . '/removeChannel', ['channel' => $agent]);
                $this->ari('DELETE', '/ari/bridges/' . rawurlencode($bridgeId));
                return ['ok' => false, 'channel_id' => null, 'bridge_id' => null, 'error' => $new['error'] ?? 'Danışma kanalı açılamadı.'];
            }
            return ['ok' => true, 'channel_id' => (string)($new['data']['id'] ?? ''), 'bridge_id' => $bridgeId, 'error' => null];
        }

        public function attendedTransferComplete(?string $channelId, ?string $consultChannelId, string $target, array $context = []): array
        {
            $bridgeId = $this->channelId((string)($context['bridge_id'] ?? ''));
            $customer = $this->channelId((string)($context['customer_channel'] ?? $channelId));
            $agent = $this->channelId((string)($context['agent_channel'] ?? $channelId));
            if ($bridgeId === '' || $customer === '' || $agent === '') {
                return ['ok' => false, 'error' => 'Danışma köprüsü veya kanal bilgisi eksik.'];
            }
            $addCustomer = $this->ari('POST', '/ari/bridges/' . rawurlencode($bridgeId) . '/addChannel', ['channel' => $customer]);
            if (!$addCustomer['ok']) {
                return ['ok' => false, 'error' => $addCustomer['error'] ?? 'Müşteri kanalı aktarım köprüsüne alınamadı.'];
            }
            $removeAgent = $this->ari('DELETE', '/ari/bridges/' . rawurlencode($bridgeId) . '/removeChannel', ['channel' => $agent]);
            if (!$removeAgent['ok'] && $removeAgent['code'] !== 404) {
                return ['ok' => false, 'error' => $removeAgent['error'] ?? 'Ajan kanalı aktarım köprüsünden çıkarılamadı.'];
            }
            return ['ok' => true, 'error' => null];
        }

        public function attendedTransferCancel(?string $consultChannelId, array $context = []): array
        {
            $consult = $this->channelId($consultChannelId);
            if ($consult === '') {
                return ['ok' => false, 'error' => 'Danışma kanalı yok.'];
            }
            $end = $this->ari('DELETE', '/ari/channels/' . rawurlencode($consult));
            if (!$end['ok'] && $end['code'] !== 404) {
                return ['ok' => false, 'error' => $end['error'] ?? 'Danışma araması kapatılamadı.'];
            }
            $bridgeId = $this->channelId((string)($context['bridge_id'] ?? ''));
            $customer = $this->channelId((string)($context['customer_channel'] ?? ''));
            $agent = $this->channelId((string)($context['agent_channel'] ?? ''));
            if ($bridgeId !== '' && $agent !== '') {
                $this->ari('DELETE', '/ari/bridges/' . rawurlencode($bridgeId) . '/removeChannel', ['channel' => $agent]);
                if ($customer !== '' && $customer !== $agent) {
                    $this->ariRestoreAgentBridge($customer, $agent);
                }
                $this->ari('DELETE', '/ari/bridges/' . rawurlencode($bridgeId));
            }
            return ['ok' => true, 'error' => null];
        }

        private function ariRestoreAgentBridge(string $customer, string $agent): void
        {
            $bridges = $this->ari('GET', '/ari/bridges');
            $customerBridge = '';
            if ($bridges['ok'] && is_array($bridges['data'])) {
                foreach ($bridges['data'] as $b) {
                    $channels = is_array($b['channels'] ?? null) ? $b['channels'] : [];
                    if ($customerBridge === '' && in_array($customer, $channels, true)) {
                        $customerBridge = (string)($b['id'] ?? '');
                    }
                }
            }
            if ($customerBridge === '') {
                $created = $this->ari('POST', '/ari/bridges', ['type' => 'mixing']);
                $customerBridge = (string)($created['data']['id'] ?? '');
                if ($customerBridge === '') {
                    return;
                }
                $this->ari('POST', '/ari/bridges/' . rawurlencode($customerBridge) . '/addChannel', ['channel' => $customer]);
            }
            $this->ari('POST', '/ari/bridges/' . rawurlencode($customerBridge) . '/addChannel', ['channel' => $agent]);
        }

        public function addCall(?string $channelId, string $target, array $vars = []): array
        {
            $dest = $this->dialTarget($target);
            $customer = $this->channelId((string)($vars['customer_channel'] ?? $channelId));
            $agent = $this->channelId((string)($vars['agent_channel'] ?? $channelId));
            $callId = (int)($vars['call_id'] ?? 0);
            if ($dest === '' || $customer === '') {
                return ['ok' => false, 'channel_id' => null, 'bridge_id' => null, 'error' => 'Kanal veya hedef eksik.'];
            }
            $bridge = $this->ari('POST', '/ari/bridges', ['type' => 'mixing']);
            $bridgeId = (string)($bridge['data']['id'] ?? '');
            if (!$bridge['ok'] || $bridgeId === '') {
                return ['ok' => false, 'channel_id' => null, 'bridge_id' => null, 'error' => $bridge['error'] ?? 'Köprü oluşturulamadı.'];
            }
            $addCustomer = $this->ari('POST', '/ari/bridges/' . rawurlencode($bridgeId) . '/addChannel', ['channel' => $customer]);
            if (!$addCustomer['ok']) {
                $this->ari('DELETE', '/ari/bridges/' . rawurlencode($bridgeId));
                return ['ok' => false, 'channel_id' => null, 'bridge_id' => null, 'error' => $addCustomer['error'] ?? 'Mevcut kanal köprüye alınamadı.'];
            }
            if ($agent !== '' && $agent !== $customer) {
                $this->ari('POST', '/ari/bridges/' . rawurlencode($bridgeId) . '/addChannel', ['channel' => $agent]);
            }
            $args = 'add|' . $bridgeId . '|' . $dest . '|' . $callId;
            $new = $this->ari('POST', '/ari/channels', [
                'app' => 'proars-calls',
                'appArgs' => $args,
                'callerId' => (string)($this->cfg['caller_id'] ?? '') ?: 'Proars',
            ]);
            if (!$new['ok']) {
                $this->ari('DELETE', '/ari/bridges/' . rawurlencode($bridgeId));
                return ['ok' => false, 'channel_id' => null, 'bridge_id' => null, 'error' => $new['error'] ?? 'İlave kanal açılamadı.'];
            }
            return ['ok' => true, 'channel_id' => (string)($new['data']['id'] ?? ''), 'bridge_id' => $bridgeId, 'error' => null];
        }

        public function listActive(): array
        {
            $res = $this->ari('GET', '/ari/channels');
            return ['ok' => $res['ok'], 'channels' => is_array($res['data']) ? $res['data'] : [], 'error' => $res['error']];
        }

        private function isTrunkContext(string $context): bool
        {
            $ctx = strtolower(trim($context));
            if ($ctx === '') {
                return false;
            }
            if (str_contains($ctx, 'internal') || str_contains($ctx, 'local')) {
                return false;
            }
            return str_starts_with($ctx, 'from-') || str_contains($ctx, 'trunk') || str_contains($ctx, 'pstn');
        }

        private function extensionFromChannel(string $channel, string $exten): string
        {
            if (preg_match('#^PJSIP/([^/\-]+)-[0-9a-zA-Z]+$#', $channel, $m)) {
                return $m[1];
            }
            if (preg_match('#^(?:Local|SIP)/([^/@\-]+)#', $channel, $m)) {
                return $m[1];
            }
            return trim($exten);
        }

        /** @param array<string,string> $f */
        private function handleAmiEvent(array $f, array &$events): void
        {
            $event = strtolower((string)($f['event'] ?? ''));
            $channel = (string)($f['channel'] ?? '');
            $uniqueid = (string)($f['uniqueid'] ?? '');
            $linkedid = (string)($f['linkedid'] ?? '') ?: $uniqueid;
            if ($event === 'newchannel') {
                $context = (string)($f['context'] ?? '');
                $caller = (string)($f['calleridnum'] ?? $f['callerid'] ?? '');
                $exten = (string)($f['exten'] ?? '');
                if ($this->isTrunkContext($context) && $channel !== '' && $caller !== '') {
                    if (!isset($this->inboundEmitted[$linkedid])) {
                        $this->pendingInbound[$linkedid] = [
                            'channel' => $channel,
                            'uniqueid' => $uniqueid,
                            'number' => $caller,
                        ];
                    }
                    return;
                }
                if ($channel !== '' && isset($this->pendingInbound[$linkedid])) {
                    $ext = $this->extensionFromChannel($channel, $exten);
                    $this->emitInboundEvent($this->pendingInbound[$linkedid], $linkedid, $ext, $channel, $uniqueid, $events);
                    return;
                }
                if ($channel !== '' && $linkedid !== '' && $linkedid !== $uniqueid) {
                    $events[] = [
                        'type' => 'leg',
                        'channel_id' => $channel,
                        'uniqueid' => $uniqueid,
                        'linkedid' => $linkedid,
                        'context' => $context,
                        'exten' => $exten,
                    ];
                }
                return;
            }
            if ($event === 'dialbegin') {
                if (isset($this->pendingInbound[$linkedid])) {
                    $destChannel = (string)($f['destchannel'] ?? '');
                    $destExten = (string)($f['destexten'] ?? '');
                    $dialString = (string)($f['dialstring'] ?? '');
                    $ext = $this->extensionFromChannel($destChannel !== '' ? $destChannel : $dialString, $destExten);
                    $this->emitInboundEvent($this->pendingInbound[$linkedid], $linkedid, $ext, $destChannel, (string)($f['destuniqueid'] ?? ''), $events);
                }
                return;
            }
            if ($event === 'bridgeenter') {
                if ($channel !== '') {
                    $events[] = ['type' => 'answered', 'channel_id' => $channel, 'uniqueid' => $uniqueid, 'linkedid' => $linkedid];
                }
                return;
            }
            if ($event === 'dialend') {
                $status = strtolower((string)($f['dialstatus'] ?? ''));
                if ($channel !== '' && $status === 'answer') {
                    $events[] = ['type' => 'answered', 'channel_id' => $channel, 'uniqueid' => $uniqueid, 'linkedid' => $linkedid];
                }
                return;
            }
            if ($event === 'hangup') {
                unset($this->pendingInbound[$linkedid]);
                if ($channel !== '') {
                    $events[] = [
                        'type' => 'hangup',
                        'channel_id' => $channel,
                        'uniqueid' => $uniqueid,
                        'linkedid' => $linkedid,
                        'cause' => (string)($f['cause'] ?? ''),
                    ];
                }
                unset($this->inboundEmitted[$linkedid]);
                return;
            }
            if ($event === 'originateresponse') {
                $resp = strtolower((string)($f['response'] ?? ''));
                $events[] = [
                    'type' => 'originate_result',
                    'action_id' => (string)($f['actionid'] ?? ''),
                    'channel_id' => $channel,
                    'uniqueid' => $uniqueid,
                    'linkedid' => $linkedid,
                    'ok' => $resp === 'success',
                    'reason' => (string)($f['reason'] ?? ''),
                ];
            }
        }

        /** @param array<string,string> $pending */
        private function emitInboundEvent(array $pending, string $linkedid, string $extension, string $agentChannel, string $agentUniqueid, array &$events): void
        {
            if ($extension === '') {
                return;
            }
            unset($this->pendingInbound[$linkedid]);
            $this->inboundEmitted[$linkedid] = true;
            $events[] = [
                'type' => 'incoming',
                'channel_id' => $pending['channel'],
                'uniqueid' => $pending['uniqueid'],
                'linkedid' => $linkedid,
                'number' => $pending['number'],
                'extension' => $extension,
                'agent_channel_id' => $agentChannel,
                'agent_uniqueid' => $agentUniqueid,
            ];
        }

        /** @param array<string,mixed> $event */
        private function handleAriEvent(array $event, array &$events): void
        {
            $type = strtolower((string)($event['type'] ?? ''));
            $channelId = (string)($event['channel']['id'] ?? '');
            if ($type === 'stasisstart') {
                $rawArgs = $event['args'] ?? [];
                $argStr = is_array($rawArgs) ? implode(',', array_map('strval', $rawArgs)) : (string)$rawArgs;
                $parts = explode('|', $argStr);
                $mode = $parts[0] ?? '';
                if ($channelId === '' || !in_array($mode, ['consult', 'add'], true)) {
                    return;
                }
                if ($mode === 'consult') {
                    $p = ['mode' => 'consult', 'bridge' => (string)($parts[1] ?? ''), 'customer' => (string)($parts[2] ?? ''), 'agent' => (string)($parts[3] ?? ''), 'target' => (string)($parts[4] ?? ''), 'call_id' => (string)(int)($parts[5] ?? 0)];
                } else {
                    $p = ['mode' => 'add', 'bridge' => (string)($parts[1] ?? ''), 'customer' => '', 'agent' => '', 'target' => (string)($parts[2] ?? ''), 'call_id' => (string)(int)($parts[3] ?? 0)];
                }
                $this->pendingAri[$channelId] = $p;
                $dest = $this->dialTarget($p['target']);
                if ($dest === '') {
                    unset($this->pendingAri[$channelId]);
                    $events[] = ['type' => 'ari_dial_failed', 'call_id' => (int)$p['call_id'], 'channel_id' => $channelId, 'status' => 'invalid_target', 'error' => 'Hedef numara geçersiz.'];
                    return;
                }
                $dial = $this->ari('POST', '/ari/channels/' . rawurlencode($channelId) . '/dial', ['endpoint' => 'PJSIP/' . $dest, 'timeout' => 30]);
                if (!$dial['ok']) {
                    unset($this->pendingAri[$channelId]);
                    $this->abortAriPending($p);
                    $events[] = ['type' => 'ari_dial_failed', 'call_id' => (int)$p['call_id'], 'channel_id' => $channelId, 'status' => 'dial_failed', 'error' => $dial['error'] ?? 'Arama başlatılamadı.'];
                }
                return;
            }
            if ($type === 'dial') {
                $pending = $this->pendingAri[$channelId] ?? null;
                if ($pending === null) {
                    return;
                }
                $status = strtolower((string)($event['dialstatus'] ?? ''));
                if ($status === 'answer') {
                    $add = $this->ari('POST', '/ari/bridges/' . rawurlencode($pending['bridge']) . '/addChannel', ['channel' => $channelId]);
                    if (!$add['ok']) {
                        $events[] = ['type' => 'ari_dial_failed', 'call_id' => (int)$pending['call_id'], 'channel_id' => $channelId, 'status' => 'bridge_failed', 'error' => $add['error'] ?? 'Kanal köprüye alınamadı.'];
                    } else {
                        $events[] = ['type' => 'ari_dial_answered', 'call_id' => (int)$pending['call_id'], 'channel_id' => $channelId, 'bridge_id' => $pending['bridge'], 'mode' => $pending['mode'], 'target' => $pending['target']];
                    }
                    unset($this->pendingAri[$channelId]);
                    return;
                }
                if ($status !== '') {
                    $events[] = ['type' => 'ari_dial_failed', 'call_id' => (int)$pending['call_id'], 'channel_id' => $channelId, 'status' => $status, 'error' => 'Hedef cevaplamadı (' . $status . ').'];
                    $this->abortAriPending($pending);
                    unset($this->pendingAri[$channelId]);
                }
                return;
            }
            if ($type === 'channeldestroyed' || $type === 'stasisend') {
                if (isset($this->pendingAri[$channelId])) {
                    $pending = $this->pendingAri[$channelId];
                    unset($this->pendingAri[$channelId]);
                    if ($type === 'channeldestroyed') {
                        $events[] = ['type' => 'ari_dial_failed', 'call_id' => (int)$pending['call_id'], 'channel_id' => $channelId, 'status' => 'destroyed', 'error' => 'Hedef kanal kapandı.'];
                    }
                }
            }
        }

        /** @return AmiConnectionInterface|null */
        private function ensureAmiEvents()
        {
            if ($this->amiEventConn !== null) {
                return $this->amiEventConn;
            }
            [$conn, $err] = $this->amiOpen(true, 2.0);
            $this->amiEventConn = $conn;
            $this->lastAmiError = $conn === null ? ($err ?? 'AMI bağlantısı kurulamadı.') : null;
            return $conn;
        }

        /** @return AriEventClientInterface|null */
        private function ensureAriEvents()
        {
            if ($this->ariEventConn !== null) {
                return $this->ariEventConn;
            }
            $wsUrl = trim((string)($this->cfg['ws_url'] ?? ''));
            if ($wsUrl === '') {
                $this->lastAriError = null;
                return null;
            }
            try {
                $conn = $this->ariEventConnector->connect($wsUrl, (string)($this->cfg['ari_user'] ?? ''), $this->ariSecret, 2.0);
                $this->lastAriError = $conn === null ? 'ARI olay bağlantısı kurulamadı (' . $wsUrl . ').' : null;
            } catch (Throwable $e) {
                $conn = null;
                $this->lastAriError = 'ARI olay bağlantısı kurulamadı: ' . $e->getMessage();
            }
            $this->ariEventConn = $conn;
            return $conn;
        }

        public function pollEvents(int $waitSeconds = 2): array
        {
            $wait = max(0.2, min(10.0, (float)$waitSeconds));
            $deadline = microtime(true) + $wait;
            $events = [];
            $this->lastPollError = null;
            while (microtime(true) < $deadline) {
                $ami = $this->ensureAmiEvents();
                if ($ami !== null) {
                    for ($i = 0; $i < 20; $i++) {
                        try {
                            $block = $ami->readBlock(0.03);
                        } catch (Throwable $e) {
                            $ami->close();
                            $this->amiEventConn = null;
                            $this->lastAmiError = 'AMI bağlantısı koptu: ' . $e->getMessage();
                            $block = null;
                            break;
                        }
                        if ($block === null) {
                            break;
                        }
                        $this->handleAmiEvent($this->parseAmiBlock($block), $events);
                    }
                }
                $ari = $this->ensureAriEvents();
                if ($ari !== null) {
                    try {
                        $ariEvent = $ari->nextEvent($events ? 0.01 : 0.15);
                    } catch (Throwable $e) {
                        $ari->close();
                        $this->ariEventConn = null;
                        $this->lastAriError = 'ARI olay bağlantısı koptu: ' . $e->getMessage();
                        $ariEvent = null;
                    }
                    if (is_array($ariEvent)) {
                        $this->handleAriEvent($ariEvent, $events);
                    }
                }
                if ($events) {
                    $this->refreshPollError();
                    return $events;
                }
                if ($ami === null && $ari === null) {
                    break;
                }
            }
            $this->refreshPollError();
            return $events;
        }
    }
}
