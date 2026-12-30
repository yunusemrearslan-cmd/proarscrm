<?php
/**
 * Proars CRM - Santral trunk kontrol betiği (CLI)
 *
 * AMI üzerinden PJSIP endpoint, outbound kayıt ve kişi (contact) durumunu,
 * ARI üzerinden ilgili PJSIP uç noktasını sorgular ve raporlar.
 * Şifreler bağlantı dışında kullanılmaz; ekrana ve loga yazılmaz.
 *
 * Kullanım:
 *   php crm/bin/telephony_trunk_check.php
 *   php crm/bin/telephony_trunk_check.php --trunk=proars-trunk
 *   php crm/bin/telephony_trunk_check.php --json
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "This script can only run from the command line.\n";
    exit(1);
}

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'telephony/provider.php';
require_once INCLUDES_PATH . 'telephony/transport.php';

$jsonOut = false;
$trunkArg = '';
foreach (array_slice($argv, 1) as $arg) {
    $arg = (string)$arg;
    if ($arg === '--json') {
        $jsonOut = true;
    } elseif (preg_match('/^--trunk=(.+)$/', $arg, $m)) {
        $trunkArg = trim((string)$m[1]);
    } elseif ($arg === '--help' || $arg === '-h') {
        echo "Kullanım: php telephony_trunk_check.php [--trunk=ENDPOINT] [--json]\n";
        echo "Trunk adı verilmezse Ayarlar ekranındaki trunk_name kullanılır.\n";
        exit(0);
    }
}

if (!function_exists('telephonyTrunkCheckRedact')) {
    /** Bilinen şifreleri ve gizli alan değerlerini metinden temizler. */
    function telephonyTrunkCheckRedact(string $text, array $secrets): string
    {
        foreach ($secrets as $secret) {
            $secret = (string)$secret;
            if ($secret !== '') {
                $text = str_replace($secret, '[gizli]', $text);
            }
        }
        // URL icindeki kullanici/sifre bilgisini maskele (or. http://kullanici:sifre@host).
        $text = preg_replace('#([a-z][a-z0-9+.\-]*://)([^/\s@]+)@#i', '$1[gizli]@', $text) ?? $text;
        // Anahtar=deger bicimindeki gizli alanlari maskele.
        $text = preg_replace('/\b(password|passwd|secret|token|authorization)(\s*[=:]\s*)(?:"[^"]*"|\'[^\']*\'|\S+)/i', '$1$2[gizli]', $text) ?? $text;
        return $text;
    }
}

if (!function_exists('telephonyTrunkCheckParseBlock')) {
    /** AMI bloğunu alan adı -> değer dizisine çevirir. */
    function telephonyTrunkCheckParseBlock(string $block): array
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
}

if (!function_exists('telephonyTrunkCheckSafeFields')) {
    /** Gizli anahtarları atlayarak güvenli alan listesi döndürür. */
    function telephonyTrunkCheckSafeFields(array $fields, array $allow = []): array
    {
        $out = [];
        foreach ($fields as $key => $value) {
            $keyLower = strtolower((string)$key);
            if (preg_match('/secret|password|passwd|credential|token|authorization/', $keyLower)) {
                continue;
            }
            if ($allow && !in_array($keyLower, $allow, true)) {
                continue;
            }
            if (is_scalar($value) && trim((string)$value) !== '') {
                $out[(string)$key] = trim((string)$value);
            }
        }
        return $out;
    }
}

if (!function_exists('telephonyTrunkCheckAmiLogin')) {
    /**
     * AMI bağlantısı açar ve giriş yapar.
     * @return array{conn:?AmiConnectionInterface,error:?string}
     */
    function telephonyTrunkCheckAmiLogin(AmiConnectorInterface $connector, string $host, int $port, string $user, string $secret, float $timeout = 5.0): array
    {
        try {
            $conn = $connector->connect($host, $port, $timeout);
        } catch (Throwable $e) {
            return ['conn' => null, 'error' => 'AMI bağlantısı kurulamadı: ' . $e->getMessage()];
        }
        if ($conn === null) {
            return ['conn' => null, 'error' => 'AMI bağlantısı kurulamadı (' . $host . ':' . $port . ').'];
        }
        $login = "Action: Login\r\nUsername: " . str_replace(["\r", "\n"], '', $user)
            . "\r\nSecret: " . str_replace(["\r", "\n"], '', $secret)
            . "\r\nEvents: off\r\n\r\n";
        if (!$conn->write($login)) {
            $conn->close();
            return ['conn' => null, 'error' => 'AMI giriş isteği gönderilemedi.'];
        }
        $deadline = microtime(true) + $timeout;
        while (microtime(true) < $deadline) {
            try {
                $block = $conn->readBlock(max(0.1, $deadline - microtime(true)));
            } catch (Throwable $e) {
                $conn->close();
                return ['conn' => null, 'error' => 'AMI bağlantısı giriş sırasında kapandı: ' . $e->getMessage()];
            }
            if ($block === null) {
                continue;
            }
            $fields = telephonyTrunkCheckParseBlock($block);
            if (!isset($fields['response'])) {
                continue;
            }
            if (strcasecmp($fields['response'], 'Success') === 0) {
                return ['conn' => $conn, 'error' => null];
            }
            $msg = (string)($fields['message'] ?? 'AMI girişi reddedildi.');
            $conn->close();
            return ['conn' => null, 'error' => 'AMI girişi başarısız: ' . $msg];
        }
        $conn->close();
        return ['conn' => null, 'error' => 'AMI girişi zaman aşımına uğradı.'];
    }
}

if (!function_exists('telephonyTrunkCheckAmiAction')) {
    /**
     * AMI eylemi çalıştırır; yanıt ve olay bloklarını döndürür.
     * @return array{ok:bool,error:?string,blocks:array<int,array<string,string>>}
     */
    function telephonyTrunkCheckAmiAction(AmiConnectionInterface $conn, string $action, array $fields = [], float $timeout = 4.0): array
    {
        $actionId = 'proars-check-' . bin2hex(random_bytes(6));
        $msg = 'Action: ' . $action . "\r\nActionID: " . $actionId . "\r\n";
        foreach ($fields as $k => $v) {
            foreach (is_array($v) ? $v : [$v] as $item) {
                $msg .= $k . ': ' . str_replace(["\r", "\n"], ' ', (string)$item) . "\r\n";
            }
        }
        $msg .= "\r\n";
        if (!$conn->write($msg)) {
            return ['ok' => false, 'error' => 'AMI isteği gönderilemedi (' . $action . ').', 'blocks' => []];
        }
        $blocks = [];
        $responseOk = false;
        $error = null;
        $deadline = microtime(true) + $timeout;
        while (microtime(true) < $deadline) {
            $block = $conn->readBlock(max(0.1, $deadline - microtime(true)));
            if ($block === null) {
                continue;
            }
            $f = telephonyTrunkCheckParseBlock($block);
            if (!isset($f['event']) && isset($f['response'])) {
                $responseOk = strcasecmp($f['response'], 'Success') === 0;
                if (!$responseOk) {
                    $detail = (string)($f['message'] ?? 'AMI yanıtı başarısız.');
                    $error = 'AMI ' . $action . ' başarısız: ' . $detail;
                    break;
                }
                continue;
            }
            if (isset($f['event'])) {
                $blocks[] = $f;
                $event = strtolower((string)$f['event']);
                $eventList = strtolower((string)($f['eventlist'] ?? ''));
                if ($eventList === 'complete' || str_ends_with($event, 'complete')) {
                    break;
                }
            }
        }
        if ($error === null && !$responseOk && !$blocks) {
            $error = 'AMI yanıtı zaman aşımına uğradı (' . $action . ').';
        }
        return ['ok' => $error === null, 'error' => $error, 'blocks' => $blocks];
    }
}

if (!function_exists('telephonyTrunkCheckMatchesTrunk')) {
    function telephonyTrunkCheckMatchesTrunk(array $fields, string $trunk): bool
    {
        $trunkLower = strtolower($trunk);
        foreach (['objectname', 'endpointname', 'endpoint', 'aor', 'aorname', 'name', 'id'] as $key) {
            $value = strtolower(trim((string)($fields[$key] ?? '')));
            if ($value === '') {
                continue;
            }
            if ($value === $trunkLower || str_starts_with($value, $trunkLower . '/') || str_starts_with($value, $trunkLower . '-')) {
                return true;
            }
        }
        return false;
    }
}

$settings = telephonySettings(true);
$trunk = telephonyTrunkName($trunkArg !== '' ? $trunkArg : (string)($settings['trunk_name'] ?? ''));
$amiHost = trim((string)($settings['ami_host'] ?? ''));
$amiPort = max(1, min(65535, (int)($settings['ami_port'] ?? 5038) ?: 5038));
$amiUser = trim((string)($settings['ami_user'] ?? ''));
$ariUrl = rtrim(trim((string)($settings['ari_url'] ?? '')), '/');
$ariUser = trim((string)($settings['ari_user'] ?? ''));
$provider = (string)($settings['provider'] ?? 'mock');
$wsUrl = trim((string)($settings['ws_url'] ?? ''));
$amiSecret = telephonySecret('ami_secret');
$ariSecret = telephonySecret('ari_secret');
$urlSecrets = [];
foreach ([$ariUrl, $wsUrl] as $urlWithCreds) {
    $parts = parse_url($urlWithCreds);
    if (is_array($parts)) {
        foreach (['user', 'pass'] as $credKey) {
            if (!empty($parts[$credKey])) {
                $rawCred = (string)$parts[$credKey];
                $urlSecrets[] = $rawCred;
                $urlSecrets[] = rawurldecode($rawCred);
                $urlSecrets[] = urldecode($rawCred);
            }
        }
    }
}
$secrets = array_values(array_unique(array_filter(
    array_merge([$amiSecret, $ariSecret], $urlSecrets),
    static fn($value): bool => (string)$value !== ''
)));
$report = [
    'time' => date('c'),
    'provider' => $provider,
    'trunk' => $trunk,
    'ami' => ['host' => $amiHost, 'port' => $amiPort, 'connected' => false, 'error' => null],
    'ari' => ['url' => $ariUrl, 'ok' => false, 'code' => 0, 'error' => null, 'endpoint' => null],
    'pjsip_endpoint' => ['found' => false, 'fields' => []],
    'pjsip_registration' => ['found' => false, 'fields' => [], 'discovered' => []],
    'pjsip_contact' => ['found' => false, 'fields' => [], 'discovered' => []],
    'errors' => [],
];

if ($trunk === '') {
    $report['errors'][] = 'Trunk adı (trunk_name) ayarlarda boş. --trunk=ENDPOINT ile belirtin.';
} elseif ($provider !== 'asterisk') {
    $report['errors'][] = 'Sağlayıcı "asterisk" değil (mevcut: ' . $provider . '). AMI/ARI ayarlarını kontrol edin.';
}

if ($trunk !== '') {
    $conn = null;
    try {
        if ($provider !== 'asterisk') {
            $report['ami']['error'] = 'Sağlayıcı mock modda; AMI kontrolü atlandı.';
            $report['ari']['error'] = 'Sağlayıcı mock modda; ARI kontrolü atlandı.';
        } elseif ($amiUser === '' || $amiSecret === '') {
            $report['ami']['error'] = 'AMI kullanıcı veya şifresi tanımlı değil.';
        } else {
            $login = telephonyTrunkCheckAmiLogin(new SocketAmiConnector(), $amiHost, $amiPort, $amiUser, $amiSecret);
            $conn = $login['conn'];
            if ($conn === null) {
                $report['ami']['error'] = $login['error'];
            } else {
                $report['ami']['connected'] = true;

                $endpoints = telephonyTrunkCheckAmiAction($conn, 'PJSIPShowEndpoints');
                if (!$endpoints['ok']) {
                    $report['errors'][] = (string)$endpoints['error'];
                } else {
                    foreach ($endpoints['blocks'] as $b) {
                        $ev = strtolower((string)($b['event'] ?? ''));
                        if (($ev === 'endpointlist' || $ev === 'endpointdetail') && telephonyTrunkCheckMatchesTrunk($b, $trunk)) {
                            $report['pjsip_endpoint'] = [
                                'found' => true,
                                'fields' => telephonyTrunkCheckSafeFields($b, ['objectname', 'devicestate', 'state', 'activechannels', 'aors', 'aor', 'contacts', 'maxcontacts', 'transport', 'context', 'disallow', 'allow']),
                            ];
                            break;
                        }
                    }
                }

                $endpointDetail = telephonyTrunkCheckAmiAction($conn, 'PJSIPShowEndpoint', ['Endpoint' => $trunk]);
                if (!$endpointDetail['ok']) {
                    $report['errors'][] = (string)$endpointDetail['error'];
                } else {
                    $contactFromDetail = [];
                    foreach ($endpointDetail['blocks'] as $b) {
                        $ev = strtolower((string)($b['event'] ?? ''));
                        if ($ev === 'endpointdetail' && telephonyTrunkCheckMatchesTrunk($b, $trunk) && !$report['pjsip_endpoint']['found']) {
                            $report['pjsip_endpoint'] = [
                                'found' => true,
                                'fields' => telephonyTrunkCheckSafeFields($b, ['objectname', 'devicestate', 'state', 'activechannels', 'aors', 'aor', 'contacts', 'maxcontacts', 'transport', 'context', 'disallow', 'allow']),
                            ];
                        } elseif ($ev === 'contactdetail' && telephonyTrunkCheckMatchesTrunk($b, $trunk)) {
                            $contactFromDetail[] = telephonyTrunkCheckSafeFields($b, ['objectname', 'endpointname', 'uri', 'useragent', 'status', 'qualify', 'roundtripusec', 'viaaddr', 'viaport']);
                        }
                    }
                    if ($contactFromDetail) {
                        $report['pjsip_contact']['found'] = true;
                        $report['pjsip_contact']['fields'] = $contactFromDetail;
                    }
                }

                $registrations = telephonyTrunkCheckAmiAction($conn, 'PJSIPShowRegistrationsOutbound');
                if (!$registrations['ok']) {
                    $report['errors'][] = (string)$registrations['error'];
                } else {
                    foreach ($registrations['blocks'] as $b) {
                        $ev = strtolower((string)($b['event'] ?? ''));
                        if (!str_contains($ev, 'registration') || str_ends_with($ev, 'complete')) {
                            continue;
                        }
                        $name = trim((string)($b['objectname'] ?? ($b['endpoint'] ?? '')));
                        if ($name !== '' && !in_array($name, $report['pjsip_registration']['discovered'], true)) {
                            $report['pjsip_registration']['discovered'][] = $name;
                        }
                        if (telephonyTrunkCheckMatchesTrunk($b, $trunk)) {
                            $report['pjsip_registration'] = [
                                'found' => true,
                                'fields' => telephonyTrunkCheckSafeFields($b, ['objectname', 'endpoint', 'status', 'serveruri', 'expiration', 'nextreg', 'retryinterval', 'maxretries', 'transport']),
                                'discovered' => $report['pjsip_registration']['discovered'],
                            ];
                        }
                    }
                }

                $contacts = telephonyTrunkCheckAmiAction($conn, 'PJSIPShowContacts');
                if (!$contacts['ok']) {
                    $report['errors'][] = (string)$contacts['error'];
                } else {
                    $contactRows = $report['pjsip_contact']['fields'] ?: [];
                    foreach ($contacts['blocks'] as $b) {
                        $ev = strtolower((string)($b['event'] ?? ''));
                        if (!str_contains($ev, 'contact') || str_ends_with($ev, 'complete')) {
                            continue;
                        }
                        $name = trim((string)($b['objectname'] ?? ''));
                        if ($name !== '' && !in_array($name, $report['pjsip_contact']['discovered'], true)) {
                            $report['pjsip_contact']['discovered'][] = $name;
                        }
                        if (telephonyTrunkCheckMatchesTrunk($b, $trunk)) {
                            $contactRows[] = telephonyTrunkCheckSafeFields($b, ['objectname', 'endpointname', 'uri', 'useragent', 'status', 'qualify', 'roundtripusec', 'viaaddr', 'viaport']);
                        }
                    }
                    if ($contactRows) {
                        $report['pjsip_contact']['found'] = true;
                        $report['pjsip_contact']['fields'] = array_values(array_unique($contactRows, SORT_REGULAR));
                    }
                }
            }
        }
    } catch (Throwable $e) {
        $report['errors'][] = 'AMI sorgusu sırasında hata: ' . $e->getMessage();
    } finally {
        if ($conn !== null) {
            $conn->close();
        }
    }

    try {
        if ($ariUrl === '' || $ariUser === '' || $ariSecret === '') {
            $report['ari']['error'] = 'ARI adresi, kullanıcı veya şifresi tanımlı değil.';
        } else {
            $ariPath = '/ari/endpoints/PJSIP/' . rawurlencode($trunk);
            $res = (new CurlAriHttpClient())->request('GET', $ariUrl . $ariPath, $ariUser, $ariSecret, null);
            $report['ari']['ok'] = !empty($res['ok']);
            $report['ari']['code'] = (int)($res['code'] ?? 0);
            $report['ari']['error'] = $res['error'] ?? null;
            if (!empty($res['ok']) && is_array($res['data'])) {
                $data = $res['data'];
                $report['ari']['endpoint'] = [
                    'technology' => (string)($data['technology'] ?? ''),
                    'resource' => (string)($data['resource'] ?? ''),
                    'state' => (string)($data['state'] ?? ''),
                    'channel_ids' => is_array($data['channel_ids'] ?? null) ? array_values($data['channel_ids']) : [],
                ];
            } elseif (!empty($res['ok']) && !is_array($res['data'])) {
                $report['ari']['ok'] = false;
                $report['ari']['error'] = 'ARI yanıtı okunamadı (geçersiz JSON).';
            }
        }
    } catch (Throwable $e) {
        $report['ari']['error'] = 'ARI sorgusu sırasında hata: ' . $e->getMessage();
    }
}

$redact = static function ($value, callable $redactor) use (&$redact) {
    if (is_array($value)) {
        foreach ($value as $k => $v) {
            $value[$k] = $redact($v, $redactor);
        }
        return $value;
    }
    if (is_string($value)) {
        return $redactor($value);
    }
    return $value;
};
$redactor = static function (string $text) use ($secrets): string {
    return telephonyTrunkCheckRedact($text, $secrets);
};
$report = $redact($report, $redactor);

$ok = $report['ami']['connected']
    && $report['pjsip_endpoint']['found']
    && $report['ari']['ok'];

if ($jsonOut) {
    echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
    exit($ok ? 0 : 1);
}

echo 'Proars CRM - Trunk Kontrol Raporu' . PHP_EOL;
echo 'Zaman: ' . $report['time'] . PHP_EOL;
echo 'Trunk: ' . ($report['trunk'] !== '' ? $report['trunk'] : '(boş)') . PHP_EOL;
echo 'AMI: ' . $report['ami']['host'] . ':' . $report['ami']['port'] . ' -> ' . ($report['ami']['connected'] ? 'bağlı' : 'bağlanamadı') . PHP_EOL;
if ($report['ami']['error']) {
    echo '  Hata: ' . $report['ami']['error'] . PHP_EOL;
}
echo 'PJSIP Endpoint: ' . ($report['pjsip_endpoint']['found'] ? 'bulundu' : 'bulunamadı') . PHP_EOL;
foreach ($report['pjsip_endpoint']['fields'] as $k => $v) {
    echo '  ' . $k . ': ' . $v . PHP_EOL;
}
echo 'PJSIP Kayıt (outbound): ' . ($report['pjsip_registration']['found'] ? 'bulundu' : 'bulunamadı') . PHP_EOL;
foreach ($report['pjsip_registration']['fields'] as $k => $v) {
    echo '  ' . $k . ': ' . $v . PHP_EOL;
}
if (!$report['pjsip_registration']['found'] && $report['pjsip_registration']['discovered']) {
    echo '  Görülen kayıtlar: ' . implode(', ', $report['pjsip_registration']['discovered']) . PHP_EOL;
}
echo 'PJSIP Kişi (contact): ' . ($report['pjsip_contact']['found'] ? 'bulundu' : 'bulunamadı') . PHP_EOL;
$contactFields = $report['pjsip_contact']['fields'];
if ($contactFields && !array_is_list($contactFields)) {
    $contactFields = [$contactFields];
}
foreach ($contactFields as $row) {
    foreach ($row as $k => $v) {
        echo '  ' . $k . ': ' . $v . PHP_EOL;
    }
    echo '  ---' . PHP_EOL;
}
if (!$report['pjsip_contact']['found'] && $report['pjsip_contact']['discovered']) {
    echo '  Görülen kişiler: ' . implode(', ', $report['pjsip_contact']['discovered']) . PHP_EOL;
}
echo 'ARI: ' . $report['ari']['url'] . ' -> ' . ($report['ari']['ok'] ? 'HTTP ' . $report['ari']['code'] : 'hata') . PHP_EOL;
if ($report['ari']['error']) {
    echo '  Hata: ' . $report['ari']['error'] . PHP_EOL;
}
if ($report['ari']['endpoint']) {
    foreach ($report['ari']['endpoint'] as $k => $v) {
        echo '  ' . $k . ': ' . (is_array($v) ? implode(', ', $v) : (string)$v) . PHP_EOL;
    }
}
foreach ($report['errors'] as $err) {
    echo 'Uyarı: ' . $err . PHP_EOL;
}
echo 'Sonuç: ' . ($ok ? 'tamam' : 'eksik / hata') . PHP_EOL;
exit($ok ? 0 : 1);
