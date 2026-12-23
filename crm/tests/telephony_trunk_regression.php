<?php
/**
 * Proars CRM - SIP Trunk originate regresyon testi
 * AsteriskTelephonyProvider originate: trunk modunda önce ajan dahilisi aranır,
 * ajan cevaplayınca Dial uygulaması hedefi PJSIP/<trunk>/<önek><numara> ile arar.
 * Dahili modunun bozulmadığını da doğrular.
 * Kullanım: php crm/tests/telephony_trunk_regression.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}
require_once __DIR__ . '/../config/app.php';

$pdo = getDBConnection();
    // Setup self-contained test data (users, customers, quotes)
    $stmt = $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES ('qa_admin', 'qa_admin@example.invalid', ?, 'QA Admin', 'admin', 1, NOW(), NOW())");
    $stmt->execute(['$2y$10$4kwRATZITaTr1CvZmR4DZetQr6udGeP4XihlZ/iA9DLQ58KJ8AW7a']);
    $userId = (int)$pdo->lastInsertId();
    $stmt = $pdo->prepare("INSERT INTO customers (customer_type, first_name, last_name, email, phone, is_active, created_at, updated_at) VALUES ('individual', 'QA', 'Customer1', 'qa1@example.invalid', '05320000001', 1, NOW(), NOW())");
    $stmt->execute();
    $customerId = (int)$pdo->lastInsertId();
    $stmt = $pdo->prepare("INSERT INTO quotes (quote_no, customer_id, user_id, status, grand_total, created_at, updated_at) VALUES ('QA-QUOTE-1', ?, ?, 'draft', 100.00, NOW(), NOW())");
    $stmt->execute([$customerId, $userId]);
    $quoteId = (int)$pdo->lastInsertId();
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

// Trunk + ajan dahilisi: önce ajan aranır, ajan cevaplayınca hedef trunk üzerinden aranır.
$trunkCfg = $baseCfg + ['trunk_name' => 'proars-trunk', 'trunk_prefix' => '9'];
$conn = new TrunkFakeAmiConnection([
    $loginBlock,
    "Response: Success\nMessage: Originate successfully queued\nActionID: {ACTIONID}",
    "Event: Newchannel\nChannel: PJSIP/101-00000001\nUniqueid: 5001.1\nLinkedid: 5001.1\nAccountCode: {ACTIONID}",
]);
$prov = new AsteriskTelephonyProvider($trunkCfg, '', '', new TrunkFakeAmiConnector([$conn]), new TrunkFakeAriHttp(), new TrunkFakeAriEvents());
$res = $prov->originate('101', '05320000000', '02120000000', ['PROARS_CALL_ID' => 7]);
$writes = implode("\n", $conn->writes);
t_check('Trunk modu önce ajan dahilisini arar', !empty($res['ok'])
    && ($res['channel_id'] ?? '') === 'PJSIP/101-00000001' && ($res['uniqueid'] ?? '') === '5001.1', json_encode($res));
t_check('Trunk modunda originated kanal ajan dahilisidir', str_contains($writes, 'Channel: PJSIP/101'), $writes);
t_check('Ajan cevaplayınca hedef PJSIP/<trunk>/<önek><numara> Dial edilir',
    preg_match('/Application: Dial\r?\n/', $writes) === 1
    && str_contains($writes, 'Data: PJSIP/proars-trunk/905320000000,30'), $writes);
t_check('Trunk modu context ve Exten göndermez',
    preg_match('/^Context:/mi', $writes) === 0 && preg_match('/^Exten:/mi', $writes) === 0, $writes);
t_check('Trunk originate arayan numarayı CallerID olarak taşır', str_contains($writes, 'CallerID: 02120000000'));
t_check('Trunk originate PROARS_CALL_ID değişkenini taşır', str_contains($writes, 'Variable: PROARS_CALL_ID=7'));

// Önek boş: hedef numara doğrudan trunk kanalına gider.
$conn2 = new TrunkFakeAmiConnection([
    $loginBlock,
    "Response: Success\nMessage: Originate successfully queued\nActionID: {ACTIONID}",
    "Event: Newchannel\nChannel: PJSIP/101-00000002\nUniqueid: 5002.1\nLinkedid: 5002.1\nAccountCode: {ACTIONID}",
]);
$prov2 = new AsteriskTelephonyProvider($baseCfg + ['trunk_name' => 'proars-trunk'], '', '', new TrunkFakeAmiConnector([$conn2]), new TrunkFakeAriHttp(), new TrunkFakeAriEvents());
$res2 = $prov2->originate('101', '05320000002', '');
$writes2 = implode("\n", $conn2->writes);
t_check('Önek boşsa Dial hedefi trunk üzerinde hedef numaradır', !empty($res2['ok'])
    && str_contains($writes2, 'Data: PJSIP/proars-trunk/05320000002,30'), $writes2);

// Trunk modu + ajan dahilisi yok: hedef doğrudan trunk üzerinden aranır.
$connNoExt = new TrunkFakeAmiConnection([
    $loginBlock,
    "Response: Success\nMessage: Originate successfully queued\nActionID: {ACTIONID}",
    "Event: Newchannel\nChannel: PJSIP/proars-trunk-00000005\nUniqueid: 5005.1\nLinkedid: 5005.1\nAccountCode: {ACTIONID}",
]);
$ast = new AsteriskTelephonyProvider($trunkCfg, '', '', new TrunkFakeAmiConnector([$connNoExt]), new TrunkFakeAriHttp(), new TrunkFakeAriEvents());
$noExt = $ast->originate('', '05320000000', '');
$writesNoExt = implode("\n", $connNoExt->writes);
t_check('Trunk modu ajan dahilisi yoksa hedefi doğrudan trunk üzerinden arar', !empty($noExt['ok'])
    && str_contains($writesNoExt, 'Channel: PJSIP/proars-trunk/905320000000')
    && preg_match('/Application: Wait\r?\n/', $writesNoExt) === 1 && str_contains($writesNoExt, 'Data: 3600'), $writesNoExt);
t_check('Trunk modu (dahili yok) context ve Exten göndermez',
    preg_match('/^Context:/mi', $writesNoExt) === 0 && preg_match('/^Exten:/mi', $writesNoExt) === 0, $writesNoExt);

// Trunk modu hedefsiz isteği reddeder.
t_check('Trunk modu hedef numara olmadan originate reddeder', empty($ast->originate('101', '', '')['ok']));

// Geriye dönük dahili modu (trunk adı boş).
$conn4 = new TrunkFakeAmiConnection([
    $loginBlock,
    "Response: Success\nMessage: Originate successfully queued\nActionID: {ACTIONID}",
    "Event: Newchannel\nChannel: PJSIP/101-00000004\nUniqueid: 5004.1\nLinkedid: 5004.1\nAccountCode: {ACTIONID}",
]);
$prov4 = new AsteriskTelephonyProvider($baseCfg, '', '', new TrunkFakeAmiConnector([$conn4]), new TrunkFakeAriHttp(), new TrunkFakeAriEvents());
$res4 = $prov4->originate('101', '05320000003', '101');
$writes4 = implode("\n", $conn4->writes);
t_check('Trunk adı boşken eski dahili modu korunur (Context + Exten)', !empty($res4['ok'])
    && ($res4['channel_id'] ?? '') === 'PJSIP/101-00000004'
    && str_contains($writes4, 'Channel: PJSIP/101') && str_contains($writes4, 'Context: from-internal')
    && str_contains($writes4, 'Exten: 05320000003')
    && preg_match('/^Application:/mi', $writes4) === 0, $writes4);
t_check('Trunk adı boşken eksik dahili reddedilir', empty($ast->originate('', '05320000000', '')['ok']) && empty($baseCfg['trunk_name'] ?? ''));

echo "\nSonuç: {$pass} geçti, {$fail} başarısız.\n";
if ($fail > 0) {
    echo 'Başarısız: ' . implode(', ', $failures) . "\n";
    exit(1);
}
exit(0);
