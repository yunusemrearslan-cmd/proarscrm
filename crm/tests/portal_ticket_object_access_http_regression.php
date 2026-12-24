<?php
/**
 * Proars CRM - Portal ticket nesne erişimi regresyon testi
 *
 * Modül yetkisi olan bir kullanıcı, ID değiştirerek başka müşterinin
 * ticket'ını açamaz veya not ekleyemez.
 *
 * Kullanım:
 *   CRM_TEST_BASE_URL=http://localhost:8080/crm/ php crm/tests/portal_ticket_object_access_http_regression.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/qa_http_helper.php';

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

function qa_obj_cleanup(PDO $pdo): void
{
    global $createdCustomerIds, $cookieFiles;
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $createdCustomerIds = is_array($createdCustomerIds) ? $createdCustomerIds : [];
    try {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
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
    finally {
        try {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        } catch (Throwable $e) {
            fwrite(STDERR, "FK restore hatası: {$e->getMessage()}\n");
        }
    }
    qa_http_cleanup($pdo);
}

register_shutdown_function(static function () use ($pdo): void {
    qa_obj_cleanup($pdo);
});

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
$pdo->prepare("INSERT INTO portal_users (customer_id, email, password_hash, full_name, role, is_active) VALUES (?, ?, ?, ?, 'editor', 1)")
    ->execute([$customerA, $emailA, password_hash($password, PASSWORD_DEFAULT), "QA Obj Editor {$suffix}"]);
$userA = (int)$pdo->lastInsertId();

$pdo->prepare("INSERT INTO tickets (ticket_no, customer_id, subject, description, channel, priority, status, created_by) VALUES (?, ?, ?, ?, 'portal', 'normal', 'new', ?)")
    ->execute(["QA-OBJ-A-{$suffix}", $customerA, "Object test A {$suffix}", 'Fixture A', $userA]);
$ticketA = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO tickets (ticket_no, customer_id, subject, description, channel, priority, status, created_by) VALUES (?, ?, ?, ?, 'portal', 'normal', 'new', ?)")
    ->execute(["QA-OBJ-B-{$suffix}", $customerB, "Object test B {$suffix}", 'Fixture B', $userA]);
$ticketB = (int)$pdo->lastInsertId();

$clientA = new QaHttpClient($portalBaseUrl);
$cookieFiles[] = $clientA->cookieFile;
$login = $clientA->request('POST', 'index.php', ['email' => $emailA, 'password' => $password]);
$locPath = (string)(parse_url($login['location'], PHP_URL_PATH) ?: $login['location']);
if ($login['status'] !== 302 || !str_ends_with($locPath, 'dashboard.php')) {
    fwrite(STDERR, "HATA: editor girişi başarısız.\n");
    exit(2);
}

// 1. Başka müşterinin ticket detayını GET ile açamaz.
$res = $clientA->request('GET', 'ticket_detail.php?id=' . $ticketB);
qa_http_check(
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
qa_http_check(
    'Başka ticket detayına not eklenemez',
    $res['status'] === 302 && $noteCount === 0,
    'status=' . $res['status'] . ' notes=' . $noteCount
);

// 3. tickets.php üzerinden başka ticket'a not ekleyemez.
$ticketsPage = $clientA->request('GET', 'tickets.php');
$token = $clientA->csrfFrom($ticketsPage['body']);
$res = $clientA->request('POST', 'tickets.php', [
    'csrf_token' => $token,
    'action' => 'add_note',
    'ticket_id' => $ticketB,
    'message' => $noteMsg . ' tickets',
]);
$noteCount = (int)$pdo->query("SELECT COUNT(*) FROM ticket_events WHERE ticket_id = {$ticketB} AND type = 'note'")->fetchColumn();
qa_http_check(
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
qa_http_check(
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
