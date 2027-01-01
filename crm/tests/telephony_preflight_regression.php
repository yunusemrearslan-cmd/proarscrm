<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - Santral salt okunur ön kontrol aracı regresyon testi
 *
 * Sahte AMI/ARI sunucularıyla telephony_preflight.php betiğini çalıştırır:
 *  - Sağlıklı yol: tüm erişim açıkken rapor ve çıkış kodu 0
 *  - Salt okunur istekler: AMI'de yalnız Login, ARI'de yalnız GET
 *  - Yalnız AMI kapalıyken doğru alan hata verir, ARI yine kontrol edilir
 *  - AMI authfail yanıtındaki kullanıcı ve şifre JSON ve metin çıktısında maskelenir
 *  - TCP zaman aşımı ağ engeli olarak raporlanır; dış zaman aşımı komutu sonlandırır
 *  - Ayarlar test sonunda geri yüklenir
 *
 * Test yalnız QA veritabanında çalışır.
 * Kullanım: php crm/tests/run_regression.php telephony_preflight
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}
require_once __DIR__ . '/../config/app.php';

$pass = 0; $fail = 0; $failures = [];
function pf_check(string $name, bool $cond, string $detail = ''): void {
    global $pass, $fail, $failures;
    if ($cond) { $pass++; echo "[PASS] {$name}\n"; }
    else { $fail++; $failures[] = $name . ($detail !== '' ? " — {$detail}" : ''); echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

$pdo = getDBConnection();
$script = dirname(__DIR__) . '/bin/telephony_preflight.php';
$fakeServer = __DIR__ . '/telephony_trunk_check_fake_server.php';
$tmpDir = sys_get_temp_dir();
$suffix = bin2hex(random_bytes(4));
$trunk = 'qa-pf-trunk-' . $suffix;
$amiUser = 'qa_pf_ami_' . $suffix;
$amiSecret = 'Qa@PF:Ami/Sec!ret#%&' . $suffix;
$ariUser = 'qa_pf_ari_' . $suffix;
$ariSecret = 'Qa@PF:Ari/Sec!ret#%&' . $suffix;
$trunkSecret = 'Qa@PF:Trunk/Sec!ret#%&' . $suffix;
$tmpFile = static fn(string $name): string => $tmpDir . DIRECTORY_SEPARATOR . 'qa_pf_' . $name . '_' . $suffix;
$healthyAmiOut = $tmpFile('ami.out');
$healthyAmiReady = $tmpFile('ami.ready');
$healthyAriOut = $tmpFile('ari.out');
$healthyAriReady = $tmpFile('ari.ready');
$authfailOut = $tmpFile('authfail.out');
$authfailReady = $tmpFile('authfail.ready');
$hangScript = $tmpFile('hang.php');
$cleanupFiles = [$healthyAmiOut, $healthyAmiReady, $healthyAriOut, $healthyAriReady, $authfailOut, $authfailReady, $hangScript];

$pickPort = static function (): int {
    $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!$sock) {
        throw new RuntimeException('Boş port bulunamadı: ' . $errstr);
    }
    $name = (string)stream_socket_get_name($sock, false);
    fclose($sock);
    return (int)substr($name, strrpos($name, ':') + 1);
};
$usedPorts = [];
$pickUniquePort = static function () use (&$usedPorts, $pickPort): int {
    do {
        $port = $pickPort();
    } while (in_array($port, $usedPorts, true));
    $usedPorts[] = $port;
    return $port;
};
$closedPort = $pickUniquePort();
// Fake servers bind port 0 and report the chosen port via ready file.
$amiPort = 0;
$ariPort = 0;
$authfailPort = 0;

$runPreflight = static function (array $args, ?string $scriptPath = null) use ($script): array {
    $runner = $scriptPath ?? $script;
    $outFile = tempnam(sys_get_temp_dir(), 'qa_pf_run_');
    $proc = proc_open(
        array_merge([PHP_BINARY, $runner], $args),
        [0 => ['pipe', 'r'], 1 => ['file', $outFile, 'w'], 2 => ['file', $outFile, 'a']],
        $pipes,
        dirname(__DIR__, 2)
    );
    if (!is_resource($proc)) {
        @unlink($outFile);
        return ['exit' => 127, 'output' => ''];
    }
    fclose($pipes[0]);
    $exit = 124;
    $deadline = microtime(true) + 20.0;
    while (microtime(true) < $deadline) {
        $st = proc_get_status($proc);
        if (!$st['running']) {
            $exit = (int)$st['exitcode'];
            break;
        }
        usleep(50000);
    }
    if ($exit === 124) {
        proc_terminate($proc, 9);
    }
    proc_close($proc);
    $output = (string)@file_get_contents($outFile);
    @unlink($outFile);
    return ['exit' => $exit, 'output' => $output];
};

$savedSettings = [];
$servers = [];
$serverPipes = [];

$startFake = static function (string $kind, int $port, string $out, string $ready, array $extra = []) use ($fakeServer, &$servers, &$serverPipes): void {
    @unlink($out);
    @unlink($ready);
    $pipes = [];
    $proc = proc_open(
        array_merge([PHP_BINARY, $fakeServer, $kind, (string)$port, $out, $ready], $extra),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        dirname(__DIR__, 2)
    );
    if (is_resource($proc)) {
        @fclose($pipes[0]);
        $pipes[0] = null;
    }
    $servers[] = $proc;
    $serverPipes[] = $pipes;
};

$stopServers = static function () use (&$servers, &$serverPipes): void {
    foreach ($servers as $i => $proc) {
        if (!is_resource($proc)) { continue; }
        foreach ($serverPipes[$i] ?? [] as $pipe) {
            if (is_resource($pipe)) { @fclose($pipe); }
        }
        if (proc_get_status($proc)['running']) { proc_terminate($proc); }
        $deadline = microtime(true) + 3.0;
        while (microtime(true) < $deadline && proc_get_status($proc)['running']) { usleep(50000); }
        if (proc_get_status($proc)['running']) { proc_terminate($proc, 9); }
        proc_close($proc);
    }
    $servers = [];
    $serverPipes = [];
};

$cleanup = static function () use ($stopServers, &$savedSettings, $pdo, $cleanupFiles): bool {
    static $done = false;
    if ($done) { return true; }
    $done = true;
    $stopServers();
    foreach ($cleanupFiles as $file) {
        if (is_file($file)) { @unlink($file); }
    }
    try {
        $upd = $pdo->prepare('UPDATE settings SET setting_value = ?, setting_group = ? WHERE setting_key = ?');
        $del = $pdo->prepare('DELETE FROM settings WHERE setting_key = ?');
        $verify = $pdo->prepare('SELECT setting_value, setting_group FROM settings WHERE setting_key = ?');
        $ok = true;
        foreach ($savedSettings as $key => $row) {
            if (is_array($row)) {
                $upd->execute([(string)($row['setting_value'] ?? ''), (string)($row['setting_group'] ?? 'general'), $key]);
            } else {
                $del->execute([$key]);
            }
            $verify->execute([$key]);
            $now = $verify->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                if (!is_array($now) || (string)($now['setting_value'] ?? '') !== (string)($row['setting_value'] ?? '')
                    || (string)($now['setting_group'] ?? '') !== (string)($row['setting_group'] ?? '')) {
                    $ok = false;
                }
            } elseif ($now !== false) {
                $ok = false;
            }
        }
        return $ok;
    } catch (Throwable $e) {
        fwrite(STDERR, 'Ayar geri yükleme hatası: ' . $e->getMessage() . "\n");
        return false;
    }
};

$maskedOutput = static function (array $run, string $expected) use ($amiUser, $amiSecret): bool {
    return $run['exit'] === 1
        && str_contains($run['output'], $expected)
        && substr_count($run['output'], '[gizli]') >= 2
        && !str_contains($run['output'], $amiUser)
        && !str_contains($run['output'], $amiSecret);
};

register_shutdown_function($cleanup);

$cleanupOk = null;
try {
    pf_check('Ön kontrol betiği ve sahte sunucu dosyası bulunur', is_file($script) && is_file($fakeServer));

    $sel = $pdo->prepare('SELECT setting_value, setting_group FROM settings WHERE setting_key = ?');
    $upsert = $pdo->prepare("INSERT INTO settings (setting_key, setting_value, setting_group, updated_at) VALUES (?, ?, 'telephony', NOW()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), setting_group = 'telephony', updated_at = NOW()");
    $setSetting = static function (string $key, string $value) use ($sel, $upsert, &$savedSettings): void {
        $sel->execute([$key]);
        $row = $sel->fetch(PDO::FETCH_ASSOC);
        if (!array_key_exists($key, $savedSettings)) {
            $savedSettings[$key] = $row !== false ? $row : null;
        }
        $upsert->execute([$key, $value]);
    };
    $startFake('ami', 0, $healthyAmiOut, $healthyAmiReady, [$trunk, $amiSecret]);
    $startFake('ari', 0, $healthyAriOut, $healthyAriReady, [$trunk]);
    $startFake('ami', 0, $authfailOut, $authfailReady, [$trunk, $amiSecret, 'authfail']);
    $waitReady = static function (string $file): bool {
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            clearstatcache(true, $file);
            if (is_file($file)) {
                $v = trim((string)@file_get_contents($file));
                if ($v !== '' && $v !== 'ready' && ctype_digit($v)) { return true; }
                if ($v === 'ready') { return true; }
            }
            usleep(50000);
        }
        return false;
    };
    pf_check('Sahte AMI, ARI ve authfail sunucuları başlatıldı',
        $waitReady($healthyAmiReady) && $waitReady($healthyAriReady) && $waitReady($authfailReady));

    // Read chosen ports from ready files.
    $amiPort = (int)trim((string)@file_get_contents($healthyAmiReady));
    $ariPort = (int)trim((string)@file_get_contents($healthyAriReady));
    $authfailPort = (int)trim((string)@file_get_contents($authfailReady));

    $settingValues = [
        'telephony_provider' => 'asterisk',
        'telephony_enabled' => '1',
        'telephony_ami_host' => '127.0.0.1',
        'telephony_ami_port' => (string)$amiPort,
        'telephony_ami_user' => $amiUser,
        'telephony_ami_secret' => secretEncrypt($amiSecret),
        'telephony_ari_url' => 'http://127.0.0.1:' . $ariPort,
        'telephony_ari_user' => $ariUser,
        'telephony_ari_secret' => secretEncrypt($ariSecret),
        'telephony_ws_url' => 'ws://127.0.0.1:' . $amiPort . '/ws',
        'telephony_trunk_name' => $trunk,
        'telephony_trunk_host' => '127.0.0.1',
        'telephony_trunk_user' => 'qa_pf_trunk_user',
        'telephony_trunk_secret' => secretEncrypt($trunkSecret),
        'telephony_trunk_prefix' => '9',
    ];
    foreach ($settingValues as $key => $value) {
        $setSetting($key, $value);
    }

    // 1) Sağlıklı yol: tüm erişim açık.
    $healthyRun = $runPreflight(['--json', '--timeout=2']);
    $healthyReport = json_decode($healthyRun['output'], true);
    $dnsOk = is_array($healthyReport) && !empty($healthyReport['dns']);
    foreach (($healthyReport['dns'] ?? []) as $dnsRow) {
        if (empty($dnsRow['ok'])) { $dnsOk = false; }
    }
    pf_check('Tüm erişim açıkken ön kontrol 0 döner ve tüm alanlar sağlıklıdır',
        $healthyRun['exit'] === 0 && is_array($healthyReport) && !empty($healthyReport['ok'])
        && $dnsOk
        && !empty($healthyReport['tcp']['ami']['ok'])
        && !empty($healthyReport['tcp']['ari']['ok'])
        && !empty($healthyReport['tcp']['websocket']['ok'])
        && !empty($healthyReport['ami']['ok'])
        && !empty($healthyReport['ari']['ok'])
        && (int)($healthyReport['ari']['code'] ?? 0) === 200,
        'exit=' . $healthyRun['exit'] . ' out=' . substr($healthyRun['output'], 0, 900));

    // 2) Salt okunur istekler.
    usleep(150000);
    $amiRequests = is_file($healthyAmiOut) ? (string)@file_get_contents($healthyAmiOut) : '';
    $ariRequests = is_file($healthyAriOut) ? (string)@file_get_contents($healthyAriOut) : '';
    pf_check('AMI tarafında yalnız Login isteği gönderilir',
        str_contains($amiRequests, 'Action: Login')
        && !str_contains($amiRequests, 'Action: Originate')
        && !str_contains($amiRequests, 'PJSIPShow')
        && !str_contains($amiRequests, 'Action: UpdateConfig'),
        'istek=' . substr($amiRequests, 0, 400));
    pf_check('ARI tarafında yalnız GET isteği gönderilir',
        str_contains($ariRequests, 'GET /ari/endpoints/PJSIP/' . rawurlencode($trunk) . ' HTTP/')
        && !preg_match('/^(POST|PUT|DELETE|PATCH) /m', $ariRequests),
        'istek=' . substr($ariRequests, 0, 400));

    // 3) Yalnız AMI kapalı.
    $setSetting('telephony_ami_port', (string)$closedPort);
    $closedRun = $runPreflight(['--json', '--timeout=2']);
    $closedReport = json_decode($closedRun['output'], true);
    pf_check('Yalnız AMI kapalıyken doğru alan hata verir, ARI yine kontrol edilir',
        $closedRun['exit'] === 1 && is_array($closedReport) && empty($closedReport['ok'])
        && empty($closedReport['tcp']['ami']['ok'])
        && empty($closedReport['ami']['ok'])
        && !empty($closedReport['ari']['ok']),
        'exit=' . $closedRun['exit'] . ' out=' . substr($closedRun['output'], 0, 900));
    $closedTextRun = $runPreflight(['--timeout=2']);
    pf_check('Metin raporu AMI hatasını ve sonucu gösterir',
        $closedTextRun['exit'] === 1
        && str_contains($closedTextRun['output'], 'Proars CRM - Santral On Kontrol Raporu (salt okunur)')
        && (str_contains($closedTextRun['output'], 'AMI 127.0.0.1:' . $closedPort . ' -> kapalı')
            || str_contains($closedTextRun['output'], 'AMI 127.0.0.1:' . $closedPort . ' -> zaman aşımı'))
        && str_contains($closedTextRun['output'], 'Sonuç: sorun var')
        && !str_contains($closedTextRun['output'], $amiSecret)
        && !str_contains($closedTextRun['output'], $ariSecret),
        'exit=' . $closedTextRun['exit'] . ' out=' . substr($closedTextRun['output'], 0, 900));

    // 4) AMI authfail: kullanıcı ve şifre JSON ve metin çıktısında maskelenir.
    $setSetting('telephony_ami_port', (string)$authfailPort);
    $authJsonRun = $runPreflight(['--json', '--timeout=2']);
    $authJsonReport = json_decode($authJsonRun['output'], true);
    $authJsonError = is_array($authJsonReport) ? (string)($authJsonReport['ami']['error'] ?? '') : '';
    pf_check('AMI authfail yanıtında kullanıcı ve şifre JSON çıktısında maskelenir',
        $maskedOutput($authJsonRun, 'AMI girişi başarısız')
        && is_array($authJsonReport)
        && empty($authJsonReport['ami']['ok'])
        && str_contains($authJsonError, 'AMI girişi başarısız'),
        'exit=' . $authJsonRun['exit'] . ' out=' . substr($authJsonRun['output'], 0, 900));

    $authTextRun = $runPreflight(['--timeout=2']);
    pf_check('AMI authfail yanıtında kullanıcı ve şifre metin (uyarı) çıktısında maskelenir',
        $maskedOutput($authTextRun, 'AMI girişi: 127.0.0.1:' . $authfailPort . ' -> başarısız'),
        'exit=' . $authTextRun['exit'] . ' out=' . substr($authTextRun['output'], 0, 900));

    // 5) TCP zaman aşımı: sağlayıcı ağı engeli, kimlik hatası değil.
    $setSetting('telephony_ami_host', '10.255.255.1');
    $setSetting('telephony_ami_port', '5038');
    $setSetting('telephony_ari_url', 'http://10.255.255.1:8088');
    $timeoutRun = $runPreflight(['--json', '--timeout=2']);
    $timeoutReport = json_decode($timeoutRun['output'], true);
    $timeoutAmiError = is_array($timeoutReport) ? (string)($timeoutReport['ami']['error'] ?? '') : '';
    $timeoutAriError = is_array($timeoutReport) ? (string)($timeoutReport['ari']['error'] ?? '') : '';
    $networkKind = is_array($timeoutReport) ? (string)($timeoutReport['tcp']['ami']['kind'] ?? '') : '';
    pf_check('TCP zaman aşımı sağlayıcı ağı engeli olarak raporlanır',
        $timeoutRun['exit'] === 1 && is_array($timeoutReport)
        && $networkKind === 'timeout'
        && !empty($timeoutReport['network_block'])
        && empty($timeoutReport['tcp']['ami']['ok'])
        && str_contains($timeoutAmiError, 'Ağ engeli')
        && str_contains($timeoutAmiError, 'kimlik bilgileri denenmedi')
        && str_contains($timeoutAriError, 'Ağ engeli')
        && str_contains($timeoutAriError, 'kimlik bilgileri denenmedi')
        && !str_contains($timeoutAmiError, 'başarısız')
        && !empty($timeoutReport['tcp']['websocket']['ok']),
        'exit=' . $timeoutRun['exit'] . ' kind=' . $networkKind . ' out=' . substr($timeoutRun['output'], 0, 900));
    $timeoutTextRun = $runPreflight(['--timeout=2']);
    pf_check('Metin raporda zaman aşımı ağ engeli ayrı gösterilir',
        $timeoutTextRun['exit'] === 1
        && str_contains($timeoutTextRun['output'], 'zaman aşımı')
        && str_contains($timeoutTextRun['output'], 'Ağ engeli: sağlayıcı ağı TCP bağlantılarını engelliyor')
        && !str_contains($timeoutTextRun['output'], $amiSecret)
        && !str_contains($timeoutTextRun['output'], $ariSecret),
        'exit=' . $timeoutTextRun['exit'] . ' out=' . substr($timeoutTextRun['output'], 0, 900));

    // 6) Dış zaman aşımı takılan komutu sonlandırır.
    file_put_contents($hangScript, "<?php\nrequire_once " . var_export(dirname(__DIR__) . '/includes/cli_timeout.php', true) . ";\ncliRunWithOuterTimeout('Test kontolu', 1.0, 'test_timeout');\nsleep(30);\nexit(0);\n");
    $startedAt = microtime(true);
    $hangRun = $runPreflight(['--outer-timeout=1'], $hangScript);
    $hangElapsed = microtime(true) - $startedAt;
    pf_check('Dış zaman aşımı takılan komutu sonlandırır ve 124 döner',
        $hangRun['exit'] === 124
        && $hangElapsed < 10.0
        && str_contains($hangRun['output'], 'dis zaman asimi')
        && str_contains($hangRun['output'], 'Kod: test_timeout'),
        'exit=' . $hangRun['exit'] . ' elapsed=' . round($hangElapsed, 2) . ' out=' . $hangRun['output']);
} catch (Throwable $e) {
    pf_check('Test istisnası', false, $e->getMessage());
} finally {
    $cleanupOk = $cleanup();
}
pf_check('Ayarlar test öncesi haline geri yüklendi', $cleanupOk === true);

echo "\nSonuç: {$pass} geçti, {$fail} başarısız.\n";
if ($fail > 0) {
    echo 'Başarısız: ' . implode(', ', $failures) . "\n";
    exit(1);
}
exit(0);
