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
    exit("CLI only\n");
}

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../../itsm/includes/sla_engine.php';

$pdo = getDBConnection();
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

// Helper: create a test ticket with SLA due dates
function createTestTicket(PDO $pdo, string $ticketNo): int
{
    $pdo->prepare("INSERT INTO tickets
        (ticket_no, customer_id, subject, channel, ticket_type, priority, impact, urgency,
         priority_source, status, created_by, response_due_at, resolve_due_at,
         sla_paused_seconds, sla_breached, sla_response_breached, created_at, updated_at)
        VALUES (?, 4, 'SLA test', 'internal', 'incident', 'normal', 2, 2, 'matrix',
                'new', 1, DATE_ADD(NOW(), INTERVAL 1 HOUR), DATE_ADD(NOW(), INTERVAL 2 HOUR),
                0, 0, 0, NOW(), NOW())")
        ->execute([$ticketNo]);
    return (int)$pdo->lastInsertId();
}

try {
    // 1. Due dates are computed and ordered correctly.
    [$responseDue, $resolveDue] = itsmSlaComputeDue('normal', time());
    check('SLA due dates are valid and ordered',
          strtotime($responseDue) !== false && strtotime($resolveDue) !== false &&
          strtotime($responseDue) < strtotime($resolveDue),
          $responseDue . ' / ' . $resolveDue);

    // 2. Pause and resume move due dates and track paused seconds.
    $ticketId = createTestTicket($pdo, 'TEST-SLA-' . bin2hex(random_bytes(4)));

    itsmSlaHandleStatusChange($pdo, $ticketId, 'new', 'waiting_customer');
    $paused = $pdo->prepare("SELECT sla_paused_at FROM tickets WHERE id = ?");
    $paused->execute([$ticketId]);
    check('SLA pauses on waiting status', (string)$paused->fetchColumn() !== '');

    sleep(1);
    itsmSlaHandleStatusChange($pdo, $ticketId, 'waiting_customer', 'in_progress');
    $resumed = $pdo->prepare("SELECT sla_paused_at, sla_paused_seconds, resolve_due_at FROM tickets WHERE id = ?");
    $resumed->execute([$ticketId]);
    $r = $resumed->fetch(PDO::FETCH_ASSOC) ?: [];
    check('SLA resumes and clears pause marker', empty($r['sla_paused_at']));
    check('SLA records paused seconds', (int)($r['sla_paused_seconds'] ?? 0) >= 1,
          '(got ' . ($r['sla_paused_seconds'] ?? '') . ')');
    check('SLA extends due date after resume', strtotime((string)($r['resolve_due_at'] ?? '')) >= strtotime('+1 hour'));

    // 3. Breach marking flags an overdue, non-paused ticket.
    $pdo->prepare("UPDATE tickets SET resolve_due_at = DATE_SUB(NOW(), INTERVAL 1 HOUR),
                   sla_paused_at = NULL, sla_breached = 0 WHERE id = ?")
        ->execute([$ticketId]);
    itsmMarkBreaches();
    $breached = $pdo->prepare("SELECT sla_breached, sla_breached_at FROM tickets WHERE id = ?");
    $breached->execute([$ticketId]);
    $b = $breached->fetch(PDO::FETCH_ASSOC) ?: [];
    check('SLA marks overdue ticket as breached',
          (int)($b['sla_breached'] ?? 0) === 1 && !empty($b['sla_breached_at']),
          'breached=' . ($b['sla_breached'] ?? '') . ' breached_at=' . ($b['sla_breached_at'] ?? ''));

} finally {
    if ($ticketId > 0) {
        $pdo->prepare("DELETE FROM ticket_events WHERE ticket_id = ?")->execute([$ticketId]);
        $pdo->prepare("DELETE FROM tickets WHERE id = ?")->execute([$ticketId]);
    }
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

echo "\nSonuç: {$passed} geçti, {$failed} başarısız.\n";
if ($failed > 0) {
    foreach ($failures as $failure) {
        echo " - {$failure}\n";
    }
    exit(1);
}
exit(0);