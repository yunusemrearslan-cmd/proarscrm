<?php
/**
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
$username = "qa_notifroute_{$suffix}";
$password = 'QaNotifRoute123!';
$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 'admin', 1, NOW(), NOW())")
    ->execute([$username, "{$username}@example.test", password_hash($password, PASSWORD_DEFAULT), "QA NotifRoute {$suffix}"]);
$userId = (int)$pdo->lastInsertId();

try {
    // ---- 1. notificationRecipientIds: ticket event with assigned_to ----
    $ids = notificationRecipientIds(['id' => 1, 'assigned_to' => 777], $pdo);
    check('Ticket assignee from data (assigned_to)',
          $ids === [777],
          'got=' . implode(',', $ids));

    $ids = notificationRecipientIds(['id' => 2, 'assignee_id' => 888], $pdo);
    check('Ticket assignee from data (assignee_id)',
          $ids === [888],
          'got=' . implode(',', $ids));

    // ---- 2. notificationRecipientIds: ticket event without assignee → staff fallback ----
    $staffIds = crmStaffUserIds($pdo);
    $ids = notificationRecipientIds(['id' => 3], $pdo);
    check('Ticket fallback to staff when no assignee',
          $ids === $staffIds,
          'got=' . implode(',', $ids));

    // ---- 3. notify() creates in-app rows for customer.created ----
    $GLOBALS['qa_force_quiet'] = false;
    $GLOBALS['__qa_force_mail_success'] = true;

    $beforeNotif = (int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn();
    $result = notify('customer.created', ['id' => 900010, 'name' => 'Test Customer'], [], true, false);
    $afterNotif = (int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn();
    // in-app rows created for each staff member
    check('notify customer.created creates in-app rows',
          $afterNotif > $beforeNotif,
          "before={$beforeNotif} after={$afterNotif}");

    // ---- 4. notify() creates in-app rows for order.updated ----
    $beforeNotif = (int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn();
    $result = notify('order.updated', ['id' => 900011, 'order_no' => 'ORD-999'], [], true, false);
    $afterNotif = (int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn();
    check('notify order.updated creates in-app rows',
          $afterNotif > $beforeNotif,
          "before={$beforeNotif} after={$afterNotif}");

    // ---- 5. notify() creates in-app rows for invoice.paid ----
    $beforeNotif = (int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn();
    $result = notify('invoice.paid', ['id' => 900012, 'name' => 'Test Invoice'], [], true, false);
    $afterNotif = (int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn();
    check('notify invoice.paid creates in-app rows',
          $afterNotif > $beforeNotif,
          "before={$beforeNotif} after={$afterNotif}");

    unset($GLOBALS['__qa_force_mail_success']);

} catch (Throwable $e) {
    echo "[FAIL] Test çalıştırma hatası — " . $e->getMessage() . "\n";
    $failed++;
    $failures[] = 'Test çalıştırma hatası: ' . $e->getMessage();
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    // Cleanup
    $pdo->exec("DELETE FROM notifications WHERE related_id IN (900010, 900011, 900012)");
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
