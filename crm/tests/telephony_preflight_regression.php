<?php
/**
 * Proars CRM - Santral salt okunur ön kontrol aracı regresyon testi
 *
 * Sahte AMI/ARI sunucularıyla telephony_preflight.php betiğini çalıştırır:
 *  - Sağlıklı yol: tüm erişim açıkken rapor ve çıkış kodu 0
 *  - Salt okunur istekler: AMI'de yalnız Login, ARI'de yalnız GET
 *  - Yalnız AMI kapalıyken doğru alan hata verir, ARI yine kontrol edilir
 *  - AMI authfail yanıtındaki kullanıcı ve şifre JSON ve metin uyarı çıktısında maskelenir
 *  - TCP zaman aşımı sağlayıcı ağı engeli olarak raporlanır; kimlik hatasıyla karışmaz
 *  - Araç salt okunurdur: AMI'de yalnız Login, ARI'de yalnız GET isteği gönderir
 *  - Ayarlar test sonunda geri yüklenir ve doğrulanır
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
$settingKeys = [
    'telephony_provider', 'telephony_enabled', 'telephony_ami_host', 'telephony_ami_port',
    'telephony_ami_user', 'telephony_ami_secret', 'telephony_ari_url', 'telephony_ari_user',
    'telephony_ari_secret', 'telephony_ws_url', 'telephony_trunk_name', 'telephony_trunk_host',
    'telephony_trunk_user', 'telephony_trunk_secret', 'telephony_trunk_prefix',
];
$savedSettings = [];
$amiProc = null; $ariProc = null; $authfailProc = null; $amiPipes = []; $ariPipes = []; $authfailPipes = [];
$amiOut = $tmpDir . DIRECTORY_SEPARATOR . 'qa_pf_ami_' . $suffix . '.out';
$ariOut = $tmpDir . DIRECTORY_SEPARATOR . 'qa_pf_ari_' . $suffix . '.out';
$authfailOut = $tmpDir . DIRECTORY_SEPARATOR . 'qa_pf_authfail_' . $suffix . '.out';
$amiReady = $tmpDir . DIRECTORY_SEPARATOR . 'qa_pf_ami_' . $suffix . '.ready';
$ariReady = $tmpDir . DIRECTORY_SEPARATOR . 'qa_pf_ari_' . $suffix . '.ready';
$authfailReady = $tmpDir . DIRECTORY_SEPARATOR . 'qa_pf_authfail_' . $suffix . '.ready';

$pickPort = static function (): int {
    $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!$sock) {
        throw new RuntimeException('Boş port bulunamadı: ' . $errstr);
    }
    $name = (string)stream_socket_get_name($sock, false);
    fclose($sock);
    return (int)substr($name, strrpos($name, ':') + 1);
};
$closedPort = $pickPort();
$amiPort = $pickPort();
do { $ariPort = $pickPort(); } while ($ariPort === $amiPort || $ariPort === $closedPort);
do { $authfailPort = $pickPort(); } while (in_array($authfailPort, [$amiPort, $ariPort, $closedPort], true));

$stopProc = static function (&$proc, array &$pipes): void {
    if (is_resource($proc)) {
        foreach ($pipes as $p) { if (is_resource($p)) { @fclose($p); } }
        $st = proc_get_status($proc);
        if ($st['running']) { proc_terminate($proc); }
        $deadline = microtime(true) + 3.0;
        while (microtime(true) < $deadline && proc_get_status($proc)['running']) { usleep(50000); }
        if (proc_get_status($proc)['running']) { proc_terminate($proc, 9); }
        proc_close($proc);
    }
    $proc = null;
    $pipes = [];
};
$closedPort = $pickUniquePort();
$amiPort = $pickUniquePort();
$ariPort = $pickUniquePort();
$authfailPort = $pickUniquePort();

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

$cleanup = static function () use ($pdo, &$savedSettings, &$amiProc, &$ariProc, &$authfailProc, &$amiPipes, &$ariPipes, &$authfailPipes, $stopProc, $amiOut, $ariOut, $authfailOut, $amiReady, $ariReady, $authfailReady): bool {
    static $done = false;
    if ($done) { return true; }
    $done = true;
    $stopProc($amiProc, $amiPipes);
    $stopProc($ariProc, $ariPipes);
    $stopProc($authfailProc, $authfailPipes);
    foreach ([$amiOut, $ariOut, $authfailOut, $amiReady, $ariReady, $authfailReady] as $file) {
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
    foreach ($settingValues as $key => $value) {
        $setSetting($key, $value);
    }

    $startFake('ami', $amiPort, $healthyAmiOut, $healthyAmiReady, [$trunk, $amiSecret]);
    $startFake('ari', $ariPort, $healthyAriOut, $healthyAriReady, [$trunk]);
    $startFake('ami', $authfailPort, $authfailOut, $authfailReady, [$trunk, $amiSecret, 'authfail']);
    $waitReady = static function (string $file): bool {
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            clearstatcache(true, $file);
            if (is_file($file)) { return trim((string)@file_get_contents($file)) === 'ready'; }
            usleep(50000);
        }
        return false;
    };
    pf_check('Sahte AMI, ARI ve authfail sunucuları başlatıldı',
        $waitReady($healthyAmiReady) && $waitReady($healthyAriReady) && $waitReady($authfailReady));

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
        $textRun['exit'] === 1
        && str_contains($textRun['output'], 'Proars CRM - Santral On Kontrol Raporu (salt okunur)')
        && (str_contains($textRun['output'], 'AMI 127.0.0.1:' . $closedPort . ' -> kapalı')
            || str_contains($textRun['output'], 'AMI 127.0.0.1:' . $closedPort . ' -> zaman aşımı'))
        && str_contains($textRun['output'], 'Sonuç: sorun var')
        && !str_contains($textRun['output'], $amiSecret)
        && !str_contains($textRun['output'], $ariSecret),
        'exit=' . $textRun['exit'] . ' out=' . substr($textRun['output'], 0, 900));

    // 3) AMI authfail: kullanıcı ve şifre yanıtta geri yansır, raporda maskelenir.
    @unlink($authfailOut); @unlink($authfailReady);
    $authfailProc = proc_open([PHP_BINARY, $fakeServer, 'ami', (string)$authfailPort, $authfailOut, $authfailReady, $trunk, $amiSecret, 'authfail'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $authfailPipes, dirname(__DIR__, 2));
    if (is_resource($authfailProc)) { fclose($authfailPipes[0]); $authfailPipes[0] = null; }
    pf_check('Sahte AMI authfail sunucusu başlatıldı', $waitReady($authfailReady));
    $upsert->execute(['telephony_ami_port', (string)$authfailPort]);
    $authJsonRun = $runPreflight(['--json', '--timeout=2']);
    $authJsonReport = json_decode($authJsonRun['output'], true);
    $authJsonError = is_array($authJsonReport) ? (string)($authJsonReport['ami']['error'] ?? '') : '';
    pf_check('AMI authfail yanıtında kullanıcı ve şifre JSON çıktısında maskelenir',
        $authJsonRun['exit'] === 1 && is_array($authJsonReport)
        && empty($authJsonReport['ami']['ok'])
        && str_contains($authJsonError, 'AMI girişi başarısız')
        && substr_count($authJsonError, '[gizli]') >= 2
        && !str_contains($authJsonRun['output'], $amiUser)
        && !str_contains($authJsonRun['output'], $amiSecret),
        'exit=' . $authJsonRun['exit'] . ' out=' . substr($authJsonRun['output'], 0, 900));
    $authTextRun = $runPreflight(['--timeout=2']);
    pf_check('AMI authfail yanıtında kullanıcı ve şifre metin uyarı çıktısında maskelenir',
        $authTextRun['exit'] === 1
        && str_contains($authTextRun['output'], 'AMI girişi: 127.0.0.1:' . $authfailPort . ' -> başarısız')
        && str_contains($authTextRun['output'], '[gizli]')
        && substr_count($authTextRun['output'], '[gizli]') >= 2
        && !str_contains($authTextRun['output'], $amiUser)
        && !str_contains($authTextRun['output'], $amiSecret),
        'exit=' . $authTextRun['exit'] . ' out=' . substr($authTextRun['output'], 0, 900));
    // 4) TCP zaman aşımı: sağlayıcı ağı engeli, kimlik hatası değil.
    $upsert->execute(['telephony_ami_host', '10.255.255.1']);
    $upsert->execute(['telephony_ami_port', '5038']);
    $upsert->execute(['telephony_ari_url', 'http://10.255.255.1:8088']);
    $timeoutRun = $runPreflight(['--json', '--timeout=1']);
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
    $timeoutTextRun = $runPreflight(['--timeout=1']);
    pf_check('Metin raporda zaman aşımı ağ engeli ayrı gösterilir',
        $timeoutTextRun['exit'] === 1
        && str_contains($timeoutTextRun['output'], 'zaman aşımı')
        && str_contains($timeoutTextRun['output'], 'Ağ engeli: sağlayıcı ağı TCP bağlantılarını engelliyor')
        && !str_contains($timeoutTextRun['output'], $amiSecret)
        && !str_contains($timeoutTextRun['output'], $ariSecret),
        'exit=' . $timeoutTextRun['exit'] . ' out=' . substr($timeoutTextRun['output'], 0, 900));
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
