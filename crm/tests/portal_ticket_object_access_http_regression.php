<?php
/**
 * Proars CRM - Portal ticket nesne erişimi regresyon testi
 *
 * Modül yetkisi olan bir kullanıcı, ID değiştirerek başka müşterinin
 * ticket'ını açamaz veya not ekleyemez.
 *
 * Portal'da ayrı bir ek dosya uç noktası yoktur; ek erişimi ticket detay
 * ve not akışlarıyla birlikte dolaylı olarak kapsanır.
 *
 * Kullanım:
 *   CRM_TEST_BASE_URL=http://localhost:8080/crm/ php crm/tests/portal_ticket_object_access_http_regression.php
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
        fwrite(STDERR, "HATA: Portal adresi türetilemedi.\n");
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
$password = 'PortalObject!' . bin2hex(random_bytes(5));
$createdCustomerIds = [];
$cookieFiles = [];
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];

function qa_obj_check(string $name, bool $condition, string $detail = ''): void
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

function qa_obj_cleanup(PDO $pdo, array $createdCustomerIds, array $cookieFiles): void
{
    try {
        if ($createdCustomerIds) {
            $inC = implode(',', array_fill(0, count($createdCustomerIds), '?'));
            $stmt = $pdo->prepare("SELECT id FROM tickets WHERE customer_id IN ($inC)");
            $stmt->execute($createdCustomerIds);
            $ticketIds = array_values(array_unique(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN))));
            if ($ticketIds) {
                $inT = implode(',', array_fill(0, count($ticketIds), '?'));
                $pdo->prepare("DELETE FROM ticket_events WHERE ticket_id IN ($inT)")->execute($ticketIds);
                $pdo->prepare("DELETE FROM tickets WHERE id IN ($inT)")->execute($ticketIds);
            }
            $pdo->prepare("DELETE FROM portal_users WHERE customer_id IN ($inC)")->execute($createdCustomerIds);
            $pdo->prepare("DELETE FROM customers WHERE id IN ($inC)")->execute($createdCustomerIds);
        }
    } catch (Throwable $e) {
        fwrite(STDERR, "TEMİZLİK HATASI: {$e->getMessage()}\n");
    }
    foreach ($cookieFiles as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
}

register_shutdown_function(static function () use ($pdo, &$createdCustomerIds, &$cookieFiles): void {
    qa_obj_cleanup($pdo, $createdCustomerIds, $cookieFiles);
});

final class ObjHttp
{
    public string $cookieFile;

    public function __construct(private string $base)
    {
        $this->cookieFile = tempnam(sys_get_temp_dir(), 'portal_obj_');
        if ($this->cookieFile === false) {
            throw new RuntimeException('Çerez dosyası oluşturulamadı.');
        }
        chmod($this->cookieFile, 0600);
    }

    public function request(string $method, string $path, array $post = []): array
    {
        $url = $this->base . ltrim($path, '/');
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

    public function login(string $email, string $password): bool
    {
        $res = $this->request('POST', 'index.php', ['email' => $email, 'password' => $password]);
        $locPath = (string)(parse_url($res['location'], PHP_URL_PATH) ?: $res['location']);
        return $res['status'] === 302 && str_ends_with($locPath, 'dashboard.php');
    }
}

// İki müşteri ve portal kullanıcısı: biri editor, biri viewer; her birinin bir ticket'ı var.
$pdo->prepare("INSERT INTO customers (customer_type, company_name, email, is_active, created_at, updated_at) VALUES ('corporate', ?, ?, 1, NOW(), NOW())")
    ->execute(["QA Obj A {$suffix}", "qa_obj_a_{$suffix}@example.test"]);
$customerA = (int)$pdo->lastInsertId();
$createdCustomerIds[] = $customerA;
$pdo->prepare("INSERT INTO customers (customer_type, company_name, email, is_active, created_at, updated_at) VALUES ('corporate', ?, ?, 1, NOW(), NOW())")
    ->execute(["QA Obj B {$suffix}", "qa_obj_b_{$suffix}@example.test"]);
$customerB = (int)$pdo->lastInsertId();
$createdCustomerIds[] = $customerB;

$emailA = "qa_obj_editor_{$suffix}@example.test";
$emailB = "qa_obj_viewer_{$suffix}@example.test";
$pdo->prepare("INSERT INTO portal_users (customer_id, email, password_hash, full_name, role, is_active) VALUES (?, ?, ?, ?, 'editor', 1)")
    ->execute([$customerA, $emailA, password_hash($password, PASSWORD_DEFAULT), "QA Obj Editor {$suffix}"]);
$userA = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO portal_users (customer_id, email, password_hash, full_name, role, is_active) VALUES (?, ?, ?, ?, 'viewer', 1)")
    ->execute([$customerB, $emailB, password_hash($password, PASSWORD_DEFAULT), "QA Obj Viewer {$suffix}"]);
$userB = (int)$pdo->lastInsertId();

$pdo->prepare("INSERT INTO tickets (ticket_no, customer_id, subject, description, channel, priority, status, created_by) VALUES (?, ?, ?, ?, 'portal', 'normal', 'new', ?)")
    ->execute(["QA-OBJ-A-{$suffix}", $customerA, "Object test A {$suffix}", 'Fixture A', $userA]);
$ticketA = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO tickets (ticket_no, customer_id, subject, description, channel, priority, status, created_by) VALUES (?, ?, ?, ?, 'portal', 'normal', 'new', ?)")
    ->execute(["QA-OBJ-B-{$suffix}", $customerB, "Object test B {$suffix}", 'Fixture B', $userB]);
$ticketB = (int)$pdo->lastInsertId();

$clientA = new ObjHttp($portalBaseUrl);
$cookieFiles[] = $clientA->cookieFile;
if (!$clientA->login($emailA, $password)) {
    fwrite(STDERR, "HATA: editor girişi başarısız.\n");
    exit(2);
}

// 1. Başka müşterinin ticket detayını GET ile açamaz.
$res = $clientA->request('GET', 'ticket_detail.php?id=' . $ticketB);
qa_obj_check(
    'Başka ticket detayı GET ile açılamaz',
    $res['status'] === 302 && str_ends_with((string)(parse_url($res['location'], PHP_URL_PATH) ?: ''), 'tickets.php'),
    'status=' . $res['status'] . ' loc=' . $res['location']
);

// 2. ticket_detail.php üzerinden not ekleyemez.
$detailPage = $clientA->request('GET', 'ticket_detail.php?id=' . $ticketB);
$token = $clientA->csrfFrom($detailPage['body']);
$noteMsg = "QA object note {$suffix}";
$res = $clientA->request('POST', 'ticket_detail.php?id=' . $ticketB, [
    'csrf_token' => $token,
    'action' => 'add_note',
    'message' => $noteMsg,
]);
$noteCount = (int)$pdo->query("SELECT COUNT(*) FROM ticket_events WHERE ticket_id = {$ticketB} AND type = 'note' AND message = " . $pdo->quote($noteMsg))->fetchColumn();
qa_obj_check(
    'Başka ticket detayına not eklenemez',
    $res['status'] === 302 && $noteCount === 0,
    'status=' . $res['status'] . ' notes=' . $noteCount
);

// 3. tickets.php üzerinden başka ticket'a not ekleyemez.
$profilePage = $clientA->request('GET', 'profile.php');
$token = $clientA->csrfFrom($profilePage['body']);
$res = $clientA->request('POST', 'tickets.php', [
    'csrf_token' => $token,
    'action' => 'add_note',
    'ticket_id' => $ticketB,
    'message' => $noteMsg . ' tickets',
]);
$noteCount = (int)$pdo->query("SELECT COUNT(*) FROM ticket_events WHERE ticket_id = {$ticketB} AND type = 'note'")->fetchColumn();
qa_obj_check(
    "tickets.php ile başka ticket'a not eklenemez",
    $res['status'] === 302 && $noteCount === 0,
    'status=' . $res['status'] . ' notes=' . $noteCount
);

// 4. Kendi ticket'ı üzerinde not eklenebildiğini doğrula.
$ownPage = $clientA->request('GET', 'ticket_detail.php?id=' . $ticketA);
$token = $clientA->csrfFrom($ownPage['body']);
$ownNote = "QA own note {$suffix}";
$res = $clientA->request('POST', 'ticket_detail.php?id=' . $ticketA, [
    'csrf_token' => $token,
    'action' => 'add_note',
    'message' => $ownNote,
]);
$ownNoteCount = (int)$pdo->query("SELECT COUNT(*) FROM ticket_events WHERE ticket_id = {$ticketA} AND type = 'note' AND message = " . $pdo->quote($ownNote))->fetchColumn();
qa_obj_check(
    "Kendi ticket'ına not eklenebilir",
    $res['status'] === 302 && $ownNoteCount === 1,
    'status=' . $res['status'] . ' notes=' . $ownNoteCount
);

echo "\n=== PORTAL TICKET NESNE ERİŞİMİ ÖZETİ ===\n";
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
