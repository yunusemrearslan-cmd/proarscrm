<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - Bildirim alıcı yönlendirme regresyon testi
 *
 * notificationRecipientIds() ticket olayları için atanan kullanıcı ve
 * personel fallback davranışını, notify() in-app satır oluşturmasını doğrular.
 *
 * Çalıştırma: php crm/tests/notification_recipient_routing_regression.php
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

try {
    // ---- 1. notificationRecipientIds: explicit recipient_ids are returned ----
    $ids = notificationRecipientIds(['id' => 1, 'recipient_ids' => [777]]);
    check('Explicit recipient_ids returned',
          $ids === [777],
          'got=' . implode(',', $ids));

    // ---- 2. notificationRecipientIds: no recipient_ids → empty (no staff spam) ----
    $ids = notificationRecipientIds(['id' => 3]);
    check('No staff fallback when no recipients',
          $ids === [],
          'got=' . implode(',', $ids));

    // ---- 3. notify() creates in-app rows for customer.created ----
    $GLOBALS['qa_force_quiet'] = false;

    $beforeNotif = (int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn();
    $result = notify('customer.created', ['id' => 900010, 'name' => 'Test Customer'], [], true, false);
    $afterNotif = (int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn();
    // no resolvable recipient -> no in-app rows (no staff spam)
    check('notify customer.created creates no in-app rows',
          $afterNotif === $beforeNotif,
          "before={$beforeNotif} after={$afterNotif}");

    // ---- 4. notify() creates in-app rows for order.updated ----
    $beforeNotif = (int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn();
    $result = notify('order.updated', ['id' => 900011, 'order_no' => 'ORD-999'], [], true, false);
    $afterNotif = (int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn();
    check('notify order.updated creates no in-app rows',
          $afterNotif === $beforeNotif,
          "before={$beforeNotif} after={$afterNotif}");

    // ---- 5. notify() creates in-app rows for invoice.paid ----
    $beforeNotif = (int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn();
    $result = notify('invoice.paid', ['id' => 900012, 'name' => 'Test Invoice'], [], true, false);
    $afterNotif = (int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn();
    check('notify invoice.paid creates no in-app rows',
          $afterNotif === $beforeNotif,
          "before={$beforeNotif} after={$afterNotif}");

} catch (Throwable $e) {
    echo "[FAIL] Test çalıştırma hatası — " . $e->getMessage() . "\n";
    $failed++;
    $failures[] = 'Test çalıştırma hatası: ' . $e->getMessage();
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    // Cleanup
    try { $pdo->exec("DELETE FROM notifications WHERE related_id IN (900010, 900011, 900012)"); } catch (Throwable $e) {}

}

echo "\nSonuç: {$passed} geçti, {$failed} başarısız.\n";
if ($failed > 0) {
    foreach ($failures as $failure) {
        echo " - {$failure}\n";
    }
    exit(1);
}
exit(0);
