<?php
/**
 * Proars CRM - Müşteri Portalı RBAC HTTP regresyon testi
 *
 * Portal kullanıcılarıyla (admin, editor, viewer) gerçek oturum açar;
 * portalRequireAccess() kontrollerini GET ve CSRF jetonlu POST, PUT, DELETE
 * işlemlerinde doğrular. Test kendi geçici müşteri, portal kullanıcısı ve ticket kayıtlarını
 * oluşturur ve sonunda siler.
 *
 * Kullanım:
 *   CRM_TEST_BASE_URL=http://127.0.0.1:8095/crm/ php crm/tests/portal_rbac_http_regression.php
 *
 * Portal tabanı CRM_TEST_BASE_URL içindeki /crm/ -> /portal/ olarak türetilir.
 * Gerekirse PORTAL_TEST_BASE_URL ile ayrıca verilebilir.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';

$crmBaseUrl = rtrim((string)(getenv('CRM_TEST_BASE_URL') ?: 'http://localhost:8080/crm/'), '/') . '/';
$portalBaseEnv = trim((string)(getenv('PORTAL_TEST_BASE_URL') ?: ''));
if ($portalBaseEnv !== '') {
    $portalBaseUrl = rtrim($portalBaseEnv, '/') . '/';
} else {
    $derived = preg_replace('#/crm/?$#', '/portal/', $crmBaseUrl);
    if (!is_string($derived) || $derived === $crmBaseUrl) {
        fwrite(STDERR, "HATA: Portal adresi türetilemedi. PORTAL_TEST_BASE_URL girin.\n");
        exit(2);
    }
    $portalBaseUrl = $derived;
}

if (!function_exists('curl_init')) {
    fwrite(STDERR, "HATA: PHP curl eklentisi gerekli.\n");
    exit(2);
}

$pdo = getDBConnection();
$suffix = bin2hex(random_bytes(4));
$createdCustomerIds = [];
$tempRoleKeys = [];
$cookieFiles = [];
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];
$cleanedUp = false;

function qa_portal_check(string $name, bool $condition, string $detail = ''): void
{
    global $results;
    if ($condition) {
        $results['pass']++;
        echo "[PASS] {$name}\n";
    } else {
        $results['fail']++;
        $results['failures'][] = $name . ($detail !== '' ? ' — ' . $detail : '');
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

function qa_portal_cleanup(PDO $pdo): void
{
    global $createdCustomerIds, $tempRoleKeys, $cookieFiles, $cleanedUp;
    if ($cleanedUp) {
        return;
    }
    $cleanedUp = true;

    try {
        $customerIds = array_values(array_filter(array_map('intval', $createdCustomerIds)));
        if ($customerIds) {
            $inC = implode(',', array_fill(0, count($customerIds), '?'));
            $stmt = $pdo->prepare("SELECT id FROM tickets WHERE customer_id IN ($inC)");
            $stmt->execute($customerIds);
            $ticketIds = array_values(array_unique(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN))));
            if ($ticketIds) {
                $inT = implode(',', array_fill(0, count($ticketIds), '?'));
                $pdo->prepare("DELETE FROM ticket_events WHERE ticket_id IN ($inT)")->execute($ticketIds);
                $pdo->prepare("DELETE FROM tickets WHERE id IN ($inT)")->execute($ticketIds);
            $pdo->prepare("DELETE FROM orders WHERE customer_id IN ($inC)")->execute($customerIds);
            }
            $pdo->prepare("DELETE FROM portal_users WHERE customer_id IN ($inC)")->execute($customerIds);
            $pdo->prepare("DELETE FROM customers WHERE id IN ($inC)")->execute($customerIds);
        }
        if ($tempRoleKeys) {
            $inR = implode(',', array_fill(0, count($tempRoleKeys), '?'));
            $pdo->prepare("DELETE FROM portal_role_capabilities WHERE role_key IN ($inR)")->execute($tempRoleKeys);
            $pdo->prepare("DELETE FROM portal_roles WHERE role_key IN ($inR)")->execute($tempRoleKeys);
        }
    } catch (Throwable $e) {
        fwrite(STDERR, 'TEMİZLİK HATASI: ' . $e->getMessage() . "\n");
    }

    foreach ($cookieFiles as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
}

register_shutdown_function(static function () use ($pdo): void {
    qa_portal_cleanup($pdo);
});

final class PortalHttp
{
    public string $cookieFile;

    public function __construct(private string $base)
    {
        $this->cookieFile = tempnam(sys_get_temp_dir(), 'portal_rbac_qa_');
        if ($this->cookieFile === false) {
            throw new RuntimeException('Çerez dosyası oluşturulamadı.');
        }
        chmod($this->cookieFile, 0600);
    }

    /**
     * @return array{status:int,body:string,location:string}
     */
    public function request(string $method, string $pathOrUrl, array $post = []): array
    {
        $url = preg_match('#^https?://#i', $pathOrUrl) ? $pathOrUrl : $this->base . ltrim($pathOrUrl, '/');
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('curl başlatılamadı.');
        }
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_COOKIEJAR => $this->cookieFile,
            CURLOPT_COOKIEFILE => $this->cookieFile,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_USERAGENT => 'ProarsCRM-QA-PortalRBAC/1.0',
        ];
        $method = strtoupper($method);
        if ($method === 'GET') {
            $opts[CURLOPT_HTTPGET] = true;
        } else {
            $opts[CURLOPT_CUSTOMREQUEST] = $method;
            $opts[CURLOPT_POSTFIELDS] = http_build_query($post);
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        if ($raw === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new RuntimeException("HTTP isteği başarısız: {$method} {$url} — {$err}");
        }
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);
        $headers = substr($raw, 0, $headerSize);
        $body = substr($raw, $headerSize);
        $location = '';
        if (preg_match_all('/^Location:\s*(.+)$/mi', $headers, $lm)) {
            $location = trim((string)end($lm[1]));
        }
        return ['status' => $status, 'body' => $body, 'location' => $location];
    }

    public function csrfFrom(string $html): string
    {
        if (preg_match_all('/<input\b[^>]*>/i', $html, $tags)) {
            foreach ($tags[0] as $tag) {
                if (preg_match('/\bname=["\']csrf_token["\']/i', $tag)
                    && preg_match('/\bvalue=["\']([^"\']*)["\']/i', $tag, $m)) {
                    return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }
            }
        }
        return '';
    }

    /** @return array{status:int,body:string,location:string} */
    public function login(string $email, string $password): array
    {
        $res = $this->request('POST', 'index.php', ['email' => $email, 'password' => $password]);
        $locPath = (string)(parse_url($res['location'], PHP_URL_PATH) ?: $res['location']);
        if ($res['status'] !== 302 || !str_ends_with($locPath, 'dashboard.php')) {
            return $res;
        }
        return $this->request('GET', $res['location'] !== '' ? $res['location'] : 'dashboard.php');
    }
}

/* ------------------------------------------------------------------ */
/* Geçici QA verileri                                                  */
/* ------------------------------------------------------------------ */

$roles = ['admin', 'editor', 'viewer'];
$password = 'PortalQa!' . bin2hex(random_bytes(5));
$fixtures = [];
$assignedUser = $pdo->query('SELECT id, full_name FROM users ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
if (!$assignedUser) {
    fwrite(STDERR, "HATA: Test için atanacak kullanıcı bulunamadı.\n");
    exit(2);
}
$assignedName = htmlspecialchars((string)$assignedUser['full_name'], ENT_QUOTES, 'UTF-8');

foreach ($roles as $role) {
    $customerEmail = "qa_portal_rbac_customer_{$role}_{$suffix}@example.test";
    $stmt = $pdo->prepare("INSERT INTO customers (customer_type, company_name, email, is_active, created_at, updated_at)
                           VALUES ('corporate', ?, ?, 1, NOW(), NOW())");
    $stmt->execute(["QA Portal RBAC {$role} {$suffix}", $customerEmail]);
    $customerId = (int)$pdo->lastInsertId();
    $createdCustomerIds[] = $customerId;

    $portalEmail = "qa_portal_rbac_{$role}_{$suffix}@example.test";
    $fullName = "QA Portal " . ucfirst($role) . " {$suffix}";
    $stmt = $pdo->prepare("INSERT INTO portal_users (customer_id, email, password_hash, full_name, role, is_active)
                           VALUES (?, ?, ?, ?, ?, 1)");
    $stmt->execute([$customerId, $portalEmail, password_hash($password, PASSWORD_DEFAULT), $fullName, $role]);
    $portalUserId = (int)$pdo->lastInsertId();

    $ticketNo = 'QA-PRB-' . $suffix . '-' . $role;
    $stmt = $pdo->prepare("INSERT INTO tickets (ticket_no, customer_id, subject, description, channel, priority, status, assigned_user_id, created_by)
                           VALUES (?, ?, ?, ?, 'portal', 'normal', 'new', ?, ?)");
    $stmt->execute([$ticketNo, $customerId, "QA portal fixture {$role} {$suffix}", 'Fixture ticket for portal RBAC HTTP tests', (int)$assignedUser['id'], $portalUserId]);
    $ticketId = (int)$pdo->lastInsertId();

    $fixtures[$role] = [
        'customer_id' => $customerId,
        'portal_user_id' => $portalUserId,
        'email' => $portalEmail,
        'customer_email' => $customerEmail,
        'company_name' => "QA Portal RBAC {$role} {$suffix}",
        'full_name' => $fullName,
        'fixture_ticket_id' => $ticketId,
        'fixture_ticket_no' => $ticketNo,
    ];
}

/* ------------------------------------------------------------------ */
/* Sunucu erişimi                                                      */
/* ------------------------------------------------------------------ */

$probe = curl_init($portalBaseUrl . 'index.php');
curl_setopt_array($probe, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3]);
$probeBody = curl_exec($probe);
$probeCode = (int)curl_getinfo($probe, CURLINFO_RESPONSE_CODE);
curl_close($probe);
if ($probeBody === false || $probeCode === 0) {
    fwrite(STDERR, "HATA: Portal sunucusuna ulaşılamadı: {$portalBaseUrl}\n");
    exit(2);
}

$newClient = static function () use ($portalBaseUrl, &$cookieFiles): PortalHttp {
    $client = new PortalHttp($portalBaseUrl);
    $cookieFiles[] = $client->cookieFile;
    return $client;
};

// Oturumsuz erişim: portalRequireAccess() giriş sayfasına yönlendirmeli
$anon = $newClient();
$res = $anon->request('GET', 'tickets.php');
qa_portal_check('oturumsuz tickets.php 302 -> index.php', $res['status'] === 302 && str_ends_with((string)(parse_url($res['location'], PHP_URL_PATH) ?: ''), 'index.php'), 'status=' . $res['status'] . ' loc=' . $res['location']);

$limitedRole = 'qa_limited_' . $suffix;
$tempRoleKeys[] = $limitedRole;
$pdo->prepare('INSERT INTO portal_roles (role_key, label, description, sort_order, is_system) VALUES (?, ?, ?, 99, 0)')
    ->execute([$limitedRole, 'QA Limited', 'QA temporary limited role']);
$capStmt = $pdo->prepare('INSERT INTO portal_role_capabilities (role_key, module_key, capability_key, allowed) VALUES (?, ?, ?, ?)');
foreach ([['dashboard', 'view', 1], ['tickets', 'view', 1], ['profile', 'view', 1]] as [$moduleKey, $capabilityKey, $allowed]) {
    $capStmt->execute([$limitedRole, $moduleKey, $capabilityKey, $allowed]);
}
$limitedEmail = "qa_portal_rbac_limited_{$suffix}@example.test";
$pdo->prepare("INSERT INTO customers (customer_type, company_name, email, is_active, created_at, updated_at)
               VALUES ('corporate', ?, ?, 1, NOW(), NOW())")
    ->execute(["QA Portal Limited {$suffix}", "qa_portal_rbac_limited_customer_{$suffix}@example.test"]);
$limitedCustomerId = (int)$pdo->lastInsertId();
$createdCustomerIds[] = $limitedCustomerId;
$pdo->prepare("INSERT INTO portal_users (customer_id, email, password_hash, full_name, role, is_active)
               VALUES (?, ?, ?, ?, ?, 1)")
    ->execute([$limitedCustomerId, $limitedEmail, password_hash($password, PASSWORD_DEFAULT), "QA Portal Limited {$suffix}", $limitedRole]);

$clients = [];
foreach ($roles as $role) {
    $fx = $fixtures[$role];
    $client = $newClient();
    $res = $client->login($fx['email'], $password);
    qa_portal_check("[{$role}] portal girişi ve dashboard 200", $res['status'] === 200 && str_contains($res['body'], 'Hoş geldiniz'), 'status=' . $res['status']);
    $clients[$role] = $client;
}

// Sınırlı rol: yalnız dashboard, tickets ve profile görüntüleme yetkisi
$limitedClient = $newClient();
$res = $limitedClient->login($limitedEmail, $password);
$limitedMenuOk = $res['status'] === 200
    && str_contains($res['body'], 'href="tickets.php"')
    && str_contains($res['body'], 'href="profile.php"')
    && str_contains($res['body'], 'href="2fa_setup.php"')
    && !str_contains($res['body'], 'href="orders.php"')
    && !str_contains($res['body'], 'href="quotes.php"')
    && !str_contains($res['body'], 'href="contracts.php"')
    && !str_contains($res['body'], 'Onay bekleyen teklif')
    && !str_contains($res['body'], 'Son teklifler')
    && !str_contains($res['body'], 'Yürürlükteki sözleşme');
qa_portal_check('[limited] dashboard 200, menü ve özet yalnız izinli modülleri gösterir', $limitedMenuOk, 'status=' . $res['status']);
$res = $limitedClient->request('GET', 'tickets.php');
qa_portal_check('[limited] GET tickets.php 200 (tickets.view)', $res['status'] === 200 && str_contains($res['body'], 'Ticketlar'), 'status=' . $res['status']);
foreach (['orders.php', 'quotes.php', 'quote.php?id=1', 'quote_pdf.php?id=1', 'contracts.php'] as $path) {
    $res = $limitedClient->request('GET', $path);
    qa_portal_check("[limited] GET {$path} 403 Yetkisiz Erişim", $res['status'] === 403 && str_contains($res['body'], 'Yetkisiz Erişim'), 'status=' . $res['status']);
}

/* ------------------------------------------------------------------ */
/* GET: portalRequireAccess() kontrolleri                              */
/* ------------------------------------------------------------------ */

foreach ($roles as $role) {
    $fx = $fixtures[$role];
    $client = $clients[$role];
    $canEdit = in_array($role, ['admin', 'editor'], true);

    $res = $client->request('GET', 'tickets.php');
    qa_portal_check("[{$role}] GET tickets.php 200 + kendi ticketı", $res['status'] === 200 && str_contains($res['body'], 'Ticketlar') && str_contains($res['body'], $fx['fixture_ticket_no']), 'status=' . $res['status']);

    $res = $client->request('GET', 'ticket_new.php');
    if ($canEdit) {
        qa_portal_check("[{$role}] GET ticket_new.php 200 (tickets.create)", $res['status'] === 200 && str_contains($res['body'], 'Yeni Ticket Oluştur'), 'status=' . $res['status']);
    } else {
        qa_portal_check("[{$role}] GET ticket_new.php 403 Yetkisiz Erişim (tickets.create)", $res['status'] === 403 && str_contains($res['body'], 'Yetkisiz Erişim') && !str_contains($res['body'], 'Yeni Ticket Oluştur'), 'status=' . $res['status']);
    }

    $res = $client->request('GET', 'profile.php');
    $profileOk = $res['status'] === 200 && str_contains($res['body'], 'Profil Bilgileri') && str_contains($res['body'], $fx['full_name']);
    if ($canEdit) {
        $profileOk = $profileOk && str_contains($res['body'], 'Kaydet') && !str_contains($res['body'], 'profil bilgilerini değiştirmeye izin vermiyor');
    } else {
        $profileOk = $profileOk && str_contains($res['body'], 'profil bilgilerini değiştirmeye izin vermiyor') && !str_contains($res['body'], '>Kaydet<');
    }
    qa_portal_check("[{$role}] GET profile.php 200 + rol görünümü (profile.view)", $profileOk, 'status=' . $res['status']);

    $res = $client->request('GET', 'profile.php?order_status=pending&ticket_status=open');
    $filterOk = $res['status'] === 200
        && substr_count($res['body'], '<form method="GET" action="profile.php"') === 2
        && preg_match('/<option value="pending"\s+selected>/', $res['body']) === 1
        && preg_match('/<option value="open"\s+selected>/', $res['body']) === 1;
    qa_portal_check("[{$role}] GET profile.php filtre formları seçili durumu korur", $filterOk, 'status=' . $res['status']);

    $res = $client->request('GET', 'ticket_detail.php?id=' . $fx['fixture_ticket_id']);
    $detailOk = $res['status'] === 200 && str_contains($res['body'], $fx['fixture_ticket_no']) && str_contains($res['body'], $assignedName);
    if ($canEdit) {
        $detailOk = $detailOk && str_contains($res['body'], 'Not Ekle');
    } else {
        $detailOk = $detailOk && !str_contains($res['body'], 'Not Ekle');
    }
    qa_portal_check("[{$role}] GET ticket_detail.php 200 + not formu rolüne uygun (tickets.view/update)", $detailOk, 'status=' . $res['status']);

    $modulePagesOk = true;
    foreach (['orders.php', 'quotes.php', 'contracts.php'] as $path) {
        $modulePagesOk = $modulePagesOk && $client->request('GET', $path)['status'] === 200;
    }
    qa_portal_check("[{$role}] GET orders/quotes/contracts 200 (view)", $modulePagesOk);

    $res = $client->request('GET', '2fa_setup.php');
    if ($canEdit) {
        qa_portal_check("[{$role}] GET 2fa_setup.php 200 + etkinleştir görünür (profile.update)", $res['status'] === 200 && str_contains($res['body'], "2FA'yı Etkinleştir"), 'status=' . $res['status']);
    } else {
        qa_portal_check("[{$role}] GET 2fa_setup.php 200 + salt okunur uyarı (profile.update yok)", $res['status'] === 200 && str_contains($res['body'], '2FA ayarlarını değiştirmeye izin vermiyor') && !str_contains($res['body'], "2FA'yı Etkinleştir"), 'status=' . $res['status']);
    }
}

/* ------------------------------------------------------------------ */
/* POST: CSRF jetonlu işlemler                                        */
/* ------------------------------------------------------------------ */

// Viewer: tüm yetkisiz POST işlemleri 403 dönmeli (geçerli CSRF jetonuyla bile)
$viewer = $clients['viewer'];
$fx = $fixtures['viewer'];

$profilePage = $viewer->request('GET', 'profile.php');
$viewerToken = $viewer->csrfFrom($profilePage['body']);
qa_portal_check('[viewer] profile.php formundan CSRF jetonu alındı', $viewerToken !== '');

$res = $viewer->request('POST', 'ticket_new.php', [
    'csrf_token' => $viewerToken,
    'subject' => 'QA viewer should not create',
    'description' => 'Yetkisiz ticket denemesi',
]);
$stillTickets = (int)$pdo->query('SELECT COUNT(*) FROM tickets WHERE customer_id = ' . (int)$fx['customer_id'])->fetchColumn();
qa_portal_check('[viewer] POST ticket_new.php + CSRF -> 403, ticket oluşmadı', $res['status'] === 403 && str_contains($res['body'], 'Yetkisiz Erişim') && $stillTickets === 1, 'status=' . $res['status'] . ' tickets=' . $stillTickets);

$res = $viewer->request('POST', 'tickets.php', [
    'csrf_token' => $viewerToken,
    'action' => 'add_note',
    'ticket_id' => $fx['fixture_ticket_id'],
    'message' => 'QA viewer note should not be added',
]);
$noteCount = (int)$pdo->query("SELECT COUNT(*) FROM ticket_events WHERE ticket_id = " . (int)$fx['fixture_ticket_id'] . " AND type = 'note'")->fetchColumn();
qa_portal_check('[viewer] POST tickets.php add_note + CSRF -> 403, not eklenmedi', $res['status'] === 403 && str_contains($res['body'], 'Yetkisiz Erişim') && $noteCount === 0, 'status=' . $res['status'] . ' notes=' . $noteCount);

$res = $viewer->request('POST', 'ticket_detail.php?id=' . $fx['fixture_ticket_id'], [
    'csrf_token' => $viewerToken,
    'action' => 'add_note',
    'message' => 'QA viewer detail note should not be added',
]);
$noteCount = (int)$pdo->query("SELECT COUNT(*) FROM ticket_events WHERE ticket_id = " . (int)$fx['fixture_ticket_id'] . " AND type = 'note'")->fetchColumn();
qa_portal_check('[viewer] POST ticket_detail.php add_note + CSRF -> 403, not eklenmedi', $res['status'] === 403 && str_contains($res['body'], 'Yetkisiz Erişim') && $noteCount === 0, 'status=' . $res['status'] . ' notes=' . $noteCount);

$res = $viewer->request('POST', 'profile.php', [
    'csrf_token' => $viewerToken,
    'full_name' => 'QA Hacked Name',
    'company_name' => $fx['company_name'],
    'email' => $fx['customer_email'],
]);
$storedName = (string)$pdo->query('SELECT full_name FROM portal_users WHERE id = ' . (int)$fx['portal_user_id'])->fetchColumn();
qa_portal_check('[viewer] POST profile.php güncelleme + CSRF -> 403, isim değişmedi', $res['status'] === 403 && str_contains($res['body'], 'Yetkisiz Erişim') && $storedName === $fx['full_name'], 'status=' . $res['status']);

$res = $viewer->request('POST', 'profile.php', [
    'csrf_token' => $viewerToken,
    'ticket_action' => 'create',
    'subject' => 'QA viewer profile ticket should not be created',
    'description' => 'Yetkisiz ticket denemesi',
]);
$stillTickets = (int)$pdo->query('SELECT COUNT(*) FROM tickets WHERE customer_id = ' . (int)$fx['customer_id'])->fetchColumn();
qa_portal_check('[viewer] POST profile.php ticket_action=create + CSRF -> 403, ticket oluşmadı', $res['status'] === 403 && str_contains($res['body'], 'Yetkisiz Erişim') && $stillTickets === 1, 'status=' . $res['status'] . ' tickets=' . $stillTickets);

$res = $viewer->request('POST', '2fa_setup.php', [
    'csrf_token' => $viewerToken,
    'action' => 'disable',
    'code' => '000000',
]);
qa_portal_check('[viewer] POST 2fa_setup.php disable + CSRF -> 403', $res['status'] === 403 && str_contains($res['body'], 'Yetkisiz Erişim'), 'status=' . $res['status']);

// Admin ve editor: yetkili POST işlemleri CSRF jetonuyla çalışmalı
foreach (['admin', 'editor'] as $role) {
    $fx = $fixtures[$role];
    $client = $clients[$role];

    $page = $client->request('GET', 'ticket_new.php');
    $token = $client->csrfFrom($page['body']);
    $subject = "QA portal ticket {$role} {$suffix}";
    $res = $client->request('POST', 'ticket_new.php', [
        'csrf_token' => $token,
        'subject' => $subject,
        'description' => 'Portal RBAC HTTP test ticket',
    ]);
    $createdId = 0;
    if (preg_match('/ticket_detail\.php\?id=(\d+)/', $res['location'], $m)) {
        $createdId = (int)$m[1];
    }
    $createdOk = $res['status'] === 302 && $createdId > 0;
    $dbOk = false;
    if ($createdOk) {
        $stmt = $pdo->prepare('SELECT customer_id, subject FROM tickets WHERE id = ?');
        $stmt->execute([$createdId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $dbOk = $row && (int)$row['customer_id'] === (int)$fx['customer_id'] && $row['subject'] === $subject;
    }
    qa_portal_check("[{$role}] POST ticket_new.php + CSRF -> 302, ticket oluştu", $createdOk && $dbOk, 'status=' . $res['status'] . ' loc=' . $res['location']);

    if ($createdOk) {
        $detail = $client->request('GET', $res['location']);
        qa_portal_check("[{$role}] oluşturulan ticket detayı 200", $detail['status'] === 200 && str_contains($detail['body'], $subject), 'status=' . $detail['status']);

        // Not ekleme: admin tickets.php, editor ticket_detail.php üzerinden
        $noteMessage = "QA portal note {$role} {$suffix}";
        if ($role === 'admin') {
            // tickets.php listesinde form/CSRF alanı yoktur; jeton ticket_detail formundan alınır
            $noteToken = $client->csrfFrom($detail['body']);
            $resNote = $client->request('POST', 'tickets.php', [
                'csrf_token' => $noteToken,
                'action' => 'add_note',
                'ticket_id' => $createdId,
                'message' => $noteMessage,
            ]);
        } else {
            $detailPage = $client->request('GET', 'ticket_detail.php?id=' . $createdId);
            $noteToken = $client->csrfFrom($detailPage['body']);
            $resNote = $client->request('POST', 'ticket_detail.php?id=' . $createdId, [
                'csrf_token' => $noteToken,
                'action' => 'add_note',
                'message' => $noteMessage,
            ]);
        }
        $follow = $resNote['location'] !== '' ? $client->request('GET', $resNote['location']) : ['status' => 0, 'body' => ''];
        $noteSaved = false;
        try {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM ticket_events WHERE ticket_id = ? AND type = 'note' AND message = ?");
            $stmt->execute([$createdId, $noteMessage]);
            $noteSaved = (int)$stmt->fetchColumn() > 0;
        } catch (Throwable $e) {
            $noteSaved = false;
        }
        $noteOk = $resNote['status'] === 302
            && preg_match('/ticket_detail\.php\?id=' . $createdId . '/', $resNote['location']) === 1
            && $follow['status'] === 200
            && str_contains($follow['body'], 'Not eklendi.')
            && str_contains($follow['body'], $noteMessage)
            && $noteSaved;
        qa_portal_check("[{$role}] POST not ekleme + CSRF -> 302, not kaydedildi", $noteOk, 'status=' . $resNote['status'] . ' loc=' . $resNote['location'] . ' db=' . ($noteSaved ? '1' : '0'));

        // Eksik CSRF jetonu ile not eklenmemeli
        $missingMsg = "QA portal missing csrf {$role} {$suffix}";
        $resBad = $client->request('POST', 'ticket_detail.php?id=' . $createdId, [
            'action' => 'add_note',
            'message' => $missingMsg,
        ]);
        $followBad = $resBad['location'] !== '' ? $client->request('GET', $resBad['location']) : ['status' => 0, 'body' => ''];
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM ticket_events WHERE ticket_id = ? AND message = ?");
        $stmt->execute([$createdId, $missingMsg]);
        $badSaved = (int)$stmt->fetchColumn();
        $badOk = $resBad['status'] === 302
            && $followBad['status'] === 200
            && str_contains($followBad['body'], 'Güvenlik doğrulaması başarısız')
            && $badSaved === 0;
        qa_portal_check("[{$role}] POST not ekleme (CSRF yok) -> reddedildi, not eklenmedi", $badOk, 'status=' . $resBad['status'] . ' db=' . $badSaved);
    }

    // Profil güncelleme
    $profilePage = $client->request('GET', 'profile.php');
    $token = $client->csrfFrom($profilePage['body']);
    $newName = "QA Portal {$role} Updated {$suffix}";
    $res = $client->request('POST', 'profile.php', [
        'csrf_token' => $token,
        'full_name' => $newName,
        'company_name' => $fx['company_name'],
        'email' => $fx['customer_email'],
    ]);
    $afterProfile = $res['location'] !== '' ? $client->request('GET', $res['location']) : ['status' => 0, 'body' => ''];
    $storedName = (string)$pdo->query('SELECT full_name FROM portal_users WHERE id = ' . (int)$fx['portal_user_id'])->fetchColumn();
    $profileOk = $res['status'] === 302
        && $afterProfile['status'] === 200
        && str_contains($afterProfile['body'], 'Profil bilgileriniz güncellendi.')
        && str_contains($afterProfile['body'], $newName)
        && $storedName === $newName;
    qa_portal_check("[{$role}] POST profile.php güncelleme + CSRF -> 302, isim güncellendi", $profileOk, 'status=' . $res['status'] . ' name=' . $storedName);

    // 2FA POST: CSRF geçerli, 2FA kapalı olduğu için kod doğrulanamaz
    $token = $client->csrfFrom($client->request('GET', 'profile.php')['body']);
    $res = $client->request('POST', '2fa_setup.php', [
        'csrf_token' => $token,
        'action' => 'disable',
        'code' => '000000',
    ]);
    qa_portal_check("[{$role}] POST 2fa_setup.php disable + CSRF -> 200 doğrulama hatası (403 değil)", $res['status'] === 200 && str_contains($res['body'], 'Doğrulama kodu hatalı.'), 'status=' . $res['status']);
}

/* ------------------------------------------------------------------ */
/* PUT / DELETE: CSRF jetonlu, veri değiştirmemeli                    */
/* ------------------------------------------------------------------ */

$stateFor = static function (PDO $pdo, array $fx): array {
    $customerId = (int)$fx['customer_id'];
    $portalUserId = (int)$fx['portal_user_id'];
    $profile = $pdo->query("SELECT pu.full_name, pu.email, pu.totp_secret, c.company_name
                            FROM portal_users pu
                            JOIN customers c ON c.id = pu.customer_id
                            WHERE pu.id = {$portalUserId}")->fetch(PDO::FETCH_ASSOC);
    return [
        'tickets' => (int)$pdo->query('SELECT COUNT(*) FROM tickets WHERE customer_id = ' . $customerId)->fetchColumn(),
        'notes' => (int)$pdo->query("SELECT COUNT(*) FROM ticket_events te JOIN tickets t ON t.id = te.ticket_id WHERE t.customer_id = {$customerId} AND te.type = 'note'")->fetchColumn(),
        'profile' => $profile ?: [],
    ];
};

foreach (['PUT', 'DELETE'] as $method) {
    foreach ($roles as $role) {
        $fx = $fixtures[$role];
        $client = $clients[$role];
        $canWrite = in_array($role, ['admin', 'editor'], true);
        $token = $client->csrfFrom($client->request('GET', 'profile.php')['body']);
        $before = $stateFor($pdo, $fx);

        $noteMsg = "QA {$method} note should not be added {$role}";
        $requests = [
            ['ticket_new.php', ['csrf_token' => $token, 'subject' => "QA {$method} should not create ticket {$role}", 'description' => 'Method test ticket body'], $canWrite ? 200 : 403, $canWrite ? 'Yeni Ticket Oluştur' : 'Yetkisiz Erişim'],
            ['tickets.php', ['csrf_token' => $token, 'action' => 'add_note', 'ticket_id' => $fx['fixture_ticket_id'], 'message' => $noteMsg], $canWrite ? 200 : 403, $canWrite ? '' : 'Yetkisiz Erişim'],
            ['ticket_detail.php?id=' . $fx['fixture_ticket_id'], ['csrf_token' => $token, 'action' => 'add_note', 'message' => $noteMsg], $canWrite ? 200 : 403, $canWrite ? '' : 'Yetkisiz Erişim'],
            ['profile.php', ['csrf_token' => $token, 'full_name' => "QA {$method} hacked {$role}", 'company_name' => 'QA Hacked Company', 'email' => $fx['customer_email']], $canWrite ? 200 : 403, $canWrite ? '' : 'Yetkisiz Erişim'],
            ['2fa_setup.php', ['csrf_token' => $token, 'action' => 'disable', 'code' => '000000'], $canWrite ? 200 : 403, $canWrite ? '' : 'Yetkisiz Erişim'],
        ];
        $responsesOk = true;
        foreach ($requests as [$path, $payload, $expectedStatus, $expectedBody]) {
            $response = $client->request($method, $path, $payload);
            $responsesOk = $responsesOk
                && $response['status'] === $expectedStatus
                && ($expectedBody === '' || str_contains($response['body'], $expectedBody));
        }
        qa_portal_check(
            "[{$role}] {$method} + CSRF -> veri değişmedi",
            $responsesOk && $stateFor($pdo, $fx) === $before
        );
    }
}

/* ------------------------------------------------------------------ */
/* PUT / DELETE: eksik veya geçersiz CSRF jetonu reddedilmeli         */
/* ------------------------------------------------------------------ */

foreach (['PUT', 'DELETE'] as $method) {
    foreach ($roles as $role) {
        $fx = $fixtures[$role];
        $client = $clients[$role];
        $canWrite = in_array($role, ['admin', 'editor'], true);

        foreach (['missing' => null, 'invalid' => 'qa-invalid-csrf-' . $suffix] as $case => $badToken) {
            $before = $stateFor($pdo, $fx);
            $payload = static function (array $data) use ($badToken): array {
                return $badToken === null ? $data : $data + ['csrf_token' => $badToken];
            };
            $noteMsg = "QA {$method} bad csrf {$case} note {$role} {$suffix}";
            $requests = [
                ['tickets.php', $payload(['action' => 'add_note', 'ticket_id' => $fx['fixture_ticket_id'], 'message' => $noteMsg])],
                ['ticket_detail.php?id=' . $fx['fixture_ticket_id'], $payload(['action' => 'add_note', 'message' => $noteMsg])],
                ['profile.php', $payload(['full_name' => "QA {$method} bad csrf {$role}", 'company_name' => 'QA Bad CSRF', 'email' => $fx['customer_email']])],
                ['2fa_setup.php', $payload(['action' => 'disable', 'code' => '000000'])],
            ];

            $responsesOk = true;
            foreach ($requests as [$path, $data]) {
                $res = $client->request($method, $path, $data);
                if (!$canWrite) {
                    $responsesOk = $responsesOk && $res['status'] === 403 && str_contains($res['body'], 'Yetkisiz Erişim');
                    continue;
                }
                if ($path === '2fa_setup.php') {
                    $responsesOk = $responsesOk && $res['status'] === 200 && str_contains($res['body'], 'Güvenlik doğrulaması başarısız');
                    continue;
                }
                $follow = $res['location'] !== '' ? $client->request('GET', $res['location']) : ['status' => 0, 'body' => ''];
                $responsesOk = $responsesOk
                    && $res['status'] === 302
                    && $follow['status'] === 200
                    && str_contains($follow['body'], 'Güvenlik doğrulaması başarısız');
            }
            qa_portal_check(
                "[{$role}] {$method} bad CSRF ({$case}) -> reddedildi, veri değişmedi",
                $responsesOk && $stateFor($pdo, $fx) === $before
            );
        }
    }
}

/* ------------------------------------------------------------------ */
/* Profil filtre veri kontrolleri (sadece eşleşen satırlar)            */
/* ------------------------------------------------------------------ */

$adminClient = $clients['admin'];
$adminFx = $fixtures['admin'];
$adminCustomerId = (int)$adminFx['customer_id'];
$adminPortalUserId = (int)$adminFx['portal_user_id'];
$suffixFilter = substr($suffix, 0, 6);

$pendingOrderNo = 'QO-P-' . $suffixFilter;
$doneOrderNo = 'QO-D-' . $suffixFilter;
$pdo->prepare("INSERT INTO orders (customer_id, quote_id, order_no, status, total_amount, total_currency, order_date, created_at, updated_at) VALUES (?, 1, ?, 'pending', 10.00, 'TL', CURDATE(), NOW(), NOW())")->execute([$adminCustomerId, $pendingOrderNo]);
$pdo->prepare("INSERT INTO orders (customer_id, quote_id, order_no, status, total_amount, total_currency, order_date, created_at, updated_at) VALUES (?, 1, ?, 'completed', 20.00, 'TL', CURDATE(), NOW(), NOW())")->execute([$adminCustomerId, $doneOrderNo]);

$openTicketNo = 'QT-O-' . $suffixFilter;
$closedTicketNo = 'QT-C-' . $suffixFilter;
$pdo->prepare("INSERT INTO tickets (ticket_no, customer_id, subject, description, channel, priority, status, assigned_user_id, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, 'portal', 'normal', 'assigned', NULL, ?, NOW(), NOW())")->execute([$openTicketNo, $adminCustomerId, 'QA filter open', 'body', $adminPortalUserId]);
$pdo->prepare("INSERT INTO tickets (ticket_no, customer_id, subject, description, channel, priority, status, assigned_user_id, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, 'portal', 'normal', 'closed', NULL, ?, '2020-01-01 10:00:00', '2020-01-01 10:00:00')")->execute([$closedTicketNo, $adminCustomerId, 'QA filter closed', 'body', $adminPortalUserId]);

$res = $adminClient->request('GET', 'profile.php?order_status=pending');
qa_portal_check(
    '[admin] order_status=pending yalnız eşleşen siparişi gösterir',
    str_contains($res['body'], $pendingOrderNo) && !str_contains($res['body'], $doneOrderNo),
    'status=' . $res['status']
);

$res = $adminClient->request('GET', 'profile.php?order_q=' . urlencode($pendingOrderNo));
qa_portal_check(
    '[admin] order_q araması yalnız eşleşen siparişi gösterir',
    str_contains($res['body'], $pendingOrderNo) && !str_contains($res['body'], $doneOrderNo),
    'status=' . $res['status']
);

$res = $adminClient->request('GET', 'profile.php?ticket_status=assigned');
qa_portal_check(
    '[admin] ticket_status=assigned yalnız eşleşen ticketi gösterir',
    str_contains($res['body'], $openTicketNo) && !str_contains($res['body'], $closedTicketNo),
    'status=' . $res['status']
);

$res = $adminClient->request('GET', 'profile.php?ticket_date_from=' . date('Y-m-d') . '&ticket_date_to=' . date('Y-m-d'));
qa_portal_check(
    '[admin] ticket tarih filtresi yalnız eşleşen ticketi gösterir',
    str_contains($res['body'], $openTicketNo) && !str_contains($res['body'], $closedTicketNo),
    'status=' . $res['status']
);

/* ------------------------------------------------------------------ */
/* Eksik CSRF jetonu kontrolleri                                       */
/* ------------------------------------------------------------------ */

$adminClient = $clients['admin'];
$adminFx = $fixtures['admin'];

$beforeTickets = (int)$pdo->query('SELECT COUNT(*) FROM tickets')->fetchColumn();
$res = $adminClient->request('POST', 'ticket_new.php', [
    'subject' => 'QA missing csrf ticket ' . $suffix,
    'description' => 'Portal missing CSRF regression check',
]);
$afterTickets = (int)$pdo->query('SELECT COUNT(*) FROM tickets')->fetchColumn();
qa_portal_check(
    '[admin] POST ticket_new.php CSRF jetonu yok -> reddedildi',
    $res['status'] === 200
        && str_contains($res['body'], 'Güvenlik doğrulaması başarısız')
        && $afterTickets === $beforeTickets,
    'status=' . $res['status'] . ' tickets=' . $afterTickets
);

$stmt = $pdo->prepare('SELECT full_name FROM portal_users WHERE id = ? LIMIT 1');
$stmt->execute([(int)$adminFx['portal_user_id']]);
$nameBefore = (string)$stmt->fetchColumn();
$res = $adminClient->request('POST', 'profile.php', [
    'full_name' => 'QA Missing Csrf Hacked ' . $suffix,
    'company_name' => 'QA Missing Csrf Company',
    'email' => $adminFx['customer_email'],
]);
$stmt->execute([(int)$adminFx['portal_user_id']]);
$nameAfter = (string)$stmt->fetchColumn();
$locPath = (string)(parse_url($res['location'], PHP_URL_PATH) ?: $res['location']);
qa_portal_check(
    '[admin] POST profile.php CSRF jetonu yok -> reddedildi',
    $res['status'] === 302
        && str_ends_with($locPath, 'profile.php')
        && $nameAfter === $nameBefore,
    'status=' . $res['status'] . ' loc=' . $res['location']
);

$res = $adminClient->request('POST', '2fa_setup.php', [
    'action' => 'disable',
    'code' => '000000',
]);
qa_portal_check(
    '[admin] POST 2fa_setup.php CSRF jetonu yok -> reddedildi',
    $res['status'] === 200 && str_contains($res['body'], 'Güvenlik doğrulaması başarısız'),
    'status=' . $res['status']
);

/* ------------------------------------------------------------------ */

echo "\n=== PORTAL RBAC HTTP TEST ÖZETİ ===\n";
echo "Geçen: {$results['pass']}\n";
echo "Başarısız: {$results['fail']}\n";
echo 'Toplam: ' . ($results['pass'] + $results['fail']) . "\n";
if ($results['fail'] > 0) {
    echo "Başarısız kontroller:\n";
    foreach ($results['failures'] as $failure) {
        echo " - {$failure}\n";
    }
    exit(1);
}
exit(0);
