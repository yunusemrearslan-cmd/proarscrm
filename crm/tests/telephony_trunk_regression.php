<?php
/**
 * Proars CRM - SIP Trunk originate regresyon testi
 * AsteriskTelephonyProvider originate kanalının trunk adı verildiğinde
 * PJSIP/<trunk>/<önek><numara> üzerinden kurulduğunu, dahili modunun bozulmadığını doğrular.
 * Kullanım: php crm/tests/telephony_trunk_regression.php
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
require_once INCLUDES_PATH . 'telephony/provider.php';
require_once INCLUDES_PATH . 'telephony/asterisk.php';

$pass = 0; $fail = 0; $failures = [];
function t_check(string $name, bool $cond, string $detail = ''): void {
    global $pass, $fail, $failures;
    if ($cond) { $pass++; echo "[PASS] {$name}\n"; }
    else { $fail++; $failures[] = $name . ($detail !== '' ? " — {$detail}" : ''); echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

final class TrunkFakeAmiConnection implements AmiConnectionInterface
{
    /** @var string[] */ public array $blocks;
    /** @var string[] */ public array $writes = [];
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
        if (!$this->blocks) { return null; }
        $block = array_shift($this->blocks);
        return str_replace('{ACTIONID}', $this->lastActionId, (string)$block);
    }
    public function close(): void {}
}

final class TrunkFakeAmiConnector implements AmiConnectorInterface
{
    /** @var TrunkFakeAmiConnection[] */ private array $connections;
    public function __construct(array $connections) { $this->connections = array_values($connections); }
    public function connect(string $host, int $port, float $timeoutSeconds): ?AmiConnectionInterface
    {
        return $this->connections ? array_shift($this->connections) : null;
    }
}

final class TrunkFakeAriHttp implements AriHttpClientInterface
{
    public function request(string $method, string $url, string $user, string $secret, ?array $body = null): array
    {
        return ['ok' => true, 'code' => 200, 'data' => [], 'error' => null];
    }
}

final class TrunkFakeAriEvents implements AriEventConnectorInterface
{
    public function connect(string $wsUrl, string $user, string $secret, float $timeoutSeconds): ?AriEventClientInterface { return null; }
}

$baseCfg = [
    'ami_host' => '127.0.0.1', 'ami_port' => 5038, 'ami_user' => 'qa', 'ami_secret' => '',
    'ari_url' => 'http://127.0.0.1:8088', 'ari_user' => 'qa', 'ws_url' => 'ws://127.0.0.1:8089/ws',
    'context' => 'from-internal', 'originate_wait_ms' => 80,
];
$loginBlock = "Response: Success\nMessage: Authentication accepted";

$settings = telephonySettings(true);
t_check('Ayar anahtarları trunk alanlarını içerir',
    array_key_exists('trunk_name', $settings) && array_key_exists('trunk_host', $settings)
    && array_key_exists('trunk_user', $settings) && array_key_exists('trunk_secret', $settings)
    && array_key_exists('trunk_prefix', $settings));

// Trunk modu: dahili olmasa da dış hat trunk üzerinden aranır.
$trunkCfg = $baseCfg + ['trunk_name' => 'proars-trunk', 'trunk_prefix' => '9'];
$conn = new TrunkFakeAmiConnection([
    $loginBlock,
    "Response: Success\nMessage: Originate successfully queued\nActionID: {ACTIONID}",
    "Event: Newchannel\nChannel: PJSIP/proars-trunk-00000001\nUniqueid: 5001.1\nLinkedid: 5001.1\nAccountCode: {ACTIONID}",
]);
$prov = new AsteriskTelephonyProvider($trunkCfg, '', '', new TrunkFakeAmiConnector([$conn]), new TrunkFakeAriHttp(), new TrunkFakeAriEvents());
$res = $prov->originate('', '05320000000', '02120000000', ['PROARS_CALL_ID' => 7]);
$writes = implode("\n", $conn->writes);
t_check('Trunk modu dahili olmadan originate başlatır', !empty($res['ok'])
    && ($res['channel_id'] ?? '') === 'PJSIP/proars-trunk-00000001' && ($res['uniqueid'] ?? '') === '5001.1', json_encode($res));
t_check('Trunk kanalı PJSIP/<trunk>/<önek><numara> biçimindedir',
    str_contains($writes, 'Channel: PJSIP/proars-trunk/905320000000'), $writes);
t_check('Trunk originate arayan numarayı CallerID olarak taşır', str_contains($writes, 'CallerID: 02120000000'));
t_check('Trunk originate PROARS_CALL_ID değişkenini taşır', str_contains($writes, 'Variable: PROARS_CALL_ID=7'));
t_check('Dahili tanımlı değilse hedef cevaplanınca bekleme uygulaması kullanılır',
    preg_match('/Application: Wait\r?\n/', $writes) === 1 && str_contains($writes, 'Data: 3600'));

// Trunk + ajan dahilisi: hedef cevaplanınca ajan dahilisi aranır.
$conn2 = new TrunkFakeAmiConnection([
    $loginBlock,
    "Response: Success\nMessage: Originate successfully queued\nActionID: {ACTIONID}",
    "Event: Newchannel\nChannel: PJSIP/proars-trunk-00000002\nUniqueid: 5002.1\nLinkedid: 5002.1\nAccountCode: {ACTIONID}",
]);
$prov2 = new AsteriskTelephonyProvider($trunkCfg, '', '', new TrunkFakeAmiConnector([$conn2]), new TrunkFakeAriHttp(), new TrunkFakeAriEvents());
$res2 = $prov2->originate('101', '05320000001', '');
$writes2 = implode("\n", $conn2->writes);
t_check('Trunk modu ajan dahilisiyle Dial uygulamasını kurar', !empty($res2['ok'])
    && preg_match('/Application: Dial\r?\n/', $writes2) === 1 && str_contains($writes2, 'Data: PJSIP/101,30'), $writes2);

// Önek boş: kanal numarası doğrudan hedef numaradır.
$conn3 = new TrunkFakeAmiConnection([
    $loginBlock,
    "Response: Success\nMessage: Originate successfully queued\nActionID: {ACTIONID}",
    "Event: Newchannel\nChannel: PJSIP/proars-trunk-00000003\nUniqueid: 5003.1\nLinkedid: 5003.1\nAccountCode: {ACTIONID}",
]);
$prov3 = new AsteriskTelephonyProvider($baseCfg + ['trunk_name' => 'proars-trunk'], '', '', new TrunkFakeAmiConnector([$conn3]), new TrunkFakeAriHttp(), new TrunkFakeAriEvents());
$res3 = $prov3->originate('', '05320000002', '');
t_check('Önek boşsa kanal numarası hedef numaradır', !empty($res3['ok'])
    && str_contains(implode("\n", $conn3->writes), 'Channel: PJSIP/proars-trunk/05320000002'));

// Trunk modu hedefsiz isteği reddeder.
$ast = new AsteriskTelephonyProvider($trunkCfg, '', '');
t_check('Trunk modu hedef numara olmadan originate reddeder', empty($ast->originate('', '', '')['ok']));

// Geriye dönük dahili modu (trunk adı boş).
$conn4 = new TrunkFakeAmiConnection([
    $loginBlock,
    "Response: Success\nMessage: Originate successfully queued\nActionID: {ACTIONID}",
    "Event: Newchannel\nChannel: PJSIP/101-00000004\nUniqueid: 5004.1\nLinkedid: 5004.1\nAccountCode: {ACTIONID}",
]);
$prov4 = new AsteriskTelephonyProvider($baseCfg, '', '', new TrunkFakeAmiConnector([$conn4]), new TrunkFakeAriHttp(), new TrunkFakeAriEvents());
$res4 = $prov4->originate('101', '05320000003', '101');
$writes4 = implode("\n", $conn4->writes);
t_check('Trunk adı boşken eski dahili modu korunur', !empty($res4['ok'])
    && ($res4['channel_id'] ?? '') === 'PJSIP/101-00000004'
    && str_contains($writes4, 'Channel: PJSIP/101') && str_contains($writes4, 'Context: from-internal')
    && str_contains($writes4, 'Exten: 05320000003'), $writes4);
t_check('Trunk adı boşken eksik dahili reddedilir', empty($ast->originate('', '05320000000', '')['ok']) && empty($baseCfg['trunk_name'] ?? ''));

echo "\nSonuç: {$pass} geçti, {$fail} başarısız.\n";
if ($fail > 0) {
    echo 'Başarısız: ' . implode(', ', $failures) . "\n";
    exit(1);
}
exit(0);
