<?php
d
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
eclare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

require_once __DIR__ . '/qa_bootstrap.php';

if (!function_exists('curl_init')) {
    fwrite(STDERR, "HATA: PHP curl eklentisi gerekli.\n");
    exit(2);
}

$crmBaseUrl = rtrim((string)(getenv('CRM_TEST_BASE_URL') ?: 'http://localhost:8080/crm/'), '/') . '/';
$itsmBaseUrl = rtrim((string)(getenv('ITSM_TEST_BASE_URL') ?: str_replace('/crm/', '/itsm/', $crmBaseUrl)), '/') . '/';

$suffix = bin2hex(random_bytes(4));
$createdUserIds = [];
$createdUsernames = [];
$createdCustomerIds = [];
$createdTicketIds = [];
$cookieFiles = [];
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];

function check(string $name, bool $cond, string $detail = ''): void {
    global $results;
    if ($cond) { $results['pass']++; echo "[PASS] {$name}\n"; }
    else { $results['fail']++; $results['failures'][] = $name . ($detail !== '' ? " — {$detail}" : ""); echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : "") . "\n"; }
}

$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Probe CRM
$probe = curl_init($crmBaseUrl . 'index.php');
curl_setopt_array($probe, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3]);
$probeBody = curl_exec($probe);
$probeCode = (int)curl_getinfo($probe, CURLINFO_RESPONSE_CODE);
curl_close($probe);
if ($probeBody === false || $probeCode === 0) {
    fwrite(STDERR, "HATA: Sunucuya ulasilamadi: {$crmBaseUrl}\n");
    exit(2);
}

register_shutdown_function(static function () use ($pdo): void {
    global $createdTicketIds, $createdCustomerIds, $createdUserIds;
    foreach ($createdTicketIds as $tid) {
        try { $pdo->exec("DELETE FROM notifications WHERE related_type = 'ticket' AND related_id = " . (int)$tid); } catch (Throwable $e) {}
        try { $pdo->exec("DELETE FROM ticket_events WHERE ticket_id = " . (int)$tid); } catch (Throwable $e) {}
        try { $pdo->exec("DELETE FROM tickets WHERE id = " . (int)$tid); } catch (Throwable $e) {}
    }
    foreach ($createdCustomerIds as $cid) {
        try { $pdo->exec("DELETE FROM customers WHERE id = " . (int)$cid); } catch (Throwable $e) {}
    }
    foreach ($createdUserIds as $uid) {
        try { $pdo->exec("DELETE FROM user_module_permissions WHERE user_id = " . (int)$uid); } catch (Throwable $e) {}
        try { $pdo->exec("DELETE FROM notification_queue WHERE user_id = " . (int)$uid); } catch (Throwable $e) {}
        try { $pdo->exec("DELETE FROM notification_preferences WHERE user_id = " . (int)$uid); } catch (Throwable $e) {}
        try { $pdo->exec("DELETE FROM notifications WHERE user_id = " . (int)$uid); } catch (Throwable $e) {}
        try { $pdo->exec("DELETE FROM mail_outbox WHERE user_id = " . (int)$uid); } catch (Throwable $e) {}
        try { $pdo->exec("DELETE FROM audit_log WHERE user_id = " . (int)$uid); } catch (Throwable $e) {}
        try { $pdo->exec("DELETE FROM audit_log WHERE record_id = " . (int)$uid . " AND table_name = 'users'"); } catch (Throwable $e) {}
        try { $pdo->exec("DELETE FROM users WHERE id = " . (int)$uid); } catch (Throwable $e) {}
    }
});

// Dedicated QA manager user
$username = "qa_notif_e2e_{$suffix}";
$password = 'Qa!' . bin2hex(random_bytes(8));
$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 'admin', 1, NOW(), NOW())")
    ->execute([$username, "{$username}@example.invalid", password_hash($password, PASSWORD_DEFAULT), "QA Notif E2E"]);
$managerId = (int)$pdo->lastInsertId();
$createdUserIds[] = $managerId;
$createdUsernames[] = $username;
$pdo->prepare("INSERT INTO user_module_permissions (user_id, module_key, access) VALUES (?, 'itsm.tickets', 'manage')")->execute([$managerId]);

// Customer + ticket
$pdo->prepare("INSERT INTO customers (customer_type, company_name, email, is_active, created_at, updated_at) VALUES ('corporate', ?, ?, 1, NOW(), NOW())")
    ->execute(["QA Notif E2E {$suffix}", "qa_notif_e2e_{$suffix}@example.test"]);
$customerId = (int)$pdo->lastInsertId();
$createdCustomerIds[] = $customerId;

$ticketNo = "QA-NE2E-{$suffix}";
$pdo->prepare("INSERT INTO tickets (ticket_no, customer_id, subject, description, channel, priority, status, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, 'email', 'normal', 'new', ?, NOW(), NOW())")
    ->execute([$ticketNo, $customerId, "QA Notif E2E {$suffix}", 'QA E2E desc', $managerId]);
$ticketId = (int)$pdo->lastInsertId();
$createdTicketIds[] = $ticketId;

// Seed one unresolved notification for this ticket (grouped per record).
$pdo->prepare("INSERT INTO notifications (user_id, event, title, body, related_type, related_id, is_read) VALUES (1, 'ticket.created', 't', 'b', 'ticket', ?, 0)")
    ->execute([$ticketId]);

// Second ticket that must stay untouched
$otherTicketNo = "QA-NE2E-OTHER-{$suffix}";
$pdo->prepare("INSERT INTO tickets (ticket_no, customer_id, subject, description, channel, priority, status, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, 'email', 'normal', 'new', ?, NOW(), NOW())")
    ->execute([$otherTicketNo, $customerId, "QA Notif E2E other {$suffix}", 'QA E2E other', $managerId]);
$otherTicketId = (int)$pdo->lastInsertId();
$createdTicketIds[] = $otherTicketId;
$pdo->prepare("INSERT INTO notifications (user_id, event, title, body, related_type, related_id, is_read) VALUES (1, 'ticket.created', 't', 'b', 'ticket', ?, 0)")
    ->execute([$otherTicketId]);

// Login via CRM HTTP
$client = new QaHttpClient($crmBaseUrl);
$cookieFiles[] = $client->cookieFile;
$client->login($username, $password);

// Load ITSM ticket page for CSRF token
$ticketPage = $client->request('GET', $itsmBaseUrl . 'ticket.php?id=' . $ticketId);
$csrf = $client->csrf($ticketPage['body']);
check('ITSM ticket page loads', $ticketPage['status'] === 200, 'status=' . $ticketPage['status']);
check('CSRF token found on ticket page', $csrf !== '', 'csrf=' . ($csrf ?: '(empty)'));

// POST status change to closed
$statusRes = $client->request('POST', $itsmBaseUrl . 'ticket.php?id=' . $ticketId, [
    'csrf_token' => $csrf,
    'action' => 'status',
    'status' => 'closed',
    'resolution' => 'QA e2e resolution',
]);
check('Status change POST redirects', $statusRes['status'] === 302, 'status=' . $statusRes['status']);

// Verify ticket is closed in DB
$dbStatus = (string)$pdo->query("SELECT status FROM tickets WHERE id = {$ticketId}")->fetchColumn();
check('Ticket status is closed in DB', $dbStatus === 'closed', 'status=' . $dbStatus);

// Verify ticket notifications resolved
$stmt = $pdo->prepare("SELECT is_read, resolved_at FROM notifications WHERE related_type = 'ticket' AND related_id = ? ORDER BY id");
$stmt->execute([$ticketId]);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
$allResolved = count($rows) >= 1;
foreach ($rows as $row) {
    if ((int)($row['is_read'] ?? 0) !== 1 || empty($row['resolved_at'])) { $allResolved = false; break; }
}
check('All ticket notifications resolved after HTTP close', $allResolved, 'count=' . count($rows));

// Verify other ticket notification untouched
$otherResolved = (int)$pdo->query("SELECT is_read FROM notifications WHERE related_type = 'ticket' AND related_id = {$otherTicketId} LIMIT 1")->fetchColumn();
$otherResolvedAt = $pdo->query("SELECT resolved_at FROM notifications WHERE related_type = 'ticket' AND related_id = {$otherTicketId} LIMIT 1")->fetchColumn();
check('Other ticket notification not affected', $otherResolved === 0 && ($otherResolvedAt === null || $otherResolvedAt === ''), 'is_read=' . $otherResolved);

// Verify ticket_events has status change entry (HTTP path actually ran)
$eventCount = (int)$pdo->query("SELECT COUNT(*) FROM ticket_events WHERE ticket_id = {$ticketId}")->fetchColumn();
check('Ticket event rows exist after HTTP POST', $eventCount > 0, 'events=' . $eventCount);

echo "\nSonuc: {$results['pass']} gecti, {$results['fail']} basarisiz.\n";
exit($results['fail'] > 0 ? 1 : 0);
