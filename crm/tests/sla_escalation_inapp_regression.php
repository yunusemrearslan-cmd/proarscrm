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
require_once __DIR__ . '/../../itsm/config/bootstrap.php';
require_once __DIR__ . '/../includes/sla_escalation.php';
require_once __DIR__ . '/qa_http_helper.php';

$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Start a fake SMTP server so escalation mail succeeds and in-app notification is created.
$smtpReadyFile = sys_get_temp_dir() . '/qa_sla_smtp_' . bin2hex(random_bytes(4)) . '.ready';
@unlink($smtpReadyFile);
$smtpProc = proc_open([PHP_BINARY, '-d', 'extension=sockets', __DIR__ . '/fake_smtp_server.php', $smtpReadyFile],
    [0 => ['pipe', 'r'], 1 => ['file', sys_get_temp_dir() . '/fake_smtp.log', 'w'], 2 => ['file', sys_get_temp_dir() . '/fake_smtp.log', 'a']],
    $pipes);
fclose($pipes[0]);
// Wait for ready file with chosen port.
$smtpPort = 0;
for ($i = 0; $i < 50; $i++) {
    if (is_file($smtpReadyFile)) {
        $val = trim((string)@file_get_contents($smtpReadyFile));
        if ($val !== '' && ctype_digit($val)) { $smtpPort = (int)$val; break; }
    }
    usleep(100000);
}
if ($smtpPort <= 0) {
    fwrite(STDERR, "HATA: fake SMTP server did not report port.\n");
    exit(2);
}

register_shutdown_function(static function () use ($pdo, $smtpProc, $smtpReadyFile): void {
    if (is_resource($smtpProc)) {
        proc_terminate($smtpProc);
        proc_close($smtpProc);
    }
    @unlink($smtpReadyFile);
    qa_cleanup_qa_rows($pdo);
});

$seeded = qa_seed_qa_rows($pdo, withQuote: false);
$userId = $seeded['user_id'];
$customerId = $seeded['customer_id'];
$suffix = bin2hex(random_bytes(4));
if ($userId <= 0 || $customerId <= 0) {
    fwrite(STDERR, "HATA: QA kullanıcısı/müşterisi bulunamadı.\n");
    exit(2);
}

$passed = 0; $failed = 0; $failures = [];
function check(string $name, bool $cond, string $detail = ''): void {
    global $passed, $failed, $failures;
    if ($cond) { $passed++; echo "[PASS] {$name}\n"; }
    else { $failed++; $failures[] = $name . ($detail !== '' ? " — {$detail}" : ''); echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

$ticketId = 0;
try {
    // Configure SMTP so escalation mail is "sent" and in-app notification is created.
    putenv('SMTP_PASSWORD=test');
    updateSetting('smtp_host', '127.0.0.1', 'mail');
    updateSetting('smtp_port', (string)$smtpPort, 'mail');
    updateSetting('smtp_username', 'test', 'mail');
    updateSetting('mail_from_email', 'test@example.invalid', 'mail');

    // Enable escalation with a single level pointing at the QA user.
    itsmEscalationSaveConfig(true, [
        ['level' => 1, 'label' => 'Atanan kişi', 'recipient' => 'user', 'user_id' => $userId, 'threshold_pct' => 50],
    ]);

    // Create an open, overdue ticket assigned to the QA user.
    $ticketNo = 'TEST-SLA-ESC-' . $suffix;
    $pdo->prepare("INSERT INTO tickets
        (ticket_no, customer_id, subject, channel, ticket_type, priority, impact, urgency,
         priority_source, status, assigned_user_id, created_by, response_due_at, resolve_due_at,
         sla_paused_seconds, sla_breached, sla_response_breached, created_at, updated_at)
        VALUES (?, ?, 'SLA escalation in-app test', 'internal', 'incident', 'normal', 2, 2, 'matrix',
                'new', ?, ?, DATE_SUB(NOW(), INTERVAL 1 HOUR), DATE_SUB(NOW(), INTERVAL 1 HOUR),
                0, 0, 0, DATE_SUB(NOW(), INTERVAL 3 HOUR), NOW())")
        ->execute([$ticketNo, $customerId, $userId, $userId]);
    $ticketId = (int)$pdo->lastInsertId();

    // Clear any prior in-app notifications for this user/record.
    $pdo->prepare("DELETE FROM notifications WHERE user_id = ? AND related_type = 'ticket' AND related_id = ?")
        ->execute([$userId, $ticketId]);

    // Run escalation (force).
    $summary = itsmEscalationRun($pdo, true);
    check('Escalation run executed', (bool)($summary['ran'] ?? false), json_encode($summary));

    // Verify an in-app notification row was created for the recipient.
    $nStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND event = 'sla.breached' AND related_type = 'ticket' AND related_id = ?");
    $nStmt->execute([$userId, $ticketId]);
    $nCount = (int)$nStmt->fetchColumn();
    check('In-app notification created for recipient', $nCount >= 1, "count={$nCount}");

} finally {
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
