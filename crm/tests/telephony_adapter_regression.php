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
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start(['use_cookies' => 0, 'cache_limiter' => '']);
}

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
    public bool $throwOnEmpty = false;
    public function __construct(array $events) { $this->events = array_values($events); }
    public function nextEvent(float $timeoutSeconds): ?array
    {
        if ($this->events) { return array_shift($this->events); }
        if ($this->throwOnEmpty) { $this->throwOnEmpty = false; throw new TelephonyTransportException('ARI bağlantısı kapandı (sahte).'); }
        return null;
    }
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
// Seed an active user for call activity creation.
$existingAdmin = (int)$pdo->query("SELECT id FROM users WHERE username = 'qa_admin' LIMIT 1")->fetchColumn();
if ($existingAdmin === 0) {
    $stmt = $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES ('qa_admin', 'qa_admin@example.invalid', ?, 'QA Admin', 'admin', 1, NOW(), NOW())");
    $stmt->execute(['$2y$10$4kwRATZITaTr1CvZmR4DZetQr6udGeP4XihlZ/iA9DLQ58KJ8AW7a']);
}
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
$pdo->exec("DELETE FROM call_participants WHERE call_id IN (SELECT id FROM calls WHERE provider = 'asterisk')");
$pdo->exec("DELETE FROM call_notes WHERE call_id IN (SELECT id FROM calls WHERE provider = 'asterisk')");
$pdo->exec("DELETE FROM call_events WHERE call_id IN (SELECT id FROM calls WHERE provider = 'asterisk')");
$pdo->exec("DELETE FROM calls WHERE provider = 'asterisk'");
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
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
    // ---- Asterisk AMI/ARI ağ dışı birim testleri (sahte taşıma, bağımlılık enjeksiyonu) ----
    $loginBlock = "Response: Success\nMessage: Authentication accepted";
    $astCfg = ['ami_host' => '127.0.0.1', 'ami_port' => 5038, 'ami_user' => 'qa', 'ami_secret' => '', 'ari_url' => 'http://127.0.0.1:8088', 'ari_user' => 'qa', 'ws_url' => 'ws://127.0.0.1:8089/ws', 'context' => 'from-internal', 'originate_wait_ms' => 80];
    $noAriEvents = static fn (): FakeAriEventConnector => new FakeAriEventConnector([]);

    // Originate başarılı: gerçek kanal/uniqueid/action_id ve PROARS_CALL_ID değişkeni
    $origConn = new FakeAmiConnection([
        $loginBlock,
        "Response: Success\nMessage: Originate successfully queued\nActionID: {ACTIONID}",
        "Event: Newchannel\nChannel: PJSIP/101-000001\nUniqueid: 1001.1\nLinkedid: 1001.1\nContext: from-internal\nAccountCode: {ACTIONID}",
    ]);
    $origProv = new AsteriskTelephonyProvider($astCfg, '', '', new FakeAmiConnector([$origConn]), new FakeAriHttp(), $noAriEvents());
    $origRes = $origProv->originate('101', '05320000000', '101', ['PROARS_CALL_ID' => 42]);
    $origWrites = implode("\n", $origConn->writes);
    t_check('Asterisk originate gerçek kanal/uniqueid/action_id döndürür', !empty($origRes['ok'])
        && ($origRes['channel_id'] ?? '') === 'PJSIP/101-000001' && ($origRes['uniqueid'] ?? '') === '1001.1'
        && str_starts_with((string)($origRes['action_id'] ?? ''), 'proars-orig-'), json_encode($origRes));
    t_check('Originate isteği PROARS_CALL_ID değişkenini taşır', str_contains($origWrites, 'Variable: PROARS_CALL_ID=42'));

    // Farklı dahili Newchannel olayı originate kanal kimliğini kirletmemeli.
    $matchConn = new FakeAmiConnection([
        $loginBlock,
        "Response: Success\nMessage: Originate successfully queued\nActionID: {ACTIONID}",
        "Event: Newchannel\nChannel: PJSIP/102-000099\nUniqueid: 1099.1\nLinkedid: 1099.1",
        "Event: Newchannel\nChannel: PJSIP/101-000100\nUniqueid: 1100.1\nLinkedid: 1100.1\nAccountCode: {ACTIONID}",
    ]);
    $matchProv = new AsteriskTelephonyProvider($astCfg, '', '', new FakeAmiConnector([$matchConn]), new FakeAriHttp(), $noAriEvents());
    $matchRes = $matchProv->originate('101', '05320000000', '101');
    t_check('Originate yabancı dahili kanalını eşleştirmez', !empty($matchRes['ok']) && ($matchRes['channel_id'] ?? '') === 'PJSIP/101-000100'
        && ($matchRes['uniqueid'] ?? '') === '1100.1', json_encode($matchRes));

    $earlyEventConn = new FakeAmiConnection([
        $loginBlock,
        "Event: Newchannel\nChannel: PJSIP/101-000101\nUniqueid: 1101.1\nLinkedid: 1101.1\nAccountCode: {ACTIONID}",
        "Response: Success\nMessage: Originate successfully queued\nActionID: {ACTIONID}",
    ]);
    $earlyEventProv = new AsteriskTelephonyProvider($astCfg, '', '', new FakeAmiConnector([$earlyEventConn]), new FakeAriHttp(), $noAriEvents());
    $earlyEventRes = $earlyEventProv->originate('101', '05320000000', '101');
    t_check('Originate kanal olayı onay yanıtından önce gelse de kanal kaydedilir', !empty($earlyEventRes['ok'])
        && ($earlyEventRes['channel_id'] ?? '') === 'PJSIP/101-000101' && ($earlyEventRes['uniqueid'] ?? '') === '1101.1', json_encode($earlyEventRes));

    // Aynı dahilde eşzamanlı iki originate: başka originate kanalının Newchannel olayı önce gelse de
    // kendi kanalı benzersiz Account kodu (ActionID) ile eşleştirilir.
    $concurrentConn = new FakeAmiConnection([
        $loginBlock,
        "Response: Success\nMessage: Originate successfully queued\nActionID: {ACTIONID}",
        "Event: Newchannel\nChannel: PJSIP/101-000201\nUniqueid: 2001.1\nLinkedid: 2001.1\nAccountCode: proars-orig-other-session",
        "Event: Newchannel\nChannel: PJSIP/101-000101\nUniqueid: 1001.1\nLinkedid: 1001.1\nAccountCode: {ACTIONID}",
    ]);
    $concurrentProv = new AsteriskTelephonyProvider($astCfg, '', '', new FakeAmiConnector([$concurrentConn]), new FakeAriHttp(), $noAriEvents());
    $concurrentRes = $concurrentProv->originate('101', '05320000000', '101');
    $concurrentWrites = implode("\n", $concurrentConn->writes);
    $concurrentAction = (string)($concurrentRes['action_id'] ?? '');
    t_check('Eşzamanlı originate aynı dahilde başka kanalı değil kendi kanalını eşleştirir',
        !empty($concurrentRes['ok']) && ($concurrentRes['channel_id'] ?? '') === 'PJSIP/101-000101'
        && ($concurrentRes['uniqueid'] ?? '') === '1001.1', json_encode($concurrentRes));
    t_check('Originate isteği eşleştirme için benzersiz Account kodu taşır',
        $concurrentAction !== '' && str_contains($concurrentWrites, "Account: {$concurrentAction}"), $concurrentWrites);

    // AccountCode alanı boş gelen tek Newchannel olayı eşleşmemeli.
    $noAccountConn = new FakeAmiConnection([
        $loginBlock,
        "Response: Success\nMessage: Originate successfully queued\nActionID: {ACTIONID}",
        "Event: Newchannel\nChannel: PJSIP/101-000301\nUniqueid: 3001.1\nLinkedid: 3001.1",
    ]);
    $noAccountProv = new AsteriskTelephonyProvider($astCfg, '', '', new FakeAmiConnector([$noAccountConn]), new FakeAriHttp(), $noAriEvents());
    $noAccountRes = $noAccountProv->originate('101', '05320000000', '101');
    t_check('Account kodu taşımayan yabancı Newchannel olayı aynı dahilde originate kanalı sanılmaz',
        !empty($noAccountRes['ok']) && empty($noAccountRes['channel_id']) && empty($noAccountRes['uniqueid']), json_encode($noAccountRes));

    // OriginateResponse Failure
    $failConn = new FakeAmiConnection([
        $loginBlock,
        "Response: Success\nMessage: Originate successfully queued\nActionID: {ACTIONID}",
        "Event: OriginateResponse\nResponse: Failure\nReason: 5\nActionID: {ACTIONID}\nChannel: PJSIP/101-000002\nUniqueid: 1001.2",
    ]);
    $failProv = new AsteriskTelephonyProvider($astCfg, '', '', new FakeAmiConnector([$failConn]), new FakeAriHttp(), $noAriEvents());
    $failRes = $failProv->originate('101', '05320000000', '101');
    t_check('OriginateResponse Failure hata olarak döner', empty($failRes['ok']) && str_contains((string)($failRes['error'] ?? ''), 'Reason: 5'), json_encode($failRes));

    // AMI yanıt hatası ve giriş reddi
    $errConn = new FakeAmiConnection([$loginBlock, "Response: Error\nMessage: Permission denied\nActionID: {ACTIONID}"]);
    $errProv = new AsteriskTelephonyProvider($astCfg, '', '', new FakeAmiConnector([$errConn]), new FakeAriHttp(), $noAriEvents());
    $errRes = $errProv->originate('101', '05320000000', '101');
    t_check('AMI hata yanıtı originate hatasına dönüşür', empty($errRes['ok']) && str_contains((string)($errRes['error'] ?? ''), 'Originate başarısız'), json_encode($errRes));
    $rejConn = new FakeAmiConnection(["Response: Error\nMessage: Authentication failed"]);
    $rejProv = new AsteriskTelephonyProvider($astCfg, '', '', new FakeAmiConnector([$rejConn]), new FakeAriHttp(), $noAriEvents());
    $rejRes = $rejProv->originate('101', '05320000000', '101');
    t_check('AMI giriş reddi hata olarak döner', empty($rejRes['ok']) && str_contains((string)($rejRes['error'] ?? ''), 'AMI girişi başarısız'), json_encode($rejRes));

    // Bağlantı testi: AMI ve ARI hata yanıtlarını raporlar
    $tcConn = new FakeAmiConnection([$loginBlock, "Response: Error\nMessage: Permission denied\nActionID: {ACTIONID}"]);
    $tcHttp = new FakeAriHttp(static fn (): array => ['ok' => false, 'code' => 401, 'data' => null, 'error' => 'HTTP 401: Unauthorized']);
    $tcProv = new AsteriskTelephonyProvider($astCfg, 's3cret', 's3cret', new FakeAmiConnector([$tcConn]), $tcHttp, $noAriEvents());
    $tcRes = $tcProv->testConnection();
    t_check('Bağlantı testi AMI/ARI hata yanıtlarını bildirir', empty($tcRes['ok'])
        && str_contains((string)($tcRes['message'] ?? ''), 'AMI:') && str_contains((string)($tcRes['message'] ?? ''), 'ARI:') && str_contains((string)($tcRes['message'] ?? ''), 'HTTP 401'), json_encode($tcRes));

    // Kalıcı AMI olay bağlantısı ve kopunca yeniden bağlanma
    $persistConn1 = new FakeAmiConnection([$loginBlock, "Event: BridgeEnter\nChannel: qa-persist-a\nUniqueid: 2001.1\nLinkedid: 2001.1"]);
    $persistConn2 = new FakeAmiConnection([$loginBlock, "Event: Hangup\nChannel: qa-persist-b\nUniqueid: 2002.1\nLinkedid: 2002.1"]);
    $persistConnector = new FakeAmiConnector([$persistConn1, $persistConn2]);
    $persistProv = new AsteriskTelephonyProvider($astCfg, '', '', $persistConnector, new FakeAriHttp(), $noAriEvents());
    $ev1 = $persistProv->pollEvents(1);
    $connects1 = $persistConnector->connectCalls;
    $ev2 = $persistProv->pollEvents(1);
    $connects2 = $persistConnector->connectCalls;
    t_check('AMI kalıcı olay bağlantısı aynı bağlantıyı kullanır', count($ev1) === 1 && $connects1 === 1 && $ev2 === [] && $connects2 === 1,
        'ev1=' . count($ev1) . ' c1=' . $connects1 . ' c2=' . $connects2);
    $persistConn1->throwOnEmpty = true;
    $ev3 = $persistProv->pollEvents(1);
    t_check('AMI kopunca yeniden bağlanır ve olay akışı sürer', $persistConnector->connectCalls === 2
        && count($ev3) === 1 && ($ev3[0]['type'] ?? '') === 'hangup' && $persistConn1->closed, json_encode($ev3));

    // Gelen arama: trunk + dahili kanal ayrımı, tek kayıt, cevaplama, kapanma
    $trunkCh = 'PJSIP/trunk-qa-' . $suffix;
    $agentCh = 'PJSIP/101-qa-' . $suffix;
    $linked = 'qa-link-' . $suffix;
    $flowConn = new FakeAmiConnection([
        $loginBlock,
        "Event: Newchannel\nChannel: {$trunkCh}\nUniqueid: {$linked}.1\nLinkedid: {$linked}.1\nContext: from-pstn\nCallerIDNum: 05321234567\nExten: 08501234567",
        "Event: Newchannel\nChannel: {$agentCh}\nUniqueid: {$linked}.2\nLinkedid: {$linked}.1\nContext: from-internal\nCallerIDNum: 05321234567\nExten: 101",
        "Event: BridgeEnter\nChannel: {$agentCh}\nUniqueid: {$linked}.2\nLinkedid: {$linked}.1",
        "Event: Hangup\nChannel: {$trunkCh}\nUniqueid: {$linked}.1\nLinkedid: {$linked}.1\nCause: 16",
    ]);
    $flowProv = new AsteriskTelephonyProvider($astCfg, '', '', new FakeAmiConnector([$flowConn]), new FakeAriHttp(), $noAriEvents());
    $flowEvents = $flowProv->pollEvents(1);
    t_check('Asterisk gelen arama olayları (incoming/answered/hangup) üretilir', count($flowEvents) === 3
        && ($flowEvents[0]['type'] ?? '') === 'incoming' && ($flowEvents[1]['type'] ?? '') === 'answered' && ($flowEvents[2]['type'] ?? '') === 'hangup', json_encode($flowEvents));
    $flowCallId = 0;
    foreach ($flowEvents as $fe) {
        $processed = callsProcessProviderEvent($pdo, $fe);
        if ($flowCallId === 0 && $processed) { $flowCallId = (int)$processed; }
    }
    if ($flowCallId > 0) { $callIds[] = $flowCallId; }
    $flowRow = $flowCallId ? callsGet($pdo, $flowCallId) : null;
    $flowCountStmt = $pdo->prepare("SELECT COUNT(*) FROM calls WHERE provider = 'asterisk' AND provider_call_id = ?");
    $flowCountStmt->execute([$trunkCh]);
    t_check('Gelen aramada trunk ve dahili ayrılır, tek kayıt açılır', $flowRow
        && ($flowRow['direction'] ?? '') === 'inbound' && ($flowRow['provider_call_id'] ?? '') === $trunkCh
        && ($flowRow['agent_channel_id'] ?? '') === $agentCh && ($flowRow['extension'] ?? '') === '101'
        && str_ends_with((string)($flowRow['from_number'] ?? ''), '1234567') && (int)$flowCountStmt->fetchColumn() === 1, json_encode($flowRow));
    t_check('Gelen arama cevap ve kapanışı işlenir', $flowRow && ($flowRow['status'] ?? '') === 'ended'
        && !empty($flowRow['answered_at']) && !empty($flowRow['ended_at']));

    $ambiguousLinked = 'qa-ambiguous-' . $suffix;
    $otherLinkedCall = callsCreate($pdo, ['direction' => 'outbound', 'provider' => 'asterisk', 'provider_uniqueid' => $ambiguousLinked,
        'agent_user_id' => null, 'status' => 'ringing'], 0);
    $otherLinkedCallId = (int)($otherLinkedCall['id'] ?? 0); if ($otherLinkedCallId > 0) { $callIds[] = $otherLinkedCallId; }
    $inboundDuplicateChannel = 'PJSIP/trunk-ambiguous-' . $suffix;
    $inboundAmbiguous = callsProcessProviderEvent($pdo, ['type' => 'incoming', 'channel_id' => $inboundDuplicateChannel,
        'uniqueid' => $ambiguousLinked . '.1', 'linkedid' => $ambiguousLinked, 'number' => '00000000000', 'extension' => '101',
        'agent_channel_id' => 'PJSIP/101-ambiguous-' . $suffix]);
    if ((int)$inboundAmbiguous > 0) { $callIds[] = (int)$inboundAmbiguous; }
    $inboundDuplicateCount = (int)$pdo->query("SELECT COUNT(*) FROM calls WHERE provider = 'asterisk' AND provider_call_id = " . $pdo->quote($inboundDuplicateChannel))->fetchColumn();
    t_check('Gelen arama linkedid tek başına mevcut çağrıya bağlanmaz', (int)$inboundAmbiguous !== $otherLinkedCallId
        && $inboundDuplicateCount === 1, 'existing=' . $otherLinkedCallId . ' incoming=' . (int)$inboundAmbiguous);

    $dedupLinked = 'qa-inbound-dedup-' . $suffix;
    $dedupChA = 'PJSIP/trunk-dedup-a-' . $suffix;
    $dedupChB = 'PJSIP/trunk-dedup-b-' . $suffix;
    $dedupFirst = callsProcessProviderEvent($pdo, ['type' => 'incoming', 'channel_id' => $dedupChA,
        'uniqueid' => $dedupLinked . '.1', 'linkedid' => $dedupLinked, 'number' => '00000000001', 'extension' => '101',
        'agent_channel_id' => 'PJSIP/101-dedup-' . $suffix]);
    if ((int)$dedupFirst > 0) { $callIds[] = (int)$dedupFirst; }
    $dedupSecond = callsProcessProviderEvent($pdo, ['type' => 'incoming', 'channel_id' => $dedupChB,
        'uniqueid' => '', 'linkedid' => $dedupLinked, 'number' => '00000000001', 'extension' => '101',
        'agent_channel_id' => 'PJSIP/102-dedup-' . $suffix]);
    if ((int)$dedupSecond > 0) { $callIds[] = (int)$dedupSecond; }
    $dedupCountStmt = $pdo->prepare("SELECT COUNT(*) FROM calls WHERE provider = 'asterisk' AND provider_call_id IN (?, ?)");
    $dedupCountStmt->execute([$dedupChA, $dedupChB]);
    $dedupCount = (int)$dedupCountStmt->fetchColumn();
    t_check('Gelen arama tekrarı farklı kanal ve boş uniqueid ile aynı linkedid çağrıyı çiftlemez',
        (int)$dedupFirst > 0 && (int)$dedupSecond === (int)$dedupFirst && $dedupCount === 1,
        'first=' . (int)$dedupFirst . ' second=' . (int)$dedupSecond . ' count=' . $dedupCount);

    // inbound_extensions dışı gelen arama kaydı açılmaz
    $oldInbound = $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'telephony_inbound_extensions' LIMIT 1")->fetchColumn();
    $hadInbound = $oldInbound !== false;
    if ($hadInbound) {
        $pdo->prepare("UPDATE settings SET setting_value = '101', setting_group = 'telephony' WHERE setting_key = 'telephony_inbound_extensions'")->execute();
    } else {
        $pdo->prepare("INSERT INTO settings (setting_key, setting_value, setting_group, updated_at) VALUES ('telephony_inbound_extensions', '101', 'telephony', NOW())")->execute();
    }
    $filtered = callsProcessProviderEvent($pdo, ['type' => 'incoming', 'channel_id' => 'qa-filter-ch-' . $suffix, 'uniqueid' => 'qa-filter-u-' . $suffix, 'linkedid' => 'qa-filter-l-' . $suffix, 'number' => '05320009999', 'extension' => '999']);
    if ($hadInbound) {
        $pdo->prepare("UPDATE settings SET setting_value = ? WHERE setting_key = 'telephony_inbound_extensions'")->execute([(string)$oldInbound]);
    } else {
        $pdo->prepare("DELETE FROM settings WHERE setting_key = 'telephony_inbound_extensions'")->execute();
    }
    t_check('inbound_extensions dışındaki gelen arama kayıt açmaz', $filtered === null);

    // Worker originate_result: başarısız -> ended + originate_failed, başarılı -> answered + leg eşleşmesi
    $outFail = callsCreate($pdo, ['direction' => 'outbound', 'provider' => 'asterisk', 'to_number' => '05327770001', 'status' => 'ringing'], 0);
    $outFailId = (int)($outFail['id'] ?? 0); if ($outFailId > 0) { $callIds[] = $outFailId; }
    $failAction = 'proars-orig-fail-' . $suffix;
    $pdo->prepare("UPDATE calls SET originate_action_id = ?, agent_channel_id = ?, provider_call_id = ?, provider_uniqueid = ? WHERE id = ?")
        ->execute([$failAction, 'PJSIP/101-orig0', 'PJSIP/101-orig0', 'orig0.1', $outFailId]);
    $resFailEv = callsProcessProviderEvent($pdo, ['type' => 'originate_result', 'action_id' => $failAction, 'ok' => false, 'reason' => '5', 'channel_id' => 'PJSIP/101-orig0']);
    $outFailRow = callsGet($pdo, $outFailId) ?: [];
    $failEvCount = (int)$pdo->query("SELECT COUNT(*) FROM call_events WHERE call_id = {$outFailId} AND event_type = 'originate_failed'")->fetchColumn();
    t_check('OriginateResponse FAILURE çağrıyı kapatır ve olay yazar', (int)$resFailEv === $outFailId
        && ($outFailRow['status'] ?? '') === 'ended' && $failEvCount === 1, json_encode($outFailRow));

    $outOk = callsCreate($pdo, ['direction' => 'outbound', 'provider' => 'asterisk', 'to_number' => '05327770002', 'status' => 'ringing'], 0);
    $outOkId = (int)($outOk['id'] ?? 0); if ($outOkId > 0) { $callIds[] = $outOkId; }
    $okAction = 'proars-orig-ok-' . $suffix;
    $pdo->prepare("UPDATE calls SET originate_action_id = ?, agent_channel_id = ?, provider_call_id = ?, provider_uniqueid = ? WHERE id = ?")
        ->execute([$okAction, 'PJSIP/101-orig1', 'PJSIP/101-orig1', 'orig1.1', $outOkId]);
    $resOkEv = callsProcessProviderEvent($pdo, ['type' => 'originate_result', 'action_id' => $okAction, 'ok' => true, 'channel_id' => 'PJSIP/101-orig1', 'uniqueid' => 'orig1.1']);
    $outOkRow = callsGet($pdo, $outOkId) ?: [];
    t_check('OriginateResponse SUCCESS çağrıyı cevaplanmış yapar', (int)$resOkEv === $outOkId && ($outOkRow['status'] ?? '') === 'answered' && !empty($outOkRow['answered_at']), json_encode($outOkRow));
    $legRes = callsProcessProviderEvent($pdo, ['type' => 'leg', 'channel_id' => 'PJSIP/trunk-leg-' . $suffix, 'uniqueid' => 'orig1.2', 'linkedid' => 'orig1.1']);
    $outLegRow = callsGet($pdo, $outOkId) ?: [];
    t_check('leg olayı müşteri kanalını provider_call_id yapar', (int)$legRes === $outOkId && ($outLegRow['provider_call_id'] ?? '') === 'PJSIP/trunk-leg-' . $suffix, json_encode($outLegRow));

    $raceAgentChannel = 'PJSIP/101-race-' . $suffix;
    $raceCustomerChannel = 'PJSIP/trunk-race-' . $suffix;
    $raceOrig = callsCreate($pdo, ['direction' => 'outbound', 'provider' => 'asterisk', 'to_number' => '05327770003',
        'provider_call_id' => $raceCustomerChannel, 'agent_channel_id' => $raceAgentChannel, 'provider_uniqueid' => 'race-uid-' . $suffix,
        'originate_action_id' => 'race-action-' . $suffix, 'status' => 'ringing'], 0);
    $raceOrigId = (int)($raceOrig['id'] ?? 0); if ($raceOrigId > 0) { $callIds[] = $raceOrigId; }
    callsStoreOriginateChannels($pdo, $raceOrigId, ['channel_id' => $raceAgentChannel, 'uniqueid' => 'race-uid-' . $suffix, 'action_id' => 'race-action-' . $suffix]);
    $raceOrigAfter = callsGet($pdo, $raceOrigId) ?: [];
    t_check('Originate yanıtı önceden kaydedilmiş müşteri kanalını ezmez', function_exists('callsStoreOriginateChannels')
        && ($raceOrigAfter['provider_call_id'] ?? '') === $raceCustomerChannel && ($raceOrigAfter['agent_channel_id'] ?? '') === $raceAgentChannel);
    t_check('Santral olayı ajan kanalından çağrıyı bulur', callsFindCallIdForEvent($pdo, $raceAgentChannel) === $raceOrigId);

    // ARI köprüleme: danışma init / tamamla / iptal, ilave arama ve hata yanıtı
    $ariCall = callsCreate($pdo, ['direction' => 'outbound', 'provider' => 'asterisk', 'to_number' => '05328880001', 'agent_channel_id' => 'cust-ari-' . $suffix, 'provider_call_id' => 'cust-ari-' . $suffix, 'provider_uniqueid' => 'ari-' . $suffix, 'status' => 'answered'], 0);
    $ariCallId = (int)($ariCall['id'] ?? 0); if ($ariCallId > 0) { $callIds[] = $ariCallId; }
    $custCh = 'cust-ari-' . $suffix;
    $agentChAri = 'agent-ari-' . $suffix;
    $ariHandler = static function (string $method, string $path, ?array $body) use ($custCh): array {
        if ($method === 'POST' && $path === '/ari/bridges') { return ['ok' => true, 'code' => 200, 'data' => ['id' => 'b1'], 'error' => null]; }
        if ($method === 'POST' && $path === '/ari/channels') {
            $args = (string)($body['appArgs'] ?? '');
            return ['ok' => true, 'code' => 200, 'data' => ['id' => str_starts_with($args, 'add|') ? 'add-c1' : 'consult-c1'], 'error' => null];
        }
        if ($method === 'GET' && $path === '/ari/bridges') { return ['ok' => true, 'code' => 200, 'data' => [['id' => 'orig-b', 'channels' => [$custCh]]], 'error' => null]; }
        return ['ok' => true, 'code' => 200, 'data' => [], 'error' => null];
    };
    $ariHttp = new FakeAriHttp($ariHandler);
    $ariProv = new AsteriskTelephonyProvider($astCfg, '', '', new FakeAmiConnector([]), $ariHttp, $noAriEvents());
    $ariInit = $ariProv->attendedTransferInit($custCh, '106', ['customer_channel' => $custCh, 'agent_channel' => $agentChAri, 'call_id' => $ariCallId]);
    $ariInitReq = json_encode($ariHttp->requests, JSON_UNESCAPED_UNICODE);
    $ariInitPaths = array_map(static fn (array $r): string => $r['method'] . ' ' . $r['path'], $ariHttp->requests);
    $ariInitChReq = null;
    foreach ($ariHttp->requests as $req) {
        if (($req['method'] ?? '') === 'POST' && ($req['path'] ?? '') === '/ari/channels') { $ariInitChReq = $req; }
    }
    t_check('ARI danışma aktarımı köprü + ajan + Stasis kanalı kurar', !empty($ariInit['ok'])
        && ($ariInit['channel_id'] ?? '') === 'consult-c1' && ($ariInit['bridge_id'] ?? '') === 'b1'
        && in_array('POST /ari/bridges/b1/addChannel', $ariInitPaths, true)
        && ($ariInitChReq['body']['appArgs'] ?? '') === 'consult|b1|' . $custCh . '|' . $agentChAri . '|106|' . $ariCallId, $ariInitReq);

    $ariHttp->requests = [];
    $ariComplete = $ariProv->attendedTransferComplete($custCh, 'consult-c1', '106', ['bridge_id' => 'b1', 'customer_channel' => $custCh, 'agent_channel' => $agentChAri]);
    $compReq = $ariHttp->requests;
    t_check('ARI danışmalı aktarım müşteriyi ekler, ajanı çıkarır', !empty($ariComplete['ok'])
        && ($compReq[0]['path'] ?? '') === '/ari/bridges/b1/addChannel' && ($compReq[0]['body']['channel'] ?? '') === $custCh
        && ($compReq[1]['path'] ?? '') === '/ari/bridges/b1/removeChannel' && ($compReq[1]['body']['channel'] ?? '') === $agentChAri, json_encode($compReq));

    $ariHttp->requests = [];
    $ariCancel = $ariProv->attendedTransferCancel('consult-c1', ['bridge_id' => 'b1', 'customer_channel' => $custCh, 'agent_channel' => $agentChAri]);
    $cancelPaths = array_map(static fn (array $r): string => $r['method'] . ' ' . $r['path'], $ariHttp->requests);
    t_check('ARI danışma iptali ajanı müşteri köprüsüne geri alır', !empty($ariCancel['ok'])
        && in_array('DELETE /ari/channels/consult-c1', $cancelPaths, true)
        && in_array('POST /ari/bridges/orig-b/addChannel', $cancelPaths, true)
        && in_array('DELETE /ari/bridges/b1', $cancelPaths, true), json_encode($cancelPaths));

    $ariHttp->requests = [];
    $ariAdd = $ariProv->addCall($custCh, '107', ['customer_channel' => $custCh, 'agent_channel' => $agentChAri, 'call_id' => $ariCallId]);
    $addReq = json_encode($ariHttp->requests, JSON_UNESCAPED_UNICODE);
    $addChannels = []; $addChArgs = '';
    foreach ($ariHttp->requests as $req) {
        if (($req['method'] ?? '') === 'POST' && ($req['path'] ?? '') === '/ari/bridges/b1/addChannel') { $addChannels[] = (string)($req['body']['channel'] ?? ''); }
        if (($req['method'] ?? '') === 'POST' && ($req['path'] ?? '') === '/ari/channels') { $addChArgs = (string)($req['body']['appArgs'] ?? ''); }
    }
    t_check('ARI ilave arama köprü + mevcut kanallar + Stasis kanalı kurar', !empty($ariAdd['ok'])
        && ($ariAdd['channel_id'] ?? '') === 'add-c1' && $addChArgs === 'add|b1|107|' . $ariCallId
        && in_array($custCh, $addChannels, true) && in_array($agentChAri, $addChannels, true), $addReq);

    $ariErrHttp = new FakeAriHttp(static function (string $method, string $path): array {
        if ($method === 'POST' && $path === '/ari/bridges') { return ['ok' => false, 'code' => 500, 'data' => null, 'error' => 'HTTP 500: Internal Server Error']; }
        return ['ok' => true, 'code' => 200, 'data' => [], 'error' => null];
    });
    $ariErrProv = new AsteriskTelephonyProvider($astCfg, '', '', new FakeAmiConnector([]), $ariErrHttp, $noAriEvents());
    $ariErr = $ariErrProv->attendedTransferInit($custCh, '106', ['customer_channel' => $custCh, 'agent_channel' => $agentChAri, 'call_id' => $ariCallId]);
    $errPaths = array_map(static fn (array $r): string => $r['method'] . ' ' . $r['path'], $ariErrHttp->requests);
    t_check('ARI hata yanıtı aktarımı başlatmaz ve hatayı döndürür', empty($ariErr['ok'])
        && str_contains((string)($ariErr['error'] ?? ''), 'HTTP 500') && !in_array('POST /ari/channels', $errPaths, true), json_encode($ariErr));

    // ARI olay akışı: StasisStart -> dial -> Dial ANSWER / BUSY -> köprü / hata olayı
    $httpEvents = new FakeAriHttp(static function (string $method, string $path): array {
        if ($method === 'GET' && $path === '/ari/bridges') { return ['ok' => true, 'code' => 200, 'data' => [['id' => 'orig-b', 'channels' => ['cust-evt']]], 'error' => null]; }
        return ['ok' => true, 'code' => 200, 'data' => [], 'error' => null];
    });
    $ariEventClient = new FakeAriEventClient([
        ['type' => 'StasisStart', 'channel' => ['id' => 'consult-e1'], 'args' => ['consult|b9|cust-evt|agent-evt|106|' . $ariCallId]],
        ['type' => 'Dial', 'channel' => ['id' => 'consult-e1'], 'dialstatus' => 'ANSWER'],
    ]);
    $ariEventProv = new AsteriskTelephonyProvider($astCfg, '', '', new FakeAmiConnector([]), $httpEvents, new FakeAriEventConnector([$ariEventClient]));
    $ariEvents = $ariEventProv->pollEvents(1);
    $ariEventReq = json_encode($httpEvents->requests, JSON_UNESCAPED_UNICODE);
    $ariEventPaths = array_map(static fn (array $r): string => $r['method'] . ' ' . $r['path'], $httpEvents->requests);
    $ariDialReq = null;
    foreach ($httpEvents->requests as $req) {
        if (($req['path'] ?? '') === '/ari/channels/consult-e1/dial') { $ariDialReq = $req; }
    }
    t_check('ARI StasisStart danışma kanalını arar, ANSWER köprüye ekler', count($ariEvents) === 1
        && ($ariEvents[0]['type'] ?? '') === 'ari_dial_answered' && ($ariEvents[0]['mode'] ?? '') === 'consult'
        && ($ariEvents[0]['call_id'] ?? 0) === $ariCallId && ($ariDialReq['body']['endpoint'] ?? '') === 'PJSIP/106'
        && in_array('POST /ari/channels/consult-e1/dial', $ariEventPaths, true)
        && in_array('POST /ari/bridges/b9/addChannel', $ariEventPaths, true), $ariEventReq);
    foreach ($ariEvents as $ae) { callsProcessProviderEvent($pdo, $ae); }
    $consultEvCount = (int)$pdo->query("SELECT COUNT(*) FROM call_events WHERE call_id = {$ariCallId} AND event_type = 'transfer_consult_ready'")->fetchColumn();
    t_check('Danışma cevabı transfer_consult_ready olayı yazar', $consultEvCount === 1);

    $httpBusy = new FakeAriHttp(static function (string $method, string $path): array {
        if ($method === 'GET' && $path === '/ari/bridges') { return ['ok' => true, 'code' => 200, 'data' => [['id' => 'orig-b', 'channels' => ['cust-evt']]], 'error' => null]; }
        return ['ok' => true, 'code' => 200, 'data' => [], 'error' => null];
    });
    $busyClient = new FakeAriEventClient([
        ['type' => 'StasisStart', 'channel' => ['id' => 'consult-e2'], 'args' => ['consult|b9|cust-evt|agent-evt|108|' . $ariCallId]],
        ['type' => 'Dial', 'channel' => ['id' => 'consult-e2'], 'dialstatus' => 'BUSY'],
    ]);
    $busyProv = new AsteriskTelephonyProvider($astCfg, '', '', new FakeAmiConnector([]), $httpBusy, new FakeAriEventConnector([$busyClient]));
    $busyEvents = $busyProv->pollEvents(1);
    $busyReq = json_encode($httpBusy->requests, JSON_UNESCAPED_UNICODE);
    $busyPaths = array_map(static fn (array $r): string => $r['method'] . ' ' . $r['path'], $httpBusy->requests);
    t_check('ARI hedef cevaplamazsa köprü geri alınır ve hata olayı üretilir', count($busyEvents) === 1
        && ($busyEvents[0]['type'] ?? '') === 'ari_dial_failed'
        && in_array('DELETE /ari/bridges/b9/removeChannel', $busyPaths, true)
        && in_array('POST /ari/bridges/orig-b/addChannel', $busyPaths, true)
        && in_array('DELETE /ari/bridges/b9', $busyPaths, true), $busyReq);
    foreach ($busyEvents as $be) { callsProcessProviderEvent($pdo, $be); }
    $busyEvCount = (int)$pdo->query("SELECT COUNT(*) FROM call_events WHERE call_id = {$ariCallId} AND event_type = 'control_failed'")->fetchColumn();
    t_check('ARI hedef hatası control_failed olayı yazar', $busyEvCount >= 1);

    $httpAddEv = new FakeAriHttp(static fn (): array => ['ok' => true, 'code' => 200, 'data' => [], 'error' => null]);
    $addClient = new FakeAriEventClient([
        ['type' => 'StasisStart', 'channel' => ['id' => 'add-e1'], 'args' => ['add|b10|107|' . $ariCallId]],
        ['type' => 'Dial', 'channel' => ['id' => 'add-e1'], 'dialstatus' => 'ANSWER'],
    ]);
    $addEvProv = new AsteriskTelephonyProvider($astCfg, '', '', new FakeAmiConnector([]), $httpAddEv, new FakeAriEventConnector([$addClient]));
    $addEvEvents = $addEvProv->pollEvents(1);
    t_check('ARI ilave arama StasisStart + dial + bridge akışı', count($addEvEvents) === 1
        && ($addEvEvents[0]['type'] ?? '') === 'ari_dial_answered' && ($addEvEvents[0]['mode'] ?? '') === 'add', json_encode($addEvEvents));
    foreach ($addEvEvents as $addE) { callsProcessProviderEvent($pdo, $addE); }
    $addEvCount = (int)$pdo->query("SELECT COUNT(*) FROM call_events WHERE call_id = {$ariCallId} AND event_type = 'add_call_ready'")->fetchColumn();
    t_check('İlave arama cevabı add_call_ready olayı yazar', $addEvCount === 1);

    $ariReconnectHttp = new FakeAriHttp(static fn (): array => ['ok' => true, 'code' => 200, 'data' => [], 'error' => null]);
    $ariReconnectClient1 = new FakeAriEventClient([
        ['type' => 'StasisStart', 'channel' => ['id' => 'reconnect-old'], 'args' => ['add|b11|107|' . $ariCallId]],
    ]);
    $ariReconnectClient2 = new FakeAriEventClient([
        ['type' => 'StasisStart', 'channel' => ['id' => 'reconnect-new'], 'args' => ['add|b12|107|' . $ariCallId]],
        ['type' => 'Dial', 'channel' => ['id' => 'reconnect-new'], 'dialstatus' => 'ANSWER'],
    ]);
    $ariReconnectConnector = new FakeAriEventConnector([$ariReconnectClient1, $ariReconnectClient2]);
    $ariReconnectProv = new AsteriskTelephonyProvider($astCfg, '', '', new FakeAmiConnector([]), $ariReconnectHttp, $ariReconnectConnector);
    $ariReconnectProv->pollEvents(1);
    $ariReconnectClient1->throwOnEmpty = true;
    $ariReconnectEvents = $ariReconnectProv->pollEvents(1);
    t_check('ARI olay bağlantısı kopunca yeniden bağlanıp olay işlemeye devam eder', $ariReconnectConnector->connectCalls === 2
        && $ariReconnectClient1->closed && count($ariReconnectEvents) === 1
        && ($ariReconnectEvents[0]['type'] ?? '') === 'ari_dial_answered'
        && ($ariReconnectEvents[0]['channel_id'] ?? '') === 'reconnect-new', json_encode($ariReconnectEvents));

    // Worker kurtarma: listActive hata verirse dokunma; aktif kanal kalır; kanalsız eski çağrı kapanır
    $recMissing = callsCreate($pdo, ['direction' => 'outbound', 'provider' => 'asterisk', 'provider_call_id' => 'missing-ch-' . $suffix, 'to_number' => '05329990001', 'status' => 'answered'], 0);
    $recMissingId = (int)($recMissing['id'] ?? 0); if ($recMissingId > 0) { $callIds[] = $recMissingId; }
    $recActive = callsCreate($pdo, ['direction' => 'outbound', 'provider' => 'asterisk', 'provider_call_id' => 'active-ch-' . $suffix, 'to_number' => '05329990002', 'status' => 'answered'], 0);
    $recActiveId = (int)($recActive['id'] ?? 0); if ($recActiveId > 0) { $callIds[] = $recActiveId; }
    $recRecent = callsCreate($pdo, ['direction' => 'outbound', 'provider' => 'asterisk', 'provider_call_id' => 'recent-ch-' . $suffix, 'to_number' => '05329990003', 'status' => 'ringing'], 0);
    $recRecentId = (int)($recRecent['id'] ?? 0); if ($recRecentId > 0) { $callIds[] = $recRecentId; }
    $pdo->prepare('UPDATE calls SET started_at = DATE_SUB(NOW(), INTERVAL 2 HOUR), updated_at = DATE_SUB(NOW(), INTERVAL 2 HOUR), answered_at = DATE_SUB(NOW(), INTERVAL 2 HOUR) WHERE id IN (?, ?)')->execute([$recMissingId, $recActiveId]);
    $listProvider = static function (array $res): MockTelephonyProvider {
        return new class($res) extends MockTelephonyProvider {
            public function __construct(private array $res) {}
            public function name(): string { return 'asterisk'; }
            public function listActive(): array { return $this->res; }
        };
    };
    $recFailCount = callsRecoverStale($pdo, $listProvider(['ok' => false, 'channels' => []]), 60);
    $missingBefore = callsGet($pdo, $recMissingId) ?: [];
    t_check('Kurtarma listActive hata verirse çağrı kapatmaz', $recFailCount === 0 && ($missingBefore['status'] ?? '') !== 'ended');
    $recOkCount = callsRecoverStale($pdo, $listProvider(['ok' => true, 'channels' => [['id' => 'active-ch-' . $suffix, 'name' => 'active-ch-' . $suffix]]]), 60);
    $missingAfter = callsGet($pdo, $recMissingId) ?: [];
    $activeAfter = callsGet($pdo, $recActiveId) ?: [];
    $recentAfter = callsGet($pdo, $recRecentId) ?: [];
    $recEvCount = (int)$pdo->query("SELECT COUNT(*) FROM call_events WHERE call_id = {$recMissingId} AND event_type = 'recovered'")->fetchColumn();
    $recActStatus = (string)$pdo->query("SELECT COALESCE(a.status, '') FROM calls c LEFT JOIN activities a ON a.id = c.activity_id WHERE c.id = {$recMissingId}")->fetchColumn();
    t_check('Kurtarma kanalsız eski çağrıyı kapatır (recovered + aktivite tamamlanır)', $recOkCount >= 1
        && ($missingAfter['status'] ?? '') === 'ended' && !empty($missingAfter['ended_at']) && $recEvCount === 1 && $recActStatus === 'completed',
        'ended=' . $recOkCount . ' status=' . ($missingAfter['status'] ?? '') . ' ev=' . $recEvCount . ' act=' . $recActStatus);
    t_check('Kurtarma aktif kanallı ve yeni çağrıya dokunmaz', ($activeAfter['status'] ?? '') === 'answered' && ($recentAfter['status'] ?? '') === 'ringing');

    $agentOnlyChannel = 'active-agent-' . $suffix;
    $recAgentOnly = callsCreate($pdo, ['direction' => 'outbound', 'provider' => 'asterisk', 'agent_channel_id' => $agentOnlyChannel, 'provider_call_id' => null, 'to_number' => '05329990004', 'status' => 'answered'], 0);
    $recAgentOnlyId = (int)($recAgentOnly['id'] ?? 0); if ($recAgentOnlyId > 0) { $callIds[] = $recAgentOnlyId; }
    $pdo->prepare('UPDATE calls SET started_at = DATE_SUB(NOW(), INTERVAL 2 HOUR), updated_at = DATE_SUB(NOW(), INTERVAL 2 HOUR), answered_at = DATE_SUB(NOW(), INTERVAL 2 HOUR) WHERE id = ?')->execute([$recAgentOnlyId]);
    $recAgentOnlyCount = callsRecoverStale($pdo, $listProvider(['ok' => true, 'channels' => [['id' => $agentOnlyChannel, 'name' => $agentOnlyChannel]]]), 60);
    $recAgentOnlyAfter = callsGet($pdo, $recAgentOnlyId) ?: [];
    t_check('Kurtarma aktif ajan kanalını provider_call_id olmadan da korur', ($recAgentOnlyAfter['status'] ?? '') === 'answered', json_encode($recAgentOnlyAfter));

    $mockRecoveryAsterisk = callsCreate($pdo, ['direction' => 'outbound', 'provider' => 'asterisk', 'provider_call_id' => 'mock-recovery-ch-' . $suffix, 'to_number' => '05329990005', 'status' => 'answered'], 0);
    $mockRecoveryAsteriskId = (int)($mockRecoveryAsterisk['id'] ?? 0); if ($mockRecoveryAsteriskId > 0) { $callIds[] = $mockRecoveryAsteriskId; }
    $pdo->prepare('UPDATE calls SET started_at = DATE_SUB(NOW(), INTERVAL 2 HOUR), updated_at = DATE_SUB(NOW(), INTERVAL 2 HOUR), answered_at = DATE_SUB(NOW(), INTERVAL 2 HOUR) WHERE id = ?')->execute([$mockRecoveryAsteriskId]);
    callsRecoverStale($pdo, new MockTelephonyProvider(), 60);
    $mockRecoveryAsteriskAfter = callsGet($pdo, $mockRecoveryAsteriskId) ?: [];
    t_check('Mock sağlayıcı kurtarması eski asterisk çağrısını kapatmaz', ($mockRecoveryAsteriskAfter['status'] ?? '') === 'answered', json_encode($mockRecoveryAsteriskAfter));

    // Worker yokken sonlandırma: mock çağrı DB'de ended olur, santral gerekmez.
    $noWorker = callsCreate($pdo, ['direction' => 'outbound', 'provider' => 'mock', 'provider_call_id' => 'mock-noworker-' . $suffix,
        'to_number' => '05329990010', 'status' => 'answered'], 0);
    $noWorkerId = (int)($noWorker['id'] ?? 0); if ($noWorkerId > 0) { $callIds[] = $noWorkerId; }
    $noWorkerEnd = callsEndCall($pdo, $noWorkerId, 0, null, true, new MockTelephonyProvider());
    $noWorkerAfter = callsGet($pdo, $noWorkerId) ?: [];
    $noWorkerEv = (int)$pdo->query("SELECT COUNT(*) FROM call_events WHERE call_id = {$noWorkerId} AND event_type = 'ended'")->fetchColumn();
    t_check('Worker yokken çağrı sonlandırılır (mock: ended, uyarı yok)', !empty($noWorkerEnd['ok'])
        && ($noWorkerEnd['hangup_ok'] ?? false) === true && empty($noWorkerEnd['warning'])
        && ($noWorkerAfter['status'] ?? '') === 'ended' && !empty($noWorkerAfter['ended_at']) && $noWorkerEv === 1,
        json_encode($noWorkerEnd, JSON_UNESCAPED_UNICODE));

    // Silinmiş ajanın çağrısı sonlandırılırken aktivite yabancı anahtar hatası vermemeli.
    $orphan = callsCreate($pdo, ['direction' => 'outbound', 'provider' => 'mock', 'provider_call_id' => 'mock-orphan-' . $suffix,
        'to_number' => '05329990015', 'status' => 'answered'], 0);
    $orphanId = (int)($orphan['id'] ?? 0); if ($orphanId > 0) { $callIds[] = $orphanId; }
    $orphanOldAct = (int)($orphan['activity_id'] ?? 0);
    if ($orphanId > 0) {
        $pdo->prepare('UPDATE calls SET agent_user_id = 99999999, created_by = 99999999, activity_id = NULL WHERE id = ?')->execute([$orphanId]);
        if ($orphanOldAct > 0) { $pdo->prepare('DELETE FROM activities WHERE id = ?')->execute([$orphanOldAct]); }
    }
    $orphanEnd = $orphanId > 0 ? callsEndCall($pdo, $orphanId, 0, null, true, new MockTelephonyProvider()) : [];
    $orphanAfter = $orphanId > 0 ? (callsGet($pdo, $orphanId) ?: []) : [];
    $orphanActId = (int)($orphanAfter['activity_id'] ?? 0);
    $orphanActUser = $orphanActId > 0 ? (int)$pdo->query('SELECT user_id FROM activities WHERE id = ' . $orphanActId)->fetchColumn() : 0;
    $orphanUserExists = $orphanActUser > 0 ? (bool)$pdo->query('SELECT id FROM users WHERE id = ' . $orphanActUser)->fetchColumn() : false;
    t_check('Silinmiş ajanın çağrısı sonlandırılırken aktivite senkronu hata vermez', !empty($orphanEnd['ok'])
        && ($orphanAfter['status'] ?? '') === 'ended' && $orphanActId > 0 && $orphanUserExists,
        json_encode(['res' => $orphanEnd, 'act' => $orphanActId, 'user' => $orphanActUser], JSON_UNESCAPED_UNICODE));

    // Santral hatasında sonlandırma: çağrı yine ended olur, hata kayda ve yanıta yazılır.
    $failCall = callsCreate($pdo, ['direction' => 'outbound', 'provider' => 'asterisk', 'provider_call_id' => 'fail-ch-' . $suffix,
        'to_number' => '05329990011', 'status' => 'answered'], 0);
    $failId = (int)($failCall['id'] ?? 0); if ($failId > 0) { $callIds[] = $failId; }
    $failProvider = new class extends MockTelephonyProvider {
        public function hangup(?string $channelId): array
        {
            return ['ok' => false, 'error' => 'Santral erişilemedi: bağlantı zaman aşımı'];
        }
    };
    $failEnd = callsEndCall($pdo, $failId, 0, null, true, $failProvider);
    $failAfter = callsGet($pdo, $failId) ?: [];
    $failEv = $pdo->prepare("SELECT message FROM call_events WHERE call_id = ? AND event_type = 'hangup_failed'");
    $failEv->execute([$failId]);
    $failMsg = (string)($failEv->fetchColumn() ?: '');
    $endedEv = $pdo->prepare("SELECT message FROM call_events WHERE call_id = ? AND event_type = 'ended'");
    $endedEv->execute([$failId]);
    $endedMsg = (string)($endedEv->fetchColumn() ?: '');
    t_check('Santral hatasında çağrı ended olur, hata kayda ve kullanıcı yanıtına yazılır', !empty($failEnd['ok'])
        && ($failEnd['hangup_ok'] ?? true) === false && str_contains((string)($failEnd['warning'] ?? ''), 'bağlantı zaman aşımı')
        && ($failAfter['status'] ?? '') === 'ended' && !empty($failAfter['ended_at'])
        && str_contains($failMsg, 'bağlantı zaman aşımı') && str_contains($endedMsg, 'bağlantı zaman aşımı'),
        json_encode(['res' => $failEnd, 'msg' => $failMsg], JSON_UNESCAPED_UNICODE));

    $throwCall = callsCreate($pdo, ['direction' => 'outbound', 'provider' => 'asterisk', 'provider_call_id' => 'throw-ch-' . $suffix,
        'to_number' => '05329990012', 'status' => 'answered'], 0);
    $throwId = (int)($throwCall['id'] ?? 0); if ($throwId > 0) { $callIds[] = $throwId; }
    $throwProvider = new class extends MockTelephonyProvider {
        public function hangup(?string $channelId): array
        {
            throw new RuntimeException('Santral bağlantısı koptu');
        }
    };
    $throwEnd = callsEndCall($pdo, $throwId, 0, null, true, $throwProvider);
    $throwAfter = callsGet($pdo, $throwId) ?: [];
    t_check('Santral istisnasında da çağrı ended olur ve hata kullanıcıya döner', !empty($throwEnd['ok'])
        && ($throwEnd['hangup_ok'] ?? true) === false && str_contains((string)($throwEnd['warning'] ?? ''), 'Santral bağlantısı koptu')
        && ($throwAfter['status'] ?? '') === 'ended' && !empty($throwAfter['ended_at']),
        json_encode($throwEnd, JSON_UNESCAPED_UNICODE));

    // Mock kurtarma: cevaplanmadan eski kalan ringing kapatılır; aktif answered/held korunur.
    $staleMockRinging = callsCreate($pdo, ['direction' => 'outbound', 'provider' => 'mock', 'provider_call_id' => null,
        'to_number' => '05329990013', 'status' => 'ringing'], 0);
    $staleMockRingingId = (int)($staleMockRinging['id'] ?? 0); if ($staleMockRingingId > 0) { $callIds[] = $staleMockRingingId; }
    $staleMockAnswered = callsCreate($pdo, ['direction' => 'outbound', 'provider' => 'mock', 'provider_call_id' => null,
        'to_number' => '05329990013', 'status' => 'answered'], 0);
    $staleMockAnsweredId = (int)($staleMockAnswered['id'] ?? 0); if ($staleMockAnsweredId > 0) { $callIds[] = $staleMockAnsweredId; }
    $staleMockHeld = callsCreate($pdo, ['direction' => 'outbound', 'provider' => 'mock', 'provider_call_id' => null,
        'to_number' => '05329990013', 'status' => 'held'], 0);
    $staleMockHeldId = (int)($staleMockHeld['id'] ?? 0); if ($staleMockHeldId > 0) { $callIds[] = $staleMockHeldId; }
    $staleMockRecent = callsCreate($pdo, ['direction' => 'outbound', 'provider' => 'mock', 'provider_call_id' => null,
        'to_number' => '05329990014', 'status' => 'ringing'], 0);
    $staleMockRecentId = (int)($staleMockRecent['id'] ?? 0); if ($staleMockRecentId > 0) { $callIds[] = $staleMockRecentId; }
    $staleMockOldIds = array_values(array_filter([$staleMockRingingId, $staleMockAnsweredId, $staleMockHeldId]));
    if ($staleMockOldIds) {
        $inStale = implode(',', array_map('intval', $staleMockOldIds));
        $pdo->exec("UPDATE calls SET started_at = DATE_SUB(NOW(), INTERVAL 2 HOUR), updated_at = DATE_SUB(NOW(), INTERVAL 2 HOUR), answered_at = DATE_SUB(NOW(), INTERVAL 2 HOUR) WHERE id IN ({$inStale})");
    }
    $mockRecovered = callsRecoverStale($pdo, new MockTelephonyProvider(), 60);
    $staleRingingAfter = $staleMockRingingId > 0 ? (callsGet($pdo, $staleMockRingingId) ?: []) : [];
    $staleAnsweredAfter = $staleMockAnsweredId > 0 ? (callsGet($pdo, $staleMockAnsweredId) ?: []) : [];
    $staleHeldAfter = $staleMockHeldId > 0 ? (callsGet($pdo, $staleMockHeldId) ?: []) : [];
    $staleRecentAfter = $staleMockRecentId > 0 ? (callsGet($pdo, $staleMockRecentId) ?: []) : [];
    $mockRecEv = static function (int $id) use ($pdo): int {
        return $id > 0 ? (int)$pdo->query("SELECT COUNT(*) FROM call_events WHERE event_type = 'recovered' AND call_id = {$id}")->fetchColumn() : -1;
    };
    $staleRingingEv = $mockRecEv($staleMockRingingId);
    $staleAnsweredEv = $mockRecEv($staleMockAnsweredId);
    $staleHeldEv = $mockRecEv($staleMockHeldId);
    t_check('Asılı mock kurtarma yalnız eski ringing çağrıyı kapatır; aktif answered/held korunur',
        $mockRecovered >= 1 && count($staleMockOldIds) === 3
        && ($staleRingingAfter['status'] ?? '') === 'ended' && !empty($staleRingingAfter['ended_at']) && $staleRingingEv === 1
        && ($staleAnsweredAfter['status'] ?? '') === 'answered' && $staleAnsweredEv === 0
        && ($staleHeldAfter['status'] ?? '') === 'held' && $staleHeldEv === 0
        && ($staleRecentAfter['status'] ?? '') === 'ringing',
        'recovered=' . $mockRecovered . ' ringing=' . ($staleRingingAfter['status'] ?? '') . '/' . $staleRingingEv
        . ' answered=' . ($staleAnsweredAfter['status'] ?? '') . '/' . $staleAnsweredEv
        . ' held=' . ($staleHeldAfter['status'] ?? '') . '/' . $staleHeldEv
        . ' recent=' . ($staleRecentAfter['status'] ?? ''));

    // Ayrı çağrı CSRF jetonu ana form jetonundan bağımsızdır ve tüketilmez; POST, boş POST + başlık ve tekrar kullanım çalışır.
    $_SESSION = [];
    $mainGenerated = generateCSRFToken();
    $callsGenerated = callsCsrfToken();
    $callsGeneratedAgain = callsCsrfToken();
    $_POST = ['csrf_token' => $callsGenerated];
    $mainAcceptsCalls = validateCSRFToken(false);
    $mainStillSet = ($_SESSION['csrf_token'] ?? '') === $mainGenerated;
    $callsTokenFirst = callsValidateCsrfToken();
    $callsTokenAgain = callsValidateCsrfToken();
    $_POST = ['csrf_token' => ''];
    $_SERVER['HTTP_X_CSRF_TOKEN'] = $callsGenerated;
    $callsHeaderOk = callsValidateCsrfToken();
    unset($_SERVER['HTTP_X_CSRF_TOKEN']);
    $_POST = ['csrf_token' => $mainGenerated];
    $mainFormOk = validateCSRFToken();
    $mainConsumed = empty($_SESSION['csrf_token']);
    $_POST = ['csrf_token' => $callsGenerated];
    $callsAfterMain = callsValidateCsrfToken();
    $_POST = ['csrf_token' => $mainGenerated];
    $mainInCalls = callsValidateCsrfToken();
    t_check('Ayrı çağrı CSRF jetonu ana jetonu tüketmez, tekrar kullanılabilir ve ana jeton APIde reddedilir',
        $mainGenerated !== '' && $callsGenerated !== '' && $mainGenerated !== $callsGenerated && $callsGeneratedAgain === $callsGenerated
        && !$mainAcceptsCalls && $mainStillSet && $callsTokenFirst && $callsTokenAgain && $callsHeaderOk
        && $mainFormOk && $mainConsumed && $callsAfterMain && !$mainInCalls);
    $_POST = []; $_SESSION = [];

    // Eşzamanlı çağrı numarası: paralel PHP süreçleri benzersiz call_no üretir
    $workerFile = sys_get_temp_dir() . '/proars_calls_conc_' . $suffix . '.php';
    $crmDir = dirname(__DIR__);
    file_put_contents($workerFile, <<<'PHP'
<?php
require $argv[1] . '/config/app.php';
require INCLUDES_PATH . 'calls.php';
$pdo = getDBConnection();
$ids = [];
for ($i = 0; $i < 4; $i++) {
    $c = callsCreate($pdo, ['direction' => 'outbound', 'provider' => 'mock', 'to_number' => '05320000000', 'status' => 'ringing'], 0);
    if (!empty($c['id'])) { $ids[] = (int)$c['id']; }
}
echo 'IDS:' . json_encode($ids) . "\n";
PHP
    );
    $procs = [];
    for ($w = 0; $w < 4; $w++) {
        $pipes = [];
        $proc = proc_open([PHP_BINARY, $workerFile, $crmDir], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (is_resource($proc)) { $procs[] = [$proc, $pipes]; }
    }
    $concIds = []; $concErr = '';
    foreach ($procs as $i => [$proc, $pipes]) {
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]); fclose($pipes[0]);
        $code = proc_close($proc);
        if ($code !== 0) { $concErr .= "w{$i}:{$code} " . trim((string)$err) . '; '; }
        if (preg_match('/IDS:(\[[^\]]*\])/', (string)$out, $m)) {
            $ids = json_decode($m[1], true);
            if (is_array($ids)) { foreach ($ids as $cid) { $concIds[] = (int)$cid; } }
        }
    }
    @unlink($workerFile);
    foreach ($concIds as $cid) { if ($cid > 0) { $callIds[] = $cid; } }
    $concUniqueNos = [];
    if ($concIds) {
        $in = implode(',', array_map('intval', $concIds));
        foreach ($pdo->query("SELECT call_no FROM calls WHERE id IN ({$in})")->fetchAll(PDO::FETCH_COLUMN) as $no) { $concUniqueNos[(string)$no] = true; }
    }
    t_check('Eşzamanlı çağrı oluşturma benzersiz çağrı numarası üretir', $concErr === '' && count($procs) === 4
        && count($concIds) === 16 && count(array_unique($concIds)) === 16 && count($concUniqueNos) === 16,
        'ids=' . count($concIds) . ' no=' . count($concUniqueNos) . ' err=' . $concErr);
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
            $pdo->prepare('DELETE FROM calls WHERE id = ?')->execute([$cid]);
            if ($aid > 0) { $pdo->prepare('DELETE FROM activities WHERE id = ?')->execute([$aid]); }
        }
        if ($customerId > 0) { $pdo->prepare('DELETE FROM customers WHERE id = ?')->execute([$customerId]); }
        // Remove the seeded QA fixtures so they do not leak between runs.
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $pdo->prepare("DELETE FROM quotes WHERE quote_no = 'QA-QUOTE-1'")->execute();
        $pdo->prepare("DELETE FROM customers WHERE email = 'qa1@example.invalid'")->execute();
        $pdo->prepare("DELETE FROM users WHERE username = 'qa_admin'")->execute();
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    } catch (Throwable $e) {
        fwrite(STDERR, 'Temizlik hatası: ' . $e->getMessage() . "\n");
    }
}

echo "\nSonuç: {$pass} geçti, {$fail} başarısız.\n";
if ($fail > 0) { echo 'Başarısız: ' . implode(', ', $failures) . "\n"; exit(1); }
exit(0);
