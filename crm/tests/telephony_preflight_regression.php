<?php
/**
 * Proars CRM - Santral salt okunur ön kontrol aracı regresyon testi
 *
 * AMI authfail yanıtındaki kullanıcı ve şifrenin JSON ve metin raporunda
 * maskelendiğini doğrular.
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
$suffix = bin2hex(random_bytes(4));
$trunk = 'qa-pf-trunk-' . $suffix;
$amiUser = 'qa_pf_ami_' . $suffix;
$amiSecret = 'Qa@PF:Ami/Sec!ret#%&' . $suffix;
$authfailOut = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qa_pf_authfail_' . $suffix . '.out';
$authfailReady = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qa_pf_authfail_' . $suffix . '.ready';

$pickPort = static function (): int {
    $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!$sock) {
        throw new RuntimeException('Boş port bulunamadı: ' . $errstr);
    }
    $name = (string)stream_socket_get_name($sock, false);
    fclose($sock);
    return (int)substr($name, strrpos($name, ':') + 1);
};
$port = $pickPort();

$runPreflight = static function (array $args) use ($script): array {
    $outFile = tempnam(sys_get_temp_dir(), 'qa_pf_run_');
    $proc = proc_open(
        array_merge([PHP_BINARY, $script], $args),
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

$settingValues = [
    'telephony_provider' => 'asterisk',
    'telephony_enabled' => '1',
    'telephony_ami_host' => '127.0.0.1',
    'telephony_ami_port' => (string)$port,
    'telephony_ami_user' => $amiUser,
    'telephony_ami_secret' => secretEncrypt($amiSecret),
    'telephony_ari_url' => '',
    'telephony_ari_user' => '',
    'telephony_ari_secret' => '',
    'telephony_ws_url' => '',
    'telephony_trunk_name' => $trunk,
    'telephony_trunk_host' => '',
    'telephony_trunk_user' => '',
    'telephony_trunk_secret' => '',
    'telephony_trunk_prefix' => '',
];
$savedSettings = [];
$proc = null;
$pipes = [];
$cleaned = false;

$stopServer = static function () use (&$proc, &$pipes): void {
    if (!is_resource($proc)) {
        return;
    }
    foreach ($pipes as $pipe) {
        if (is_resource($pipe)) {
            @fclose($pipe);
        }
    }
    if (proc_get_status($proc)['running']) {
        proc_terminate($proc);
    }
    $deadline = microtime(true) + 3.0;
    while (microtime(true) < $deadline && proc_get_status($proc)['running']) {
        usleep(50000);
    }
    if (proc_get_status($proc)['running']) {
        proc_terminate($proc, 9);
    }
    proc_close($proc);
    $proc = null;
    $pipes = [];
};

$cleanup = static function () use (&$cleaned, $stopServer, &$savedSettings, $pdo, $authfailOut, $authfailReady): bool {
    if ($cleaned) {
        return true;
    }
    $cleaned = true;
    $stopServer();
    foreach ([$authfailOut, $authfailReady] as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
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
        return true;
    } catch (Throwable $e) {
        fwrite(STDERR, 'Ayar geri yükleme hatası: ' . $e->getMessage() . "\n");
        return false;
    }
};
register_shutdown_function($cleanup);

$cleanupOk = null;
try {
    pf_check('Ön kontrol betiği ve sahte sunucu dosyası bulunur', is_file($script) && is_file($fakeServer));

    $sel = $pdo->prepare('SELECT setting_value, setting_group FROM settings WHERE setting_key = ?');
    $upsert = $pdo->prepare("INSERT INTO settings (setting_key, setting_value, setting_group, updated_at) VALUES (?, ?, 'telephony', NOW()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), setting_group = 'telephony', updated_at = NOW()");
    foreach ($settingValues as $key => $value) {
        $sel->execute([$key]);
        $row = $sel->fetch(PDO::FETCH_ASSOC);
        $savedSettings[$key] = $row !== false ? $row : null;
        $upsert->execute([$key, $value]);
    }

    $proc = proc_open(
        [PHP_BINARY, $fakeServer, 'ami', (string)$port, $authfailOut, $authfailReady, $trunk, $amiSecret, 'authfail'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        dirname(__DIR__, 2)
    );
    if (is_resource($proc)) {
        fclose($pipes[0]);
        $pipes[0] = null;
    }
    $ready = false;
    $deadline = microtime(true) + 5.0;
    while (microtime(true) < $deadline) {
        clearstatcache(true, $authfailReady);
        if (is_file($authfailReady)) {
            $ready = trim((string)@file_get_contents($authfailReady)) === 'ready';
            break;
        }
        usleep(50000);
    }
    pf_check('Sahte AMI authfail sunucusu başlatıldı', $ready);

    $authJsonRun = $runPreflight(['--json', '--timeout=2']);
    $authJsonReport = json_decode($authJsonRun['output'], true);
    $authJsonError = is_array($authJsonReport) ? (string)($authJsonReport['ami']['error'] ?? '') : '';
    pf_check('AMI authfail yanıtında kullanıcı ve şifre JSON çıktısında maskelenir',
        $authJsonRun['exit'] === 1
        && is_array($authJsonReport)
        && empty($authJsonReport['ami']['ok'])
        && str_contains($authJsonError, 'AMI girişi başarısız')
        && substr_count($authJsonError, '[gizli]') >= 2
        && !str_contains($authJsonRun['output'], $amiUser)
        && !str_contains($authJsonRun['output'], $amiSecret),
        'exit=' . $authJsonRun['exit'] . ' out=' . substr($authJsonRun['output'], 0, 900));

    $authTextRun = $runPreflight(['--timeout=2']);
    pf_check('AMI authfail yanıtında kullanıcı ve şifre metin çıktısında maskelenir',
        $authTextRun['exit'] === 1
        && str_contains($authTextRun['output'], 'AMI girişi: 127.0.0.1:' . $port . ' -> başarısız')
        && substr_count($authTextRun['output'], '[gizli]') >= 2
        && !str_contains($authTextRun['output'], $amiUser)
        && !str_contains($authTextRun['output'], $amiSecret),
        'exit=' . $authTextRun['exit'] . ' out=' . substr($authTextRun['output'], 0, 900));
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
