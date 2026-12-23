<?php
/**
 * Proars CRM - Portal müşteriler arası ID erişimi regresyon testi
 *
 * Başka müşterinin portal ticket, sipariş, teklif, sözleşme ve eklerine
 * ID değiştirilerek okuma veya değiştirme denemeleri engellenmelidir.
 *
 * Kullanım:
 *   CRM_TEST_BASE_URL=http://127.0.0.1:8095/crm/ php crm/tests/portal_cross_customer_id_access_http_regression.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'portal_rbac.php';
require_once dirname(__DIR__, 2) . '/portal/includes/data.php';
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
// Seed one CRM user; the test creates its own customers and quotes.
$existingAdmin = (int)$pdo->query("SELECT id FROM users WHERE username = 'qa_admin' LIMIT 1")->fetchColumn();
if ($existingAdmin === 0) {
    $stmt = $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES ('qa_admin', 'qa_admin@example.invalid', ?, 'QA Admin', 'admin', 1, NOW(), NOW())");
    $stmt->execute(['$2y$10$4kwRATZITaTr1CvZmR4DZetQr6udGeP4XihlZ/iA9DLQ58KJ8AW7a']);
}
$suffix = bin2hex(random_bytes(4));
$password = 'PortalCross!' . bin2hex(random_bytes(5));
$fixtures = ['customers' => [], 'portal_users' => [], 'tickets' => [], 'quotes' => [], 'documents' => []];
$documentFile = '';
$cookieFiles = [];
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];

function qa_cross_cleanup(PDO $pdo): void
{
    global $fixtures, $documentFile, $cookieFiles;
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    try {
        $customerIds = array_values(array_filter(array_map('intval', $fixtures['customers'])));
        $ticketIds = array_values(array_filter(array_map('intval', $fixtures['tickets'])));
        $quoteIds = array_values(array_filter(array_map('intval', $fixtures['quotes'])));
        $documentIds = array_values(array_filter(array_map('intval', $fixtures['documents'])));

        if ($ticketIds) {
            $in = implode(',', array_fill(0, count($ticketIds), '?'));
            $pdo->prepare("DELETE FROM ticket_events WHERE ticket_id IN ($in)")->execute($ticketIds);
            $pdo->prepare("DELETE FROM tickets WHERE id IN ($in)")->execute($ticketIds);
        }
        if ($customerIds) {
            $in = implode(',', array_fill(0, count($customerIds), '?'));
            $pdo->prepare("DELETE FROM orders WHERE customer_id IN ($in)")->execute($customerIds);
            $pdo->prepare("DELETE FROM contracts WHERE customer_id IN ($in)")->execute($customerIds);
        }
        if ($quoteIds) {
            $in = implode(',', array_fill(0, count($quoteIds), '?'));
            $pdo->prepare("DELETE FROM quote_documents WHERE quote_id IN ($in)")->execute($quoteIds);
            $pdo->prepare("DELETE FROM quote_items WHERE quote_id IN ($in)")->execute($quoteIds);
            $pdo->prepare("DELETE FROM quotes WHERE id IN ($in)")->execute($quoteIds);
        }
        if ($documentIds) {
            $in = implode(',', array_fill(0, count($documentIds), '?'));
            $pdo->prepare("DELETE FROM quote_documents WHERE document_id IN ($in)")->execute($documentIds);
            $pdo->prepare("DELETE FROM documents WHERE id IN ($in)")->execute($documentIds);
        }
        if ($customerIds) {
            $in = implode(',', array_fill(0, count($customerIds), '?'));
            $pdo->prepare("DELETE FROM portal_users WHERE customer_id IN ($in)")->execute($customerIds);
            $pdo->prepare("DELETE FROM customers WHERE id IN ($in)")->execute($customerIds);
        }
        if ($documentFile !== '' && is_file($documentFile)) {
            @unlink($documentFile);
        }
    } catch (Throwable $e) {
        fwrite(STDERR, "TEMİZLİK HATASI: {$e->getMessage()}\n");
    }

    // Remove the seeded QA fixtures so they do not leak between runs.
    try {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $pdo->prepare("DELETE FROM quotes WHERE quote_no = 'QA-QUOTE-1'")->execute();
        $pdo->prepare("DELETE FROM customers WHERE email = 'qa1@example.invalid'")->execute();
        $pdo->prepare("DELETE FROM users WHERE username = 'qa_admin'")->execute();
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    } catch (Throwable $e) {
        fwrite(STDERR, 'TEMIZLIK HATASI: ' . $e->getMessage() . "
");
    }

    qa_http_cleanup($pdo);
}

register_shutdown_function(static function () use ($pdo): void {
    qa_cross_cleanup($pdo);
});

try {
    $crmUserId = (int)$pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
    if ($crmUserId <= 0) {
        fwrite(STDERR, "HATA: Test için CRM kullanıcısı bulunamadı.\n");
        exit(2);
    }

    // İki müşteri ve portal kullanıcıları
    $pdo->prepare("INSERT INTO customers (customer_type, company_name, email, is_active, created_at, updated_at) VALUES ('corporate', ?, ?, 1, NOW(), NOW())")
        ->execute(["QA Cross A {$suffix}", "qa_cross_a_{$suffix}@example.test"]);
    $customerA = (int)$pdo->lastInsertId();
    $fixtures['customers'][] = $customerA;

    $pdo->prepare("INSERT INTO customers (customer_type, company_name, email, is_active, created_at, updated_at) VALUES ('corporate', ?, ?, 1, NOW(), NOW())")
        ->execute(["QA Cross B {$suffix}", "qa_cross_b_{$suffix}@example.test"]);
    $customerB = (int)$pdo->lastInsertId();
    $fixtures['customers'][] = $customerB;

    $emailA = "qa_cross_a_{$suffix}@example.test";
    $pdo->prepare("INSERT INTO portal_users (customer_id, email, password_hash, full_name, role, is_active) VALUES (?, ?, ?, ?, 'admin', 1)")
        ->execute([$customerA, $emailA, password_hash($password, PASSWORD_DEFAULT), "QA Cross Admin {$suffix}"]);
    $portalUserA = (int)$pdo->lastInsertId();
    $fixtures['portal_users'][] = $portalUserA;

    $pdo->prepare("INSERT INTO portal_users (customer_id, email, password_hash, full_name, role, is_active) VALUES (?, ?, ?, ?, 'editor', 1)")
        ->execute([$customerB, "qa_cross_b_{$suffix}@example.test", password_hash($password, PASSWORD_DEFAULT), "QA Cross B {$suffix}"]);
    $portalUserB = (int)$pdo->lastInsertId();
    $fixtures['portal_users'][] = $portalUserB;

    // Ticketlar
    $subjectA = "QA Cross own ticket {$suffix}";
    $pdo->prepare("INSERT INTO tickets (ticket_no, customer_id, subject, description, channel, priority, status, created_by) VALUES (?, ?, ?, ?, 'portal', 'normal', 'new', ?)")
        ->execute(["QA-CR-A-{$suffix}", $customerA, $subjectA, 'Owner fixture', $portalUserA]);
    $ticketA = (int)$pdo->lastInsertId();
    $fixtures['tickets'][] = $ticketA;

    $subjectB = "QA Cross foreign ticket {$suffix}";
    $pdo->prepare("INSERT INTO tickets (ticket_no, customer_id, subject, description, channel, priority, status, created_by) VALUES (?, ?, ?, ?, 'portal', 'normal', 'new', ?)")
        ->execute(["QA-CR-B-{$suffix}", $customerB, $subjectB, 'Foreign secret fixture', $portalUserB]);
    $ticketB = (int)$pdo->lastInsertId();
    $fixtures['tickets'][] = $ticketB;

    // Teklifler
    $quoteNoA = "QA-CQ-A-{$suffix}";
    $pdo->prepare("INSERT INTO quotes (quote_no, customer_id, user_id, quote_date, status, grand_total, notes, created_at, updated_at) VALUES (?, ?, ?, CURDATE(), 'pending', 100.00, ?, NOW(), NOW())")
        ->execute([$quoteNoA, $customerA, $crmUserId, 'Owner quote fixture']);
    $quoteA = (int)$pdo->lastInsertId();
    $fixtures['quotes'][] = $quoteA;

    $quoteNoB = "QA-CQ-B-{$suffix}";
    $pdo->prepare("INSERT INTO quotes (quote_no, customer_id, user_id, quote_date, status, grand_total, notes, created_at, updated_at) VALUES (?, ?, ?, CURDATE(), 'pending', 999.00, ?, NOW(), NOW())")
        ->execute([$quoteNoB, $customerB, $crmUserId, 'Foreign quote secret ' . $suffix]);
    $quoteB = (int)$pdo->lastInsertId();
    $fixtures['quotes'][] = $quoteB;

    // Siparişler
    $orderNoA = "QA-CO-A-{$suffix}";
    $pdo->prepare("INSERT INTO orders (order_no, quote_id, customer_id, status, total_amount, total_currency, order_date) VALUES (?, ?, ?, 'pending', 100.00, 'TRY', CURDATE())")
        ->execute([$orderNoA, $quoteA, $customerA]);
    $orderA = (int)$pdo->lastInsertId();

    $orderNoB = "QA-CO-B-{$suffix}";
    $pdo->prepare("INSERT INTO orders (order_no, quote_id, customer_id, status, total_amount, total_currency, order_date) VALUES (?, ?, ?, 'pending', 999.00, 'TRY', CURDATE())")
        ->execute([$orderNoB, $quoteB, $customerB]);
    $orderB = (int)$pdo->lastInsertId();

    // Sözleşmeler
    $contractNoA = "QA-CC-A-{$suffix}";
    $pdo->prepare("INSERT INTO contracts (contract_no, customer_id, title, contract_type, start_date, end_date, amount, currency, status, created_by) VALUES (?, ?, ?, 'hizmet', CURDATE(), DATE_ADD(CURDATE(), INTERVAL 1 YEAR), 100.00, 'TRY', 'active', ?)")
        ->execute([$contractNoA, $customerA, "QA Owner Contract {$suffix}", $crmUserId]);

    $contractNoB = "QA-CC-B-{$suffix}";
    $pdo->prepare("INSERT INTO contracts (contract_no, customer_id, title, contract_type, start_date, end_date, amount, currency, status, created_by) VALUES (?, ?, ?, 'hizmet', CURDATE(), DATE_ADD(CURDATE(), INTERVAL 1 YEAR), 999.00, 'TRY', 'active', ?)")
        ->execute([$contractNoB, $customerB, "QA Foreign Contract Secret {$suffix}", $crmUserId]);
    $contractB = (int)$pdo->lastInsertId();

    // Başka müşterinin teklif eki (document + quote_documents) ve geçici dosyası
    $fileMarker = "PORTAL-FOREIGN-ATTACHMENT-{$suffix}";
    $uploadDir = UPLOADS_PATH . 'documents';
    if (!is_dir($uploadDir)) {
        @mkdir($uploadDir, 0775, true);
    }
    $fileName = "qa_cross_attachment_{$suffix}.txt";
    $documentFile = $uploadDir . DIRECTORY_SEPARATOR . $fileName;
    file_put_contents($documentFile, $fileMarker);

    $pdo->prepare("INSERT INTO documents (title, description, file_name) VALUES (?, ?, ?)")
        ->execute(["QA Foreign Doc {$suffix}", 'Foreign attachment fixture', $fileName]);
    $documentB = (int)$pdo->lastInsertId();
    $fixtures['documents'][] = $documentB;
    $pdo->prepare("INSERT INTO quote_documents (quote_id, document_id) VALUES (?, ?)")->execute([$quoteB, $documentB]);

    // Müşteri A portal oturumu
    $clientA = new QaHttpClient($portalBaseUrl);
    $cookieFiles[] = $clientA->cookieFile;
    $login = $clientA->request('POST', 'index.php', ['email' => $emailA, 'password' => $password]);
    $locPath = (string)(parse_url($login['location'], PHP_URL_PATH) ?: $login['location']);
    qa_http_check(
        'Müşteri A portal girişi yapılabilir',
        $login['status'] === 302 && str_ends_with($locPath, 'dashboard.php'),
        'status=' . $login['status'] . ' loc=' . $login['location']
    );

    // Pozitif kontrol: kendi kayıtları görülebilir
    $ownTicket = $clientA->request('GET', 'ticket_detail.php?id=' . $ticketA);
    qa_http_check(
        'Kendi ticket detayı görüntülenebilir',
        $ownTicket['status'] === 200 && str_contains($ownTicket['body'], $subjectA),
        'status=' . $ownTicket['status']
    );
    $ownQuote = $clientA->request('GET', 'quote.php?id=' . $quoteA);
    qa_http_check(
        'Kendi teklif detayı görüntülenebilir',
        $ownQuote['status'] === 200 && str_contains($ownQuote['body'], $quoteNoA),
        'status=' . $ownQuote['status']
    );
    $profilePage = $clientA->request('GET', 'profile.php');
    $token = $clientA->csrfFrom($profilePage['body']);

    /* ---------------- Ticket ---------------- */
    $res = $clientA->request('GET', 'ticket_detail.php?id=' . $ticketB);
    qa_http_check(
        'Başka müşterinin ticket detayı GET ile okunamaz',
        $res['status'] === 302
            && str_ends_with((string)(parse_url($res['location'], PHP_URL_PATH) ?: ''), 'tickets.php')
            && !str_contains($res['body'], $subjectB),
        'status=' . $res['status'] . ' loc=' . $res['location']
    );

    $foreignNote = "QA cross foreign note {$suffix}";
    $res = $clientA->request('POST', 'tickets.php', [
        'csrf_token' => $token,
        'action' => 'add_note',
        'ticket_id' => $ticketB,
        'message' => $foreignNote,
    ]);
    $noteCount = (int)$pdo->query("SELECT COUNT(*) FROM ticket_events WHERE ticket_id = {$ticketB} AND type = 'note' AND message = " . $pdo->quote($foreignNote))->fetchColumn();
    qa_http_check(
        "Başka müşterinin ticket'ına tickets.php ile not eklenemez",
        $res['status'] === 302 && $noteCount === 0,
        'status=' . $res['status'] . ' notes=' . $noteCount
    );

    $res = $clientA->request('POST', 'ticket_detail.php?id=' . $ticketB, [
        'csrf_token' => $token,
        'action' => 'add_note',
        'message' => $foreignNote . ' detail',
    ]);
    $noteCount2 = (int)$pdo->query("SELECT COUNT(*) FROM ticket_events WHERE ticket_id = {$ticketB} AND type = 'note'")->fetchColumn();
    qa_http_check(
        "Başka müşterinin ticket detayına not eklenemez",
        $res['status'] === 302 && $noteCount2 === 0,
        'status=' . $res['status'] . ' notes=' . $noteCount2
    );

    /* ---------------- Sipariş ---------------- */
    $ordersPage = $clientA->request('GET', 'orders.php?order_id=' . $orderB);
    qa_http_check(
        'Başka müşterinin siparişi ID ile okunamaz veya listede görünmez',
        $ordersPage['status'] === 200
            && str_contains($ordersPage['body'], $orderNoA)
            && !str_contains($ordersPage['body'], $orderNoB)
            && portalOrder($pdo, $orderB, $customerA) === null,
        'status=' . $ordersPage['status']
    );

    $res = $clientA->request('POST', 'orders.php', [
        'csrf_token' => $token,
        'order_id' => $orderB,
        'order_action' => 'approve',
    ]);
    $orderBStatus = (string)$pdo->query("SELECT status FROM orders WHERE id = {$orderB}")->fetchColumn();
    qa_http_check(
        'Başka müşterinin siparişi onaylanamaz',
        $res['status'] === 302 && $orderBStatus === 'pending',
        'status=' . $res['status'] . ' order_status=' . $orderBStatus
    );

    $res = $clientA->request('POST', 'orders.php', [
        'csrf_token' => $token,
        'order_id' => $orderB,
        'order_action' => 'cancel',
    ]);
    $orderBStatus2 = (string)$pdo->query("SELECT status FROM orders WHERE id = {$orderB}")->fetchColumn();
    qa_http_check(
        'Başka müşterinin siparişi iptal edilemez',
        $res['status'] === 302 && $orderBStatus2 === 'pending',
        'status=' . $res['status'] . ' order_status=' . $orderBStatus2
    );

    /* ---------------- Teklif ---------------- */
    $res = $clientA->request('GET', 'quote.php?id=' . $quoteB);
    qa_http_check(
        'Başka müşterinin teklifi GET ile okunamaz',
        $res['status'] === 404
            && !str_contains($res['body'], $quoteNoB)
            && !str_contains($res['body'], 'Foreign quote secret ' . $suffix),
        'status=' . $res['status']
    );

    $res = $clientA->request('GET', 'quote_pdf.php?id=' . $quoteB);
    qa_http_check(
        "Başka müşterinin teklif PDF eki indirilemez",
        $res['status'] === 404 && !str_contains($res['body'], '%PDF'),
        'status=' . $res['status']
    );

    /* ---------------- Sözleşme ---------------- */
    $contractsPage = $clientA->request('GET', 'contracts.php?id=' . $contractB);
    $contractRows = portalContractList($pdo, $customerA);
    $contractNos = array_column($contractRows, 'contract_no');
    qa_http_check(
        'Başka müşterinin sözleşmesi ID ile okunamaz veya listede görünmez',
        $contractsPage['status'] === 200
            && str_contains($contractsPage['body'], $contractNoA)
            && !str_contains($contractsPage['body'], $contractNoB)
            && !str_contains($contractsPage['body'], "QA Foreign Contract Secret {$suffix}")
            && in_array($contractNoA, $contractNos, true)
            && !in_array($contractNoB, $contractNos, true),
        'status=' . $contractsPage['status']
    );

    /* ---------------- Ek / dosya ---------------- */
    $res = $clientA->request('GET', 'download.php?type=document&id=' . $documentB);
    qa_http_check(
        'Başka müşterinin portal belge eki portal üzerinden indirilemez',
        $res['status'] === 404 && !str_contains($res['body'], $fileMarker),
        'status=' . $res['status']
    );

    $res = $clientA->request('GET', $crmBaseUrl . 'download.php?type=document&id=' . $documentB);
    qa_http_check(
        'Başka müşterinin portal belge eki CRM indirme uç noktasından portal oturumuyla indirilemez',
        $res['status'] !== 200 && !str_contains($res['body'], $fileMarker),
        'status=' . $res['status']
    );
} catch (Throwable $e) {
    qa_http_check('test çalıştırma', false, $e->getMessage());
}

echo "\n=== PORTAL MÜŞTERİLER ARASI ID ERİŞİMİ ÖZETİ ===\n";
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
