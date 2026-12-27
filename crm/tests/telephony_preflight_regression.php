<?php
/**
 * Proars CRM - Santral salt okunur ön kontrol aracı regresyon testi
 *
 * Sahte AMI/ARI sunucularıyla telephony_preflight.php betiğini çalıştırır:
 *  - Tüm erişim açıkken rapor ve çıkış kodu 0; gizli bilgiler maskeli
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
    if (!$sock) { throw new RuntimeException('Boş port bulunamadı: ' . $errstr); }
    $name = (string)stream_socket_get_name($sock, false);
    fclose($sock);
    $parts = explode(':', $name);
    return (int)end($parts);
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

$runPreflight = static function (array $args) use ($script): array {
    $outFile = tempnam(sys_get_temp_dir(), 'qa_pf_run_');
    $proc = proc_open(array_merge([PHP_BINARY, $script], $args), [0 => ['pipe', 'r'], 1 => ['file', $outFile, 'w'], 2 => ['file', $outFile, 'a']], $pipes, dirname(__DIR__, 2));
    if (!is_resource($proc)) { @unlink($outFile); return ['exit' => 127, 'output' => '']; }
    fclose($pipes[0]);
    $exit = 124;
    $deadline = microtime(true) + 20.0;
    while (microtime(true) < $deadline) {
        $st = proc_get_status($proc);
        if (!$st['running']) { $exit = (int)$st['exitcode']; break; }
        usleep(50000);
    }
    if ($exit === 124) { proc_terminate($proc, 9); }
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
    $ok = true;
    try {
        $upd = $pdo->prepare('UPDATE settings SET setting_value = ?, setting_group = ? WHERE setting_key = ?');
        $del = $pdo->prepare('DELETE FROM settings WHERE setting_key = ?');
        foreach ($savedSettings as $key => $row) {
            if (is_array($row)) {
                $upd->execute([(string)($row['setting_value'] ?? ''), (string)($row['setting_group'] ?? 'general'), $key]);
            } else {
                $del->execute([$key]);
            }
        }
        $check = $pdo->prepare('SELECT setting_value, setting_group FROM settings WHERE setting_key = ?');
        foreach ($savedSettings as $key => $row) {
            $check->execute([$key]);
            $now = $check->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                if (!is_array($now) || (string)($now['setting_value'] ?? '') !== (string)($row['setting_value'] ?? '')
                    || (string)($now['setting_group'] ?? '') !== (string)($row['setting_group'] ?? '')) {
                    $ok = false;
                }
            } elseif ($now !== false) {
                $ok = false;
            }
        }
    } catch (Throwable $e) {
        $ok = false;
        fwrite(STDERR, 'Ayar geri yükleme hatası: ' . $e->getMessage() . "\n");
    }
    return $ok;
};
register_shutdown_function($cleanup);

$cleanupOk = null;
try {
    pf_check('Ön kontrol betiği ve sahte sunucu dosyası bulunur', is_file($script) && is_file($fakeServer));

    $sel = $pdo->prepare('SELECT setting_value, setting_group FROM settings WHERE setting_key = ?');
    $upsert = $pdo->prepare("INSERT INTO settings (setting_key, setting_value, setting_group, updated_at) VALUES (?, ?, 'telephony', NOW()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), setting_group = 'telephony', updated_at = NOW()");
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
        $sel->execute([$key]);
        $row = $sel->fetch(PDO::FETCH_ASSOC);
        $savedSettings[$key] = $row !== false ? $row : null;
        $upsert->execute([$key, $value]);
    }

    @unlink($amiOut); @unlink($ariOut); @unlink($amiReady); @unlink($ariReady);
    $amiProc = proc_open([PHP_BINARY, $fakeServer, 'ami', (string)$amiPort, $amiOut, $amiReady, $trunk, $amiSecret], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $amiPipes, dirname(__DIR__, 2));
    $ariProc = proc_open([PHP_BINARY, $fakeServer, 'ari', (string)$ariPort, $ariOut, $ariReady, $trunk], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $ariPipes, dirname(__DIR__, 2));
    if (is_resource($amiProc)) { fclose($amiPipes[0]); $amiPipes[0] = null; }
    if (is_resource($ariProc)) { fclose($ariPipes[0]); $ariPipes[0] = null; }
    $waitReady = static function (string $file): bool {
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            clearstatcache(true, $file);
            if (is_file($file)) { return trim((string)@file_get_contents($file)) === 'ready'; }
            usleep(50000);
        }
        return false;
    };
    pf_check('Sahte AMI ve ARI sunucuları başlatıldı', $waitReady($amiReady) && $waitReady($ariReady));

    // 1) Tüm erişim açık.
    $run = $runPreflight(['--json', '--timeout=2']);
    $report = json_decode($run['output'], true);
    $dnsAllOk = is_array($report) && !empty($report['dns']);
    foreach (($report['dns'] ?? []) as $dnsRow) {
        if (empty($dnsRow['ok'])) { $dnsAllOk = false; }
    }
    pf_check('Tüm erişim açıkken ön kontrol 0 döner ve tüm alanlar sağlıklıdır',
        $run['exit'] === 0 && is_array($report) && !empty($report['ok'])
        && $dnsAllOk
        && !empty($report['tcp']['ami']['ok'])
        && !empty($report['tcp']['ari']['ok'])
        && !empty($report['tcp']['websocket']['ok'])
        && !empty($report['ami']['ok'])
        && !empty($report['ari']['ok'])
        && (int)($report['ari']['code'] ?? 0) === 200,
        'exit=' . $run['exit'] . ' out=' . substr($run['output'], 0, 900));
    pf_check('Ön kontrol raporunda gizli bilgiler maskelenir',
        is_array($report)
        && !str_contains($run['output'], $amiSecret)
        && !str_contains($run['output'], $ariSecret)
        && !str_contains($run['output'], $trunkSecret),
        substr($run['output'], 0, 600));

    // Salt okunur istek kontrolü.
    usleep(100000);
    $amiRequests = is_file($amiOut) ? (string)@file_get_contents($amiOut) : '';
    $ariRequests = is_file($ariOut) ? (string)@file_get_contents($ariOut) : '';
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

    // 2) Yalnız AMI kapalı.
    $upsert->execute(['telephony_ami_port', (string)$closedPort]);
    $run2 = $runPreflight(['--json', '--timeout=2']);
    $report2 = json_decode($run2['output'], true);
    pf_check('Yalnız AMI kapalıyken doğru alan hata verir, ARI yine kontrol edilir',
        $run2['exit'] === 1 && is_array($report2) && empty($report2['ok'])
        && empty($report2['tcp']['ami']['ok'])
        && empty($report2['ami']['ok'])
        && !empty($report2['ari']['ok']),
        'exit=' . $run2['exit'] . ' out=' . substr($run2['output'], 0, 900));
    $textRun = $runPreflight(['--timeout=2']);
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
