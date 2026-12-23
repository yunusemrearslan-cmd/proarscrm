<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../../itsm/config/bootstrap.php';

$pdo = getDBConnection();
// Seed the user and customer used by the ticket fixture.
$userId = (int)$pdo->query("SELECT id FROM users WHERE username = 'qa_admin' LIMIT 1")->fetchColumn();
if ($userId === 0) {
    $stmt = $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES ('qa_admin', 'qa_admin@example.invalid', ?, 'QA Admin', 'admin', 1, NOW(), NOW())");
    $stmt->execute(['$2y$10$4kwRATZITaTr1CvZmR4DZetQr6udGeP4XihlZ/iA9DLQ58KJ8AW7a']);
    $userId = (int)$pdo->lastInsertId();
}
$customerId = (int)$pdo->query("SELECT id FROM customers WHERE email = 'qa1@example.invalid' LIMIT 1")->fetchColumn();
if ($customerId === 0) {
    $stmt = $pdo->prepare("INSERT INTO customers (customer_type, first_name, last_name, email, phone, is_active, created_at, updated_at) VALUES ('individual', 'QA', 'Customer1', 'qa1@example.invalid', '05320000001', 1, NOW(), NOW())");
    $stmt->execute();
    $customerId = (int)$pdo->lastInsertId();
}
$suffix = bin2hex(random_bytes(4));
if ($userId <= 0 || $customerId <= 0) {
    fwrite(STDERR, "HATA: Test için QA kullanıcısı veya müşterisi bulunamadı.\n");
    exit(2);
}
$pdo->beginTransaction();

$passed = 0;
$failed = 0;
$failures = [];

function check(string $name, bool $cond, string $detail = ''): void
{
    global $passed, $failed, $failures;
    if ($cond) {
        $passed++;
        echo "[PASS] {$name}\n";
    } else {
        $failed++;
        $failures[] = $name . ($detail !== '' ? " — {$detail}" : '');
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

// Helper: create a test ticket with SLA due dates and assignee
function createTestTicket(PDO $pdo, string $ticketNo, int $customerId, int $userId): int
{
    $pdo->prepare("INSERT INTO tickets
        (ticket_no, customer_id, subject, channel, ticket_type, priority, impact, urgency,
         priority_source, status, assigned_user_id, created_by, response_due_at, resolve_due_at,
         sla_paused_seconds, sla_breached, sla_response_breached, created_at, updated_at)
        VALUES (?, ?, 'SLA breach email test', 'internal', 'incident', 'normal', 2, 2, 'matrix',
                'new', ?, ?, DATE_ADD(NOW(), INTERVAL 1 HOUR), DATE_ADD(NOW(), INTERVAL 2 HOUR),
                0, 0, 0, NOW(), NOW())")
        ->execute([$ticketNo, $customerId, $userId, $userId]);
    return (int)$pdo->lastInsertId();
}

$ticketId = 0;
try {
    // 1. Create a test ticket with overdue resolve due date
    $ticketNo = 'TEST-SLA-EMAIL-' . $suffix;
    $ticketId = createTestTicket($pdo, $ticketNo, $customerId, $userId);

    // Make it overdue
    $pdo->prepare("UPDATE tickets SET resolve_due_at = DATE_SUB(NOW(), INTERVAL 1 HOUR),
                   sla_paused_at = NULL, sla_breached = 0 WHERE id = ?")
        ->execute([$ticketId]);

    // Record count of queued SLA emails before
    $beforeStmt = $pdo->query("SELECT COUNT(*) FROM mail_outbox WHERE context = 'itsm' AND status = 'queued'");
    $beforeCount = (int)$beforeStmt->fetchColumn();

    // 2. Run itsmMarkBreaches
    itsmMarkBreaches();

    // 3. Verify ticket is marked as breached
    $breachedStmt = $pdo->prepare("SELECT sla_breached, sla_breached_at FROM tickets WHERE id = ?");
    $breachedStmt->execute([$ticketId]);
    $b = $breachedStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    check('SLA marks overdue ticket as breached',
          (int)($b['sla_breached'] ?? 0) === 1 && !empty($b['sla_breached_at']),
          'breached=' . ($b['sla_breached'] ?? '') . ' breached_at=' . ($b['sla_breached_at'] ?? ''));

    // 4. Verify emails were queued to mail_outbox
    $afterStmt = $pdo->query("SELECT COUNT(*) FROM mail_outbox WHERE context = 'itsm' AND status = 'queued'");
    $afterCount = (int)$afterStmt->fetchColumn();
    check('SLA breach queues at least one email',
          $afterCount > $beforeCount,
          "before={$beforeCount} after={$afterCount}");

    // 5. Verify queued email has correct content (subject contains SLA breach)
    $emailStmt = $pdo->query("SELECT subject, to_emails FROM mail_outbox WHERE context = 'itsm' AND status = 'queued' ORDER BY id DESC LIMIT 1");
    $emailRow = $emailStmt->fetch(PDO::FETCH_ASSOC);
    check('Queued email has SLA breach subject',
          $emailRow && stripos($emailRow['subject'] ?? '', 'SLA') !== false,
          "subject=" . ($emailRow['subject'] ?? 'none'));

    // 6. Verify ticket event was logged
    $eventStmt = $pdo->prepare("SELECT COUNT(*) FROM ticket_events WHERE ticket_id = ? AND type = 'mail'");
    $eventStmt->execute([$ticketId]);
    $eventCount = (int)$eventStmt->fetchColumn();
    check('SLA breach logs mail event to ticket_events',
          $eventCount >= 1,
          "events={$eventCount}");

} finally {
    // All test writes are inside this transaction; rollback removes them together.
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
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

echo "\nSonuç: {$passed} geçti, {$failed} başarısız.\n";
echo "\nSonuç: {$passed} geçti, {$failed} başarısız.\n";
if ($failed > 0) {
    foreach ($failures as $failure) {
        echo " - {$failure}\n";
    }
    exit(1);
}
exit(0);
