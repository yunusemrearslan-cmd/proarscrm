<?php
/** Proars CRM - Portal viewer ticket nesne erişimi regresyon testi */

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
$password = 'PortalViewer!' . bin2hex(random_bytes(5));
$createdCustomerIds = [];
$cookieFiles = [];
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];

function qa_vc_check(string $name, bool $condition, string $detail = ''): void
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

class VcHttp
{
    public string $cookieFile;
    private string $base;

    public function __construct(string $base)
    {
        $this->base = rtrim($base, '/') . '/';
        $this->cookieFile = tempnam(sys_get_temp_dir(), 'portal_vc_');
        if ($this->cookieFile === false) {
            throw new RuntimeException('Çerez dosyası oluşturulamadı.');
        }
        chmod($this->cookieFile, 0600);
    }

    public function login(string $email, string $password): bool
    {
        $page = $this->request('GET', 'index.php');
        preg_match('/name="csrf_token"\s+value="([^"]+)"/', $page['body'], $m);
        $token = $m[1] ?? '';
        $res = $this->request('POST', 'index.php', [
            'csrf_token' => $token,
            'email' => $email,
            'password' => $password,
            'login' => '1',
        ]);
        return $res['status'] === 302 && str_contains((string)$res['location'], 'dashboard.php');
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
        ];
        if ($method === 'POST') {
            $opts[CURLOPT_POST] = true;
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
        return ['status' => $status, 'headers' => $headers, 'body' => $body, 'location' => $location];
    }

    public function csrfFrom(string $html): string
    {
        if (preg_match('/name="csrf_token"\s+value="([^"]+)"/', $html, $m)) {
            return $m[1];
        }
        return '';
    }
}

register_shutdown_function(static function () use ($pdo, &$createdCustomerIds, &$cookieFiles): void {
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
});

try {
    // Customer A (viewer) ve Customer B (ticket owner)
    $pdo->prepare("INSERT INTO customers (customer_type, company_name, email, is_active, created_at, updated_at) VALUES ('corporate', ?, ?, 1, NOW(), NOW())")
        ->execute(["QA Vc A {$suffix}", "qa_vc_a_{$suffix}@example.test"]);
    $customerA = (int)$pdo->lastInsertId();
    $createdCustomerIds[] = $customerA;

    $pdo->prepare("INSERT INTO customers (customer_type, company_name, email, is_active, created_at, updated_at) VALUES ('corporate', ?, ?, 1, NOW(), NOW())")
        ->execute(["QA Vc B {$suffix}", "qa_vc_b_{$suffix}@example.test"]);
    $customerB = (int)$pdo->lastInsertId();
    $createdCustomerIds[] = $customerB;

    $emailViewer = "qa_vc_viewer_{$suffix}@example.test";
    $pdo->prepare("INSERT INTO portal_users (customer_id, email, password_hash, full_name, role, is_active) VALUES (?, ?, ?, ?, 'viewer', 1)")
        ->execute([$customerA, $emailViewer, password_hash($password, PASSWORD_DEFAULT), "QA Vc Viewer {$suffix}"]);

    // Ticket owner user under customer B (created via customer B's own portal user? unique constraint: one user per customer)
    // Create a portal user for customer B to be the ticket creator.
    $emailOwner = "qa_vc_owner_{$suffix}@example.test";
    $pdo->prepare("INSERT INTO portal_users (customer_id, email, password_hash, full_name, role, is_active) VALUES (?, ?, ?, ?, 'editor', 1)")
        ->execute([$customerB, $emailOwner, password_hash($password, PASSWORD_DEFAULT), "QA Vc Owner {$suffix}"]);
    $ownerId = (int)$pdo->lastInsertId();

    $pdo->prepare("INSERT INTO tickets (ticket_no, customer_id, subject, description, channel, priority, status, created_by) VALUES (?, ?, ?, ?, 'portal', 'normal', 'new', ?)")
        ->execute(["QA-VC-B-{$suffix}", $customerB, "Object test B {$suffix}", 'Fixture B', $ownerId]);
    $ticketB = (int)$pdo->lastInsertId();

    $clientViewer = new VcHttp($portalBaseUrl);
    $cookieFiles[] = $clientViewer->cookieFile;
    if (!$clientViewer->login($emailViewer, $password)) {
        fwrite(STDERR, "HATA: viewer girişi başarısız.\n");
        exit(2);
    }

    // 1. Viewer başka müşterinin ticket detayını açamaz.
    $res = $clientViewer->request('GET', 'ticket_detail.php?id=' . $ticketB);
    qa_vc_check(
        'Viewer başka ticket detayı GET ile açılamaz',
        $res['status'] === 302 && str_ends_with((string)(parse_url($res['location'], PHP_URL_PATH) ?: ''), 'tickets.php'),
        'status=' . $res['status'] . ' loc=' . $res['location']
    );

    // 2. Viewer başka ticket'a not ekleyemez.
    $ticketsPage = $clientViewer->request('GET', 'tickets.php');
    $token = $clientViewer->csrfFrom($ticketsPage['body']);
    $res = $clientViewer->request('POST', 'tickets.php', [
        'csrf_token' => $token,
        'action' => 'add_note',
        'ticket_id' => $ticketB,
        'message' => "QA viewer note {$suffix}",
    ]);
    qa_vc_check(
        "Viewer başka ticket'a not ekleyemez",
        $res['status'] === 403,
        'status=' . $res['status']
    );

    $noteCount = (int)$pdo->query("SELECT COUNT(*) FROM ticket_events WHERE ticket_id = {$ticketB} AND type = 'note' AND message = " . $pdo->quote("QA viewer note {$suffix}"))->fetchColumn();
    qa_vc_check('Viewer notu veritabanına yazılmadı', $noteCount === 0, "count={$noteCount}");

} catch (Throwable $e) {
    qa_vc_check('test çalıştırma', false, $e->getMessage());
}

echo "\n=== PORTAL VIEWER TICKET NESNE ERİŞİMİ ÖZETİ ===\n";
echo "Geçen: {$results['pass']}, Başarısız: {$results['fail']}\n";
exit($results['fail'] === 0 ? 0 : 1);
