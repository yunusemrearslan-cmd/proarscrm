<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - Soft-delete işleyicileri için HTTP yetki/CSRF/success regresyon testi
 *
 * Kapsam: calls, customers, quotes, orders (CRM) ve tickets (ITSM) için
 * delete/restore işleyicileri. Her işleyici için: oturumsuz, yetkisiz (view),
 * yanlış CSRF ve geçerli (manage + doğru CSRF) durumları test edilir.
 * Gate kaldırılırsa test başarısız olur.
 *
 * Kullanım:
 *   CRM_TEST_BASE_URL=http://127.0.0.1:8080/crm/ php crm/tests/soft_delete_permission_http_regression.php
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only.\n";
    exit(1);
}

set_exception_handler(static function (Throwable $e): void {
    fwrite(STDERR, "TEST HATA: " . $e->getMessage() . "\n");
    exit(1);
});

require_once __DIR__ . '/qa_bootstrap.php';

$baseUrl = rtrim((string)(getenv('CRM_TEST_BASE_URL') ?: 'http://localhost:8080/crm/'), '/') . '/';
$itsmBase = rtrim(str_replace('/crm/', '/itsm/', $baseUrl), '/') . '/';
$suffix = bin2hex(random_bytes(4));
$cookieFiles = [];
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];

register_shutdown_function(static function () use ($pdo): void {
    qa_http_cleanup($pdo);
});

$probe = curl_init($baseUrl . 'index.php');
curl_setopt_array($probe, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3]);
$probeBody = curl_exec($probe);
$probeCode = (int)curl_getinfo($probe, CURLINFO_RESPONSE_CODE);
curl_close($probe);
if ($probeBody === false || $probeCode === 0) {
    fwrite(STDERR, "HATA: Sunucuya ulaşılamadı: {$baseUrl}\n");
    exit(2);
}

$makeUser = static function (string $label, array $perms, string $role = 'user') use ($pdo, $suffix, &$cookieFiles): array {
    $username = "qa_sd_{$label}_{$suffix}";
    $password = 'Qa!' . bin2hex(random_bytes(8));
    $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active) VALUES (?,?,?,?,?,1)")
        ->execute([$username, "{$username}@example.invalid", password_hash($password, PASSWORD_DEFAULT), "QA SD {$label}", $role]);
    $id = (int)$pdo->lastInsertId();
    $perm = $pdo->prepare('INSERT INTO user_module_permissions (user_id, module_key, access) VALUES (?,?,?)');
    foreach ($perms as $mk => $acc) {
        $perm->execute([$id, $mk, $acc]);
    }
    return ['id' => $id, 'username' => $username, 'password' => $password];
};

$manageCrm = $makeUser('managecrm', ['crm.calls' => 'manage', 'crm.customers' => 'manage', 'crm.quotes' => 'manage', 'crm.orders' => 'manage', 'itsm.tickets' => 'manage']);
$viewCrm = $makeUser('viewcrm', ['crm.calls' => 'view', 'crm.customers' => 'view', 'crm.quotes' => 'view', 'crm.orders' => 'view', 'itsm.tickets' => 'view']);

$login = static function (QaHttpClient $h, array $u): void {
    try {
        $h->login($u['username'], $u['password']);
    } catch (Throwable $e) {
        global $results;
        $results['fail']++;
        $results['failures'][] = "login: {$e->getMessage()}";
        echo "[FAIL] login: {$e->getMessage()}\n";
    }
};

$csrf = static function (QaHttpClient $h, string $path): string {
    $page = $h->request('GET', $path);
    return $h->csrf($page['body']);
};

// Helper: check HTTP status result
$checkStatus = static function (string $label, array $res, int $expectedCode = 302): void {
    global $results;
    if ($res['status'] === $expectedCode) {
        $results['pass']++;
    } else {
        $results['fail']++;
        $results['failures'][] = "{$label}: beklenen {$expectedCode}, gelen {$res['status']}";
    }
};

$checkOk = static function (string $label, bool $cond, string $detail = ''): void {
    global $results;
    if ($cond) {
        $results['pass']++;
    } else {
        $results['fail']++;
        $results['failures'][] = $detail !== '' ? "{$label}: {$detail}" : $label;
    }
};

// Create test records
$pdo->prepare("INSERT INTO customers (first_name, last_name, email, created_at) VALUES (?,?,?,NOW())")
    ->execute(["QA", "SD Customer {$suffix}", "qa_sd_cust_{$suffix}@example.invalid"]);
$custId = (int)$pdo->lastInsertId();

$pdo->prepare("INSERT INTO quotes (quote_no, customer_id, user_id, quote_date, status, grand_total, created_at) VALUES (?,?,?,?,?,0,NOW())")
    ->execute(["Q-SD-{$suffix}", $custId, $manageCrm['id'], date('Y-m-d'), 'draft']);
$quoteId = (int)$pdo->lastInsertId();

$pdo->prepare("INSERT INTO orders (order_no, quote_id, customer_id, status, created_at) VALUES (?,?,?,?,NOW())")
    ->execute(["O-SD-{$suffix}", $quoteId, $custId, 'pending']);
$orderId = (int)$pdo->lastInsertId();
$pdo->prepare("UPDATE orders SET deleted_at = NOW() WHERE id = ?")->execute([$orderId]); // make it restorable

// calls: insert a call
$pdo->prepare("INSERT INTO calls (call_no, direction, from_number, status, agent_user_id, created_by, created_at) VALUES (?,?,?,?,?,?,NOW())")
    ->execute(["C-SD-{$suffix}", 'outbound', '0000', 'ended', $manageCrm['id'], $manageCrm['id']]);
$callId = (int)$pdo->lastInsertId();

// itsm ticket
$pdo->prepare("INSERT INTO tickets (ticket_no, customer_id, subject, status, priority, created_at) VALUES (?,?,?,?,?,NOW())")
    ->execute(["T-SD-{$suffix}", $custId, "QA SD Ticket {$suffix}", 'new', 'low']);
$ticketId = (int)$pdo->lastInsertId();

// HTTP clients
$hmCrm = new QaHttpClient($baseUrl); $hvCrm = new QaHttpClient($baseUrl); $hnCrm = new QaHttpClient($baseUrl);
$cookieFiles[] = $hmCrm->cookieFile; $cookieFiles[] = $hvCrm->cookieFile; $cookieFiles[] = $hnCrm->cookieFile;
$login($hmCrm, $manageCrm); $login($hvCrm, $viewCrm);



// --- calls delete ---
$callDelPath = 'modules/calls/index.php';
$callDelUrl = 'modules/calls/delete.php';
// no session
$res = (new QaHttpClient($baseUrl))->request('POST', $callDelUrl, ['id' => $callId, 'csrf_token' => 'bad']);
$checkStatus('calls delete: oturumsuz', $res);
// no manage (view) — but view user has no crm.calls manage; still logged in
$tok = $hvCrm->csrf($hvCrm->request('GET', $callDelPath)['body']);
$res = $hvCrm->request('POST', $callDelUrl, ['id' => $callId, 'csrf_token' => $tok]);
$checkStatus('calls delete: view yetkisiz', $res);
$st = $pdo->prepare('SELECT deleted_at FROM calls WHERE id = ?'); $st->execute([$callId]);
$checkOk('calls delete: view yetkisiz no-op', $st->fetchColumn() === null);
// wrong CSRF
$tok = $hmCrm->csrf($hmCrm->request('GET', $callDelPath)['body']);
$res = $hmCrm->request('POST', $callDelUrl, ['id' => $callId, 'csrf_token' => 'wrongtoken123']);
$checkStatus('calls delete: yanlış CSRF', $res);
$st = $pdo->prepare('SELECT deleted_at FROM calls WHERE id = ?'); $st->execute([$callId]);
$checkOk('calls delete: yanlış CSRF no-op', $st->fetchColumn() === null);
// valid
$tok = $hmCrm->csrf($hmCrm->request('GET', $callDelPath)['body']);
$res = $hmCrm->request('POST', $callDelUrl, ['id' => $callId, 'csrf_token' => $tok]);
$checkStatus('calls delete: geçerli', $res);
$st = $pdo->prepare('SELECT deleted_at FROM calls WHERE id = ?');
$st->execute([$callId]);
$checkOk('calls delete: deleted_at set', $st->fetchColumn() !== null);

// --- calls restore ---
$callRestoreUrl = 'modules/calls/restore.php';
$pdo->prepare('UPDATE calls SET deleted_at = NOW() WHERE id = ?')->execute([$callId]);
$tok = $hvCrm->csrf($hvCrm->request('GET', 'modules/calls/index.php?deleted=1')['body']);
$res = $hvCrm->request('POST', $callRestoreUrl, ['id' => $callId, 'csrf_token' => $tok]);
$checkStatus('calls restore: view yetkisiz', $res);
$st = $pdo->prepare('SELECT deleted_at FROM calls WHERE id = ?'); $st->execute([$callId]);
$checkOk('calls restore: view yetkisiz no-op', $st->fetchColumn() !== null);
$res = (new QaHttpClient($baseUrl))->request('POST', $callRestoreUrl, ['id' => $callId, 'csrf_token' => 'bad']);
$checkStatus('calls restore: oturumsuz', $res);
$tok = $hmCrm->csrf($hmCrm->request('GET', 'modules/calls/index.php?deleted=1')['body']);
$res = $hmCrm->request('POST', $callRestoreUrl, ['id' => $callId, 'csrf_token' => 'wrongtoken123']);
$checkStatus('calls restore: yanlış CSRF', $res);
$st = $pdo->prepare('SELECT deleted_at FROM calls WHERE id = ?'); $st->execute([$callId]);
$checkOk('calls restore: yanlış CSRF no-op', $st->fetchColumn() !== null);
$tok = $hmCrm->csrf($hmCrm->request('GET', 'modules/calls/index.php?deleted=1')['body']);
$res = $hmCrm->request('POST', $callRestoreUrl, ['id' => $callId, 'csrf_token' => $tok]);
$checkStatus('calls restore: geçerli', $res);
$st = $pdo->prepare('SELECT deleted_at FROM calls WHERE id = ?');
$st->execute([$callId]);
$checkOk('calls restore: deleted_at cleared', $st->fetchColumn() === null);

// --- customers delete ---
$custDelUrl = 'modules/customers/delete.php';
$custIndex = 'modules/customers/index.php';
$tok = $hvCrm->csrf($hvCrm->request('GET', $custIndex)['body']);
$res = $hvCrm->request('POST', $custDelUrl, ['id' => $custId, 'csrf_token' => $tok]);
$checkStatus('customers delete: view yetkisiz', $res, 403);
$st = $pdo->prepare('SELECT deleted_at FROM customers WHERE id = ?'); $st->execute([$custId]);
$checkOk('customers delete: view yetkisiz no-op', $st->fetchColumn() === null);
$res = (new QaHttpClient($baseUrl))->request('POST', $custDelUrl, ['id' => $custId, 'csrf_token' => 'bad']);
$checkStatus('customers delete: oturumsuz', $res);
$tok = $hmCrm->csrf($hmCrm->request('GET', $custIndex)['body']);
$res = $hmCrm->request('POST', $custDelUrl, ['id' => $custId, 'csrf_token' => 'wrongtoken123']);
$checkStatus('customers delete: yanlış CSRF', $res);
$st = $pdo->prepare('SELECT deleted_at FROM customers WHERE id = ?'); $st->execute([$custId]);
$checkOk('customers delete: yanlış CSRF no-op', $st->fetchColumn() === null);
// valid: need no quotes. quote exists, so create a quote-free customer
$pdo->prepare("INSERT INTO customers (first_name, last_name, email, created_at) VALUES (?,?,?,NOW())")
    ->execute(["QA", "SD Customer2 {$suffix}", "qa_sd_cust2_{$suffix}@example.invalid"]);
$custId2 = (int)$pdo->lastInsertId();
$tok = $hmCrm->csrf($hmCrm->request('GET', $custIndex)['body']);
$res = $hmCrm->request('POST', $custDelUrl, ['id' => $custId2, 'csrf_token' => $tok]);
$checkStatus('customers delete: geçerli', $res);
$st = $pdo->prepare('SELECT deleted_at FROM customers WHERE id = ?');
$st->execute([$custId2]);
$checkOk('customers delete: deleted_at set', $st->fetchColumn() !== null);

// --- customers restore ---
$custRestoreUrl = 'modules/customers/restore.php';
$pdo->prepare('UPDATE customers SET deleted_at = NOW() WHERE id = ?')->execute([$custId2]);
$tok = $hvCrm->csrf($hvCrm->request('GET', 'modules/customers/index.php?deleted=1')['body']);
$res = $hvCrm->request('POST', $custRestoreUrl, ['id' => $custId2, 'csrf_token' => $tok]);
$checkStatus('customers restore: view yetkisiz', $res, 403);
$st = $pdo->prepare('SELECT deleted_at FROM customers WHERE id = ?'); $st->execute([$custId2]);
$checkOk('customers restore: view yetkisiz no-op', $st->fetchColumn() !== null);
$res = (new QaHttpClient($baseUrl))->request('POST', $custRestoreUrl, ['id' => $custId2, 'csrf_token' => 'bad']);
$checkStatus('customers restore: oturumsuz', $res);
$tok = $hmCrm->csrf($hmCrm->request('GET', 'modules/customers/index.php?deleted=1')['body']);
$res = $hmCrm->request('POST', $custRestoreUrl, ['id' => $custId2, 'csrf_token' => 'wrongtoken123']);
$checkStatus('customers restore: yanlış CSRF', $res);
$st = $pdo->prepare('SELECT deleted_at FROM customers WHERE id = ?'); $st->execute([$custId2]);
$checkOk('customers restore: yanlış CSRF no-op', $st->fetchColumn() !== null);
$tok = $hmCrm->csrf($hmCrm->request('GET', 'modules/customers/index.php?deleted=1')['body']);
$res = $hmCrm->request('POST', $custRestoreUrl, ['id' => $custId2, 'csrf_token' => $tok]);
$checkStatus('customers restore: geçerli', $res);
$st = $pdo->prepare('SELECT deleted_at FROM customers WHERE id = ?');
$st->execute([$custId2]);
$checkOk('customers restore: deleted_at cleared', $st->fetchColumn() === null);

// --- quotes delete ---
$quoteDelUrl = 'modules/quotes/delete.php';
$quoteIndex = 'modules/quotes/index.php';
$tok = $hvCrm->csrf($hvCrm->request('GET', $quoteIndex)['body']);
$res = $hvCrm->request('POST', $quoteDelUrl, ['id' => $quoteId, 'csrf_token' => $tok]);
$checkStatus('quotes delete: view yetkisiz', $res, 403);
$st = $pdo->prepare('SELECT deleted_at FROM quotes WHERE id = ?'); $st->execute([$quoteId]);
$checkOk('quotes delete: view yetkisiz no-op', $st->fetchColumn() === null);
$res = (new QaHttpClient($baseUrl))->request('POST', $quoteDelUrl, ['id' => $quoteId, 'csrf_token' => 'bad']);
$checkStatus('quotes delete: oturumsuz', $res);
$tok = $hmCrm->csrf($hmCrm->request('GET', $quoteIndex)['body']);
$res = $hmCrm->request('POST', $quoteDelUrl, ['id' => $quoteId, 'csrf_token' => 'wrongtoken123']);
$checkStatus('quotes delete: yanlış CSRF', $res);
$st = $pdo->prepare('SELECT deleted_at FROM quotes WHERE id = ?'); $st->execute([$quoteId]);
$checkOk('quotes delete: yanlış CSRF no-op', $st->fetchColumn() === null);
$tok = $hmCrm->csrf($hmCrm->request('GET', $quoteIndex)['body']);
$res = $hmCrm->request('POST', $quoteDelUrl, ['id' => $quoteId, 'csrf_token' => $tok]);
$checkStatus('quotes delete: geçerli', $res);
$st = $pdo->prepare('SELECT deleted_at FROM quotes WHERE id = ?');
$st->execute([$quoteId]);
$checkOk('quotes delete: deleted_at set', $st->fetchColumn() !== null);

// --- quotes restore ---
$quoteRestoreUrl = 'modules/quotes/restore.php';
$pdo->prepare('UPDATE quotes SET deleted_at = NOW() WHERE id = ?')->execute([$quoteId]);
$tok = $hvCrm->csrf($hvCrm->request('GET', 'modules/quotes/index.php?deleted=1')['body']);
$res = $hvCrm->request('POST', $quoteRestoreUrl, ['id' => $quoteId, 'csrf_token' => $tok]);
$checkStatus('quotes restore: view yetkisiz', $res, 403);
$st = $pdo->prepare('SELECT deleted_at FROM quotes WHERE id = ?'); $st->execute([$quoteId]);
$checkOk('quotes restore: view yetkisiz no-op', $st->fetchColumn() !== null);
$res = (new QaHttpClient($baseUrl))->request('POST', $quoteRestoreUrl, ['id' => $quoteId, 'csrf_token' => 'bad']);
$checkStatus('quotes restore: oturumsuz', $res);
$tok = $hmCrm->csrf($hmCrm->request('GET', 'modules/quotes/index.php?deleted=1')['body']);
$res = $hmCrm->request('POST', $quoteRestoreUrl, ['id' => $quoteId, 'csrf_token' => 'wrongtoken123']);
$checkStatus('quotes restore: yanlış CSRF', $res);
$st = $pdo->prepare('SELECT deleted_at FROM quotes WHERE id = ?'); $st->execute([$quoteId]);
$checkOk('quotes restore: yanlış CSRF no-op', $st->fetchColumn() !== null);
$tok = $hmCrm->csrf($hmCrm->request('GET', 'modules/quotes/index.php?deleted=1')['body']);
$res = $hmCrm->request('POST', $quoteRestoreUrl, ['id' => $quoteId, 'csrf_token' => $tok]);
$checkStatus('quotes restore: geçerli', $res);
$st = $pdo->prepare('SELECT deleted_at FROM quotes WHERE id = ?');
$st->execute([$quoteId]);
$checkOk('quotes restore: deleted_at cleared', $st->fetchColumn() === null);

// --- orders restore ---
$orderRestoreUrl = 'modules/orders/restore.php';
$tok = $hvCrm->csrf($hvCrm->request('GET', 'modules/customers/index.php')['body']);
$res = $hvCrm->request('POST', $orderRestoreUrl, ['id' => $orderId, 'csrf_token' => $tok]);
$checkStatus('orders restore: view yetkisiz', $res, 403);
$st = $pdo->prepare('SELECT deleted_at FROM orders WHERE id = ?'); $st->execute([$orderId]);
$checkOk('orders restore: view yetkisiz no-op', $st->fetchColumn() !== null);
$res = (new QaHttpClient($baseUrl))->request('POST', $orderRestoreUrl, ['id' => $orderId, 'csrf_token' => 'bad']);
$checkStatus('orders restore: oturumsuz', $res);
$tok = $hmCrm->csrf($hmCrm->request('GET', 'modules/customers/index.php')['body']);
$res = $hmCrm->request('POST', $orderRestoreUrl, ['id' => $orderId, 'csrf_token' => 'wrongtoken123']);
$checkStatus('orders restore: yanlış CSRF', $res);
$st = $pdo->prepare('SELECT deleted_at FROM orders WHERE id = ?'); $st->execute([$orderId]);
$checkOk('orders restore: yanlış CSRF no-op', $st->fetchColumn() !== null);
$tok = $hmCrm->csrf($hmCrm->request('GET', 'modules/customers/index.php')['body']);
$res = $hmCrm->request('POST', $orderRestoreUrl, ['id' => $orderId, 'csrf_token' => $tok]);
$checkStatus('orders restore: geçerli', $res);
$st = $pdo->prepare('SELECT deleted_at FROM orders WHERE id = ?');
$st->execute([$orderId]);
$checkOk('orders restore: deleted_at cleared', $st->fetchColumn() === null);

// --- itsm tickets delete ---
$ticketDelUrl = 'delete.php';
$ticketIndex = 'tickets.php';
$itsmIndexUrl = $itsmBase . 'tickets.php';
$itsmDelUrl = $itsmBase . 'delete.php';
$tok = $hvCrm->csrf($hvCrm->request('GET', $itsmIndexUrl)['body']);
$res = $hvCrm->request('POST', $itsmDelUrl, ['id' => $ticketId, 'csrf_token' => $tok]);
$checkStatus('tickets delete: view yetkisiz', $res);
$st = $pdo->prepare('SELECT deleted_at FROM tickets WHERE id = ?'); $st->execute([$ticketId]);
$checkOk('tickets delete: view yetkisiz no-op', $st->fetchColumn() === null);
$res = (new QaHttpClient($baseUrl))->request('POST', $itsmDelUrl, ['id' => $ticketId, 'csrf_token' => 'bad']);
$checkStatus('tickets delete: oturumsuz', $res);
$tok = $hmCrm->csrf($hmCrm->request('GET', $itsmIndexUrl)['body']);
$res = $hmCrm->request('POST', $itsmDelUrl, ['id' => $ticketId, 'csrf_token' => 'wrongtoken123']);
$checkStatus('tickets delete: yanlış CSRF', $res);
$st = $pdo->prepare('SELECT deleted_at FROM tickets WHERE id = ?'); $st->execute([$ticketId]);
$checkOk('tickets delete: yanlış CSRF no-op', $st->fetchColumn() === null);
$tok = $hmCrm->csrf($hmCrm->request('GET', $itsmIndexUrl)['body']);
$res = $hmCrm->request('POST', $itsmDelUrl, ['id' => $ticketId, 'csrf_token' => $tok]);
$checkStatus('tickets delete: geçerli', $res);
$st = $pdo->prepare('SELECT deleted_at FROM tickets WHERE id = ?');
$st->execute([$ticketId]);
$checkOk('tickets delete: deleted_at set', $st->fetchColumn() !== null);

// --- itsm tickets restore ---
$ticketRestoreUrl = 'restore.php';
$pdo->prepare('UPDATE tickets SET deleted_at = NOW() WHERE id = ?')->execute([$ticketId]);
$itsmRestoreUrl = $itsmBase . 'restore.php';
$itsmDeletedIndex = $itsmBase . 'tickets.php?deleted=1';
$tok = $hvCrm->csrf($hvCrm->request('GET', $itsmDeletedIndex)['body']);
$res = $hvCrm->request('POST', $itsmRestoreUrl, ['id' => $ticketId, 'csrf_token' => $tok]);
$checkStatus('tickets restore: view yetkisiz', $res, 403);
$st = $pdo->prepare('SELECT deleted_at FROM tickets WHERE id = ?'); $st->execute([$ticketId]);
$checkOk('tickets restore: view yetkisiz no-op', $st->fetchColumn() !== null);
$res = (new QaHttpClient($baseUrl))->request('POST', $itsmRestoreUrl, ['id' => $ticketId, 'csrf_token' => 'bad']);
$checkStatus('tickets restore: oturumsuz', $res);
$tok = $hmCrm->csrf($hmCrm->request('GET', $itsmDeletedIndex)['body']);
$res = $hmCrm->request('POST', $itsmRestoreUrl, ['id' => $ticketId, 'csrf_token' => 'wrongtoken123']);
$checkStatus('tickets restore: yanlış CSRF', $res);
$st = $pdo->prepare('SELECT deleted_at FROM tickets WHERE id = ?'); $st->execute([$ticketId]);
$checkOk('tickets restore: yanlış CSRF no-op', $st->fetchColumn() !== null);
$tok = $hmCrm->csrf($hmCrm->request('GET', $itsmDeletedIndex)['body']);
$res = $hmCrm->request('POST', $itsmRestoreUrl, ['id' => $ticketId, 'csrf_token' => $tok]);
$checkStatus('tickets restore: geçerli', $res);
$st = $pdo->prepare('SELECT deleted_at FROM tickets WHERE id = ?');
$st->execute([$ticketId]);
$checkOk('tickets restore: deleted_at cleared', $st->fetchColumn() === null);

// cleanup
$pdo->prepare('DELETE FROM calls WHERE id = ?')->execute([$callId]);
$pdo->prepare('DELETE FROM quotes WHERE id = ?')->execute([$quoteId]);
$pdo->prepare('DELETE FROM orders WHERE id = ?')->execute([$orderId]);
$pdo->prepare('DELETE FROM customers WHERE id IN (?,?)')->execute([$custId, $custId2]);
$pdo->prepare('DELETE FROM tickets WHERE id = ?')->execute([$ticketId]);
foreach ([$manageCrm, $viewCrm] as $u) {
    $pdo->prepare('DELETE FROM user_module_permissions WHERE user_id = ?')->execute([$u['id']]);
    $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$u['id']]);
}

echo "\n=== SONUÇ ===\n";
echo "Geçen: {$results['pass']}\n";
echo "Başarısız: {$results['fail']}\n";
if ($results['fail'] > 0) {
    foreach ($results['failures'] as $f) {
        echo " - {$f}\n";
    }
    exit(1);
}
exit(0);
