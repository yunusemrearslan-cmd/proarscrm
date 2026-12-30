<?php
/**
 * Proars CRM - Santral salt okunur ön kontrol aracı (CLI)
 *
 * Hiçbir ayarı değiştirmez. Kayıtlı santral ayarlarını kullanarak DNS, TCP,
 * AMI girişi, ARI GET isteği ve WebSocket TCP/TLS erişimini ölçer.
 * Sorunun yerel makinede, ağda veya santralde olduğunu ayırmaya yardım eder.
 * Şifreler rapora yazılmaz; hata metinlerinde maskelenir.
 *
 * Kullanım:
 *   php crm/bin/telephony_preflight.php
 *   php crm/bin/telephony_preflight.php --json
 *   php crm/bin/telephony_preflight.php --timeout=3
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "This script can only run from the command line.\n";
    exit(1);
}

require_once __DIR__ . '/../includes/cli_timeout.php';

$jsonOut = false;
$timeout = 3.0;
$help = false;
foreach (array_slice($argv, 1) as $arg) {
    $arg = (string)$arg;
    if ($arg === '--json') {
        $jsonOut = true;
    } elseif (preg_match('/^--timeout=(\d+)$/', $arg, $m)) {
        $timeout = (float)max(1, min(10, (int)$m[1]));
    } elseif ($arg === '--help' || $arg === '-h') {
        $help = true;
    }
}
if ($help) {
    echo "Kullanım: php telephony_preflight.php [--json] [--timeout=SN] [--outer-timeout=SN]\n";
    echo "Salt okunur: DNS, TCP, AMI girişi, ARI GET ve WebSocket erişimini ölçer.\n";
    exit(0);
}

$preflightOuterTimeout = cliOuterTimeoutFromArgs($argv, 'PROARS_TELEPHONY_PREFLIGHT_OUTER_TIMEOUT_SEC', max(20.0, $timeout * 8.0 + 10.0));
cliRunWithOuterTimeout('Santral on kontrolu', $preflightOuterTimeout, 'preflight_timeout');

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'telephony/provider.php';
require_once INCLUDES_PATH . 'telephony/transport.php';

$settings = telephonySettings(true);
$providerName = (string)($settings['provider'] ?? 'mock');
$trunk = telephonyTrunkName((string)($settings['trunk_name'] ?? ''));
$amiHost = trim((string)($settings['ami_host'] ?? ''));
$amiPort = max(1, min(65535, (int)($settings['ami_port'] ?? 5038) ?: 5038));
$amiUser = trim((string)($settings['ami_user'] ?? ''));
$ariUrl = rtrim(trim((string)($settings['ari_url'] ?? '')), '/');
$ariUser = trim((string)($settings['ari_user'] ?? ''));
$wsUrl = trim((string)($settings['ws_url'] ?? ''));
$trunkHost = trim((string)($settings['trunk_host'] ?? ''));
$amiSecret = telephonySecret('ami_secret');
$ariSecret = telephonySecret('ari_secret');

// AMI username is masked too: error replies can echo it back.
$secrets = [$amiSecret, $ariSecret, $amiUser];
foreach ([$ariUrl, $wsUrl] as $urlWithCreds) {
    $parts = parse_url($urlWithCreds);
    if (is_array($parts)) {
        foreach (['user', 'pass'] as $credKey) {
            if (!empty($parts[$credKey])) {
                $rawCred = (string)$parts[$credKey];
                $secrets[] = $rawCred;
                $secrets[] = rawurldecode($rawCred);
                $secrets[] = urldecode($rawCred);
            }
        }
    }
}
$secrets = array_values(array_unique(array_filter($secrets, static fn($v): bool => (string)$v !== '')));
$redactor = static function (string $text) use ($secrets): string {
    foreach ($secrets as $secret) {
        $text = str_replace((string)$secret, '[gizli]', $text);
    }
    $text = preg_replace('#([a-z][a-z0-9+.\-]*://)([^/\s@]+)@#i', '$1[gizli]@', $text) ?? $text;
    $text = preg_replace('/\b(password|passwd|secret|token|authorization)(\s*[=:]\s*)(?:"[^"]*"|\'[^\']*\'|\S+)/i', '$1$2[gizli]', $text) ?? $text;
    return $text;
};

$parseUrl = static function (string $url): array {
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['host'])) {
        return ['host' => '', 'port' => 0, 'scheme' => ''];
    }
    $scheme = strtolower((string)($parts['scheme'] ?? ''));
    $defaultPort = in_array($scheme, ['https', 'wss', 'ssl'], true) ? 443 : 80;
    return [
        'host' => (string)$parts['host'],
        'port' => max(1, min(65535, (int)($parts['port'] ?? $defaultPort) ?: $defaultPort)),
        'scheme' => $scheme,
    ];
};
$ariTarget = $parseUrl($ariUrl);
$wsTarget = $parseUrl($wsUrl);
$wsSecure = in_array($wsTarget['scheme'], ['wss', 'https'], true);

$checkTcp = static function (string $host, int $port, bool $tls) use ($timeout): array {
    if ($host === '' || $port <= 0) {
        return ['ok' => false, 'kind' => 'empty', 'error' => 'Adres veya port boş.'];
    }
    $errno = 0;
    $errstr = '';
    $context = $tls ? stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host]]) : null;
    $fp = @stream_socket_client(($tls ? 'tls' : 'tcp') . '://' . $host . ':' . $port, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $context);
    if ($fp) {
        fclose($fp);
        return ['ok' => true, 'kind' => 'ok', 'error' => null];
    }
    $detail = trim(preg_replace('/\s+/', ' ', $errstr !== '' ? $errstr : 'Bağlantı kurulamadı.'));
    $lower = mb_strtolower($detail, 'UTF-8');
    $networkErrors = [
        // ETIMEDOUT (110) ve WSAETIMEDOUT (10060); metin bazı sistemlerde yerelleşir.
        'timeout' => [
            'codes' => [110, 10060],
            'needles' => ['timed out', 'timeout', 'zaman aşımı', 'süre içinde yanıt vermedi'],
            'error' => 'TCP zaman aşımı: sağlayıcı ağı bağlantıyı engelliyor olabilir. (' . $detail . ')',
        ],
        'unreachable' => [
            'codes' => [101, 113, 10051, 10065],
            'needles' => ['unreachable', 'ulaşılamıyor'],
            'error' => 'Ağ erişilemiyor: sağlayıcı ağı bağlantıyı engelliyor olabilir. (' . $detail . ')',
        ],
    ];
    foreach ($networkErrors as $kind => $rule) {
        $matched = in_array($errno, $rule['codes'], true);
        foreach ($rule['needles'] as $needle) {
            if ($matched || str_contains($lower, $needle)) { $matched = true; break; }
        }
        if ($matched) {
            return ['ok' => false, 'kind' => $kind, 'error' => $rule['error']];
        }
    }
    return ['ok' => false, 'kind' => 'error', 'error' => $detail];
};

$report = [
    'time' => date('c'),
    'readonly' => true,
    'provider' => $providerName,
    'trunk' => $trunk,
    'timeout_seconds' => $timeout,
    'dns' => [],
    'tcp' => [
        'ami' => ['host' => $amiHost, 'port' => $amiPort, 'ok' => false, 'error' => null],
        'ari' => ['host' => $ariTarget['host'], 'port' => $ariTarget['port'], 'ok' => false, 'error' => null],
        'websocket' => ['host' => $wsTarget['host'], 'port' => $wsTarget['port'], 'tls' => $wsSecure, 'ok' => false, 'error' => null],
    ],
    'ami' => ['host' => $amiHost, 'port' => $amiPort, 'ok' => false, 'error' => null],
    'ari' => ['url' => $ariUrl, 'ok' => false, 'code' => 0, 'error' => null],
    'websocket' => ['url' => $wsUrl, 'host' => $wsTarget['host'], 'port' => $wsTarget['port'], 'tls' => $wsSecure, 'ok' => false, 'error' => null],
    'network_block' => false,
    'warnings' => [],
    'ok' => false,
];

if ($providerName !== 'asterisk') {
    $report['warnings'][] = 'Sağlayıcı "asterisk" değil (mevcut: ' . $providerName . ').';
}
if ($trunk === '') {
    $report['warnings'][] = 'Trunk adı (trunk_name) ayarlarda boş.';
}

// DNS
$hosts = [];
$addHost = static function (string $label, string $host) use (&$hosts): void {
    $host = trim($host);
    if ($host === '') {
        return;
    }
    if (!isset($hosts[$host])) {
        $hosts[$host] = [];
    }
    $hosts[$host][] = $label;
};
$addHost('ami', $amiHost);
$addHost('ari', $ariTarget['host']);
$addHost('websocket', $wsTarget['host']);
$addHost('trunk', $trunkHost);
foreach ($hosts as $host => $labels) {
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        $ips = [$host];
        $dnsOk = true;
        $dnsError = null;
    } else {
        $resolved = @gethostbynamel($host);
        $ips = is_array($resolved) ? array_values($resolved) : [];
        $dnsOk = count($ips) > 0;
        $dnsError = $dnsOk ? null : 'DNS çözümlenemedi.';
    }
    $report['dns'][] = ['host' => $host, 'used_by' => $labels, 'ok' => $dnsOk, 'ips' => $ips, 'error' => $dnsError];
}

// TCP / TLS erişimi
$amiTcp = $checkTcp($amiHost, $amiPort, false);
$ariTcp = $checkTcp($ariTarget['host'], $ariTarget['port'], in_array($ariTarget['scheme'], ['https', 'wss'], true));
$wsTcp = $checkTcp($wsTarget['host'], $wsTarget['port'], $wsSecure);
foreach (['ami' => $amiTcp, 'ari' => $ariTcp, 'websocket' => $wsTcp] as $key => $tcpResult) {
    $report['tcp'][$key]['ok'] = $tcpResult['ok'];
    $report['tcp'][$key]['kind'] = $tcpResult['kind'];
    $report['tcp'][$key]['error'] = $tcpResult['error'];
    if (in_array($tcpResult['kind'], ['timeout', 'unreachable'], true)) {
        $report['network_block'] = true;
    }
}
$report['websocket']['ok'] = $wsTcp['ok'];
$report['websocket']['error'] = $wsTcp['error'];

// AMI girişi (salt okunur: yalnız Login + Events: off)
if ($amiHost === '') {
    $report['ami']['error'] = 'AMI sunucu adı boş.';
} elseif (!$amiTcp['ok']) {
    $report['ami']['error'] = $amiTcp['kind'] === 'timeout'
        ? 'Ağ engeli: sağlayıcı ağı AMI TCP bağlantısını zaman aşımına uğrattı; kimlik bilgileri denenmedi.'
        : 'AMI TCP bağlantısı kurulamadı; kimlik bilgileri denenmedi: ' . $amiTcp['error'];
} elseif ($providerName !== 'asterisk') {
    $report['ami']['error'] = 'Sağlayıcı mock modda; AMI kontrolü atlandı.';
} elseif ($amiUser === '' || $amiSecret === '') {
    $report['ami']['error'] = 'AMI kullanıcı veya şifresi tanımlı değil.';
} else {
    $conn = null;
    try {
        $conn = (new SocketAmiConnector())->connect($amiHost, $amiPort, $timeout);
        if ($conn === null) {
            $report['ami']['error'] = 'AMI bağlantısı kurulamadı (' . $amiHost . ':' . $amiPort . ').';
        } else {
            $loginMsg = "Action: Login\r\nUsername: " . str_replace(["\r", "\n"], '', $amiUser)
                . "\r\nSecret: " . str_replace(["\r", "\n"], '', $amiSecret)
                . "\r\nEvents: off\r\n\r\n";
            if (!$conn->write($loginMsg)) {
                $report['ami']['error'] = 'AMI giriş isteği gönderilemedi.';
            } else {
                $deadline = microtime(true) + $timeout;
                $amiError = 'AMI girişi zaman aşımına uğradı.';
                $amiOk = false;
                while (microtime(true) < $deadline) {
                    $block = $conn->readBlock(max(0.1, $deadline - microtime(true)));
                    if ($block === null) {
                        continue;
                    }
                    $fields = [];
                    foreach (explode("\n", $block) as $line) {
                        $pos = strpos($line, ':');
                        if ($pos !== false) {
                            $fields[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
                        }
                    }
                    if (!isset($fields['response'])) {
                        continue;
                    }
                    if (strcasecmp($fields['response'], 'Success') === 0) {
                        $amiOk = true;
                        $amiError = null;
                    } else {
                        $amiError = 'AMI girişi başarısız: ' . (string)($fields['message'] ?? 'reddedildi.');
                    }
                    break;
                }
                $report['ami']['ok'] = $amiOk;
                $report['ami']['error'] = $amiError;
            }
        }
    } catch (Throwable $e) {
        $report['ami']['error'] = 'AMI bağlantısı: ' . $e->getMessage();
    } finally {
        if ($conn !== null) {
            $conn->close();
        }
    }
}

// ARI GET (salt okunur)
$ariPath = $trunk !== '' ? '/ari/endpoints/PJSIP/' . rawurlencode($trunk) : '/ari/asterisk/info';
if ($ariUrl === '') {
    $report['ari']['error'] = 'ARI adresi tanımlı değil.';
} elseif (!$ariTcp['ok']) {
    $report['ari']['error'] = $ariTcp['kind'] === 'timeout'
        ? 'Ağ engeli: sağlayıcı ağı ARI TCP bağlantısını zaman aşımına uğrattı; HTTP isteği gönderilmedi, kimlik bilgileri denenmedi.'
        : 'ARI TCP bağlantısı kurulamadı; HTTP isteği gönderilmedi: ' . $ariTcp['error'];
} elseif ($providerName !== 'asterisk') {
    $report['ari']['error'] = 'Sağlayıcı mock modda; ARI kontrolü atlandı.';
} elseif ($ariUser === '' || $ariSecret === '') {
    $report['ari']['error'] = 'ARI kullanıcı veya şifresi tanımlı değil.';
} else {
    try {
        $res = (new CurlAriHttpClient())->request('GET', $ariUrl . $ariPath, $ariUser, $ariSecret, null);
        $report['ari']['ok'] = !empty($res['ok']);
        $report['ari']['code'] = (int)($res['code'] ?? 0);
        $report['ari']['error'] = $res['error'] ?? null;
        if (!empty($res['ok']) && !is_array($res['data'])) {
            $report['ari']['ok'] = false;
            $report['ari']['error'] = 'ARI yanıtı okunamadı (geçersiz JSON).';
        }
    } catch (Throwable $e) {
        $report['ari']['error'] = 'ARI isteği sırasında hata: ' . $e->getMessage();
    }
}

$dnsAllOk = true;
foreach ($report['dns'] as $dnsRow) {
    if (empty($dnsRow['ok'])) {
        $dnsAllOk = false;
    }
}
$ok = $dnsAllOk
    && $report['tcp']['ami']['ok']
    && $report['tcp']['ari']['ok']
    && $report['tcp']['websocket']['ok']
    && $report['ami']['ok']
    && $report['ari']['ok'];
$report['ok'] = $ok;

$redact = static function ($value) use (&$redact, $redactor) {
    if (is_array($value)) {
        foreach ($value as $k => $v) {
            $value[$k] = $redact($v);
        }
        return $value;
    }
    return is_string($value) ? $redactor($value) : $value;
};
$report = $redact($report);

if ($jsonOut) {
    echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
    exit($ok ? 0 : 1);
}

echo 'Proars CRM - Santral On Kontrol Raporu (salt okunur)' . PHP_EOL;
echo 'Zaman: ' . $report['time'] . PHP_EOL;
echo 'Sağlayıcı: ' . $report['provider'] . PHP_EOL;
echo 'Trunk: ' . ($report['trunk'] !== '' ? $report['trunk'] : '(boş)') . PHP_EOL;
echo 'DNS:' . PHP_EOL;
foreach ($report['dns'] as $row) {
    echo '  ' . $row['host'] . ' -> ' . (!empty($row['ok']) ? implode(', ', $row['ips']) : 'HATA: ' . $row['error']) . PHP_EOL;
}
echo 'TCP:' . PHP_EOL;
foreach (['ami' => 'AMI', 'ari' => 'ARI', 'websocket' => 'WebSocket'] as $key => $label) {
    $row = $report['tcp'][$key];
    $state = !empty($row['ok']) ? 'açık' : ((string)($row['kind'] ?? '') === 'timeout' ? 'zaman aşımı' : 'kapalı');
    echo '  ' . $label . ' ' . $row['host'] . ':' . $row['port'] . ($key === 'websocket' && !empty($row['tls']) ? ' (TLS)' : '') . ' -> '
        . $state . ($row['error'] ? ' (' . $row['error'] . ')' : '') . PHP_EOL;
}
if (!empty($report['network_block'])) {
    echo 'Ağ engeli: sağlayıcı ağı TCP bağlantılarını engelliyor (zaman aşımı/erişilemiyor); kimlik bilgileri bu yüzden denenmedi.' . PHP_EOL;
}
echo 'AMI girişi: ' . $report['ami']['host'] . ':' . $report['ami']['port'] . ' -> '
    . (!empty($report['ami']['ok']) ? 'başarılı' : 'başarısız' . ($report['ami']['error'] ? ' — ' . $report['ami']['error'] : '')) . PHP_EOL;
echo 'ARI isteği: ' . $report['ari']['url'] . ' -> '
    . (!empty($report['ari']['ok']) ? 'HTTP ' . $report['ari']['code'] : 'hata' . ($report['ari']['error'] ? ' — ' . $report['ari']['error'] : '')) . PHP_EOL;
foreach ($report['warnings'] as $warning) {
    echo 'Uyarı: ' . $warning . PHP_EOL;
}
echo 'Sonuç: ' . ($ok ? 'erişilebilir' : 'sorun var') . PHP_EOL;
exit($ok ? 0 : 1);
