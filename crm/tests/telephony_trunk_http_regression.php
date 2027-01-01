<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - SIP Trunk HTTP regresyon testi
 * 1) Ayarlar ekranindan kaydedilen trunk alanlarinin DB'ye ve ekrana yansidigini,
 *    SIP sifresinin sifreli saklandigini dogrular.
 * 2) Cagri API'sinin trunk modunda kullanici dahilisi olmadan arama baslatabildigini
 *    (HTTP 200, asterisk cagrisi, PJSIP/<trunk>/<onek><hedef> kanali) dogrular.
 * Kullanim: php crm/tests/run_regression.php telephony_trunk_http
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}
require_once __DIR__ . '/qa_bootstrap.php';

$baseUrl = rtrim((string)(getenv('CRM_TEST_BASE_URL') ?: 'http://localhost:8080/crm/'), '/') . '/';
$suffix = bin2hex(random_bytes(4));
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];

$telephonySnapshot = $pdo->query("SELECT setting_key, setting_value, setting_group, updated_at FROM settings WHERE setting_group = 'telephony'")->fetchAll(PDO::FETCH_ASSOC);
$createdUsers = [];
$createdUsernames = [];
$createdCalls = [];
$mockProc = null;
$mockPipes = [];
$mockOut = sys_get_temp_dir() . '/qa_trunk_ami_' . $suffix . '.txt';

$cleanup = static function () use ($pdo, &$telephonySnapshot, &$createdUsers, &$createdUsernames, &$createdCalls, &$mockProc, &$mockPipes, $mockOut): bool {
    static $done = false;
    if ($done) { return true; }
    $done = true;
    $restoreOk = true;
    try {
        if (is_resource($mockProc)) {
            foreach ($mockPipes as $p) { if (is_resource($p)) { fclose($p); } }
            proc_terminate($mockProc);
            proc_close($mockProc);
            $mockProc = null;
        }
        if (is_file($mockOut)) { @unlink($mockOut); }
        foreach ($createdCalls as $cid) {
            $pdo->prepare('DELETE FROM call_notes WHERE call_id = ?')->execute([$cid]);
            $pdo->prepare('DELETE FROM call_events WHERE call_id = ?')->execute([$cid]);
            $pdo->prepare('DELETE FROM call_participants WHERE call_id = ?')->execute([$cid]);
            $a = $pdo->prepare('SELECT activity_id FROM calls WHERE id = ?'); $a->execute([$cid]);
            $aid = (int)($a->fetchColumn() ?: 0);
            if ($aid > 0) { $pdo->prepare('DELETE FROM activities WHERE id = ?')->execute([$aid]); }
            $pdo->prepare('DELETE FROM calls WHERE id = ?')->execute([$cid]);
        }
        foreach ($createdUsers as $uid) {
            $pdo->prepare('DELETE FROM activities WHERE user_id = ?')->execute([$uid]);
            $pdo->prepare('DELETE FROM user_module_permissions WHERE user_id = ?')->execute([$uid]);
            $pdo->prepare('DELETE FROM user_telephony WHERE user_id = ?')->execute([$uid]);
            try { $pdo->prepare('DELETE FROM audit_log WHERE user_id = ?')->execute([$uid]); } catch (Throwable $e) {}
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$uid]);
        }
        foreach ($createdUsernames as $un) {
            try { $pdo->prepare('DELETE FROM login_attempts WHERE username = ?')->execute([$un]); } catch (Throwable $e) {}
        }
        // Telephony ayarlarini test oncesi haline dondur.
        $pdo->exec("DELETE FROM settings WHERE setting_group = 'telephony'");
        $ins = $pdo->prepare('INSERT INTO settings (setting_key, setting_value, setting_group, updated_at) VALUES (?, ?, ?, COALESCE(?, NOW()))');
        foreach ($telephonySnapshot as $row) {
            $ins->execute([$row['setting_key'], $row['setting_value'], $row['setting_group'], $row['updated_at']]);
        }
        $after = $pdo->query("SELECT setting_key, setting_value, setting_group FROM settings WHERE setting_group = 'telephony' ORDER BY setting_key")->fetchAll(PDO::FETCH_ASSOC);
        $before = $telephonySnapshot;
        usort($before, static fn(array $a, array $b): int => strcmp((string)$a['setting_key'], (string)$b['setting_key']));
        $beforeMap = [];
        foreach ($before as $row) { $beforeMap[(string)$row['setting_key']] = (string)$row['setting_value'] . '|' . (string)$row['setting_group']; }
        $afterMap = [];
        foreach ($after as $row) { $afterMap[(string)$row['setting_key']] = (string)$row['setting_value'] . '|' . (string)$row['setting_group']; }
        $restoreOk = $beforeMap === $afterMap;
    } catch (Throwable $e) {
        $restoreOk = false;
        fwrite(STDERR, 'Temizlik hatasi: ' . $e->getMessage() . "\n");
    } finally {
        qa_http_cleanup($pdo);
    }
    return $restoreOk;
};
register_shutdown_function($cleanup);

try {
    if (!qa_http_probe($baseUrl . 'index.php')) {
        throw new RuntimeException("Sunucuya ulasilamiyor: {$baseUrl}");
    }

    $makeUser = static function (string $label, string $role, array $perms) use ($pdo, $suffix, &$createdUsers, &$createdUsernames): array {
        $username = "qa_trunk_{$label}_{$suffix}";
        $password = 'Qa!' . bin2hex(random_bytes(8));
        $pdo->prepare('INSERT INTO users (username, email, password, full_name, role, is_active) VALUES (?, ?, ?, ?, ?, 1)')
            ->execute([$username, "{$username}@example.invalid", password_hash($password, PASSWORD_DEFAULT), "QA Trunk {$label}", $role]);
        $id = (int)$pdo->lastInsertId();
        $createdUsers[] = $id;
        $createdUsernames[] = $username;
        $perm = $pdo->prepare('INSERT INTO user_module_permissions (user_id, module_key, access) VALUES (?, ?, ?)');
        foreach ($perms as $mk => $acc) { $perm->execute([$id, $mk, $acc]); }
        return ['id' => $id, 'username' => $username, 'password' => $password];
    };
    $admin = $makeUser('admin', 'admin', []);
    // Ajan kullanicisinin user_telephony kaydi yoktur (dahili tanimli degildir).
    $agent = $makeUser('agent', 'user', ['crm.calls' => 'manage']);

    $hAdmin = new QaHttpClient($baseUrl);
    $hAgent = new QaHttpClient($baseUrl);
    $hAdmin->login($admin['username'], $admin['password'], $baseUrl);
    $hAgent->login($agent['username'], $agent['password'], $baseUrl);
    qa_http_check('QA admin ve ajan oturumu acildi', true);

    // 1) Ayarlar ekranindan trunk alanlarini kaydet.
    $settingsPage = $hAdmin->request('GET', 'modules/calls/settings.php');
    qa_http_check('Ayarlar sayfasi 200 ve SIP Trunk bolumu icerir', $settingsPage['status'] === 200
        && str_contains($settingsPage['body'], 'SIP Trunk (dış hat)') && str_contains($settingsPage['body'], 'name="trunk_name"'),
        "HTTP {$settingsPage['status']}");
    $adminToken = $hAdmin->csrf($settingsPage['body']);
    qa_http_check('Ayarlar formu CSRF jetonu alindi', $adminToken !== '');

    $trunkName = 'qa-trunk-' . $suffix;
    $trunkPrefix = '9';
    $trunkHost = 'sip.example.invalid';
    $trunkUser = 'trunkuser_' . $suffix;
    $trunkSecretPlain = 'QaTrunkSecret!' . $suffix;
    $mockPort = random_int(20000, 40000);

    $save = $hAdmin->request('POST', 'modules/calls/settings.php', [
        'csrf_token' => $adminToken,
        'action' => 'save_settings',
        'provider' => 'asterisk',
        'enabled' => '1',
        'caller_id' => '02120000000',
        'ami_host' => '127.0.0.1',
        'ami_port' => (string)$mockPort,
        'ami_user' => 'qa',
        'ami_secret' => 'qa-ami-secret',
        'ari_url' => 'http://127.0.0.1:1',
        'ari_user' => 'qa',
        'ari_secret' => 'qa-ari-secret',
        'ws_url' => '',
        'context' => 'from-internal',
        'inbound_extensions' => '',
        'trunk_name' => $trunkName,
        'trunk_prefix' => $trunkPrefix,
        'trunk_host' => $trunkHost,
        'trunk_user' => $trunkUser,
        'trunk_secret' => $trunkSecretPlain,
    ]);
    qa_http_check('Ayarlar kaydetme POST 302 yonlendirir', $save['status'] === 302, "HTTP {$save['status']} " . substr(strip_tags($save['body']), 0, 160));

    $stmt = $pdo->prepare("SELECT setting_key, setting_value FROM settings WHERE setting_group = 'telephony' AND setting_key LIKE 'telephony_trunk%'");
    $stmt->execute();
    $dbTrunk = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) { $dbTrunk[$row['setting_key']] = (string)$row['setting_value']; }
    qa_http_check('Trunk adi, host, kullanici ve onek DB ye kaydedildi',
        ($dbTrunk['telephony_trunk_name'] ?? '') === $trunkName
        && ($dbTrunk['telephony_trunk_host'] ?? '') === $trunkHost
        && ($dbTrunk['telephony_trunk_user'] ?? '') === $trunkUser
        && ($dbTrunk['telephony_trunk_prefix'] ?? '') === $trunkPrefix,
        json_encode(array_intersect_key($dbTrunk, array_flip(['telephony_trunk_name','telephony_trunk_host','telephony_trunk_user','telephony_trunk_prefix']))));
    $storedSecret = (string)($dbTrunk['telephony_trunk_secret'] ?? '');
    $decrypted = '';
    try { $decrypted = secretDecryptStrict($storedSecret); } catch (Throwable $e) { $decrypted = ''; }
    qa_http_check('Trunk SIP sifresi sifreli saklandi (duz metin degil)',
        str_starts_with($storedSecret, 'enc:') && $storedSecret !== $trunkSecretPlain && !str_contains($storedSecret, $trunkSecretPlain),
        'prefix=' . substr($storedSecret, 0, 4) . ' len=' . strlen($storedSecret));
    qa_http_check('Trunk SIP sifresi cozulunce girilen degerle ayni', $decrypted === $trunkSecretPlain);

    $settingsAfter = $hAdmin->request('GET', 'modules/calls/settings.php');
    qa_http_check('Ayarlar ekrani kaydedilen trunk degerlerini gosterir',
        $settingsAfter['status'] === 200
        && str_contains($settingsAfter['body'], 'value="' . e($trunkName) . '"')
        && str_contains($settingsAfter['body'], 'value="' . e($trunkHost) . '"')
        && str_contains($settingsAfter['body'], 'value="' . e($trunkUser) . '"')
        && str_contains($settingsAfter['body'], 'value="' . e($trunkPrefix) . '"'),
        "HTTP {$settingsAfter['status']}");

    // 2) Sahte AMI sunucusu baslat ve ajan dahilisi olmadan API start cagir.
    if (is_file($mockOut)) { @unlink($mockOut); }
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/ami_mock_server.php') . ' ' . $mockPort . ' ' . escapeshellarg($mockOut);
    $mockProc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $mockPipes);
    qa_http_check('Sahte AMI sunucusu baslatildi', is_resource($mockProc));
    usleep(400000);

    $agentCallsPage = $hAgent->request('GET', 'modules/calls/index.php');
    $agentToken = $hAgent->callsCsrf($agentCallsPage['body']);
    if ($agentToken === '' && preg_match('/var token = "([0-9a-f]{16,})"/', $agentCallsPage['body'], $m)) {
        $agentToken = $m[1];
    }
    qa_http_check('Ajan cagri sayfasi ve CSRF jetonu alindi', $agentCallsPage['status'] === 200 && $agentToken !== '', "HTTP {$agentCallsPage['status']}");

    $api = $hAgent->request('POST', 'modules/calls/api.php', [
        'action' => 'start',
        'phone' => '05320000000',
        'csrf_token' => $agentToken,
    ]);
    $apiJson = json_decode($api['body'], true);
    $callId = (int)($apiJson['call']['id'] ?? 0);
    if ($callId > 0) { $createdCalls[] = $callId; }
    qa_http_check('Trunk modunda dahili olmadan cagri API start 200 doner', $api['status'] === 200 && !empty($apiJson['ok']) && $callId > 0,
        "HTTP {$api['status']} " . substr($api['body'], 0, 220));

    $dbCall = $callId > 0 ? $pdo->query('SELECT provider, status, extension, to_number FROM calls WHERE id = ' . $callId)->fetch(PDO::FETCH_ASSOC) : [];
    $dbExt = $dbCall['extension'] ?? null;
    qa_http_check('Cagri DB kaydi asterisk saglayici, bos dahili ve hedef numara ile olusur',
        is_array($dbCall) && ($dbCall['provider'] ?? '') === 'asterisk' && ($dbCall['status'] ?? '') === 'ringing'
        && ($dbExt === null || $dbExt === '') && preg_replace('/\D+/', '', (string)($dbCall['to_number'] ?? '')) === '05320000000',
        json_encode($dbCall));

    // Sahte AMI sunucusunun aldigi Originate mesajini bekle ve dogrula.
    $received = '';
    for ($i = 0; $i < 30; $i++) {
        if (is_file($mockOut) && filesize($mockOut) > 0) { $received = (string)file_get_contents($mockOut); break; }
        usleep(100000);
    }
    if (is_resource($mockProc)) {
        foreach ($mockPipes as $p) { if (is_resource($p)) { @fclose($p); } }
        proc_terminate($mockProc);
        proc_close($mockProc);
        $mockProc = null;
    }
    qa_http_check('AMI Originate istegi trunk kanalini icerir',
        str_contains($received, 'Channel: PJSIP/' . $trunkName . '/9' . '05320000000'),
        $received !== '' ? $received : 'Originate mesaji alinamadi');
    qa_http_check('Trunk Originate istegi Context/Exten gondermez ve Wait uygulamasini kullanir',
        $received !== '' && preg_match('/^Context:/mi', $received) === 0 && preg_match('/^Exten:/mi', $received) === 0
        && preg_match('/^Application: Wait\r?$/m', $received) === 1,
        $received);
} catch (Throwable $e) {
    $results['fail']++;
    $results['failures'][] = 'İstisna: ' . $e->getMessage();
    echo "[FAIL] İstisna: {$e->getMessage()}\n";
}

$cleanupOk = $cleanup();
qa_http_check('Telephony ayarlari test oncesi haline geri yuklendi', $cleanupOk);
echo "\nSonuç: {$results['pass']} geçti, {$results['fail']} başarısız.\n";
if ($results['fail'] > 0) {
    foreach ($results['failures'] as $f) { echo " - {$f}\n"; }
    exit(1);
}
exit(0);
