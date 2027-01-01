<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - Santral trunk kontrol betiği regresyon testi
 *
 * Sahte AMI (TCP) ve sahte ARI (HTTP) sunucularıyla telephony_trunk_check.php
 * betiğini uçtan uca çalıştırır; JSON ve metin raporunu, AMI/ARI isteklerini,
 * trunk/endpoint/kayıt/kişi alanlarını ve şifrelerin maskelenmesini doğrular.
 * Kullanım: php crm/tests/run_regression.php telephony_trunk_check
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}
require_once __DIR__ . '/../config/app.php';
$pdo = getDBConnection();

$pass = 0;
$fail = 0;
$failures = [];
function tc_check(string $name, bool $condition, string $detail = ''): void
{
    global $pass, $fail, $failures;
    if ($condition) {
        $pass++;
        echo "[PASS] {$name}\n";
    } else {
        $fail++;
        $failures[] = $name . ($detail !== '' ? ' — ' . $detail : '');
        echo "[FAIL] {$name}" . ($detail !== '' ? ' — ' . $detail : '') . "\n";
    }
}

$suffix = bin2hex(random_bytes(4));
$trunk = 'qa-trunk-' . $suffix;
$amiUser = 'qa_ami_' . $suffix;
$amiSecret = 'Qa@mi:S/e!cr#et%&?' . $suffix;
$ariUser = 'qa_ari_' . $suffix;
$ariSecret = 'Qa@ri:S/e!cr#et%&?' . $suffix;
$trunkSecret = 'Qa@Trunk:S/e!cr#et%&?' . $suffix;
$script = dirname(__DIR__) . '/bin/telephony_trunk_check.php';
$fakeServer = __DIR__ . '/telephony_trunk_check_fake_server.php';
$readyAmi = sys_get_temp_dir() . '/qa_sp_ami_ready_' . $suffix;
$readyAri = sys_get_temp_dir() . '/qa_sp_ari_ready_' . $suffix;
$outAmi = sys_get_temp_dir() . '/qa_sp_ami_out_' . $suffix;
$outAri = sys_get_temp_dir() . '/qa_sp_ari_out_' . $suffix;
$amiProc = null;
$ariProc = null;
$amiPipes = [];
$ariPipes = [];
$savedSettings = [];

$pickPort = static function (): int {
    $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!$sock) {
        throw new RuntimeException('Boş port bulunamadı: ' . $errstr);
    }
    $name = (string)stream_socket_get_name($sock, false);
    fclose($sock);
    $parts = explode(':', $name);
    return (int)end($parts);
};

// Fake servers bind port 0 and report the chosen port via ready file.
$amiPort = 0;
$ariPort = 0;

$stopProcess = static function (&$proc, array &$pipes): void {
    if (is_resource($proc)) {
        foreach ($pipes as $p) {
            if (is_resource($p)) { @fclose($p); }
        }
        $st = proc_get_status($proc);
        if ($st['running']) {
            proc_terminate($proc);
            $deadline = microtime(true) + 3.0;
            while (microtime(true) < $deadline && proc_get_status($proc)['running']) {
                usleep(50000);
            }
            if (proc_get_status($proc)['running']) {
                proc_terminate($proc, 9);
            }
        }
        proc_close($proc);
    }
    $proc = null;
    $pipes = [];
};

$cleanup = static function () use (
    &$amiProc, &$ariProc, &$amiPipes, &$ariPipes, &$savedSettings, $pdo,
    $readyAmi, $readyAri, $outAmi, $outAri, $stopProcess
): bool {
    static $done = false;
    if ($done) { return true; }
    $done = true;
    $stopProcess($amiProc, $amiPipes);
    $stopProcess($ariProc, $ariPipes);
    foreach ([$readyAmi, $readyAri, $outAmi, $outAri] as $file) {
        if (is_file($file)) { @unlink($file); }
    }
    $restoreOk = true;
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
                    $restoreOk = false;
                }
            } elseif ($now !== false) {
                $restoreOk = false;
            }
        }
    } catch (Throwable $e) {
        $restoreOk = false;
        fwrite(STDERR, 'Ayar geri yükleme hatası: ' . $e->getMessage() . "\n");
    }
    return $restoreOk;
};
register_shutdown_function($cleanup);

$waitReady = static function (string $file): string {
    $deadline = microtime(true) + 5.0;
    while (microtime(true) < $deadline) {
        clearstatcache(true, $file);
        if (is_file($file)) {
            $text = trim((string)@file_get_contents($file));
            if ($text !== '') { return $text; }
        }
        usleep(50000);
    }
    return '';
};

$runCheck = static function (array $args) use ($script): array {
    $outFile = tempnam(sys_get_temp_dir(), 'qa_trunk_check_');
    if ($outFile === false) {
        throw new RuntimeException('Geçici çıktı dosyası oluşturulamadı.');
    }
    $cmd = array_merge([PHP_BINARY, $script], $args);
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $outFile, 'w'], 2 => ['file', $outFile, 'a']], $pipes, dirname(__DIR__, 2));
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

$cleanupOk = null;
try {
    tc_check('Trunk kontrol betiği ve sahte sunucu dosyası bulunur', is_file($script) && is_file($fakeServer));

    // Sahte AMI ve ARI sunucularını başlat (port 0 -> OS seçer).
    $amiProc = proc_open(
        [PHP_BINARY, $fakeServer, 'ami', '0', $outAmi, $readyAmi, $trunk, $amiSecret],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $amiPipes,
        dirname(__DIR__, 2)
    );
    $ariProc = proc_open(
        [PHP_BINARY, $fakeServer, 'ari', '0', $outAri, $readyAri, $trunk],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $ariPipes,
        dirname(__DIR__, 2)
    );
    if (is_resource($amiProc)) { fclose($amiPipes[0]); $amiPipes[0] = null; }
    if (is_resource($ariProc)) { fclose($ariPipes[0]); $ariPipes[0] = null; }
    $amiReady = $waitReady($readyAmi);
    $ariReady = $waitReady($readyAri);
    $amiPort = ctype_digit($amiReady) ? (int)$amiReady : 0;
    $ariPort = ctype_digit($ariReady) ? (int)$ariReady : 0;
    $baseUrl = 'http://127.0.0.1:' . $ariPort;
    tc_check('Sahte AMI ve ARI sunucuları başlatıldı', $amiPort > 0 && $ariPort > 0,
        'ami=' . $amiReady . ' ari=' . $ariReady);

    $settingValues = [
        'telephony_provider' => 'asterisk',
        'telephony_enabled' => '1',
        'telephony_ami_host' => '127.0.0.1',
        'telephony_ami_port' => (string)$amiPort,
        'telephony_ami_user' => $amiUser,
        'telephony_ami_secret' => secretEncrypt($amiSecret),
        'telephony_ari_url' => $baseUrl,
        'telephony_ari_user' => $ariUser,
        'telephony_ari_secret' => secretEncrypt($ariSecret),
        'telephony_trunk_name' => $trunk,
        'telephony_trunk_host' => 'sip.example.invalid',
        'telephony_trunk_user' => 'qa_trunk_user',
        'telephony_trunk_secret' => secretEncrypt($trunkSecret),
        'telephony_trunk_prefix' => '9',
        'telephony_ws_url' => 'wss://cloud.proars.com.tr:8089/ws',
    ];
    $sel = $pdo->prepare('SELECT setting_value, setting_group FROM settings WHERE setting_key = ?');
    $upsert = $pdo->prepare("INSERT INTO settings (setting_key, setting_value, setting_group, updated_at) VALUES (?, ?, 'telephony', NOW()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), setting_group = 'telephony', updated_at = NOW()");
    foreach ($settingValues as $key => $value) {
        $sel->execute([$key]);
        $row = $sel->fetch(PDO::FETCH_ASSOC);
        $savedSettings[$key] = $row !== false ? $row : null;
        $upsert->execute([$key, $value]);
    }
    tc_check('QA veritabanına asterisk/AMI/ARI/trunk ayarları yazıldı', true);

    // 1) JSON rapor: trunk adı ayarlardan gelir.
    $jsonRun = $runCheck(['--json']);
    $report = json_decode($jsonRun['output'], true);
    tc_check('JSON rapor 0 çıkış koduyla üretildi', $jsonRun['exit'] === 0 && is_array($report),
        'exit=' . $jsonRun['exit'] . ' output=' . substr($jsonRun['output'], 0, 300));
    if (!is_array($report)) { $report = []; }

    tc_check('Rapor sağlayıcı ve trunk adını doğru taşır',
        ($report['provider'] ?? '') === 'asterisk' && ($report['trunk'] ?? '') === $trunk,
        json_encode(['provider' => $report['provider'] ?? null, 'trunk' => $report['trunk'] ?? null]));
    tc_check('AMI bağlantısı kuruldu ve hata yok',
        !empty($report['ami']['connected']) && ($report['ami']['host'] ?? '') === '127.0.0.1'
        && (int)($report['ami']['port'] ?? 0) === $amiPort && empty($report['ami']['error']),
        json_encode($report['ami'] ?? []));
    tc_check('PJSIP endpoint bulundu ve güvenli alanları raporlandı',
        !empty($report['pjsip_endpoint']['found'])
        && ($report['pjsip_endpoint']['fields']['objectname'] ?? '') === $trunk
        && ($report['pjsip_endpoint']['fields']['transport'] ?? '') === 'transport-wss'
        && ($report['pjsip_endpoint']['fields']['activechannels'] ?? '') === '0',
        json_encode($report['pjsip_endpoint'] ?? []));
    tc_check('PJSIP outbound kaydı bulundu ve Registered durumunu taşır',
        !empty($report['pjsip_registration']['found'])
        && ($report['pjsip_registration']['fields']['objectname'] ?? '') === $trunk
        && ($report['pjsip_registration']['fields']['status'] ?? '') === 'Registered'
        && ($report['pjsip_registration']['fields']['serveruri'] ?? '') === 'sip:sip.example.invalid',
        json_encode($report['pjsip_registration'] ?? []));
    $contacts = $report['pjsip_contact']['fields'] ?? [];
    $contactFound = false;
    if (is_array($contacts)) {
        if (!array_is_list($contacts)) { $contacts = [$contacts]; }
        foreach ($contacts as $row) {
            if (is_array($row) && ($row['endpointname'] ?? '') === $trunk
                && ($row['status'] ?? '') === 'Avail' && ($row['useragent'] ?? '') === 'Asterisk PBX') {
                $contactFound = true;
                break;
            }
        }
    }
    tc_check('PJSIP kişi (contact) bilgisi bulundu', !empty($report['pjsip_contact']['found']) && $contactFound,
        json_encode($report['pjsip_contact'] ?? []));
    tc_check('ARI endpoint sorgusu HTTP 200 ve online döndü',
        !empty($report['ari']['ok']) && (int)($report['ari']['code'] ?? 0) === 200
        && ($report['ari']['endpoint']['technology'] ?? '') === 'PJSIP'
        && ($report['ari']['endpoint']['resource'] ?? '') === $trunk
        && ($report['ari']['endpoint']['state'] ?? '') === 'online',
        json_encode($report['ari'] ?? []));
    tc_check('Rapor hataları boş', ($report['errors'] ?? null) === [], json_encode($report['errors'] ?? null));
    tc_check('Şifreler raporda maskelendi',
        !str_contains($jsonRun['output'], $amiSecret)
        && !str_contains($jsonRun['output'], $ariSecret)
        && !str_contains($jsonRun['output'], $trunkSecret)
        && str_contains($jsonRun['output'], 'ctx-[gizli]'),
        'maskeli alan kontrolü');

    // Sunuculara giden istekleri doğrula.
    $amiRequests = is_file($outAmi) ? (string)@file_get_contents($outAmi) : '';
    $ariRequests = is_file($outAri) ? (string)@file_get_contents($outAri) : '';
    tc_check('AMI girişi kullanıcı ve çözülmüş şifreyle yapıldı',
        str_contains($amiRequests, 'Action: Login')
        && str_contains($amiRequests, 'Username: ' . $amiUser)
        && str_contains($amiRequests, 'Secret: ' . $amiSecret),
        'AMI login isteği kontrolü');
    tc_check('AMI PJSIP sorguları gönderildi',
        str_contains($amiRequests, 'Action: PJSIPShowEndpoints')
        && str_contains($amiRequests, 'Action: PJSIPShowEndpoint')
        && str_contains($amiRequests, 'Action: PJSIPShowRegistrationsOutbound')
        && str_contains($amiRequests, 'Action: PJSIPShowContacts'),
        'AMI PJSIP eylemleri kontrolü');
    tc_check('ARI isteği doğru yoldan Basic auth ile gönderildi',
        str_contains($ariRequests, 'GET /ari/endpoints/PJSIP/' . rawurlencode($trunk) . ' HTTP/')
        && str_contains($ariRequests, 'Authorization: Basic ')
        && str_contains($ariRequests, base64_encode($ariUser . ':' . $ariSecret)),
        'ARI istek kontrolü');

    // 2) Metin rapor: açık --trunk parametresi ve okunabilir çıktı.
    $textRun = $runCheck(['--trunk=' . $trunk]);
    $textOk = $textRun['exit'] === 0
        && str_contains($textRun['output'], 'Trunk: ' . $trunk)
        && str_contains($textRun['output'], 'AMI: 127.0.0.1:' . $amiPort . ' -> bağlı')
        && str_contains($textRun['output'], 'PJSIP Endpoint: bulundu')
        && str_contains($textRun['output'], 'PJSIP Kayıt (outbound): bulundu')
        && str_contains($textRun['output'], 'PJSIP Kişi (contact): bulundu')
        && str_contains($textRun['output'], 'ARI: ' . $baseUrl . ' -> HTTP 200')
        && str_contains($textRun['output'], 'Sonuç: tamam');
    tc_check('Metin raporu başarıyla üretildi', $textOk,
        'exit=' . $textRun['exit'] . ' output=' . substr($textRun['output'], 0, 500));
    tc_check('Metin raporda şifreler görünmez',
        !str_contains($textRun['output'], $amiSecret)
        && !str_contains($textRun['output'], $ariSecret)
        && !str_contains($textRun['output'], $trunkSecret),
        'metin maskeli kontrolü');
} catch (Throwable $e) {
    tc_check('Test istisnası', false, $e->getMessage());
} finally {
    $cleanupOk = $cleanup();
}
tc_check('Ayarlar test öncesi haline geri yüklendi', $cleanupOk === true);

echo "\nSonuç: {$pass} geçti, {$fail} başarısız.\n";
if ($fail > 0) {
    echo 'Başarısız: ' . implode(', ', $failures) . "\n";
    exit(1);
}
exit(0);
