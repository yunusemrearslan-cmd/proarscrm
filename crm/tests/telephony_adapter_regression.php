<?php
/**
 * Proars CRM - Santral adapter katmanı regresyon testi (mock sağlayıcı)
 * Kullanım: php crm/tests/telephony_adapter_regression.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}
require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'calls.php';
require_once INCLUDES_PATH . 'telephony/transport.php';

$pass = 0; $fail = 0; $failures = [];
function t_check(string $name, bool $cond, string $detail = ''): void {
    global $pass, $fail, $failures;
    if ($cond) { $pass++; echo "[PASS] {$name}\n"; }
    else { $fail++; $failures[] = $name . ($detail !== '' ? " — {$detail}" : ''); echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

/* ---- Ağ dışı sahte taşıma sınıfları (bağımlılık enjeksiyonu) ---- */
final class FakeAmiConnection implements AmiConnectionInterface
{
    /** @var string[] */ public array $blocks;
    /** @var string[] */ public array $writes = [];
    public bool $throwOnEmpty = false;
    public bool $closed = false;
    private string $lastActionId = '';
    public function __construct(array $blocks) { $this->blocks = $blocks; }
    public function write(string $data): bool
    {
        $this->writes[] = $data;
        if (preg_match('/^ActionID:\s*(\S+)/mi', $data, $m)) { $this->lastActionId = $m[1]; }
        return true;
    }
    public function readBlock(float $timeoutSeconds): ?string
    {
        if (!$this->blocks) {
            if ($this->throwOnEmpty) { $this->throwOnEmpty = false; throw new TelephonyTransportException('AMI bağlantısı kapandı (sahte).'); }
            return null;
        }
        $block = array_shift($this->blocks);
        return str_replace('{ACTIONID}', $this->lastActionId, (string)$block);
    }
    public function close(): void { $this->closed = true; }
}

final class FakeAmiConnector implements AmiConnectorInterface
{
    /** @var FakeAmiConnection[] */ private array $connections;
    public int $connectCalls = 0;
    public function __construct(array $connections) { $this->connections = array_values($connections); }
    public function connect(string $host, int $port, float $timeoutSeconds): ?AmiConnectionInterface
    {
        $this->connectCalls++;
        return $this->connections ? array_shift($this->connections) : null;
    }
}

final class FakeAriHttp implements AriHttpClientInterface
{
    /** @var array<int,array{method:string,path:string,body:?array}> */ public array $requests = [];
    /** @var callable */ private $handler;
    public function __construct(?callable $handler = null)
    {
        $this->handler = $handler ?? static function (string $method, string $path, ?array $body): array {
            if ($method === 'GET' && $path === '/ari/bridges') { return ['ok' => true, 'code' => 200, 'data' => [], 'error' => null]; }
            return ['ok' => true, 'code' => 200, 'data' => [], 'error' => null];
        };
    }
    public function request(string $method, string $url, string $user, string $secret, ?array $body = null): array
    {
        $path = (string)(parse_url($url, PHP_URL_PATH) ?: $url);
        $this->requests[] = ['method' => $method, 'path' => $path, 'body' => $body];
        return ($this->handler)($method, $path, $body);
    }
}

final class FakeAriEventClient implements AriEventClientInterface
{
    /** @var array<int,array<string,mixed>> */ private array $events;
    public bool $closed = false;
    public function __construct(array $events) { $this->events = array_values($events); }
    public function nextEvent(float $timeoutSeconds): ?array { return $this->events ? array_shift($this->events) : null; }
    public function close(): void { $this->closed = true; }
}

final class FakeAriEventConnector implements AriEventConnectorInterface
{
    /** @var FakeAriEventClient[] */ private array $clients;
    public int $connectCalls = 0;
    public function __construct(array $clients) { $this->clients = array_values($clients); }
    public function connect(string $wsUrl, string $user, string $secret, float $timeoutSeconds): ?AriEventClientInterface
    {
        $this->connectCalls++;
        return $this->clients ? array_shift($this->clients) : null;
    }
}

$pdo = getDBConnection();
$suffix = bin2hex(random_bytes(3));
$customerId = 0; $callIds = [];

try {
    $provider = telephonyProvider(['provider' => 'mock']);
    t_check('Fabrika mock sağlayıcı döndürür', $provider instanceof TelephonyProvider && $provider->name() === 'mock');
    t_check('Asterisk sınıfı arayüzü uygular', in_array('TelephonyProvider', class_implements('AsteriskTelephonyProvider') ?: [], true));

    $settings = telephonySettings(true);
    t_check('Santral ayar anahtarları okunabilir', isset($settings['provider'], $settings['ami_host'], $settings['ami_port'], $settings['ari_url'], $settings['context']));
    t_check('Bilinmeyen sağlayıcı mock sağlayıcıya düşer', telephonyProvider(['provider' => 'unknown'])->name() === 'mock');
    t_check('Fabrika asterisk sağlayıcı döndürür', telephonyProvider(['provider' => 'asterisk'] + $settings)->name() === 'asterisk');

    $ast = new AsteriskTelephonyProvider($settings, '', '');
    t_check('Asterisk originate eksik dahili/hedefi reddeder', empty($ast->originate('', '05320000000', '')['ok']) && empty($ast->originate('101', '', '')['ok']));
    t_check('Asterisk hangup boş kanalı reddeder', empty($ast->hangup(null)['ok']));
    t_check('Asterisk DTMF geçersiz tuşu reddeder', empty($ast->sendDTMF('qa-channel', 'xyz')['ok']));
    t_check('Asterisk kör aktarım boş hedefi reddeder', empty($ast->blindTransfer('qa-channel', '')['ok']));
    $astEmpty = new AsteriskTelephonyProvider(['ami_host' => '127.0.0.1', 'ami_port' => 1, 'ari_url' => '', 'ami_user' => ''], '', '');
    t_check('Asterisk bağlantı testi eksik kimlik bilgisini bildirir', empty($astEmpty->testConnection()['ok']));

    $conn = $provider->testConnection();
    t_check('Mock bağlantı testi başarılı', !empty($conn['ok']) && !empty($conn['message']));

    $orig = $provider->originate('101', '05320000000', '101', ['PROARS_CALL_ID' => 1]);
    t_check('Originate kanal kimliği döndürür', !empty($orig['ok']) && !empty($orig['channel_id']), json_encode($orig));
    $ch = (string)$orig['channel_id'];

    t_check('Bekletme aç/kapat', !empty($provider->hold($ch, true)['ok']) && !empty($provider->hold($ch, false)['ok']));
    t_check('Sessiz al/aç', !empty($provider->mute($ch, true)['ok']) && !empty($provider->mute($ch, false)['ok']));
    t_check('DTMF gönderimi', !empty($provider->sendDTMF($ch, '123#')['ok']));
    t_check('Kör aktarım', !empty($provider->blindTransfer($ch, '105')['ok']));
    $consult = $provider->attendedTransferInit($ch, '106');
    t_check('Danışmalı aktarım başlatma', !empty($consult['ok']) && !empty($consult['channel_id']));
    t_check('Danışmalı aktarım tamamlama', !empty($provider->attendedTransferComplete($ch, $consult['channel_id'], '106')['ok']));
    t_check('Danışmalı aktarım iptali', !empty($provider->attendedTransferCancel($ch)['ok']));
    $add = $provider->addCall($ch, '107');
    t_check('İlave arama (üçlü görüşme) köprü döndürür', !empty($add['ok']) && !empty($add['bridge_id']) && !empty($add['channel_id']));
    t_check('Kapatma', !empty($provider->hangup($ch)['ok']));
    t_check('Aktif kanal listesi', !empty($provider->listActive()['ok']) && is_array($provider->listActive()['channels']));
    t_check('Mock olay akışı boş dizi', $provider->pollEvents(1) === []);

    // Şifreli ayar yardımcıları
    $enc = secretEncrypt('qa-santral-secret-' . $suffix);
    t_check('Santral şifresi şifreli saklanır', $enc !== 'qa-santral-secret-' . $suffix && secretDecrypt($enc) === 'qa-santral-secret-' . $suffix);

    // Gelen arama olayı işleme + müşteri eşleştirme (worker akışı)
    $phone = '0532' . str_pad((string)random_int(1000000, 9999999), 7, '0', STR_PAD_LEFT);
    $pdo->prepare("INSERT INTO customers (customer_type, company_name, phone, is_active, created_at, updated_at) VALUES ('corporate', ?, ?, 1, NOW(), NOW())")
        ->execute(['QA Santral Musteri ' . $suffix, $phone]);
    $customerId = (int)$pdo->lastInsertId();

    $channel = 'qa-pjsip-' . $suffix;
    $callId = callsProcessProviderEvent($pdo, ['type' => 'incoming', 'channel_id' => $channel, 'number' => $phone, 'extension' => '101']);
    t_check('Gelen arama olayı çağrı kaydı oluşturur', $callId !== null && $callId > 0);
    if ($callId) {
        $callIds[] = $callId;
        $call = callsGet($pdo, $callId);
        t_check('Gelen aramada yön inbound', ($call['direction'] ?? '') === 'inbound');
        t_check('Gelen aramada numara müşteriyle eşleşir', (int)($call['customer_id'] ?? 0) === $customerId);
        t_check('Gelen arama aktivitesi oluşturulur', (int)($call['activity_id'] ?? 0) > 0);
        $dup = callsProcessProviderEvent($pdo, ['type' => 'incoming', 'channel_id' => $channel, 'number' => $phone, 'extension' => '101']);
        t_check('Aynı kanal için ikinci kayıt açılmaz', (int)$dup === (int)$callId);
        callsProcessProviderEvent($pdo, ['type' => 'answered', 'channel_id' => $channel]);
        $call = callsGet($pdo, $callId);
        t_check('Cevaplama olayı answered yapar', ($call['status'] ?? '') === 'answered' && !empty($call['answered_at']));
        callsProcessProviderEvent($pdo, ['type' => 'hangup', 'channel_id' => $channel]);
        $call = callsGet($pdo, $callId);
        t_check('Kapanma olayı çağrıyı sonlandırır', ($call['status'] ?? '') === 'ended' && !empty($call['ended_at']));
    }
} catch (Throwable $e) {
    t_check('Test istisnası', false, $e->getMessage());
} finally {
    try {
        foreach ($callIds as $cid) {
            $pdo->prepare('DELETE FROM call_notes WHERE call_id = ?')->execute([$cid]);
            $pdo->prepare('DELETE FROM call_events WHERE call_id = ?')->execute([$cid]);
            $pdo->prepare('DELETE FROM call_participants WHERE call_id = ?')->execute([$cid]);
            $act = $pdo->prepare('SELECT activity_id FROM calls WHERE id = ?');
            $act->execute([$cid]);
            $aid = (int)($act->fetchColumn() ?: 0);
            if ($aid > 0) { $pdo->prepare('DELETE FROM activities WHERE id = ?')->execute([$aid]); }
            $pdo->prepare('DELETE FROM calls WHERE id = ?')->execute([$cid]);
        }
        if ($customerId > 0) { $pdo->prepare('DELETE FROM customers WHERE id = ?')->execute([$customerId]); }
    } catch (Throwable $e) {
        fwrite(STDERR, 'Temizlik hatası: ' . $e->getMessage() . "\n");
    }
}

echo "\nSonuç: {$pass} geçti, {$fail} başarısız.\n";
if ($fail > 0) { echo 'Başarısız: ' . implode(', ', $failures) . "\n"; exit(1); }
exit(0);
