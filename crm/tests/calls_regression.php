<?php
/**
 * Proars CRM / IT SM - Çağrı modülü uçtan uca regresyon testi (HTTP + DB + mock santral)
 * Kullanım: php crm/tests/run_regression.php calls
 */
declare(strict_types=1);
require_once __DIR__ . '/qa_db_helper.php';
if (PHP_SAPI !== 'cli') { http_response_code(403); echo "CLI only\n"; exit(1); }
require_once __DIR__ . '/qa_bootstrap.php';
require_once INCLUDES_PATH . 'calls.php';

$baseUrl = rtrim((string)(getenv('CRM_TEST_BASE_URL') ?: 'http://localhost:8080/crm/'), '/') . '/';
$itsmUrl = preg_replace('#/crm/$#', '/itsm/', $baseUrl);
$suffix = bin2hex(random_bytes(4));
$created = ['users' => [], 'usernames' => [], 'calls' => [], 'customers' => [], 'tickets' => [], 'outcomes' => []];
$cookieFiles = [];
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];

// Test mock santral bekler. QA veritabaninda saglayiciyi mock'a sabitle.
// Canli veritabaninda bu ayara dokunulmaz.
if (str_ends_with((string)DB_NAME, '_qa')) {
    $mockSet = $pdo->prepare("UPDATE settings SET setting_value = 'mock' WHERE setting_key = 'telephony_provider'");
    $mockSet->execute();
    if ($mockSet->rowCount() === 0) {
        $pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('telephony_provider', 'mock')")->execute();
    }
}

function callsCleanup(PDO $pdo): void {
    global $created, $cookieFiles;
    qaCleanup($pdo, function (PDO $pdo) use ($created, $cookieFiles) {
        static $done = false;
        if ($done) { return; }
        $done = true;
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
    });
}
register_shutdown_function(static function () use ($pdo): void { callsCleanup($pdo); });

function apiPost(QaHttpClient $h, string $url, array $data, ?string $token = null): array {
    if ($token !== null) { $data['csrf_token'] = $token; }
    $r = $h->request('POST', $url, $data);
    $j = json_decode($r['body'], true);
    return ['status' => $r['status'], 'json' => is_array($j) ? $j : null, 'body' => $r['body']];
}

try {
    if (!qa_http_probe($baseUrl . 'index.php')) { throw new RuntimeException("Sunucuya ulaşılamıyor: {$baseUrl}"); }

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
    $ticketCallsView = $makeUser('ticketcallsview', ['itsm.tickets' => 'view', 'itsm.calls' => 'view']);
    $admin = $makeUser('admin', [], 'admin');

    $phone = '0533' . str_pad((string)random_int(1000000, 9999999), 7, '0', STR_PAD_LEFT);
    $custName = 'QA Cagri Musteri ' . $suffix;
    $pdo->prepare("INSERT INTO customers (customer_type, company_name, phone, is_active, created_at, updated_at) VALUES ('corporate', ?, ?, 1, NOW(), NOW())")
        ->execute([$custName, $phone]);
    $customerId = (int)$pdo->lastInsertId();
    $created['customers'][] = $customerId;

    $hManage = new QaHttpClient($baseUrl); $cookieFiles[] = $hManage->cookieFile;
    $hView = new QaHttpClient($baseUrl); $cookieFiles[] = $hView->cookieFile;
    $hNone = new QaHttpClient($baseUrl); $cookieFiles[] = $hNone->cookieFile;
    $hManage2 = new QaHttpClient($baseUrl); $cookieFiles[] = $hManage2->cookieFile;
    $hTicketOnly = new QaHttpClient($baseUrl); $cookieFiles[] = $hTicketOnly->cookieFile;
    $hTicketCallsView = new QaHttpClient($baseUrl); $cookieFiles[] = $hTicketCallsView->cookieFile;
    $hAdmin = new QaHttpClient($baseUrl); $cookieFiles[] = $hAdmin->cookieFile;
    $hManage->login($manage['username'], $manage['password'], $baseUrl);
    $hView->login($view['username'], $view['password'], $baseUrl);
    $hNone->login($none['username'], $none['password'], $baseUrl);
    $hManage2->login($manage2['username'], $manage2['password'], $baseUrl);
    $hTicketOnly->login($ticketOnly['username'], $ticketOnly['password'], $baseUrl);
    $hTicketCallsView->login($ticketCallsView['username'], $ticketCallsView['password'], $baseUrl);
    $hAdmin->login($admin['username'], $admin['password'], $baseUrl);
    qa_http_check('QA kullanıcıları CRM oturumu açabildi', true);

    // Yetkisiz kullanıcı: crm.calls / itsm.calls varsayılan kapalı
    $r = $hNone->request('GET', 'modules/calls/index.php');
    qa_http_check('Yetkisiz kullanıcı CRM Çağrı Merkezi 403', $r['status'] === 403, "HTTP {$r['status']}");
    $r = $hNone->request('GET', $itsmUrl . 'calls.php');
    qa_http_check('Yetkisiz kullanıcı ITSM Çağrı Merkezi 403', $r['status'] === 403, "HTTP {$r['status']}");
    $r = $hNone->request('GET', 'modules/calls/settings.php');
    qa_http_check('Yetkisiz kullanıcı santral ayarları 403', $r['status'] === 403, "HTTP {$r['status']}");
    $r = $hNone->request('GET', 'modules/search/search.php?q=' . urlencode($phone));
    qa_http_check('Çağrı yetkisi olmayan kullanıcı CRM genel aramada engellenmez (404/200)', in_array($r['status'], [200, 404], true), "HTTP {$r['status']}");

    // Görüntüleme kullanıcısı: sayfayı görür, arama başlatamaz
    $r = $hView->request('GET', 'modules/calls/index.php');
    qa_http_check('View kullanıcısı CRM listesini görür', $r['status'] === 200 && str_contains($r['body'], 'Çağrı Merkezi'));
    qa_http_check('View kullanıcısında arama başlatma düğmesi yok', !str_contains($r['body'], 'id="callQuickDial"'));
    $viewToken = $hView->csrf($r['body']);
    $r = apiPost($hView, $apiUrl, ['action' => 'start', 'customer_id' => $customerId, 'phone' => $phone], $viewToken ?: 'invalid');
    qa_http_check('View kullanıcısı API start 403', $r['status'] === 403 && empty($r['json']['ok']), "HTTP {$r['status']}");
    $r = $hView->request('GET', 'modules/calls/settings.php');
    qa_http_check('View kullanıcısı santral ayarlarına erişemez (403/302)', in_array($r['status'], [403, 302], true), "HTTP {$r['status']}");
    $r = $hView->request('GET', $itsmUrl . 'calls.php');
    qa_http_check('View kullanıcısı ITSM listesini görür, hızlı arama görmez', $r['status'] === 200 && str_contains($r['body'], 'Çağrı Merkezi') && !str_contains($r['body'], 'id="callQuickDial"'));

    // Manage kullanıcısı: sayfa, widget, JS ve ayar erişimi
    $r = $hManage->request('GET', 'modules/calls/index.php');
    qa_http_check('Manage kullanıcısı CRM Çağrı Merkezi 200', $r['status'] === 200 && str_contains($r['body'], 'id="callQuickDial"'));
    $pageToken = $hManage->callsCsrf($r['body']);
    qa_http_check('Widget yapılandırması çağrı CSRF jetonu içerir', $pageToken !== '');
    $adminCallsPage = $hAdmin->request('GET', 'modules/calls/index.php');
    $adminCallsToken = $hAdmin->callsCsrf($adminCallsPage['body']);
    $adminSettingsPage = $hAdmin->request('GET', 'modules/calls/settings.php');
    $adminMainToken = $hAdmin->csrf($adminSettingsPage['body']);
    qa_http_check('Çağrı API jetonu ana form jetonundan ayrıdır', $adminCallsPage['status'] === 200 && $adminSettingsPage['status'] === 200
        && $adminCallsToken !== '' && $adminMainToken !== '' && $adminCallsToken !== $adminMainToken);
    qa_http_check('Yüzen çağrı penceresi konteyneri sayfada', str_contains($r['body'], 'id="pcallsWindow"') || str_contains($r['body'], 'pcalls-window'));
    $js = $hManage->request('GET', $baseUrl . 'assets/js/calls.js');
    qa_http_check('Çağrı JS yüklenir', $js['status'] === 200 && str_contains($js['body'], 'ProarsCalls'));
    qa_http_check('Çağrı JS beforeunload + uygulama içi kapanma onayı içerir', str_contains($js['body'], 'beforeunload') && str_contains($js['body'], 'pcallsLeaveBackdrop') && str_contains($js['body'], 'showLeaveConfirm'));
    qa_http_check('Çağrı JS süre sayacı, bekletme, sessize alma, DTMF, aktarma ve ilave arama içerir',
        str_contains($js['body'], 'hold') && str_contains($js['body'], 'mute') && str_contains($js['body'], 'dtmf')
        && str_contains($js['body'], 'transfer_blind') && str_contains($js['body'], 'transfer_attended') && str_contains($js['body'], 'add_call'));
    $r = $hManage->request('GET', 'modules/calls/settings.php');
    qa_http_check('Admin olmayan manage kullanıcısı ayarlardan yönlendirilir', in_array($r['status'], [302, 403], true), "HTTP {$r['status']}");

    // Arama API: yetkisiz/CSRF/arama
    $r = apiPost($hManage, $apiUrl, ['action' => 'start', 'customer_id' => $customerId, 'phone' => $phone], 'bad-token');
    qa_http_check('Geçersiz CSRF jetonu reddedilir (403)', $r['status'] === 403 && empty($r['json']['ok']), "HTTP {$r['status']}");
    $r = apiPost($hManage, $apiUrl, ['action' => 'start', 'customer_id' => $customerId, 'phone' => $phone]);
    qa_http_check('CSRF jetonu olmayan POST reddedilir (403)', $r['status'] === 403, "HTTP {$r['status']}");
    $r = apiPost($hAdmin, $apiUrl, ['action' => 'search', 'q' => $custName], $adminMainToken);
    qa_http_check('Ana form jetonu çağrı API’sinde reddedilir (403)', $adminMainToken !== '' && $r['status'] === 403 && empty($r['json']['ok']), "HTTP {$r['status']}");
    $rFirst = apiPost($hAdmin, $apiUrl, ['action' => 'search', 'q' => $custName], $adminCallsToken);
    $rAgain = apiPost($hAdmin, $apiUrl, ['action' => 'search', 'q' => $custName], $adminCallsToken);
    qa_http_check('Çağrı API jetonu tüketilmeden tekrar kullanılabilir', $adminCallsToken !== '' && $rFirst['status'] === 200 && $rAgain['status'] === 200
        && !empty($rFirst['json']['ok']) && !empty($rAgain['json']['ok']), "HTTP {$rFirst['status']}/{$rAgain['status']}");
    $r = apiPost($hManage, $apiUrl, ['action' => 'search', 'q' => $custName], $pageToken);
    $found = null;
    foreach (($r['json']['results'] ?? []) as $row) { if ((int)($row['customer_id'] ?? 0) === $customerId) { $found = $row; break; } }
    qa_http_check('Müşteri araması telefonla eşleşir', $found !== null && ($found['phone'] ?? '') === $phone, $r['body']);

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
    qa_http_check('Arama başlatma başarılı (mock originate)', $r['status'] === 200 && !empty($r['json']['ok']) && $callId > 0, "HTTP {$r['status']} " . substr($r['body'], 0, 200));
    if ($callId > 0) { $created['calls'][] = $callId; }
    $dbCall = $callId > 0 ? (callsGet($pdo, $callId) ?? []) : [];
    qa_http_check('Çağrı DB kaydı: giden, ringing, sahip ajan, mock sağlayıcı', ($dbCall['direction'] ?? '') === 'outbound' && ($dbCall['status'] ?? '') === 'ringing'
        && (int)($dbCall['agent_user_id'] ?? 0) === $manage['id'] && ($dbCall['provider'] ?? '') === 'mock' && !empty($dbCall['provider_call_id']));
    qa_http_check('Çağrı numarası CL- yılı biçiminde', str_starts_with((string)($dbCall['call_no'] ?? ''), 'CL-' . date('Y') . '-'));
    $actId = (int)($dbCall['activity_id'] ?? 0);
    $act = $actId > 0 ? $pdo->query('SELECT * FROM activities WHERE id = ' . $actId)->fetch(PDO::FETCH_ASSOC) : null;
    qa_http_check('Arama aktivite kaydı oluşturur (activity_type=call, call_id, müşteri bağlı)', $act && $act['activity_type'] === 'call'
        && (int)($act['call_id'] ?? 0) === $callId && ($act['linked_type'] ?? '') === 'customer' && (int)($act['linked_id'] ?? 0) === $customerId
        && (int)($act['user_id'] ?? 0) === $manage['id']);
    $evCount = (int)$pdo->query("SELECT COUNT(*) FROM call_events WHERE call_id = {$callId} AND event_type = 'dialing'")->fetchColumn();
    qa_http_check('Çağrı olayı (dialing) kaydedilir', $evCount === 1);

    // 2. Poll
    $r = apiPost($hManage, $apiUrl, ['action' => 'poll', 'call_id' => $callId], $pageToken);
    qa_http_check('Poll çağrı ve kapanış durumlarını döndürür', $r['status'] === 200 && (int)($r['json']['call']['id'] ?? 0) === $callId
        && count($r['json']['outcomes'] ?? []) >= 5);
    $labels = array_column($r['json']['outcomes'] ?? [], 'label');
    qa_http_check('Varsayılan kapanış durumları mevcut', !array_diff(['Ulaşıldı', 'Ulaşılmadı', 'Yanlış numara'], $labels));

    // 3. Görüşme notu (otomatik kayıt, güncelleme, silme yok)
    $r = apiPost($hManage, $apiUrl, ['action' => 'note', 'call_id' => $callId, 'body' => 'QA ilk görüşme notu ' . $suffix], $pageToken);
    qa_http_check('Görüşme notu kaydedilir', $r['status'] === 200 && !empty($r['json']['ok']));
    $note2 = 'QA güncel görüşme notu ' . $suffix;
    $r = apiPost($hManage, $apiUrl, ['action' => 'note', 'call_id' => $callId, 'body' => $note2], $pageToken);
    qa_http_check('Görüşme notu güncellenir', $r['status'] === 200 && !empty($r['json']['ok']));
    $noteRows = $pdo->prepare('SELECT body FROM call_notes WHERE call_id = ?'); $noteRows->execute([$callId]);
    $notes = $noteRows->fetchAll(PDO::FETCH_COLUMN);
    qa_http_check('Tek not satırı güncellenir (kopya açılmaz)', count($notes) === 1 && $notes[0] === $note2);
    $dbCall = callsGet($pdo, $callId) ?? [];
    qa_http_check('Çağrı interaction_note alanı güncel notu taşır', ($dbCall['interaction_note'] ?? '') === $note2);
    $actRow = $pdo->query('SELECT * FROM activities WHERE id = ' . $actId)->fetch(PDO::FETCH_ASSOC) ?: [];
    qa_http_check('Aktivite güncel notu içerir', str_contains(json_encode($actRow, JSON_UNESCAPED_UNICODE), $note2));
    $r = apiPost($hManage, $apiUrl, ['action' => 'note', 'call_id' => $callId, 'body' => '   '], $pageToken);
    $noteRows = $pdo->prepare('SELECT body FROM call_notes WHERE call_id = ?'); $noteRows->execute([$callId]);
    $blankNotes = $noteRows->fetchAll(PDO::FETCH_COLUMN);
    qa_http_check('Boş not mevcut notu sıfırlamaz', $r['status'] === 200 && !empty($r['json']['note']['unchanged']) && count($blankNotes) === 1 && $blankNotes[0] === $note2);

    // 4. Kapanış durumu (çağrı sürerken de kaydedilir)
    $r = apiPost($hManage, $apiUrl, ['action' => 'outcome', 'call_id' => $callId, 'outcome_id' => $outcomeId], $pageToken);
    qa_http_check('Kapanış durumu kaydedilir', $r['status'] === 200 && (int)($r['json']['call']['outcome_id'] ?? 0) === $outcomeId && ($r['json']['call']['outcome_label'] ?? '') === $outcomeLabel);
    $r = apiPost($hManage, $apiUrl, ['action' => 'outcome', 'call_id' => $callId, 'outcome_id' => 99999999], $pageToken);
    qa_http_check('Geçersiz kapanış durumu reddedilir (422)', $r['status'] === 422 && empty($r['json']['ok']));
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
        qa_http_check("Çağrı işlemi {$act2}" . ($ctl ? "/{$ctl}" : '') . " → {$expectStatus}", $r['status'] === 200 && !empty($r['json']['ok']) && $st === $expectStatus, "HTTP {$r['status']} " . substr($r['body'], 0, 150));
    }
    $p = $pdo->prepare('SELECT role, number, left_at FROM call_participants WHERE call_id = ? ORDER BY id'); $p->execute([$callId]);
    $parts = $p->fetchAll(PDO::FETCH_ASSOC);
    qa_http_check('İlave arama katılımcısı kaydedilir (third)', in_array('third', array_column($parts, 'role'), true) && in_array('107', array_column($parts, 'number'), true));
    qa_http_check('Danışma araması katılımcısı kaydedilir (consult)', in_array('consult', array_column($parts, 'role'), true));
    $r = apiPost($hManage, $apiUrl, ['action' => 'transfer_cancel', 'call_id' => $callId], $pageToken);
    qa_http_check('Danışma araması iptal edilir, çağrı sürer', $r['status'] === 200 && ($r['json']['call']['status'] ?? '') === 'answered');
    $left = $pdo->prepare("SELECT left_at FROM call_participants WHERE call_id = ? AND role = 'consult'"); $left->execute([$callId]);
    qa_http_check('İptal edilen danışma katılımcısı kapanış zamanı alır', !empty($left->fetchColumn()));

    // 6. Detay sayfası + sahiplik
    $r = $hManage->request('GET', 'modules/calls/detail.php?id=' . $callId);
    qa_http_check('Çağrı detay sayfası 200 ve içerik doğru', $r['status'] === 200 && str_contains($r['body'], $note2) && str_contains($r['body'], (string)$dbCall['call_no']));
    $r = $hManage2->request('GET', 'modules/calls/index.php');
    $token2 = $hManage2->callsCsrf($r['body']);
    qa_http_check('Diğer ajan listesinde bu çağrı görünmez', !str_contains($r['body'], (string)$dbCall['call_no']));
    $r = $hManage2->request('GET', 'modules/calls/detail.php?id=' . $callId);
    qa_http_check('Diğer ajan detay sayfasında 403', $r['status'] === 403, "HTTP {$r['status']}");
    $r = apiPost($hManage2, $apiUrl, ['action' => 'note', 'call_id' => $callId, 'body' => 'yetkisiz'], $token2);
    qa_http_check('Diğer ajan başkasının çağrısına not yazamaz (403)', $r['status'] === 403, "HTTP {$r['status']}");
    $r = apiPost($hManage2, $apiUrl, ['action' => 'outcome', 'call_id' => $callId, 'outcome_id' => $outcomeId], $token2);
    qa_http_check('Diğer ajan başkasının çağrısına kapanış durumu yazamaz (403)', $r['status'] === 403, "HTTP {$r['status']}");
    $r = apiPost($hManage2, $apiUrl, ['action' => 'end', 'call_id' => $callId], $token2);
    qa_http_check('Diğer ajan başkasının çağrısını sonlandıramaz (403)', $r['status'] === 403, "HTTP {$r['status']}");

    $r = apiPost($hManage2, $apiUrl, ['action' => 'poll', 'call_id' => $callId], $token2);
    qa_http_check('Diğer ajan poll ile başkasının çağrısını göremez', $r['status'] === 200 && is_array($r['json']) && array_key_exists('call', $r['json']) && $r['json']['call'] === null);

    // Atanmamış çağrı havuzu ve üstlenme
    $poolCall = callsCreate($pdo, ['direction' => 'inbound', 'provider' => 'mock', 'provider_call_id' => 'qa-pool-' . $suffix, 'from_number' => '05331110022', 'to_number' => '101', 'status' => 'ringing'], 0);
    $poolId = (int)($poolCall['id'] ?? 0);
    if ($poolId > 0) { $created['calls'][] = $poolId; }
    $r = apiPost($hManage, $apiUrl, ['action' => 'poll', 'call_id' => $poolId], $pageToken);
    qa_http_check('Atanmamış çağrı havuzda görünür', $poolId > 0 && $r['status'] === 200 && (int)($r['json']['call']['id'] ?? 0) === $poolId);
    $r = apiPost($hManage, $apiUrl, ['action' => 'claim', 'call_id' => $poolId], $pageToken);
    qa_http_check('Ajan atanmamış çağrıyı üstlenir', $r['status'] === 200 && (int)($r['json']['call']['agent_user_id'] ?? 0) === $manage['id']);
    // Wait for first claim to persist to database before testing second claim (409).
    $claimPersisted = false;
    for ($i = 0; $i < 20; $i++) {
        $claimedCheck = callsGet($pdo, $poolId);
        if (($claimedCheck['agent_user_id'] ?? 0) === $manage['id']) {
            $claimPersisted = true;
            break;
        }
        usleep(100000);
    }
    $r = apiPost($hManage2, $apiUrl, ['action' => 'claim', 'call_id' => $poolId], $token2);
    qa_http_check('Başka ajan üstlenilmiş çağrıyı alamaz (409)', $r['status'] === 409, "HTTP {$r['status']}");
    $r = apiPost($hManage, $apiUrl, ['action' => 'end', 'call_id' => $poolId], $pageToken);

    // 7. Sonlandırma (kapanış durumu ile) ve sonrası
    $r = apiPost($hManage, $apiUrl, ['action' => 'end', 'call_id' => $callId, 'outcome_id' => 99999999], $pageToken);
    $still = callsGet($pdo, $callId) ?: [];
    qa_http_check('Geçersiz kapanış durumuyla bitirme reddedilir, çağrı sürer', $r['status'] === 422 && empty($r['json']['ok']) && ($still['status'] ?? '') !== 'ended', "HTTP {$r['status']}");
    $r = apiPost($hManage, $apiUrl, ['action' => 'end', 'call_id' => $callId, 'outcome_id' => $outcomeId], $pageToken);
    qa_http_check('Çağrı sonlandırılır', $r['status'] === 200 && ($r['json']['call']['status'] ?? '') === 'ended' && !empty($r['json']['call']['ended_at'])
        && ($r['json']['hangup_ok'] ?? false) === true && empty($r['json']['warning']));

    // Worker yokken sonlandırma: ikinci mock çağrı da API üzerinden ended olur, kullanıcıya gereksiz uyarı verilmez.
    $r = apiPost($hManage, $apiUrl, ['action' => 'start', 'customer_id' => $customerId, 'phone' => $phone], $pageToken);
    $noWorkerCallId = (int)($r['json']['call']['id'] ?? 0);
    if ($noWorkerCallId > 0) { $created['calls'][] = $noWorkerCallId; }
    $r = $noWorkerCallId > 0 ? apiPost($hManage, $apiUrl, ['action' => 'end', 'call_id' => $noWorkerCallId], $pageToken) : ['status' => 0, 'json' => null, 'body' => ''];
    $noWorkerDb = $noWorkerCallId > 0 ? (callsGet($pdo, $noWorkerCallId) ?? []) : [];
    qa_http_check('Worker yokken sonlandırma: API çağrıyı ended yapar, uyarı dönmez', $noWorkerCallId > 0
        && $r['status'] === 200 && !empty($r['json']['ok']) && ($r['json']['call']['status'] ?? '') === 'ended'
        && ($r['json']['hangup_ok'] ?? false) === true && empty($r['json']['warning'])
        && ($noWorkerDb['status'] ?? '') === 'ended' && !empty($noWorkerDb['ended_at']),
        "HTTP {$r['status']} " . substr((string)($r['body'] ?? ''), 0, 180));
    $dbCall = callsGet($pdo, $callId) ?? [];
    $actRow = $pdo->query('SELECT * FROM activities WHERE id = ' . $actId)->fetch(PDO::FETCH_ASSOC) ?: [];
    qa_http_check('Sonlanan çağrı aktivitesi tamamlanır', ($actRow['status'] ?? '') === 'completed' && !empty($actRow['completed_at']), (string)($actRow['status'] ?? ''));
    $r = apiPost($hManage, $apiUrl, ['action' => 'note', 'call_id' => $callId, 'body' => 'sonradan not'], $pageToken);
    qa_http_check('Sonlanmış çağrıya kısa süre içinde not yazılır', $r['status'] === 200 && ($r['json']['call']['interaction_note'] ?? '') === 'sonradan not', "HTTP {$r['status']}");
    $pdo->prepare('UPDATE calls SET ended_at = DATE_SUB(NOW(), INTERVAL 20 MINUTE) WHERE id = ?')->execute([$callId]);
    $r = apiPost($hManage, $apiUrl, ['action' => 'note', 'call_id' => $callId, 'body' => 'geç not'], $pageToken);
    qa_http_check('Süre geçince sonlanmış çağrı notu reddedilir (409)', $r['status'] === 409, "HTTP {$r['status']}");
    $r = apiPost($hManage, $apiUrl, ['action' => 'control', 'call_id' => $callId, 'control' => 'hold'], $pageToken);
    qa_http_check('Sonlanmış çağrıya kontrol uygulanamaz (409)', $r['status'] === 409, "HTTP {$r['status']}");

    // 7b. Uzaktan kapanan çağrı: poll ended döner, not düzenlenebilir kalır ve kaydedilir
    $remoteChannel = 'qa-remote-' . $suffix;
    $remoteCall = callsCreate($pdo, ['direction' => 'outbound', 'provider' => 'asterisk', 'provider_call_id' => $remoteChannel,
        'from_number' => '101', 'to_number' => '05330001144', 'extension' => '101', 'agent_user_id' => $manage['id'], 'status' => 'answered'], $manage['id']);
    $remoteId = (int)($remoteCall['id'] ?? 0);
    if ($remoteId > 0) { $created['calls'][] = $remoteId; }
    $remoteEventId = $remoteId > 0 ? callsProcessProviderEvent($pdo, ['type' => 'hangup', 'channel_id' => $remoteChannel]) : 0;
    $r = $remoteId > 0 ? apiPost($hManage, $apiUrl, ['action' => 'poll', 'call_id' => $remoteId], $pageToken) : ['status' => 0, 'json' => null, 'body' => ''];
    qa_http_check('Uzaktan kapanan çağrı poll ile ended döner, not alanı düzenlenebilir kalır', $remoteId > 0 && $remoteEventId === $remoteId
        && $r['status'] === 200 && ($r['json']['call']['status'] ?? '') === 'ended' && ($r['json']['call']['note_editable'] ?? false) === true,
        "HTTP {$r['status']} " . substr((string)($r['body'] ?? ''), 0, 180));
    $remoteNote = 'Uzaktan kapanırken yazılan not ' . $suffix;
    $r = $remoteId > 0 ? apiPost($hManage, $apiUrl, ['action' => 'note', 'call_id' => $remoteId, 'body' => $remoteNote], $pageToken) : ['status' => 0, 'json' => null, 'body' => ''];
    $remoteDb = $remoteId > 0 ? (callsGet($pdo, $remoteId) ?? []) : [];
    $remoteNoteStmt = $pdo->prepare('SELECT body FROM call_notes WHERE call_id = ? AND author_user_id = ?');
    $remoteNoteStmt->execute([$remoteId, $manage['id']]);
    $remoteStored = (string)($remoteNoteStmt->fetchColumn() ?: '');
    qa_http_check('Uzaktan kapanan çağrıda yazılmakta olan not kaydedilir', $r['status'] === 200
        && ($r['json']['call']['interaction_note'] ?? '') === $remoteNote
        && ($remoteDb['interaction_note'] ?? '') === $remoteNote && $remoteStored === $remoteNote,
        "HTTP {$r['status']} " . substr((string)($r['body'] ?? ''), 0, 180));

    // 8. Kör aktarma (ikinci çağrı)
    $r = apiPost($hManage, $apiUrl, ['action' => 'start', 'phone' => '05339998877'], $pageToken);
    $call2 = (int)($r['json']['call']['id'] ?? 0);
    if ($call2 > 0) { $created['calls'][] = $call2; }
    qa_http_check('Müşterisiz numaraya arama başlatılır', $r['status'] === 200 && $call2 > 0);
    $r = apiPost($hManage, $apiUrl, ['action' => 'transfer_blind', 'call_id' => $call2, 'value' => '105'], $pageToken);
    qa_http_check('Kör aktarım çağrıyı sonlandırır', $r['status'] === 200 && ($r['json']['call']['status'] ?? '') === 'ended');
    $tr = $pdo->prepare("SELECT COUNT(*) FROM call_participants WHERE call_id = ? AND role = 'transfer' AND number = '105'"); $tr->execute([$call2]);
    qa_http_check('Kör aktarım hedefi katılımcı olarak kaydedilir', (int)$tr->fetchColumn() === 1);
    $r = apiPost($hManage, $apiUrl, ['action' => 'transfer_complete', 'call_id' => $call2], $pageToken);
    qa_http_check('Sonlanmış çağrıda aktarım reddedilir (409)', $r['status'] === 409, "HTTP {$r['status']}");

    // 9. Silme uç noktası yok
    $r = apiPost($hManage, $apiUrl, ['action' => 'delete', 'call_id' => $callId], $pageToken);
    qa_http_check('Bilinmeyen/silme işlemi reddedilir (400)', $r['status'] === 400 && (int)$pdo->query("SELECT COUNT(*) FROM calls WHERE id = {$callId}")->fetchColumn() === 1);
    $src = file_get_contents(__DIR__ . '/../includes/calls.php') . file_get_contents(__DIR__ . '/../includes/calls_api.php');
    qa_http_check('Çağrı servisi/API kaynak kodunda DELETE FROM veya delete işlemi yok', stripos($src, 'DELETE FROM') === false && !preg_match("/action\s*===\s*'delete'/", $src));

    // 10. ITSM: liste, hızlı arama, çağrı başlatma ve detay
    $r = $hManage->request('GET', $itsmUrl . 'calls.php');
    qa_http_check('ITSM Çağrı Merkezi 200 ve hızlı arama içerir', $r['status'] === 200 && str_contains($r['body'], 'id="callQuickDial"') && str_contains($r['body'], 'pcalls'));
    $r = apiPost($hManage, $itsmApiUrl, ['action' => 'search', 'q' => $custName], $pageToken);
    qa_http_check('ITSM API müşteri araması yapar', $r['status'] === 200 && !empty($r['json']['ok']) && str_contains($r['body'], $phone));
    $r = apiPost($hManage, $itsmApiUrl, ['action' => 'start', 'customer_id' => $customerId, 'phone' => $phone], $pageToken);
    $icallId = (int)($r['json']['call']['id'] ?? 0);
    if ($icallId > 0) { $created['calls'][] = $icallId; }
    qa_http_check('ITSM API arama başlatır (scope itsm)', $r['status'] === 200 && $icallId > 0, "HTTP {$r['status']} " . substr($r['body'], 0, 150));
    $r = apiPost($hManage, $itsmApiUrl, ['action' => 'note', 'call_id' => $icallId, 'body' => 'ITSM ön notu ' . $suffix], $pageToken);
    qa_http_check('ITSM API görüşme notu kaydeder', $r['status'] === 200 && !empty($r['json']['ok']));
    $r = $hManage->request('GET', $itsmUrl . 'call.php?id=' . $icallId);
    qa_http_check('ITSM çağrı detay sayfası 200, not ve talep bağlantısı içerir', $r['status'] === 200
        && str_contains($r['body'], 'ITSM ön notu ' . $suffix) && str_contains($r['body'], 'ticket_new.php?call_id=' . $icallId));
    $r = $hManage2->request('GET', $itsmUrl . 'call.php?id=' . $icallId);
    qa_http_check('ITSM yetkisi olmayan kullanıcı çağrı detayında 403', $r['status'] === 403, "HTTP {$r['status']}");
    $r = apiPost($hView, $itsmApiUrl, ['action' => 'start', 'phone' => '05331112233'], $hView->csrf($hView->request('GET', $itsmUrl . 'calls.php')['body']) ?: 'x');
    qa_http_check('ITSM view kullanıcısı API start 403', $r['status'] === 403, "HTTP {$r['status']}");

    // 11. ITSM ticket_new: çağrıdan ön dolgu ve bağlama
    $r = $hManage->request('GET', $itsmUrl . 'ticket_new.php?call_id=' . $icallId);
    qa_http_check('ticket_new çağrıdan ön dolgu yapar', $r['status'] === 200 && str_contains($r['body'], 'name="call_id" value="' . $icallId . '"')
        && str_contains($r['body'], 'Telefon çağrısı') && str_contains($r['body'], 'ITSM ön notu ' . $suffix));
    qa_http_check('ticket_new sayfasında kaçış dizisi metni görünmez', !str_contains($r['body'], '\n<div class="page-header">'));
    $ticketToken = $hManage->csrf($r['body']);
    $subject = 'QA Cagri Talep ' . $suffix;
    $r = $hManage->request('POST', $itsmUrl . 'ticket_new.php', [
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
    qa_http_check('Çağrıdan ITSM talebi oluşturulur', $ticketId > 0, "HTTP {$r['status']} " . substr(strip_tags($r['body']), 0, 160));
    $icall = callsGet($pdo, $icallId) ?: [];
    qa_http_check('Çağrı talebe bağlanır (ticket_id, linked_type=ticket, linked_id)', (int)($icall['ticket_id'] ?? 0) === $ticketId
        && ($icall['linked_type'] ?? '') === 'ticket' && (int)($icall['linked_id'] ?? 0) === $ticketId);
    $iact = $pdo->query('SELECT * FROM activities WHERE id = ' . (int)($icall['activity_id'] ?? 0))->fetch(PDO::FETCH_ASSOC) ?: [];
    qa_http_check('Çağrı aktivitesi talebe bağlanır', ($iact['linked_type'] ?? '') === 'ticket' && (int)($iact['linked_id'] ?? 0) === $ticketId);
    $tev = $pdo->prepare("SELECT COUNT(*) FROM call_events WHERE call_id = ? AND event_type = 'ticket_created'"); $tev->execute([$icallId]);
    qa_http_check('Çağrıya talep oluşturma olayı eklenir', (int)$tev->fetchColumn() === 1);

    // 12. ITSM talep detayında bağlı aramalar kartı
    $r = $hManage->request('GET', $itsmUrl . 'ticket.php?id=' . $ticketId);
    qa_http_check('ITSM talep sayfası Bağlı Aramalar kartında çağrıyı gösterir', $r['status'] === 200
        && str_contains($r['body'], 'Bağlı Aramalar') && str_contains($r['body'], (string)($icall['call_no'] ?? ''))
        && str_contains($r['body'], 'data-call-start="1"'));
    $r = $hTicketOnly->request('GET', $itsmUrl . 'ticket.php?id=' . $ticketId);
    qa_http_check('itsm.calls görünümü olmayan kullanıcı Bağlı Aramalar kartını görmez', $r['status'] === 200
        && !str_contains($r['body'], 'Bağlı Aramalar') && !str_contains($r['body'], (string)($icall['call_no'] ?? '')));
    $r = $hTicketCallsView->request('GET', $itsmUrl . 'ticket.php?id=' . $ticketId);
    qa_http_check('itsm.calls görünümü olan başka ajan başkasının bağlı çağrısını görmez', $r['status'] === 200
        && !str_contains($r['body'], (string)($icall['call_no'] ?? '')));

    // Başlatma ve bağlama: hedef kayıt yetkisi ve tutarlılığı doğrulanır.
    $r = $hManage2->request('GET', 'modules/calls/index.php');
    $tokenM2 = $hManage2->callsCsrf($r['body']);
    $beforeTicketLinkCount = (int)$pdo->query("SELECT COUNT(*) FROM calls WHERE agent_user_id = " . (int)$manage2['id'] . " AND linked_type = 'ticket' AND linked_id = {$ticketId}")->fetchColumn();
    $r = apiPost($hManage2, $apiUrl, ['action' => 'start', 'customer_id' => $customerId, 'phone' => $phone,
        'linked_type' => 'ticket', 'linked_id' => $ticketId], $tokenM2);
    $afterTicketLinkCount = (int)$pdo->query("SELECT COUNT(*) FROM calls WHERE agent_user_id = " . (int)$manage2['id'] . " AND linked_type = 'ticket' AND linked_id = {$ticketId}")->fetchColumn();
    qa_http_check('itsm.tickets yetkisi olmayan kullanıcı çağrıyı talebe bağlayamaz (403)', $r['status'] === 403
        && empty($r['json']['ok']) && $beforeTicketLinkCount === $afterTicketLinkCount, "HTTP {$r['status']} " . substr($r['body'], 0, 160));
    $r = apiPost($hManage, $apiUrl, ['action' => 'start', 'customer_id' => $customerId, 'phone' => $phone,
        'linked_type' => 'ticket', 'linked_id' => 99999999], $pageToken);
    qa_http_check('Var olmayan bağlantı hedefiyle arama başlatılamaz (422)', $r['status'] === 422 && empty($r['json']['ok']), "HTTP {$r['status']}");
    $r = apiPost($hManage, $apiUrl, ['action' => 'start', 'customer_id' => $customerId, 'phone' => $phone,
        'linked_type' => 'ticket', 'linked_id' => $ticketId], $pageToken);
    $linkCallId = (int)($r['json']['call']['id'] ?? 0);
    if ($linkCallId > 0) { $created['calls'][] = $linkCallId; }
    $linkCallDb = $linkCallId > 0 ? (callsGet($pdo, $linkCallId) ?? []) : [];
    qa_http_check('Yetkili kullanıcı aramayı talebe bağlar; ticket_id ve linked_id birlikte yazılır', $r['status'] === 200
        && ($linkCallDb['linked_type'] ?? '') === 'ticket' && (int)($linkCallDb['linked_id'] ?? 0) === $ticketId
        && (int)($linkCallDb['ticket_id'] ?? 0) === $ticketId,
        "HTTP {$r['status']} " . json_encode(['lt' => $linkCallDb['linked_type'] ?? null, 'lid' => $linkCallDb['linked_id'] ?? null, 'tid' => $linkCallDb['ticket_id'] ?? null]));
    $linkOwned = callsCreate($pdo, ['direction' => 'outbound', 'provider' => 'mock', 'to_number' => '05330001177',
        'agent_user_id' => $manage2['id'], 'status' => 'ringing'], $manage2['id']);
    $linkOwnedId = (int)($linkOwned['id'] ?? 0);
    if ($linkOwnedId > 0) { $created['calls'][] = $linkOwnedId; }
    $r = $linkOwnedId > 0 ? apiPost($hManage2, $apiUrl, ['action' => 'link', 'call_id' => $linkOwnedId,
        'linked_type' => 'ticket', 'linked_id' => $ticketId], $tokenM2) : ['status' => 0, 'json' => null, 'body' => ''];
    $linkOwnedAfter = $linkOwnedId > 0 ? (callsGet($pdo, $linkOwnedId) ?? []) : [];
    qa_http_check('Link işlemi de hedef kayıt yetkisini denetler (403, bağlantı değişmez)', $r['status'] === 403
        && ($linkOwnedAfter['linked_type'] ?? '') === 'none' && empty($linkOwnedAfter['ticket_id']), "HTTP {$r['status']}");

    // 13. Kullanıcı silme devri: çağrı kaydı ve not korunur
    $ownCall = callsCreate($pdo, ['direction' => 'outbound', 'provider' => 'mock', 'to_number' => '05330001122', 'agent_user_id' => $manage2['id'], 'status' => 'ringing'], $manage2['id']);
    $ownId = (int)($ownCall['id'] ?? 0);
    if ($ownId > 0) { $created['calls'][] = $ownId; }
    callsSaveNote($pdo, $ownId, $manage2['id'], 'Devir notu ' . $suffix);
    $transferred = callsTransferOwnership($pdo, $manage2['id'], $manage['id']);
    $ownAfter = callsGet($pdo, $ownId) ?: [];
    $noteCount = (int)$pdo->query("SELECT COUNT(*) FROM call_notes WHERE call_id = {$ownId}")->fetchColumn();
    qa_http_check('Silinen kullanıcının çağrısı devredilir, not korunur', (int)($ownAfter['agent_user_id'] ?? 0) === $manage['id'] && $noteCount === 1 && (int)($transferred['calls'] ?? 0) >= 1);

    // Geçerli devir hedefi yoksa çağrı havuza alınır, çağrı aktivitesi geçerli bir kullanıcıya bağlanır.
    $poolUser = $makeUser('pooltransfer', ['crm.calls' => 'manage']);
    $poolCall = callsCreate($pdo, ['direction' => 'outbound', 'provider' => 'mock', 'to_number' => '05330001166',
        'agent_user_id' => $poolUser['id'], 'status' => 'ringing'], $poolUser['id']);
    $poolCallId = (int)($poolCall['id'] ?? 0);
    if ($poolCallId > 0) { $created['calls'][] = $poolCallId; }
    $poolRes = callsTransferOwnership($pdo, $poolUser['id'], 0);
    $poolCallAfter = $poolCallId > 0 ? (callsGet($pdo, $poolCallId) ?? []) : [];
    $poolActId = (int)($poolCallAfter['activity_id'] ?? 0);
    $poolActUser = $poolActId > 0 ? (int)$pdo->query('SELECT user_id FROM activities WHERE id = ' . $poolActId)->fetchColumn() : 0;
    $poolActValid = $poolActUser > 0 ? (bool)$pdo->query('SELECT id FROM users WHERE id = ' . $poolActUser)->fetchColumn() : false;
    qa_http_check('Devir hedefi yoksa çağrı havuza alınır, aktivite geçerli kullanıcıya bağlanır', $poolCallId > 0
        && empty($poolCallAfter['agent_user_id']) && empty($poolCallAfter['created_by'])
        && (int)($poolRes['pooled'] ?? 0) >= 1 && $poolActId > 0 && $poolActValid,
        json_encode(['res' => $poolRes, 'call' => ['agent' => $poolCallAfter['agent_user_id'] ?? null, 'created' => $poolCallAfter['created_by'] ?? null], 'actUser' => $poolActUser]));

    // Kullanıcı silme uç noktası: çağrı ve çağrı aktivitesi silmeden önce yöneticiye devredilir.
    $delUser = $makeUser('deletecalls', ['crm.calls' => 'manage']);
    $delCall = callsCreate($pdo, ['direction' => 'outbound', 'provider' => 'mock', 'to_number' => '05330001155',
        'agent_user_id' => $delUser['id'], 'status' => 'ringing'], $delUser['id']);
    $delCallId = (int)($delCall['id'] ?? 0);
    if ($delCallId > 0) { $created['calls'][] = $delCallId; }
    $usersPage = $hAdmin->request('GET', 'modules/users/index.php');
    $delToken = $hAdmin->csrf($usersPage['body']);
    $r = $hAdmin->request('POST', 'modules/users/delete.php', ['csrf_token' => $delToken, 'id' => $delUser['id']]);
    $delCallAfter = $delCallId > 0 ? (callsGet($pdo, $delCallId) ?? []) : [];
    $delActId = (int)($delCallAfter['activity_id'] ?? 0);
    $delActUser = $delActId > 0 ? (int)$pdo->query('SELECT user_id FROM activities WHERE id = ' . $delActId)->fetchColumn() : 0;
    $delUserLeft = (bool)$pdo->query('SELECT id FROM users WHERE id = ' . (int)$delUser['id'])->fetchColumn();
    qa_http_check('Kullanıcı silmede çağrı ve aktivitesi yöneticiye devredilir', $delCallId > 0 && !$delUserLeft
        && (int)($delCallAfter['agent_user_id'] ?? 0) === (int)$admin['id']
        && $delActId > 0 && $delActUser === (int)$admin['id'],
        json_encode(['status' => $r['status'], 'agent' => $delCallAfter['agent_user_id'] ?? null, 'actUser' => $delActUser, 'userLeft' => $delUserLeft]));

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
    qa_http_check('Kullanıcı dahilisi benzersizdir', $dupBlocked);

    // 15. Bağlantı testi formdaki değerleri kullanır, ayarı kaydetmez
    $savedBefore = (string)$pdo->query("SELECT COALESCE((SELECT setting_value FROM settings WHERE setting_key = 'telephony_provider' LIMIT 1), '')")->fetchColumn();
    $adminPage = $hAdmin->request('GET', 'modules/calls/settings.php');
    $adminToken = $hAdmin->csrf($adminPage['body']);
    qa_http_check('Admin santral ayarları sayfasını açar', $adminPage['status'] === 200 && $adminToken !== '');
    $r = $hAdmin->request('POST', 'modules/calls/settings.php', [
        'csrf_token' => $adminToken, 'action' => 'test_connection', 'provider' => 'asterisk', 'enabled' => '1',
        'ami_host' => '127.0.0.1', 'ami_port' => '1', 'ami_user' => '', 'ari_url' => '', 'ari_user' => '', 'context' => 'from-internal',
    ]);
    $afterTest = $hAdmin->request('GET', 'modules/calls/settings.php');
    $savedAfter = (string)$pdo->query("SELECT COALESCE((SELECT setting_value FROM settings WHERE setting_key = 'telephony_provider' LIMIT 1), '')")->fetchColumn();
    qa_http_check('Bağlantı testi formdaki değerlerle çalışır ve ayarı kaydetmez', $r['status'] === 302
        && str_contains($afterTest['body'], 'AMI kullanıcı/şifre tanımlı değil') && $savedBefore === $savedAfter);
} catch (Throwable $e) {
    qa_http_check('Test istisnası', false, $e->getMessage());
} finally {
    callsCleanup($pdo);
}

echo "\nSonuç: {$results['pass']} geçti, {$results['fail']} başarısız.\n";
if ($results['fail'] > 0) {
    echo 'Başarısız: ' . implode(', ', $results['failures']) . "\n";
    exit(1);
}
exit(0);
