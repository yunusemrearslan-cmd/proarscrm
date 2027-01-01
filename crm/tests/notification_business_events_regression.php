<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - İş olayı bildirim regresyon testi
 *
 * contract.expiring, invoice.overdue, sla.breached olayları için notify()
 * çağrısının doğru event anahtarı ve veriyle çalıştığını doğrular.
 *
 * Çalıştırma: php crm/tests/notification_business_events_regression.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

$GLOBALS['qa_force_quiet'] = false;
if (!function_exists('isQuietHours')) {
    function isQuietHours(): bool
    {
        return (bool)($GLOBALS['qa_force_quiet'] ?? false);
    }
}
if (!function_exists('isUrgentEvent')) {
    function isUrgentEvent(string $event): bool
    {
        return false;
    }
}

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'notifications.php';

$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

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

$suffix = bin2hex(random_bytes(4));
$username = "qa_be_{$suffix}";
$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 'admin', 1, NOW(), NOW())")
    ->execute([$username, "{$username}@example.test", password_hash('QaBe123!', PASSWORD_DEFAULT), "QA Be {$suffix}"]);
$userId = (int)$pdo->lastInsertId();

$recipients = [['email' => 'qa-be@example.invalid', 'name' => 'QA Be']];

try {
    $GLOBALS['qa_force_quiet'] = false;

    // ---- 1. contract.expiring ----
    $relId = 900030;
    $beforeOutbox = (int)$pdo->query("SELECT COUNT(*) FROM mail_outbox WHERE context='contract' AND related_type='contract' AND related_id={$relId}")->fetchColumn();
    $beforeInApp = (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE event='contract.expiring' AND related_id={$relId}")->fetchColumn();
    notify('contract.expiring', ['id' => $relId, 'contract_no' => 'CT-1', 'end_date' => '2026-12-31', 'recipient_ids' => [$userId]], $recipients);
    $afterOutbox = (int)$pdo->query("SELECT COUNT(*) FROM mail_outbox WHERE context='contract' AND related_type='contract' AND related_id={$relId}")->fetchColumn();
    $afterInApp = (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE event='contract.expiring' AND related_id={$relId}")->fetchColumn();
    check('contract.expiring: writes one mail_outbox row', $afterOutbox === $beforeOutbox + 1, "before={$beforeOutbox} after={$afterOutbox}");
    check('contract.expiring: creates in-app rows', $afterInApp > $beforeInApp, "before={$beforeInApp} after={$afterInApp}");

    // ---- 2. invoice.overdue ----
    $relId = 900031;
    $beforeOutbox = (int)$pdo->query("SELECT COUNT(*) FROM mail_outbox WHERE context='invoice' AND related_type='invoice' AND related_id={$relId}")->fetchColumn();
    $beforeInApp = (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE event='invoice.overdue' AND related_id={$relId}")->fetchColumn();
    notify('invoice.overdue', ['id' => $relId, 'invoice_no' => 'INV-31', 'due_date' => '2026-01-01', 'total_amount' => 10, 'total_currency' => 'TRY'], $recipients);
    $afterOutbox = (int)$pdo->query("SELECT COUNT(*) FROM mail_outbox WHERE context='invoice' AND related_type='invoice' AND related_id={$relId}")->fetchColumn();
    $afterInApp = (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE event='invoice.overdue' AND related_id={$relId}")->fetchColumn();
    check('invoice.overdue: writes one mail_outbox row', $afterOutbox === $beforeOutbox + 1, "before={$beforeOutbox} after={$afterOutbox}");
    check('invoice.overdue: no in-app rows (no resolvable recipient)', $afterInApp === $beforeInApp, "before={$beforeInApp} after={$afterInApp}");

    // ---- 3. sla.breached (recipients empty -> in-app only, no email) ----
    $relId = 900032;
    $beforeOutbox = (int)$pdo->query("SELECT COUNT(*) FROM mail_outbox WHERE context='ticket' AND related_type='ticket' AND related_id={$relId}")->fetchColumn();
    $beforeInApp = (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE event='sla.breached' AND related_id={$relId}")->fetchColumn();
    notify('sla.breached', ['id' => $relId, 'recipient_ids' => [$userId]], [], true, false);
    $afterOutbox = (int)$pdo->query("SELECT COUNT(*) FROM mail_outbox WHERE context='ticket' AND related_type='ticket' AND related_id={$relId}")->fetchColumn();
    $afterInApp = (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE event='sla.breached' AND related_id={$relId}")->fetchColumn();
    check('sla.breached: no mail_outbox row (email handled separately)', $afterOutbox === $beforeOutbox, "before={$beforeOutbox} after={$afterOutbox}");
    check('sla.breached: creates in-app rows', $afterInApp > $beforeInApp, "before={$beforeInApp} after={$afterInApp}");

} catch (Throwable $e) {
    echo "[FAIL] Test çalıştırma hatası — " . $e->getMessage() . "\n";
    $failed++;
    $failures[] = 'Test çalıştırma hatası: ' . $e->getMessage();
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    try { $pdo->exec("DELETE FROM notifications WHERE related_id IN (900030, 900031, 900032)"); } catch (Throwable $e) {}
    try { $pdo->exec("DELETE FROM mail_outbox WHERE related_id IN (900030, 900031, 900032)"); } catch (Throwable $e) {}
    try { $pdo->exec("DELETE FROM notification_queue WHERE related_id IN (900030, 900031, 900032)"); } catch (Throwable $e) {}
    try { $pdo->exec("DELETE FROM users WHERE id = " . (int)$userId); } catch (Throwable $e) {}
}

echo "\nSonuç: {$passed} geçti, {$failed} başarısız.\n";
if ($failed > 0) {
    foreach ($failures as $failure) {
        echo " - {$failure}\n";
    }
    exit(1);
}
exit(0);
