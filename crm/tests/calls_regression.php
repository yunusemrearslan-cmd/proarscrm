<?php
/**
 * Proars CRM / IT SM - Çağrı modülü uçtan uca regresyon testi (HTTP + DB + mock santral)
 * Kullanım: php crm/tests/run_regression.php calls
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); echo "CLI only\n"; exit(1); }
require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'calls.php';

$baseUrl = rtrim((string)(getenv('CRM_TEST_BASE_URL') ?: 'http://localhost:8080/crm/'), '/') . '/';
$itsmUrl = preg_replace('#/crm/$#', '/itsm/', $baseUrl);
$pdo = getDBConnection();
$suffix = bin2hex(random_bytes(4));
$created = ['users' => [], 'usernames' => [], 'calls' => [], 'customers' => [], 'tickets' => [], 'outcomes' => []];
$cookies = [];
$res = ['pass' => 0, 'fail' => 0, 'failures' => []];

function ck(string $name, bool $cond, string $detail = ''): void {
    global $res;
    if ($cond) { $res['pass']++; echo "[PASS] {$name}\n"; }
    else { $res['fail']++; $res['failures'][] = $name . ($detail !== '' ? " — {$detail}" : ''); echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}
function inList(array $v): string { return implode(',', array_fill(0, count($v), '?')); }

function callsCleanup(PDO $pdo): void {
    global $created, $cookies;
    static $done = false;
    if ($done) { return; }
    $done = true;
    try {
        foreach ($created['calls'] as $cid) {
            $pdo->prepare('DELETE FROM call_notes WHERE call_id = ?')->execute([$cid]);
            $pdo->prepare('DELETE FROM call_events WHERE call_id = ?')->execute([$cid]);
            $pdo->prepare('DELETE FROM call_participants WHERE call_id = ?')->execute([$cid]);
            $a = $pdo->prepare('SELECT activity_id FROM calls WHERE id = ?'); $a->execute([$cid]);
            $aid = (int)($a->fetchColumn() ?: 0);
            if ($aid > 0) { $pdo->prepare('DELETE FROM activities WHERE id = ?')->execute([$aid]); }
            $pdo->prepare('DELETE FROM calls WHERE id = ?')->execute([$cid]);
        }
        foreach ($created['tickets'] as $tid) {
            $t = $pdo->prepare('SELECT ticket_no FROM tickets WHERE id = ?'); $t->execute([$tid]);
            $tno = (string)($t->fetchColumn() ?: '');
            if ($tno !== '') {
                $ce = $pdo->prepare('SELECT call_id FROM call_events WHERE message LIKE ?'); $ce->execute(['%' . $tno . '%']);
                foreach ($ce->fetchAll(PDO::FETCH_COLUMN) as $cid) { $pdo->prepare('UPDATE calls SET ticket_id = NULL WHERE id = ?')->execute([(int)$cid]); }
            }
            $pdo->prepare('DELETE FROM ticket_events WHERE ticket_id = ?')->execute([$tid]);
            $pdo->prepare('DELETE FROM tickets WHERE id = ?')->execute([$tid]);
        }
        foreach ($created['outcomes'] as $oid) { $pdo->prepare('DELETE FROM call_outcomes WHERE id = ?')->execute([$oid]); }
        foreach ($created['customers'] as $custId) {
            $pdo->prepare('DELETE FROM customer_contacts WHERE customer_id = ?')->execute([$custId]);
            $pdo->prepare('DELETE FROM customers WHERE id = ?')->execute([$custId]);
        }
        foreach ($created['users'] as $uid) {
            $pdo->prepare('DELETE FROM activities WHERE user_id = ?')->execute([$uid]);
            foreach (['user_module_permissions', 'user_telephony'] as $tb) { $pdo->prepare("DELETE FROM $tb WHERE user_id = ?")->execute([$uid]); }
            try { $pdo->prepare("DELETE FROM audit_log WHERE user_id = ?")->execute([$uid]); } catch (Throwable $e) {}
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$uid]);
        }
        foreach ($created['usernames'] as $un) { $pdo->prepare('DELETE FROM login_attempts WHERE username = ?')->execute([$un]); }
    } catch (Throwable $e) { fwrite(STDERR, 'Temizlik hatası: ' . $e->getMessage() . "\n"); }
    foreach ($cookies as $f) { if (is_file($f)) { @unlink($f); } }
}
register_shutdown_function(static function () use ($pdo): void { callsCleanup($pdo); });

final class CallsHttp {
    public string $cookieFile;
    public function __construct(private string $base) {
        $f = tempnam(sys_get_temp_dir(), 'crm_calls_qa_');
        if ($f === false) { throw new RuntimeException('Çerez dosyası oluşturulamadı.'); }
        $this->cookieFile = $f; chmod($f, 0600);
    }
    public function req(string $method, string $path, array $post = [], bool $follow = false): array {
        $url = (str_starts_with($path, 'http') ? $path : $this->base . ltrim($path, '/'));
        $ch = curl_init($url);
        $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => $follow, CURLOPT_MAXREDIRS => 5,
            CURLOPT_COOKIEJAR => $this->cookieFile, CURLOPT_COOKIEFILE => $this->cookieFile, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_USERAGENT => 'ProarsCallsRegression/1.0'];
        if ($method === 'POST') { $opts[CURLOPT_POST] = true; $opts[CURLOPT_POSTFIELDS] = http_build_query($post); }
        else { $opts[CURLOPT_HTTPGET] = true; }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        if ($raw === false) { $e = curl_error($ch); curl_close($ch); throw new RuntimeException("HTTP hatası: {$method} {$url} — {$e}"); }
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $eff = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        curl_close($ch);
        return ['status' => $status, 'headers' => substr($raw, 0, $hs), 'body' => substr($raw, $hs), 'url' => $eff];
    }
    public function csrf(string $html): string
    {
        // Form jetonu (ana oturum) varsa önce onu al; widget ayrı çağrı jetonu taşır.
        if (preg_match_all('/<input\b[^>]*>/i', $html, $tags)) {
            foreach ($tags[0] as $tag) {
                if (preg_match('/name=["\']csrf_token["\']/i', $tag) && preg_match('/value=["\']([^"\']*)["\']/i', $tag, $m)) {
                    return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }
            }
        }
        if (preg_match('/"csrf":"([0-9a-f]{16,})"/', $html, $m)) { return $m[1]; }
        return '';
    }
    public function callsCsrf(string $html): string
    {
        if (preg_match('/"csrf":"([0-9a-f]{16,})"/', $html, $m)) { return $m[1]; }
        return '';
    }
    public function login(string $username, string $password, string $base): void {
        $page = $this->req('GET', $base . 'index.php');
        $token = $this->csrf($page['body']);
        $r = $this->req('POST', $base . 'index.php', ['csrf_token' => $token, 'username' => $username, 'password' => $password], true);
        $p = (string)(parse_url($r['url'], PHP_URL_PATH) ?: '');
        if ($r['status'] !== 200 || str_ends_with($p, '/index.php')) { throw new RuntimeException("Giriş başarısız: {$username}"); }
    }
}

function apiPost(CallsHttp $h, string $url, array $data, ?string $token = null): array {
    if ($token !== null) { $data['csrf_token'] = $token; }
    $r = $h->req('POST', $url, $data);
    $j = json_decode($r['body'], true);
    return ['status' => $r['status'], 'json' => is_array($j) ? $j : null, 'body' => $r['body']];
}

try {
    $probe = @file_get_contents($baseUrl . 'index.php');
    if ($probe === false) { throw new RuntimeException("Sunucuya ulaşılamıyor: {$baseUrl}"); }

    $apiUrl = $baseUrl . 'modules/calls/api.php';
    $itsmApiUrl = $itsmUrl . 'calls_api.php';

    $makeUser = static function (string $label, array $perms, string $role = 'user') use ($pdo, $suffix, &$created): array {
        $username = "qa_calls_{$label}_{$suffix}";
        $password = 'Qa!' . bin2hex(random_bytes(8));
        $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active) VALUES (?, ?, ?, ?, ?, 1)")
            ->execute([$username, "{$username}@example.invalid", password_hash($password, PASSWORD_DEFAULT), "QA Cagri {$label}", $role]);
        $id = (int)$pdo->lastInsertId();
        $created['users'][] = $id; $created['usernames'][] = $username;
        $perm = $pdo->prepare('INSERT INTO user_module_permissions (user_id, module_key, access) VALUES (?, ?, ?)');
        foreach ($perms as $mk => $acc) { $perm->execute([$id, $mk, $acc]); }
        return ['id' => $id, 'username' => $username, 'password' => $password];
    };
    $manage = $makeUser('manage', ['crm.calls' => 'manage', 'itsm.calls' => 'manage', 'itsm.tickets' => 'manage', 'crm.activities' => 'view']);
    $view = $makeUser('view', ['crm.calls' => 'view', 'itsm.calls' => 'view']);
    $none = $makeUser('none', ['crm.activities' => 'view']);
    $manage2 = $makeUser('manage2', ['crm.calls' => 'manage']);
    $ticketOnly = $makeUser('ticketonly', ['itsm.tickets' => 'view']);
    $admin = $makeUser('admin', [], 'admin');

    $phone = '0533' . str_pad((string)random_int(1000000, 9999999), 7, '0', STR_PAD_LEFT);
    $custName = 'QA Cagri Musteri ' . $suffix;
    $pdo->prepare("INSERT INTO customers (customer_type, company_name, phone, is_active, created_at, updated_at) VALUES ('corporate', ?, ?, 1, NOW(), NOW())")
        ->execute([$custName, $phone]);
    $customerId = (int)$pdo->lastInsertId();
    $created['customers'][] = $customerId;

    $hManage = new CallsHttp($baseUrl); $cookies[] = $hManage->cookieFile;
    $hView = new CallsHttp($baseUrl); $cookies[] = $hView->cookieFile;
    $hNone = new CallsHttp($baseUrl); $cookies[] = $hNone->cookieFile;
    $hManage2 = new CallsHttp($baseUrl); $cookies[] = $hManage2->cookieFile;
    $hTicketOnly = new CallsHttp($baseUrl); $cookies[] = $hTicketOnly->cookieFile;
    $hAdmin = new CallsHttp($baseUrl); $cookies[] = $hAdmin->cookieFile;
    $hManage->login($manage['username'], $manage['password'], $baseUrl);
    $hView->login($view['username'], $view['password'], $baseUrl);
    $hNone->login($none['username'], $none['password'], $baseUrl);
    $hManage2->login($manage2['username'], $manage2['password'], $baseUrl);
    $hTicketOnly->login($ticketOnly['username'], $ticketOnly['password'], $baseUrl);
    $hAdmin->login($admin['username'], $admin['password'], $baseUrl);
    ck('QA kullanıcıları CRM oturumu açabildi', true);

    // Yetkisiz kullanıcı: crm.calls / itsm.calls varsayılan kapalı
    $r = $hNone->req('GET', 'modules/calls/index.php');
    ck('Yetkisiz kullanıcı CRM Çağrı Merkezi 403', $r['status'] === 403, "HTTP {$r['status']}");
    $r = $hNone->req('GET', $itsmUrl . 'calls.php');
    ck('Yetkisiz kullanıcı ITSM Çağrı Merkezi 403', $r['status'] === 403, "HTTP {$r['status']}");
    $r = $hNone->req('GET', 'modules/calls/settings.php');
    ck('Yetkisiz kullanıcı santral ayarları 403', $r['status'] === 403, "HTTP {$r['status']}");
    $r = $hNone->req('GET', $baseUrl . 'search.php?q=' . urlencode($phone));
    ck('Çağrı yetkisi olmayan kullanıcı CRM genel aramada engellenmez (404/200)', in_array($r['status'], [200, 404], true), "HTTP {$r['status']}");

    // Görüntüleme kullanıcısı: sayfayı görür, arama başlatamaz
    $r = $hView->req('GET', 'modules/calls/index.php');
    ck('View kullanıcısı CRM listesini görür', $r['status'] === 200 && str_contains($r['body'], 'Çağrı Merkezi'));
    ck('View kullanıcısında arama başlatma düğmesi yok', !str_contains($r['body'], 'id="callQuickDial"'));
    $viewToken = $hView->csrf($r['body']);
    $r = apiPost($hView, $apiUrl, ['action' => 'start', 'customer_id' => $customerId, 'phone' => $phone], $viewToken ?: 'invalid');
    ck('View kullanıcısı API start 403', $r['status'] === 403 && empty($r['json']['ok']), "HTTP {$r['status']}");
    $r = $hView->req('GET', 'modules/calls/settings.php');
    ck('View kullanıcısı santral ayarlarına erişemez (403/302)', in_array($r['status'], [403, 302], true), "HTTP {$r['status']}");
    $r = $hView->req('GET', $itsmUrl . 'calls.php');
    ck('View kullanıcısı ITSM listesini görür, hızlı arama görmez', $r['status'] === 200 && str_contains($r['body'], 'Çağrı Merkezi') && !str_contains($r['body'], 'id="callQuickDial"'));

    // Manage kullanıcısı: sayfa, widget, JS ve ayar erişimi
    $r = $hManage->req('GET', 'modules/calls/index.php');
    ck('Manage kullanıcısı CRM Çağrı Merkezi 200', $r['status'] === 200 && str_contains($r['body'], 'id="callQuickDial"'));
    $pageToken = $hManage->callsCsrf($r['body']);
    ck('Widget yapılandırması çağrı CSRF jetonu içerir', $pageToken !== '');
    $adminCallsPage = $hAdmin->req('GET', 'modules/calls/index.php');
    $adminCallsToken = $hAdmin->callsCsrf($adminCallsPage['body']);
    $adminSettingsPage = $hAdmin->req('GET', 'modules/calls/settings.php');
    $adminMainToken = $hAdmin->csrf($adminSettingsPage['body']);
    ck('Çağrı API jetonu ana form jetonundan ayrıdır', $adminCallsPage['status'] === 200 && $adminSettingsPage['status'] === 200
        && $adminCallsToken !== '' && $adminMainToken !== '' && $adminCallsToken !== $adminMainToken);
    ck('Yüzen çağrı penceresi konteyneri sayfada', str_contains($r['body'], 'id="pcallsWindow"') || str_contains($r['body'], 'pcalls-window'));
    $js = $hManage->req('GET', $baseUrl . 'assets/js/calls.js');
    ck('Çağrı JS yüklenir', $js['status'] === 200 && str_contains($js['body'], 'ProarsCalls'));
    ck('Çağrı JS beforeunload + uygulama içi kapanma onayı içerir', str_contains($js['body'], 'beforeunload') && str_contains($js['body'], 'pcallsLeaveBackdrop') && str_contains($js['body'], 'showLeaveConfirm'));
    ck('Çağrı JS süre sayacı, bekletme, sessize alma, DTMF, aktarma ve ilave arama içerir',
        str_contains($js['body'], 'hold') && str_contains($js['body'], 'mute') && str_contains($js['body'], 'dtmf')
        && str_contains($js['body'], 'transfer_blind') && str_contains($js['body'], 'transfer_attended') && str_contains($js['body'], 'add_call'));
    $r = $hManage->req('GET', 'modules/calls/settings.php');
    ck('Admin olmayan manage kullanıcısı ayarlardan yönlendirilir', in_array($r['status'], [302, 403], true), "HTTP {$r['status']}");

    // Arama API: yetkisiz/CSRF/arama
    $r = apiPost($hManage, $apiUrl, ['action' => 'start', 'customer_id' => $customerId, 'phone' => $phone], 'bad-token');
    ck('Geçersiz CSRF jetonu reddedilir (403)', $r['status'] === 403 && empty($r['json']['ok']), "HTTP {$r['status']}");
    $r = apiPost($hManage, $apiUrl, ['action' => 'start', 'customer_id' => $customerId, 'phone' => $phone]);
    ck('CSRF jetonu olmayan POST reddedilir (403)', $r['status'] === 403, "HTTP {$r['status']}");
    $r = apiPost($hAdmin, $apiUrl, ['action' => 'search', 'q' => $custName], $adminMainToken);
    ck('Ana form jetonu çağrı API’sinde reddedilir (403)', $adminMainToken !== '' && $r['status'] === 403 && empty($r['json']['ok']), "HTTP {$r['status']}");
    $rFirst = apiPost($hAdmin, $apiUrl, ['action' => 'search', 'q' => $custName], $adminCallsToken);
    $rAgain = apiPost($hAdmin, $apiUrl, ['action' => 'search', 'q' => $custName], $adminCallsToken);
    ck('Çağrı API jetonu tüketilmeden tekrar kullanılabilir', $adminCallsToken !== '' && $rFirst['status'] === 200 && $rAgain['status'] === 200
        && !empty($rFirst['json']['ok']) && !empty($rAgain['json']['ok']), "HTTP {$rFirst['status']}/{$rAgain['status']}");
    $r = apiPost($hManage, $apiUrl, ['action' => 'search', 'q' => $custName], $pageToken);
    $found = null;
    foreach (($r['json']['results'] ?? []) as $row) { if ((int)($row['customer_id'] ?? 0) === $customerId) { $found = $row; break; } }
    ck('Müşteri araması telefonla eşleşir', $found !== null && ($found['phone'] ?? '') === $phone, $r['body']);

    // Kapanış durumu (admin tanımlı olanlardan ilki)
    $outcome = $pdo->query("SELECT id, label FROM call_outcomes WHERE is_active = 1 ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if (!$outcome) {
        $pdo->exec("INSERT INTO call_outcomes (code, label, badge, sort_order, is_active, created_at, updated_at) VALUES ('qa_ulasti_{$suffix}', 'QA Ulaşıldı', 'success', 1, 1, NOW(), NOW())");
        $outcome = ['id' => (int)$pdo->lastInsertId(), 'label' => 'QA Ulaşıldı'];
        $created['outcomes'][] = (int)$outcome['id'];
    }
    $outcomeId = (int)$outcome['id'];
    $outcomeLabel = (string)$outcome['label'];
    $pdo->prepare("INSERT INTO call_outcomes (code, label, badge, sort_order, is_active, created_at, updated_at) VALUES (?, ?, 'secondary', 999, 1, NOW(), NOW())")
        ->execute(['qa_gecici_' . $suffix, 'QA Gecici Durum ' . $suffix]);
    $created['outcomes'][] = (int)$pdo->lastInsertId();

    // 1. Arama başlatma + aktivite
    $r = apiPost($hManage, $apiUrl, ['action' => 'start', 'customer_id' => $customerId, 'phone' => $phone], $pageToken);
    $call = $r['json']['call'] ?? [];
    $callId = (int)($call['id'] ?? 0);
    ck('Arama başlatma başarılı (mock originate)', $r['status'] === 200 && !empty($r['json']['ok']) && $callId > 0, "HTTP {$r['status']} " . substr($r['body'], 0, 200));
    if ($callId > 0) { $created['calls'][] = $callId; }
    $dbCall = $callId > 0 ? (callsGet($pdo, $callId) ?? []) : [];
    ck('Çağrı DB kaydı: giden, ringing, sahip ajan, mock sağlayıcı', ($dbCall['direction'] ?? '') === 'outbound' && ($dbCall['status'] ?? '') === 'ringing'
        && (int)($dbCall['agent_user_id'] ?? 0) === $manage['id'] && ($dbCall['provider'] ?? '') === 'mock' && !empty($dbCall['provider_call_id']));
    ck('Çağrı numarası CL- yılı biçiminde', str_starts_with((string)($dbCall['call_no'] ?? ''), 'CL-' . date('Y') . '-'));
    $actId = (int)($dbCall['activity_id'] ?? 0);
    $act = $actId > 0 ? $pdo->query('SELECT * FROM activities WHERE id = ' . $actId)->fetch(PDO::FETCH_ASSOC) : null;
    ck('Arama aktivite kaydı oluşturur (activity_type=call, call_id, müşteri bağlı)', $act && $act['activity_type'] === 'call'
        && (int)($act['call_id'] ?? 0) === $callId && ($act['linked_type'] ?? '') === 'customer' && (int)($act['linked_id'] ?? 0) === $customerId
        && (int)($act['user_id'] ?? 0) === $manage['id']);
    $evCount = (int)$pdo->query("SELECT COUNT(*) FROM call_events WHERE call_id = {$callId} AND event_type = 'dialing'")->fetchColumn();
    ck('Çağrı olayı (dialing) kaydedilir', $evCount === 1);

    // 2. Poll
    $r = apiPost($hManage, $apiUrl, ['action' => 'poll', 'call_id' => $callId], $pageToken);
    ck('Poll çağrı ve kapanış durumlarını döndürür', $r['status'] === 200 && (int)($r['json']['call']['id'] ?? 0) === $callId
        && count($r['json']['outcomes'] ?? []) >= 5);
    $labels = array_column($r['json']['outcomes'] ?? [], 'label');
    ck('Varsayılan kapanış durumları mevcut', !array_diff(['Ulaşıldı', 'Ulaşılmadı', 'Yanlış numara'], $labels));

    // 3. Görüşme notu (otomatik kayıt, güncelleme, silme yok)
    $r = apiPost($hManage, $apiUrl, ['action' => 'note', 'call_id' => $callId, 'body' => 'QA ilk görüşme notu ' . $suffix], $pageToken);
    ck('Görüşme notu kaydedilir', $r['status'] === 200 && !empty($r['json']['ok']));
    $note2 = 'QA güncel görüşme notu ' . $suffix;
    $r = apiPost($hManage, $apiUrl, ['action' => 'note', 'call_id' => $callId, 'body' => $note2], $pageToken);
    ck('Görüşme notu güncellenir', $r['status'] === 200 && !empty($r['json']['ok']));
    $noteRows = $pdo->prepare('SELECT body FROM call_notes WHERE call_id = ?'); $noteRows->execute([$callId]);
    $notes = $noteRows->fetchAll(PDO::FETCH_COLUMN);
    ck('Tek not satırı güncellenir (kopya açılmaz)', count($notes) === 1 && $notes[0] === $note2);
    $dbCall = callsGet($pdo, $callId) ?? [];
    ck('Çağrı interaction_note alanı güncel notu taşır', ($dbCall['interaction_note'] ?? '') === $note2);
    $actRow = $pdo->query('SELECT * FROM activities WHERE id = ' . $actId)->fetch(PDO::FETCH_ASSOC) ?: [];
    ck('Aktivite güncel notu içerir', str_contains(json_encode($actRow, JSON_UNESCAPED_UNICODE), $note2));
    $r = apiPost($hManage, $apiUrl, ['action' => 'note', 'call_id' => $callId, 'body' => '   '], $pageToken);
    $noteRows = $pdo->prepare('SELECT body FROM call_notes WHERE call_id = ?'); $noteRows->execute([$callId]);
    $blankNotes = $noteRows->fetchAll(PDO::FETCH_COLUMN);
    ck('Boş not mevcut notu sıfırlamaz', $r['status'] === 200 && !empty($r['json']['note']['unchanged']) && count($blankNotes) === 1 && $blankNotes[0] === $note2);

    // 4. Kapanış durumu (çağrı sürerken de kaydedilir)
    $r = apiPost($hManage, $apiUrl, ['action' => 'outcome', 'call_id' => $callId, 'outcome_id' => $outcomeId], $pageToken);
    ck('Kapanış durumu kaydedilir', $r['status'] === 200 && (int)($r['json']['call']['outcome_id'] ?? 0) === $outcomeId && ($r['json']['call']['outcome_label'] ?? '') === $outcomeLabel);
    $r = apiPost($hManage, $apiUrl, ['action' => 'outcome', 'call_id' => $callId, 'outcome_id' => 99999999], $pageToken);
    ck('Geçersiz kapanış durumu reddedilir (422)', $r['status'] === 422 && empty($r['json']['ok']));
    $r = apiPost($hManage, $apiUrl, ['action' => 'outcome', 'call_id' => $callId, 'outcome_id' => $outcomeId], $pageToken);

    // 5. Çağrı kontrolleri
    $checks = [
        ['control', 'answer', '', 'answered'],
        ['control', 'hold', '', 'held'],
        ['control', 'unhold', '', 'answered'],
        ['control', 'mute', '', 'answered'],
        ['control', 'unmute', '', 'answered'],
        ['control', 'dtmf', '123#', 'answered'],
        ['add_call', '', '107', 'answered'],
        ['transfer_attended', '', '106', 'answered'],
    ];
    foreach ($checks as [$act2, $ctl, $val, $expectStatus]) {
        $payload = ['action' => $act2, 'call_id' => $callId];
        if ($ctl !== '') { $payload['control'] = $ctl; }
        if ($val !== '') { $payload['value'] = $val; }
        $r = apiPost($hManage, $apiUrl, $payload, $pageToken);
        $st = $r['json']['call']['status'] ?? '';
        ck("Çağrı işlemi {$act2}" . ($ctl ? "/{$ctl}" : '') . " → {$expectStatus}", $r['status'] === 200 && !empty($r['json']['ok']) && $st === $expectStatus, "HTTP {$r['status']} " . substr($r['body'], 0, 150));
    }
    $p = $pdo->prepare('SELECT role, number, left_at FROM call_participants WHERE call_id = ? ORDER BY id'); $p->execute([$callId]);
    $parts = $p->fetchAll(PDO::FETCH_ASSOC);
    ck('İlave arama katılımcısı kaydedilir (third)', in_array('third', array_column($parts, 'role'), true) && in_array('107', array_column($parts, 'number'), true));
    ck('Danışma araması katılımcısı kaydedilir (consult)', in_array('consult', array_column($parts, 'role'), true));
    $r = apiPost($hManage, $apiUrl, ['action' => 'transfer_cancel', 'call_id' => $callId], $pageToken);
    ck('Danışma araması iptal edilir, çağrı sürer', $r['status'] === 200 && ($r['json']['call']['status'] ?? '') === 'answered');
    $left = $pdo->prepare("SELECT left_at FROM call_participants WHERE call_id = ? AND role = 'consult'"); $left->execute([$callId]);
    ck('İptal edilen danışma katılımcısı kapanış zamanı alır', !empty($left->fetchColumn()));

    // 6. Detay sayfası + sahiplik
    $r = $hManage->req('GET', 'modules/calls/detail.php?id=' . $callId);
    ck('Çağrı detay sayfası 200 ve içerik doğru', $r['status'] === 200 && str_contains($r['body'], $note2) && str_contains($r['body'], (string)$dbCall['call_no']));
    $r = $hManage2->req('GET', 'modules/calls/index.php');
    $token2 = $hManage2->csrf($r['body']);
    ck('Diğer ajan listesinde bu çağrı görünmez', !str_contains($r['body'], (string)$dbCall['call_no']));
    $r = $hManage2->req('GET', 'modules/calls/detail.php?id=' . $callId);
    ck('Diğer ajan detay sayfasında 403', $r['status'] === 403, "HTTP {$r['status']}");
    $r = apiPost($hManage2, $apiUrl, ['action' => 'note', 'call_id' => $callId, 'body' => 'yetkisiz'], $token2);
    ck('Diğer ajan başkasının çağrısına not yazamaz (403)', $r['status'] === 403, "HTTP {$r['status']}");
    $r = apiPost($hManage2, $apiUrl, ['action' => 'outcome', 'call_id' => $callId, 'outcome_id' => $outcomeId], $token2);
    ck('Diğer ajan başkasının çağrısına kapanış durumu yazamaz (403)', $r['status'] === 403, "HTTP {$r['status']}");
    $r = apiPost($hManage2, $apiUrl, ['action' => 'end', 'call_id' => $callId], $token2);
    ck('Diğer ajan başkasının çağrısını sonlandıramaz (403)', $r['status'] === 403, "HTTP {$r['status']}");

    $r = apiPost($hManage2, $apiUrl, ['action' => 'poll', 'call_id' => $callId], $token2);
    ck('Diğer ajan poll ile başkasının çağrısını göremez', $r['status'] === 200 && is_array($r['json']) && array_key_exists('call', $r['json']) && $r['json']['call'] === null);

    // Atanmamış çağrı havuzu ve üstlenme
    $poolCall = callsCreate($pdo, ['direction' => 'inbound', 'provider' => 'mock', 'provider_call_id' => 'qa-pool-' . $suffix, 'from_number' => '05331110022', 'to_number' => '101', 'status' => 'ringing'], 0);
    $poolId = (int)($poolCall['id'] ?? 0);
    if ($poolId > 0) { $created['calls'][] = $poolId; }
    $r = apiPost($hManage, $apiUrl, ['action' => 'poll', 'call_id' => $poolId], $pageToken);
    ck('Atanmamış çağrı havuzda görünür', $poolId > 0 && $r['status'] === 200 && (int)($r['json']['call']['id'] ?? 0) === $poolId);
    $r = apiPost($hManage, $apiUrl, ['action' => 'claim', 'call_id' => $poolId], $pageToken);
    ck('Ajan atanmamış çağrıyı üstlenir', $r['status'] === 200 && (int)($r['json']['call']['agent_user_id'] ?? 0) === $manage['id']);
    $r = apiPost($hManage2, $apiUrl, ['action' => 'claim', 'call_id' => $poolId], $token2);
    ck('Başka ajan üstlenilmiş çağrıyı alamaz (409)', $r['status'] === 409, "HTTP {$r['status']}");
    $r = apiPost($hManage, $apiUrl, ['action' => 'end', 'call_id' => $poolId], $pageToken);

    // 7. Sonlandırma (kapanış durumu ile) ve sonrası
    $r = apiPost($hManage, $apiUrl, ['action' => 'end', 'call_id' => $callId, 'outcome_id' => 99999999], $pageToken);
    $still = callsGet($pdo, $callId) ?: [];
    ck('Geçersiz kapanış durumuyla bitirme reddedilir, çağrı sürer', $r['status'] === 422 && empty($r['json']['ok']) && ($still['status'] ?? '') !== 'ended', "HTTP {$r['status']}");
    $r = apiPost($hManage, $apiUrl, ['action' => 'end', 'call_id' => $callId, 'outcome_id' => $outcomeId], $pageToken);
    ck('Çağrı sonlandırılır', $r['status'] === 200 && ($r['json']['call']['status'] ?? '') === 'ended' && !empty($r['json']['call']['ended_at'])
        && ($r['json']['hangup_ok'] ?? false) === true && empty($r['json']['warning']));

    // Worker yokken sonlandırma: ikinci mock çağrı da API üzerinden ended olur, kullanıcıya gereksiz uyarı verilmez.
    $r = apiPost($hManage, $apiUrl, ['action' => 'start', 'customer_id' => $customerId, 'phone' => $phone], $pageToken);
    $noWorkerCallId = (int)($r['json']['call']['id'] ?? 0);
    if ($noWorkerCallId > 0) { $created['calls'][] = $noWorkerCallId; }
    $r = $noWorkerCallId > 0 ? apiPost($hManage, $apiUrl, ['action' => 'end', 'call_id' => $noWorkerCallId], $pageToken) : ['status' => 0, 'json' => null, 'body' => ''];
    $noWorkerDb = $noWorkerCallId > 0 ? (callsGet($pdo, $noWorkerCallId) ?? []) : [];
    ck('Worker yokken sonlandırma: API çağrıyı ended yapar, uyarı dönmez', $noWorkerCallId > 0
        && $r['status'] === 200 && !empty($r['json']['ok']) && ($r['json']['call']['status'] ?? '') === 'ended'
        && ($r['json']['hangup_ok'] ?? false) === true && empty($r['json']['warning'])
        && ($noWorkerDb['status'] ?? '') === 'ended' && !empty($noWorkerDb['ended_at']),
        "HTTP {$r['status']} " . substr((string)($r['body'] ?? ''), 0, 180));
    $dbCall = callsGet($pdo, $callId) ?? [];
    $actRow = $pdo->query('SELECT * FROM activities WHERE id = ' . $actId)->fetch(PDO::FETCH_ASSOC) ?: [];
    ck('Sonlanan çağrı aktivitesi tamamlanır', ($actRow['status'] ?? '') === 'completed' && !empty($actRow['completed_at']), (string)($actRow['status'] ?? ''));
    $r = apiPost($hManage, $apiUrl, ['action' => 'note', 'call_id' => $callId, 'body' => 'sonradan not'], $pageToken);
    ck('Sonlanmış çağrıya kısa süre içinde not yazılır', $r['status'] === 200 && ($r['json']['call']['interaction_note'] ?? '') === 'sonradan not', "HTTP {$r['status']}");
    $pdo->prepare('UPDATE calls SET ended_at = DATE_SUB(NOW(), INTERVAL 20 MINUTE) WHERE id = ?')->execute([$callId]);
    $r = apiPost($hManage, $apiUrl, ['action' => 'note', 'call_id' => $callId, 'body' => 'geç not'], $pageToken);
    ck('Süre geçince sonlanmış çağrı notu reddedilir (409)', $r['status'] === 409, "HTTP {$r['status']}");
    $r = apiPost($hManage, $apiUrl, ['action' => 'control', 'call_id' => $callId, 'control' => 'hold'], $pageToken);
    ck('Sonlanmış çağrıya kontrol uygulanamaz (409)', $r['status'] === 409, "HTTP {$r['status']}");

    // 7b. Uzaktan kapanan çağrı: poll ended döner, not düzenlenebilir kalır ve kaydedilir
    $remoteChannel = 'qa-remote-' . $suffix;
    $remoteCall = callsCreate($pdo, ['direction' => 'outbound', 'provider' => 'asterisk', 'provider_call_id' => $remoteChannel,
        'from_number' => '101', 'to_number' => '05330001144', 'extension' => '101', 'agent_user_id' => $manage['id'], 'status' => 'answered'], $manage['id']);
    $remoteId = (int)($remoteCall['id'] ?? 0);
    if ($remoteId > 0) { $created['calls'][] = $remoteId; }
    $remoteEventId = $remoteId > 0 ? callsProcessProviderEvent($pdo, ['type' => 'hangup', 'channel_id' => $remoteChannel]) : 0;
    $r = $remoteId > 0 ? apiPost($hManage, $apiUrl, ['action' => 'poll', 'call_id' => $remoteId], $pageToken) : ['status' => 0, 'json' => null, 'body' => ''];
    ck('Uzaktan kapanan çağrı poll ile ended döner, not alanı düzenlenebilir kalır', $remoteId > 0 && $remoteEventId === $remoteId
        && $r['status'] === 200 && ($r['json']['call']['status'] ?? '') === 'ended' && ($r['json']['call']['note_editable'] ?? false) === true,
        "HTTP {$r['status']} " . substr((string)($r['body'] ?? ''), 0, 180));
    $remoteNote = 'Uzaktan kapanırken yazılan not ' . $suffix;
    $r = $remoteId > 0 ? apiPost($hManage, $apiUrl, ['action' => 'note', 'call_id' => $remoteId, 'body' => $remoteNote], $pageToken) : ['status' => 0, 'json' => null, 'body' => ''];
    $remoteDb = $remoteId > 0 ? (callsGet($pdo, $remoteId) ?? []) : [];
    $remoteNoteStmt = $pdo->prepare('SELECT body FROM call_notes WHERE call_id = ? AND author_user_id = ?');
    $remoteNoteStmt->execute([$remoteId, $manage['id']]);
    $remoteStored = (string)($remoteNoteStmt->fetchColumn() ?: '');
    ck('Uzaktan kapanan çağrıda yazılmakta olan not kaydedilir', $r['status'] === 200
        && ($r['json']['call']['interaction_note'] ?? '') === $remoteNote
        && ($remoteDb['interaction_note'] ?? '') === $remoteNote && $remoteStored === $remoteNote,
        "HTTP {$r['status']} " . substr((string)($r['body'] ?? ''), 0, 180));

    // 8. Kör aktarma (ikinci çağrı)
    $r = apiPost($hManage, $apiUrl, ['action' => 'start', 'phone' => '05339998877'], $pageToken);
    $call2 = (int)($r['json']['call']['id'] ?? 0);
    if ($call2 > 0) { $created['calls'][] = $call2; }
    ck('Müşterisiz numaraya arama başlatılır', $r['status'] === 200 && $call2 > 0);
    $r = apiPost($hManage, $apiUrl, ['action' => 'transfer_blind', 'call_id' => $call2, 'value' => '105'], $pageToken);
    ck('Kör aktarım çağrıyı sonlandırır', $r['status'] === 200 && ($r['json']['call']['status'] ?? '') === 'ended');
    $tr = $pdo->prepare("SELECT COUNT(*) FROM call_participants WHERE call_id = ? AND role = 'transfer' AND number = '105'"); $tr->execute([$call2]);
    ck('Kör aktarım hedefi katılımcı olarak kaydedilir', (int)$tr->fetchColumn() === 1);
    $r = apiPost($hManage, $apiUrl, ['action' => 'transfer_complete', 'call_id' => $call2], $pageToken);
    ck('Sonlanmış çağrıda aktarım reddedilir (409)', $r['status'] === 409, "HTTP {$r['status']}");

    // 9. Silme uç noktası yok
    $r = apiPost($hManage, $apiUrl, ['action' => 'delete', 'call_id' => $callId], $pageToken);
    ck('Bilinmeyen/silme işlemi reddedilir (400)', $r['status'] === 400 && (int)$pdo->query("SELECT COUNT(*) FROM calls WHERE id = {$callId}")->fetchColumn() === 1);
    $src = file_get_contents(__DIR__ . '/../includes/calls.php') . file_get_contents(__DIR__ . '/../includes/calls_api.php');
    ck('Çağrı servisi/API kaynak kodunda DELETE FROM veya delete işlemi yok', stripos($src, 'DELETE FROM') === false && !preg_match("/action\s*===\s*'delete'/", $src));

    // 10. ITSM: liste, hızlı arama, çağrı başlatma ve detay
    $r = $hManage->req('GET', $itsmUrl . 'calls.php');
    ck('ITSM Çağrı Merkezi 200 ve hızlı arama içerir', $r['status'] === 200 && str_contains($r['body'], 'id="callQuickDial"') && str_contains($r['body'], 'pcalls'));
    $r = apiPost($hManage, $itsmApiUrl, ['action' => 'search', 'q' => $custName], $pageToken);
    ck('ITSM API müşteri araması yapar', $r['status'] === 200 && !empty($r['json']['ok']) && str_contains($r['body'], $phone));
    $r = apiPost($hManage, $itsmApiUrl, ['action' => 'start', 'customer_id' => $customerId, 'phone' => $phone], $pageToken);
    $icallId = (int)($r['json']['call']['id'] ?? 0);
    if ($icallId > 0) { $created['calls'][] = $icallId; }
    ck('ITSM API arama başlatır (scope itsm)', $r['status'] === 200 && $icallId > 0, "HTTP {$r['status']} " . substr($r['body'], 0, 150));
    $r = apiPost($hManage, $itsmApiUrl, ['action' => 'note', 'call_id' => $icallId, 'body' => 'ITSM ön notu ' . $suffix], $pageToken);
    ck('ITSM API görüşme notu kaydeder', $r['status'] === 200 && !empty($r['json']['ok']));
    $r = $hManage->req('GET', $itsmUrl . 'call.php?id=' . $icallId);
    ck('ITSM çağrı detay sayfası 200, not ve talep bağlantısı içerir', $r['status'] === 200
        && str_contains($r['body'], 'ITSM ön notu ' . $suffix) && str_contains($r['body'], 'ticket_new.php?call_id=' . $icallId));
    $r = $hManage2->req('GET', $itsmUrl . 'call.php?id=' . $icallId);
    ck('ITSM yetkisi olmayan kullanıcı çağrı detayında 403', $r['status'] === 403, "HTTP {$r['status']}");
    $r = apiPost($hView, $itsmApiUrl, ['action' => 'start', 'phone' => '05331112233'], $hView->csrf($hView->req('GET', $itsmUrl . 'calls.php')['body']) ?: 'x');
    ck('ITSM view kullanıcısı API start 403', $r['status'] === 403, "HTTP {$r['status']}");

    // 11. ITSM ticket_new: çağrıdan ön dolgu ve bağlama
    $r = $hManage->req('GET', $itsmUrl . 'ticket_new.php?call_id=' . $icallId);
    ck('ticket_new çağrıdan ön dolgu yapar', $r['status'] === 200 && str_contains($r['body'], 'name="call_id" value="' . $icallId . '"')
        && str_contains($r['body'], 'Telefon çağrısı') && str_contains($r['body'], 'ITSM ön notu ' . $suffix));
    ck('ticket_new sayfasında kaçış dizisi metni görünmez', !str_contains($r['body'], '\n<div class="page-header">'));
    $ticketToken = $hManage->csrf($r['body']);
    $subject = 'QA Cagri Talep ' . $suffix;
    $r = $hManage->req('POST', $itsmUrl . 'ticket_new.php', [
        'csrf_token' => $ticketToken, 'call_id' => $icallId, 'customer_id' => $customerId, 'device_id' => 0, 'category_id' => 0,
        'priority' => 'normal', 'channel' => 'phone', 'assigned_user_id' => 0, 'subject' => $subject, 'description' => 'ITSM ön notu ' . $suffix,
    ]);
    $ticketId = 0;
    if (preg_match('/ticket\.php\?id=(\d+)/', (string)$r['headers'], $m)) { $ticketId = (int)$m[1]; }
    if ($ticketId === 0) {
        $findT = $pdo->prepare('SELECT id FROM tickets WHERE subject = ? ORDER BY id DESC LIMIT 1'); $findT->execute([$subject]);
        $ticketId = (int)($findT->fetchColumn() ?: 0);
    }
    if ($ticketId > 0) { $created['tickets'][] = $ticketId; }
    ck('Çağrıdan ITSM talebi oluşturulur', $ticketId > 0, "HTTP {$r['status']} " . substr(strip_tags($r['body']), 0, 160));
    $icall = callsGet($pdo, $icallId) ?: [];
    ck('Çağrı talebe bağlanır (ticket_id, linked_type=ticket, linked_id)', (int)($icall['ticket_id'] ?? 0) === $ticketId
        && ($icall['linked_type'] ?? '') === 'ticket' && (int)($icall['linked_id'] ?? 0) === $ticketId);
    $iact = $pdo->query('SELECT * FROM activities WHERE id = ' . (int)($icall['activity_id'] ?? 0))->fetch(PDO::FETCH_ASSOC) ?: [];
    ck('Çağrı aktivitesi talebe bağlanır', ($iact['linked_type'] ?? '') === 'ticket' && (int)($iact['linked_id'] ?? 0) === $ticketId);
    $tev = $pdo->prepare("SELECT COUNT(*) FROM call_events WHERE call_id = ? AND event_type = 'ticket_created'"); $tev->execute([$icallId]);
    ck('Çağrıya talep oluşturma olayı eklenir', (int)$tev->fetchColumn() === 1);

    // 12. ITSM talep detayında bağlı aramalar kartı
    $r = $hManage->req('GET', $itsmUrl . 'ticket.php?id=' . $ticketId);
    ck('ITSM talep sayfası Bağlı Aramalar kartında çağrıyı gösterir', $r['status'] === 200
        && str_contains($r['body'], 'Bağlı Aramalar') && str_contains($r['body'], (string)($icall['call_no'] ?? ''))
        && str_contains($r['body'], 'data-call-start="1"'));
    $r = $hTicketOnly->req('GET', $itsmUrl . 'ticket.php?id=' . $ticketId);
    ck('itsm.calls görünümü olmayan kullanıcı Bağlı Aramalar kartını görmez', $r['status'] === 200
        && !str_contains($r['body'], 'Bağlı Aramalar') && !str_contains($r['body'], (string)($icall['call_no'] ?? '')));

    // 13. Kullanıcı silme devri: çağrı kaydı ve not korunur
    $ownCall = callsCreate($pdo, ['direction' => 'outbound', 'provider' => 'mock', 'to_number' => '05330001122', 'agent_user_id' => $manage2['id'], 'status' => 'ringing'], $manage2['id']);
    $ownId = (int)($ownCall['id'] ?? 0);
    if ($ownId > 0) { $created['calls'][] = $ownId; }
    callsSaveNote($pdo, $ownId, $manage2['id'], 'Devir notu ' . $suffix);
    $transferred = callsTransferOwnership($pdo, $manage2['id'], $manage['id']);
    $ownAfter = callsGet($pdo, $ownId) ?: [];
    $noteCount = (int)$pdo->query("SELECT COUNT(*) FROM call_notes WHERE call_id = {$ownId}")->fetchColumn();
    ck('Silinen kullanıcının çağrısı devredilir, not korunur', (int)($ownAfter['agent_user_id'] ?? 0) === $manage['id'] && $noteCount === 1 && (int)($transferred['calls'] ?? 0) >= 1);

    // 14. Kullanıcı dahilisi benzersizliği
    $uniqExt = '9' . substr($suffix, 0, 6);
    $pdo->prepare('DELETE FROM user_telephony WHERE extension = ?')->execute([$uniqExt]);
    $pdo->prepare('INSERT INTO user_telephony (user_id, extension) VALUES (?, ?)')->execute([$manage['id'], $uniqExt]);
    $dupBlocked = false;
    try {
        $pdo->prepare('INSERT INTO user_telephony (user_id, extension) VALUES (?, ?)')->execute([$manage2['id'], $uniqExt]);
    } catch (PDOException $e) {
        $dupBlocked = ((int)($e->errorInfo[1] ?? 0) === 1062);
    }
    $pdo->prepare('DELETE FROM user_telephony WHERE extension = ?')->execute([$uniqExt]);
    ck('Kullanıcı dahilisi benzersizdir', $dupBlocked);

    // 15. Bağlantı testi formdaki değerleri kullanır, ayarı kaydetmez
    $savedBefore = (string)$pdo->query("SELECT COALESCE((SELECT setting_value FROM settings WHERE setting_key = 'telephony_provider' LIMIT 1), '')")->fetchColumn();
    $adminPage = $hAdmin->req('GET', 'modules/calls/settings.php');
    $adminToken = $hAdmin->csrf($adminPage['body']);
    ck('Admin santral ayarları sayfasını açar', $adminPage['status'] === 200 && $adminToken !== '');
    $r = $hAdmin->req('POST', 'modules/calls/settings.php', [
        'csrf_token' => $adminToken, 'action' => 'test_connection', 'provider' => 'asterisk', 'enabled' => '1',
        'ami_host' => '127.0.0.1', 'ami_port' => '1', 'ami_user' => '', 'ari_url' => '', 'ari_user' => '', 'context' => 'from-internal',
    ]);
    $afterTest = $hAdmin->req('GET', 'modules/calls/settings.php');
    $savedAfter = (string)$pdo->query("SELECT COALESCE((SELECT setting_value FROM settings WHERE setting_key = 'telephony_provider' LIMIT 1), '')")->fetchColumn();
    ck('Bağlantı testi formdaki değerlerle çalışır ve ayarı kaydetmez', $r['status'] === 302
        && str_contains($afterTest['body'], 'AMI kullanıcı/şifre tanımlı değil') && $savedBefore === $savedAfter);
} catch (Throwable $e) {
    ck('Test istisnası', false, $e->getMessage());
} finally {
    callsCleanup($pdo);
}

echo "\nSonuç: {$res['pass']} geçti, {$res['fail']} başarısız.\n";
if ($res['fail'] > 0) {
    echo 'Başarısız: ' . implode(', ', $res['failures']) . "\n";
    exit(1);
}
exit(0);
