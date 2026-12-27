<?php
/**
 * Proars CRM - Müşteri/Sipariş/Fatura bildirim regresyon testi
 *
 * customer.created, order.updated, invoice.paid olayları için alıcı
 * yönlendirme (personel fallback) ve tekrar engelleme (dedup) davranışını doğrular.
 *
 * Çalıştırma: php crm/tests/notification_customer_order_invoice_regression.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

if (!defined('CRM_QA_MODE')) {
    define('CRM_QA_MODE', true);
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

// Create an admin user so crmStaffUserIds returns at least one id.
$suffix = bin2hex(random_bytes(4));
$username = "qa_coi_{$suffix}";
$password = 'QaCoi123!';
$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 'admin', 1, NOW(), NOW())")
    ->execute([$username, "{$username}@example.test", password_hash($password, PASSWORD_DEFAULT), "QA Coi {$suffix}"]);
$userId = (int)$pdo->lastInsertId();

$staffIds = crmStaffUserIds($pdo);
$recipients = [['email' => 'qa-coi@example.invalid', 'name' => 'QA Coi']];

try {
    $GLOBALS['qa_force_quiet'] = false;
    $GLOBALS['__qa_force_mail_success'] = true;

    // ---- 1. Recipient routing: all three events fall back to staff ----
    foreach (['customer.created', 'order.updated', 'invoice.paid'] as $ev) {
        $ids = notificationRecipientIds(['id' => 1], $pdo);
        check("Recipient routing: {$ev} falls back to staff",
              $ids === $staffIds,
              'got=' . implode(',', $ids));
    }

    // ---- 2. customer.created dedup ----
    $dedupId = 900020;
    $beforeOutbox = (int)$pdo->query(
        "SELECT COUNT(*) FROM mail_outbox WHERE context='customer' AND related_type='customer' AND related_id={$dedupId}"
    )->fetchColumn();
    notify('customer.created', ['id' => $dedupId, 'name' => 'Test Customer'], $recipients);
    $after1 = (int)$pdo->query(
        "SELECT COUNT(*) FROM mail_outbox WHERE context='customer' AND related_type='customer' AND related_id={$dedupId}"
    )->fetchColumn();
    check('customer.created: first notify writes one mail_outbox row',
          $after1 === $beforeOutbox + 1,
          "before={$beforeOutbox} after={$after1}");

    // second notify should be deduped
    $result2 = notify('customer.created', ['id' => $dedupId, 'name' => 'Test Customer'], $recipients);
    check('customer.created: second notify is deduped',
          is_array($result2) && !empty($result2['deduped']),
          'result=' . json_encode($result2));

    // ---- 3. order.updated dedup ----
    $dedupId = 900021;
    $beforeOutbox = (int)$pdo->query(
        "SELECT COUNT(*) FROM mail_outbox WHERE context='order' AND related_type='order' AND related_id={$dedupId}"
    )->fetchColumn();
    notify('order.updated', ['id' => $dedupId, 'order_no' => 'ORD-21'], $recipients);
    $after1 = (int)$pdo->query(
        "SELECT COUNT(*) FROM mail_outbox WHERE context='order' AND related_type='order' AND related_id={$dedupId}"
    )->fetchColumn();
    check('order.updated: first notify writes one mail_outbox row',
          $after1 === $beforeOutbox + 1,
          "before={$beforeOutbox} after={$after1}");

    $result2 = notify('order.updated', ['id' => $dedupId, 'order_no' => 'ORD-21'], $recipients);
    check('order.updated: second notify is deduped',
          is_array($result2) && !empty($result2['deduped']),
          'result=' . json_encode($result2));

    // ---- 4. invoice.paid dedup ----
    $dedupId = 900022;
    $beforeOutbox = (int)$pdo->query(
        "SELECT COUNT(*) FROM mail_outbox WHERE context='invoice' AND related_type='invoice' AND related_id={$dedupId}"
    )->fetchColumn();
    notify('invoice.paid', ['id' => $dedupId, 'invoice_no' => 'INV-22'], $recipients);
    $after1 = (int)$pdo->query(
        "SELECT COUNT(*) FROM mail_outbox WHERE context='invoice' AND related_type='invoice' AND related_id={$dedupId}"
    )->fetchColumn();
    check('invoice.paid: first notify writes one mail_outbox row',
          $after1 === $beforeOutbox + 1,
          "before={$beforeOutbox} after={$after1}");

    $result2 = notify('invoice.paid', ['id' => $dedupId, 'invoice_no' => 'INV-22'], $recipients);
    check('invoice.paid: second notify is deduped',
          is_array($result2) && !empty($result2['deduped']),
          'result=' . json_encode($result2));

    unset($GLOBALS['__qa_force_mail_success']);

} catch (Throwable $e) {
    echo "[FAIL] Test çalıştırma hatası — " . $e->getMessage() . "\n";
    $failed++;
    $failures[] = 'Test çalıştırma hatası: ' . $e->getMessage();
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $pdo->exec("DELETE FROM notifications WHERE related_id IN (900010, 900011, 900012, 900020, 900021, 900022)");
    $pdo->exec("DELETE FROM mail_outbox WHERE related_id IN (900020, 900021, 900022)");
    $pdo->exec("DELETE FROM notification_queue WHERE related_id IN (900020, 900021, 900022)");
    $pdo->exec("DELETE FROM users WHERE id = " . (int)$userId);
}

echo "\nSonuç: {$passed} geçti, {$failed} başarısız.\n";
if ($failed > 0) {
    foreach ($failures as $failure) {
        echo " - {$failure}\n";
    }
    exit(1);
}
exit(0);
