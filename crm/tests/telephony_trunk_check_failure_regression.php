<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - Trunk kontrol betiği kısmi/zaman aşımı/gizli bilgi regresyon testi
 *
 * Sahte AMI/ARI sunucularının hata modlarıyla:
 *  - Yalnız AMI kimlik doğrulama hatası (ARI iyi): doğru alan hata verir, gizli bilgi sızmaz
 *  - Yalnız ARI kimlik doğrulama hatası (AMI iyi, URL kullanıcı bilgisi): hata maskelenir
 *  - Bozuk ARI JSON yanıtı: geçersiz JSON hatası
 *  - AMI zaman aşımı: komut takılmadan biter, ARI yine kontrol edilir
 *  - ARI zaman aşımı: komut takılmadan biter, AMI sonuçları korunur
 *
 * Özel karakterli şifreler JSON, metin raporu ve hata mesajlarında maskelenmelidir.
 * Test yalnız QA veritabanında çalışır; ayarları sonunda geri yükler ve doğrular.
 *
 * Kullanım: php crm/tests/run_regression.php telephony_trunk_check_failure
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}
require_once __DIR__ . '/../config/app.php';

$pass = 0; $fail = 0; $failures = [];
function tf_check(string $name, bool $cond, string $detail = ''): void {
    global $pass, $fail, $failures;
    if ($cond) { $pass++; echo "[PASS] {$name}\n"; }
    else { $fail++; $failures[] = $name . ($detail !== '' ? " — {$detail}" : ''); echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

$pdo = getDBConnection();
$script = dirname(__DIR__) . '/bin/telephony_trunk_check.php';
$fakeServer = __DIR__ . '/telephony_trunk_check_fake_server.php';
$tmpDir = sys_get_temp_dir();
$suffix = bin2hex(random_bytes(4));
$trunk = 'qa-tf-trunk-' . $suffix;
$amiUser = 'qa_tf_ami_' . $suffix;
$amiSecret = 'Qa@TF:Ami/Sec!ret#%&' . $suffix;
$ariUser = 'qa_tf_ari_' . $suffix;
$ariSecret = 'Qa@TF:Ari/Sec!ret#%&' . $suffix;
$trunkSecret = 'Qa@TF:Trunk/Sec!ret#%&' . $suffix;
$urlUser = 'qa_url_user_' . $suffix;
$urlPass = 'Url@Pass:/#!%&' . $suffix;
$procs = [];
$savedSettings = [];
$settingKeys = [
    'telephony_provider', 'telephony_enabled', 'telephony_ami_host', 'telephony_ami_port',
    'telephony_ami_user', 'telephony_ami_secret', 'telephony_ari_url', 'telephony_ari_user',
    'telephony_ari_secret', 'telephony_ws_url', 'telephony_trunk_name', 'telephony_trunk_host',
    'telephony_trunk_user', 'telephony_trunk_secret', 'telephony_trunk_prefix',
];

$pickPort = static function (): int {
    $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!$sock) { throw new RuntimeException('Boş port bulunamadı: ' . $errstr); }
    $name = (string)stream_socket_get_name($sock, false);
    fclose($sock);
    $parts = explode(':', $name);
    return (int)end($parts);
};

$stopFakes = static function () use (&$procs): void {
    foreach ($procs as $item) {
        if (is_resource($item['proc'])) {
            foreach ($item['pipes'] as $p) { if (is_resource($p)) { @fclose($p); } }
            $st = proc_get_status($item['proc']);
            if ($st['running']) { proc_terminate($item['proc']); }
            $deadline = microtime(true) + 3.0;
            while (microtime(true) < $deadline && proc_get_status($item['proc'])['running']) { usleep(50000); }
            if (proc_get_status($item['proc'])['running']) { proc_terminate($item['proc'], 9); }
            proc_close($item['proc']);
        }
        foreach ($item['files'] as $f) { if (is_file($f)) { @unlink($f); } }
    }
    $procs = [];
};

$startFake = static function (string $kind, string $mode, int $port, string $amiSecretForFake, string $tag) use (&$procs, $fakeServer, $tmpDir, $suffix, $trunk): int {
    $out = $tmpDir . DIRECTORY_SEPARATOR . 'qa_tf_' . $tag . '_' . $suffix . '.out';
    $ready = $tmpDir . DIRECTORY_SEPARATOR . 'qa_tf_' . $tag . '_' . $suffix . '.ready';
    @unlink($out);
    @unlink($ready);
    $args = $kind === 'ami'
        ? [PHP_BINARY, $fakeServer, 'ami', '0', $out, $ready, $trunk, $amiSecretForFake, $mode]
        : [PHP_BINARY, $fakeServer, 'ari', '0', $out, $ready, $trunk, $mode];
    $proc = proc_open($args, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2));
    $port = 0;
    if (is_resource($proc)) {
        fclose($pipes[0]);
        $pipes[0] = null;
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            clearstatcache(true, $ready);
            if (is_file($ready)) {
                $val = trim((string)@file_get_contents($ready));
                if ($val !== '' && ctype_digit($val)) { $port = (int)$val; break; }
            }
            usleep(50000);
        }
    }
    if ($port > 0) {
        $procs[] = ['proc' => $proc, 'pipes' => $pipes, 'files' => [$out, $ready]];
    } else {
        if (is_resource($proc)) {
            foreach ($pipes as $p) { if (is_resource($p)) { @fclose($p); } }
            $st = proc_get_status($proc);
            if ($st['running']) { proc_terminate($proc); }
            proc_close($proc);
        }
        @unlink($out);
        @unlink($ready);
    }
    return $port;
};

$runCheck = static function (array $args) use ($script): array {
    $outFile = tempnam(sys_get_temp_dir(), 'qa_tf_run_');
    $cmd = array_merge([PHP_BINARY, $script], $args);
    $started = microtime(true);
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $outFile, 'w'], 2 => ['file', $outFile, 'a']], $pipes, dirname(__DIR__, 2));
    if (!is_resource($proc)) {
        @unlink($outFile);
        return ['exit' => 127, 'output' => '', 'seconds' => 0.0];
    }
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
    return ['exit' => $exit, 'output' => $output, 'seconds' => microtime(true) - $started];
};

$baseSettings = static function (int $amiPort, int $ariPort) use ($amiUser, $amiSecret, $ariUser, $ariSecret, $trunk, $trunkSecret): array {
    return [
        'telephony_provider' => 'asterisk',
        'telephony_enabled' => '1',
        'telephony_ami_host' => '127.0.0.1',
        'telephony_ami_port' => (string)$amiPort,
        'telephony_ami_user' => $amiUser,
        'telephony_ami_secret' => secretEncrypt($amiSecret),
        'telephony_ari_url' => 'http://127.0.0.1:' . $ariPort,
        'telephony_ari_user' => $ariUser,
        'telephony_ari_secret' => secretEncrypt($ariSecret),
        'telephony_ws_url' => 'ws://127.0.0.1:' . $ariPort . '/ws',
        'telephony_trunk_name' => $trunk,
        'telephony_trunk_host' => 'sip.example.invalid',
        'telephony_trunk_user' => 'qa_tf_trunk_user',
        'telephony_trunk_secret' => secretEncrypt($trunkSecret),
        'telephony_trunk_prefix' => '9',
    ];
};
$upsert = $pdo->prepare("INSERT INTO settings (setting_key, setting_value, setting_group, updated_at) VALUES (?, ?, 'telephony', NOW()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), setting_group = 'telephony', updated_at = NOW()");
$applySettings = static function (array $values) use ($upsert): void {
    foreach ($values as $key => $value) { $upsert->execute([$key, $value]); }
};

$setup = static function (string $amiMode, string $ariMode, callable $overrides) use (&$baseSettings, $stopFakes, $startFake, $applySettings, $trunk, $amiSecret): bool {
    $stopFakes();
    usleep(100000);
    $amiPort = $startFake('ami', $amiMode, 0, $amiSecret, 'ami_' . $amiMode . '_' . $ariMode);
    $ariPort = $startFake('ari', $ariMode, 0, '', 'ari_' . $ariMode . '_' . $amiMode);
    $okAmi = $amiPort > 0;
    $okAri = $ariPort > 0;
    $settings = array_merge($baseSettings($amiPort, $ariPort), $overrides($amiPort, $ariPort));
    $applySettings($settings);
    return $okAmi && $okAri;
};

$cleanup = static function () use (&$procs, &$savedSettings, $pdo, $stopFakes): bool {
    static $done = false;
    if ($done) { return true; }
    $done = true;
    $stopFakes();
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

$noSecrets = static function (string $output) use ($amiSecret, $ariSecret, $trunkSecret, $urlPass): bool {
    return !str_contains($output, $amiSecret)
        && !str_contains($output, $ariSecret)
        && !str_contains($output, $trunkSecret)
        && !str_contains($output, $urlPass);
};

$cleanupOk = null;
try {
    tf_check('Trunk kontrol betiği ve sahte sunucu dosyası bulunur', is_file($script) && is_file($fakeServer));

    $sel = $pdo->prepare('SELECT setting_value, setting_group FROM settings WHERE setting_key = ?');
    foreach ($settingKeys as $key) {
        $sel->execute([$key]);
        $row = $sel->fetch(PDO::FETCH_ASSOC);
        $savedSettings[$key] = $row !== false ? $row : null;
    }

    // 1) Yalnız AMI kimlik doğrulama hatası; ARI iyi.
    $started = $setup('authfail', 'ok', static fn(int $a, int $r): array => []);
    tf_check('Senaryo 1: sahte AMI (authfail) ve ARI (ok) başlatıldı', $started);
    $run = $runCheck(['--json']);
    $report = json_decode($run['output'], true);
    tf_check('Yalnız AMI kimlik hatasında AMI alanı hata verir, ARI yine çalışır',
        $run['exit'] === 1 && is_array($report)
        && ($report['ami']['connected'] ?? null) === false
        && str_contains((string)($report['ami']['error'] ?? ''), 'AMI girişi başarısız')
        && ($report['pjsip_endpoint']['found'] ?? null) === false
        && ($report['ari']['ok'] ?? null) === true,
        'exit=' . $run['exit'] . ' out=' . substr($run['output'], 0, 700));
    tf_check('AMI kimlik hatası yanıtındaki şifre JSON raporda maskelenir',
        is_array($report)
        && $noSecrets($run['output'])
        && str_contains($run['output'], '[gizli]'),
        substr($run['output'], 0, 700));
    $textRun = $runCheck(['--trunk=' . $trunk]);
    tf_check('AMI kimlik hatası metin raporda doğru ve masksiz sızmadan görünür',
        $textRun['exit'] === 1
        && str_contains($textRun['output'], 'AMI: 127.0.0.1:')
        && str_contains($textRun['output'], '-> bağlanamadı')
        && str_contains($textRun['output'], 'Hata: AMI girişi başarısız')
        && str_contains($textRun['output'], 'Sonuç: eksik / hata')
        && $noSecrets($textRun['output'])
        && str_contains($textRun['output'], '[gizli]'),
        'exit=' . $textRun['exit'] . ' out=' . substr($textRun['output'], 0, 700));

    // 2) Yalnız ARI kimlik doğrulama hatası; AMI iyi; ARI URL'sinde kullanıcı bilgisi var.
    $started = $setup('ok', 'authfail', static fn(int $a, int $r): array => [
        'telephony_ari_url' => 'http://' . $urlUser . ':' . rawurlencode($urlPass) . '@127.0.0.1:' . $r,
    ]);
    tf_check('Senaryo 2: sahte AMI (ok) ve ARI (authfail) başlatıldı', $started);
    $run = $runCheck(['--json']);
    $report = json_decode($run['output'], true);
    tf_check('Yalnız ARI kimlik hatasında AMI sonucu korunur, ARI alanı 401 hatası verir',
        $run['exit'] === 1 && is_array($report)
        && ($report['ami']['connected'] ?? null) === true
        && ($report['pjsip_endpoint']['found'] ?? null) === true
        && ($report['ari']['ok'] ?? null) === false
        && (int)($report['ari']['code'] ?? 0) === 401
        && str_contains((string)($report['ari']['error'] ?? ''), 'HTTP 401'),
        'exit=' . $run['exit'] . ' out=' . substr($run['output'], 0, 700));
    tf_check('ARI hata mesajı ve URL kullanıcı bilgisi raporda maskelenir',
        is_array($report)
        && $noSecrets($run['output'])
        && !str_contains($run['output'], $urlUser)
        && !str_contains($run['output'], $urlPass)
        && str_contains((string)($report['ari']['url'] ?? ''), '[gizli]@')
        && str_contains((string)($report['ari']['error'] ?? ''), '[gizli]'),
        'out=' . substr($run['output'], 0, 900));

    // 3) Bozuk ARI JSON yanıtı.
    $started = $setup('ok', 'badjson', static fn(int $a, int $r): array => []);
    tf_check('Senaryo 3: sahte AMI (ok) ve ARI (badjson) başlatıldı', $started);
    $run = $runCheck(['--json']);
    $report = json_decode($run['output'], true);
    tf_check('Bozuk ARI JSON yanıtı hata olarak raporlanır',
        $run['exit'] === 1 && is_array($report)
        && ($report['pjsip_endpoint']['found'] ?? null) === true
        && ($report['ari']['ok'] ?? null) === false
        && (int)($report['ari']['code'] ?? 0) === 200
        && str_contains((string)($report['ari']['error'] ?? ''), 'geçersiz JSON'),
        'exit=' . $run['exit'] . ' out=' . substr($run['output'], 0, 700));
    tf_check('Bozuk JSON senaryosunda da gizli bilgi sızmaz', is_array($report) && $noSecrets($run['output']));

    // 4) AMI zaman aşımı; ARI iyi.
    $started = $setup('slow', 'ok', static fn(int $a, int $r): array => []);
    tf_check('Senaryo 4: sahte AMI (slow) ve ARI (ok) başlatıldı', $started);
    $run = $runCheck(['--json']);
    $report = json_decode($run['output'], true);
    tf_check('AMI zaman aşımında komut takılmadan biter, AMI alanı hata verir, ARI kontrol edilir',
        $run['exit'] === 1 && $run['seconds'] < 15.0 && is_array($report)
        && ($report['ami']['connected'] ?? null) === false
        && str_contains((string)($report['ami']['error'] ?? ''), 'zaman aşımına uğradı')
        && ($report['ari']['ok'] ?? null) === true,
        'exit=' . $run['exit'] . ' sn=' . round($run['seconds'], 2) . ' out=' . substr($run['output'], 0, 700));

    // 5) ARI zaman aşımı; AMI iyi.
    $started = $setup('ok', 'slow', static fn(int $a, int $r): array => []);
    tf_check('Senaryo 5: sahte AMI (ok) ve ARI (slow) başlatıldı', $started);
    $run = $runCheck(['--json']);
    $report = json_decode($run['output'], true);
    tf_check('ARI zaman aşımında komut takılmadan biter, AMI sonucu korunur, ARI hata verir',
        $run['exit'] === 1 && $run['seconds'] < 15.0 && is_array($report)
        && ($report['ami']['connected'] ?? null) === true
        && ($report['pjsip_endpoint']['found'] ?? null) === true
        && ($report['ari']['ok'] ?? null) === false
        && (int)($report['ari']['code'] ?? 0) === 0
        && str_contains((string)($report['ari']['error'] ?? ''), 'ARI bağlantı hatası'),
        'exit=' . $run['exit'] . ' sn=' . round($run['seconds'], 2) . ' out=' . substr($run['output'], 0, 700));
} catch (Throwable $e) {
    tf_check('Test istisnası', false, $e->getMessage());
} finally {
    $cleanupOk = $cleanup();
}
tf_check('Ayarlar test öncesi haline geri yüklendi', $cleanupOk === true);

echo "\nSonuç: {$pass} geçti, {$fail} başarısız.\n";
if ($fail > 0) {
    echo 'Başarısız: ' . implode(', ', $failures) . "\n";
    exit(1);
}
exit(0);
