<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - WebRTC / SIP softphone kısa duman ve regresyon testi.
 * Kullanım: php crm/tests/run_regression.php softphone_smoke
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); echo "CLI only\n"; exit(1); }
require_once __DIR__ . '/qa_bootstrap.php';
require_once INCLUDES_PATH . 'softphone.php';

$baseUrl = rtrim((string)(getenv('CRM_TEST_BASE_URL') ?: 'http://localhost:8080/crm/'), '/') . '/';
$suffix = bin2hex(random_bytes(4));
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];
$created = ['users' => [], 'usernames' => [], 'calls' => [], 'customers' => []];
$cookieFiles = [];
$cleaned = false;

function softphoneSmokeCleanup(PDO $pdo): void
{
    try {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

    global $created, $cookieFiles, $cleaned;
    if ($cleaned) { return; }
    $cleaned = true;
    $activityIds = [];
    try {
        foreach ($created['calls'] as $cid) {
            $stmt = $pdo->prepare('SELECT activity_id FROM calls WHERE id = ?');
            $stmt->execute([$cid]);
            $aid = (int)($stmt->fetchColumn() ?: 0);
            if ($aid > 0) { $activityIds[] = $aid; }
            foreach (['call_notes', 'call_events', 'call_participants'] as $tb) {
                $pdo->prepare("DELETE FROM $tb WHERE call_id = ?")->execute([$cid]);
            }
            $pdo->prepare('DELETE FROM calls WHERE id = ?')->execute([$cid]);
        }
        foreach ($activityIds as $aid) {
            $pdo->prepare('DELETE FROM activities WHERE id = ?')->execute([$aid]);
        }
        foreach ($created['customers'] as $custId) {
            $pdo->prepare('DELETE FROM customers WHERE id = ?')->execute([$custId]);
        }
        foreach ($created['users'] as $uid) {
            $pdo->prepare('DELETE FROM activities WHERE user_id = ?')->execute([$uid]);
            $pdo->prepare('DELETE FROM user_telephony WHERE user_id = ?')->execute([$uid]);
            $pdo->prepare('DELETE FROM user_module_permissions WHERE user_id = ?')->execute([$uid]);
            try { $pdo->prepare('DELETE FROM audit_log WHERE user_id = ?')->execute([$uid]); } catch (Throwable $e) {}
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$uid]);
        }
        foreach ($created['usernames'] as $un) {
            $pdo->prepare('DELETE FROM login_attempts WHERE username = ?')->execute([$un]);
        }
    } catch (Throwable $e) {
        fwrite(STDERR, 'Softphone temizlik hatası: ' . $e->getMessage() . "\n");
    }
    qa_http_cleanup($pdo);
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    } catch (Throwable $e) {
        // FK_CHECKS cleanup error ignored
    }

}
register_shutdown_function(static function () use ($pdo): void { softphoneSmokeCleanup($pdo); });

function spApiPost(QaHttpClient $h, string $url, array $data, ?string $token = null): array
{
    if ($token !== null) { $data['csrf_token'] = $token; }
    $r = $h->request('POST', $url, $data);
    $j = json_decode($r['body'], true);
    return ['status' => $r['status'], 'json' => is_array($j) ? $j : null, 'body' => $r['body'], 'headers' => $r['headers']];
}

try {
    if (!qa_http_probe($baseUrl . 'index.php')) { throw new RuntimeException("Sunucuya ulaşılamıyor: {$baseUrl}"); }

    // Migration 140: sip_user kolonu ve crm.softphone modülü QA tabanında hazır.
    $hasSipUser = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'user_telephony' AND column_name = 'sip_user'")->fetchColumn();
    $softphoneModule = $pdo->query("SELECT is_enabled FROM app_modules WHERE module_key = 'crm.softphone' LIMIT 1")->fetchColumn();
    qa_http_check('Migration 140 uygulanmış: sip_user kolonu ve crm.softphone modülü etkin', $hasSipUser === 1 && (string)$softphoneModule === '1');

    $makeUser = static function (string $label, string $role, array $perms = []) use ($pdo, $suffix, &$created): array {
        $username = "qa_sp_{$label}_{$suffix}";
        $password = 'Qa!' . bin2hex(random_bytes(8));
        $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active) VALUES (?, ?, ?, ?, ?, 1)")
            ->execute([$username, "{$username}@example.invalid", password_hash($password, PASSWORD_DEFAULT), "QA Softphone {$label}", $role]);
        $id = (int)$pdo->lastInsertId();
        $created['users'][] = $id;
        $created['usernames'][] = $username;
        $perm = $pdo->prepare('INSERT INTO user_module_permissions (user_id, module_key, access) VALUES (?, ?, ?)');
        foreach ($perms as $mk => $acc) { $perm->execute([$id, $mk, $acc]); }
        return ['id' => $id, 'username' => $username, 'password' => $password];
    };

    // Manager rolü varsayılan olarak crm.softphone manage alır; normal kullanıcı almaz.
    $manager = $makeUser('manager', 'manager');
    $none = $makeUser('none', 'user');
    $extension = '8' . substr(preg_replace('/[^0-9]/', '', $suffix) . '000000', 0, 6);
    $sipUser = 'qa_sip_' . $suffix;
    $sipSecret = 'QaSipSecret!' . $suffix;
    $pdo->prepare('INSERT INTO user_telephony (user_id, extension, sip_user, sip_secret_enc) VALUES (?, ?, ?, ?)')
        ->execute([$manager['id'], $extension, $sipUser, secretEncrypt($sipSecret)]);

    $phone = '0533' . str_pad((string)random_int(1000000, 9999999), 7, '0', STR_PAD_LEFT);
    $custName = 'QA Softphone Musteri ' . $suffix;
    $pdo->prepare("INSERT INTO customers (customer_type, company_name, phone, is_active, created_at, updated_at) VALUES ('corporate', ?, ?, 1, NOW(), NOW())")
        ->execute([$custName, $phone]);
    $customerId = (int)$pdo->lastInsertId();
    $created['customers'][] = $customerId;

    $hManager = new QaHttpClient($baseUrl); $cookieFiles[] = $hManager->cookieFile;
    $hNone = new QaHttpClient($baseUrl); $cookieFiles[] = $hNone->cookieFile;
    $hManager->login($manager['username'], $manager['password'], $baseUrl);
    $hNone->login($none['username'], $none['password'], $baseUrl);
    qa_http_check('QA kullanıcıları CRM oturumu açabildi', true);

    // Sayfa ve varlıklar
    $r = $hNone->request('GET', 'modules/softphone/index.php');
    qa_http_check('Yetkisiz kullanıcı softphone sayfasında 403 alır', $r['status'] === 403, "HTTP {$r['status']}");

    $page = $hManager->request('GET', 'modules/softphone/index.php');
    $html = $page['body'];
    $token = $hManager->csrf($html);
    qa_http_check('Manager softphone sayfasını açar', $page['status'] === 200 && str_contains($html, 'WebRTC Telefon'), "HTTP {$page['status']}");
    qa_http_check('Softphone sayfası gerekli JS/CSS/JsSIP varlıklarını ve config bloğunu içerir',
        str_contains($html, 'assets/js/softphone.js') && str_contains($html, 'assets/css/softphone.css')
        && str_contains($html, 'assets/vendor/jssip/JsSIP.browser.min.js') && str_contains($html, 'id="softphoneConfig"'));
    qa_http_check('SIP parolası sayfa HTML kaynağına yazılmaz', $token !== '' && !str_contains($html, $sipSecret));
    qa_http_check('Softphone sayfasında çağrı kontrolleri ve boş geçmiş durumu var',
        str_contains($html, 'id="spCallBtn"') && str_contains($html, 'id="spHangupBtn"')
        && str_contains($html, 'id="spContactSearch"')
        && (str_contains($html, 'id="spHistoryTable"') || str_contains($html, 'Henüz WebRTC araması yok.')));
    qa_http_check('Softphone gezinme bağlantıları manager için görünür',
        str_contains($html, 'modules/softphone/index.php') && str_contains($html, 'modules/calls/index.php'));

    $callsPage = $hManager->request('GET', 'modules/calls/index.php');
    qa_http_check('Çağrı Merkezi sayfasında WebRTC Telefon bağlantısı var',
        $callsPage['status'] === 200 && str_contains($callsPage['body'], 'modules/softphone/index.php') && str_contains($callsPage['body'], 'WebRTC Telefon'));

    foreach (['assets/js/softphone.js' => 'softphoneConfig', 'assets/css/softphone.css' => 'softphone', 'assets/vendor/jssip/JsSIP.browser.min.js' => 'JsSIP'] as $asset => $needle) {
        $a = $hManager->request('GET', $asset);
        qa_http_check("Softphone varlığı erişilebilir: {$asset}", $a['status'] === 200 && str_contains($a['body'], $needle), "HTTP {$a['status']}");
    }

    // API yetki + CSRF
    $apiUrl = $baseUrl . 'modules/softphone/api.php';
    $r = spApiPost($hNone, $apiUrl, ['action' => 'config'], $token);
    qa_http_check('Yetkisiz kullanıcı API config 403 alır', $r['status'] === 403 && empty($r['json']['ok']), "HTTP {$r['status']}");
    $r = spApiPost($hManager, $apiUrl, ['action' => 'config'], 'bad-token');
    qa_http_check('Geçersiz CSRF jetonu softphone API’de 403 alır', $r['status'] === 403 && empty($r['json']['ok']), "HTTP {$r['status']}");
    $r = spApiPost($hManager, $apiUrl, ['action' => 'config']);
    qa_http_check('CSRF jetonu olmayan POST softphone API’de 403 alır', $r['status'] === 403, "HTTP {$r['status']}");

    $r = spApiPost($hManager, $apiUrl, ['action' => 'config'], $token);
    $cfg = $r['json']['config'] ?? [];
    qa_http_check('API config hazır yapılandırmayı döndürür',
        $r['status'] === 200 && !empty($r['json']['ok']) && !empty($cfg['ready'])
        && ($cfg['sip_user'] ?? '') === $sipUser && ($cfg['extension'] ?? '') === $extension
        && ($cfg['ws_url'] ?? '') !== '' && ($cfg['domain'] ?? '') !== '', "HTTP {$r['status']}");
    qa_http_check('API config, istemcinin SIP kaydı için parolayı döndürür',
        ($cfg['password'] ?? '') === $sipSecret, 'password ' . (isset($cfg['password']) ? 'var' : 'eksik'));
    qa_http_check('API config yanıtı önbelleğe alınmaz (no-store)', stripos($r['headers'], 'Cache-Control: no-store') !== false);

    // İletişim araması
    $r = spApiPost($hManager, $apiUrl, ['action' => 'search', 'q' => $custName], $token);
    $names = array_column($r['json']['results'] ?? [], 'name');
    qa_http_check('Softphone kişi araması müşteriyi bulur', $r['status'] === 200 && in_array($custName, $names, true), "HTTP {$r['status']}");

    // Giden çağrı yaşam döngüsü
    $sipCallId = 'sp-qa-' . $suffix;
    $r = spApiPost($hManager, $apiUrl, ['action' => 'call_start', 'direction' => 'outbound', 'phone' => $phone, 'sip_call_id' => $sipCallId], $token);
    $callId = (int)($r['json']['call']['id'] ?? 0);
    if ($callId > 0) { $created['calls'][] = $callId; }
    qa_http_check('API call_start giden WebRTC çağrısı oluşturur',
        $r['status'] === 200 && $callId > 0 && ($r['json']['call']['provider'] ?? '') === 'webrtc'
        && ($r['json']['call']['status'] ?? '') === 'ringing' && (int)($r['json']['call']['customer_id'] ?? 0) === $customerId,
        "HTTP {$r['status']} call={$callId}");

    $dbCall = $callId > 0 ? $pdo->query('SELECT * FROM calls WHERE id = ' . $callId)->fetch(PDO::FETCH_ASSOC) : [];
    $activityId = (int)($dbCall['activity_id'] ?? 0);
    $activityExists = $activityId > 0 && (bool)$pdo->query('SELECT id FROM activities WHERE id = ' . $activityId)->fetchColumn();
    qa_http_check('Çağrı DB’de webrtc sağlayıcısı, sahip ve aktivite bağlantısıyla kaydedilir',
        !empty($dbCall) && ($dbCall['provider'] ?? '') === 'webrtc' && (int)($dbCall['agent_user_id'] ?? 0) === $manager['id']
        && $activityExists);

    $rDup = spApiPost($hManager, $apiUrl, ['action' => 'call_start', 'direction' => 'outbound', 'phone' => $phone, 'sip_call_id' => $sipCallId], $token);
    qa_http_check('Aynı sip_call_id tekrarı aynı çağrıyı döndürür', $rDup['status'] === 200 && (int)($rDup['json']['call']['id'] ?? 0) === $callId);

    $r = spApiPost($hManager, $apiUrl, ['action' => 'call_answer', 'call_id' => $callId], $token);
    qa_http_check('API call_answer çağrıyı cevaplandı yapar', $r['status'] === 200 && ($r['json']['call']['status'] ?? '') === 'answered' && !empty($r['json']['call']['answered_at']));
    $r = spApiPost($hManager, $apiUrl, ['action' => 'call_ping', 'call_id' => $callId], $token);
    qa_http_check('API call_ping 200 döner', $r['status'] === 200 && !empty($r['json']['ok']));
    $r = spApiPost($hManager, $apiUrl, ['action' => 'call_hold', 'call_id' => $callId, 'hold' => '1'], $token);
    qa_http_check('API call_hold çağrıyı beklemeye alır', $r['status'] === 200 && ($r['json']['call']['status'] ?? '') === 'held');
    $r = spApiPost($hManager, $apiUrl, ['action' => 'call_hold', 'call_id' => $callId, 'hold' => '0'], $token);
    qa_http_check('API call_hold bekletmeden alır', $r['status'] === 200 && ($r['json']['call']['status'] ?? '') === 'answered');
    $r = spApiPost($hManager, $apiUrl, ['action' => 'call_transfer', 'call_id' => $callId, 'target' => '105'], $token);
    $participantCount = $callId > 0 ? (int)$pdo->query("SELECT COUNT(*) FROM call_participants WHERE call_id = {$callId} AND role = 'transfer' AND number = '105'")->fetchColumn() : 0;
    qa_http_check('API call_transfer aktarım katılımcısı kaydeder', $r['status'] === 200 && !empty($r['json']['ok']) && $participantCount === 1);
    $r = spApiPost($hManager, $apiUrl, ['action' => 'call_transfer', 'call_id' => $callId, 'target' => ''], $token);
    qa_http_check('API call_transfer boş hedefi 422 ile reddeder', $r['status'] === 422 && empty($r['json']['ok']));
    $r = spApiPost($hManager, $apiUrl, ['action' => 'call_end', 'call_id' => $callId, 'reason' => 'ended'], $token);
    qa_http_check('API call_end çağrıyı sonlandırır', $r['status'] === 200 && ($r['json']['call']['status'] ?? '') === 'ended' && !empty($r['json']['call']['ended_at']));
    $r = spApiPost($hManager, $apiUrl, ['action' => 'call_end', 'call_id' => $callId, 'reason' => 'ended'], $token);
    qa_http_check('API call_end tekrarı idempotent çalışır', $r['status'] === 200 && ($r['json']['call']['status'] ?? '') === 'ended');

    // Gelen çağrı kaydı
    $r = spApiPost($hManager, $apiUrl, ['action' => 'call_start', 'direction' => 'inbound', 'phone' => $phone, 'sip_call_id' => 'sp-in-' . $suffix], $token);
    $inCallId = (int)($r['json']['call']['id'] ?? 0);
    if ($inCallId > 0) { $created['calls'][] = $inCallId; }
    qa_http_check('API call_start gelen WebRTC çağrısını kaydeder',
        $r['status'] === 200 && $inCallId > 0 && ($r['json']['call']['direction'] ?? '') === 'inbound'
        && ($r['json']['call']['provider'] ?? '') === 'webrtc');
    if ($inCallId > 0) {
        spApiPost($hManager, $apiUrl, ['action' => 'call_end', 'call_id' => $inCallId, 'reason' => 'missed'], $token);
    }

    $pageAfter = $hManager->request('GET', 'modules/softphone/index.php');
    qa_http_check('Geçmiş tablosu WebRTC çağrılarını listeler', $pageAfter['status'] === 200 && str_contains($pageAfter['body'], 'data-call-id="' . $callId . '"'));
} catch (Throwable $e) {
    qa_http_check('Test istisnası', false, $e->getMessage());
} finally {
    softphoneSmokeCleanup($pdo);
}

echo "\nSonuç: {$results['pass']} geçti, {$results['fail']} başarısız.\n";
if ($results['fail'] > 0) {
    echo 'Başarısız: ' . implode(', ', $results['failures']) . "\n";
    exit(1);
}
exit(0);
