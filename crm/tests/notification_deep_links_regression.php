<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - Bildirim derin bağlantı regresyon testi
 *
 * notificationUrl() ve notificationMeta() sonuçlarını doğrular.
 *
 * Çalıştırma: php crm/tests/notification_deep_links_regression.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'notifications.php';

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

// notificationUrl tests
$base = defined('BASE_URL') ? BASE_URL : '';
$itsm = defined('ITSM_URL') ? ITSM_URL : $base;

// ticket deep link
$url = notificationUrl('ticket.created', 'ticket', 42);
check('ticket deep link', $url === $itsm . 'ticket.php?id=42', "got={$url}");

// invoice deep link
$url = notificationUrl('invoice.paid', 'invoice', 7);
check('invoice deep link', $url === $base . 'modules/invoices/view.php?id=7', "got={$url}");

// order deep link
$url = notificationUrl('order.created', 'order', 3);
check('order deep link', $url === $base . 'modules/orders/form.php?id=3', "got={$url}");

// customer deep link
$url = notificationUrl('customer.created', 'customer', 5);
check('customer deep link', $url === $base . 'modules/customers/view.php?id=5', "got={$url}");

// contract deep link
$url = notificationUrl('contract.created', 'contract', 9);
check('contract deep link', $url === $base . 'modules/contracts/form.php?id=9', "got={$url}");

// zero related id returns empty
$url = notificationUrl('ticket.created', 'ticket', 0);
check('zero id returns empty', $url === '', "got={$url}");

// unknown type returns empty
$url = notificationUrl('unknown.event', 'unknown', 1);
check('unknown type returns empty', $url === '', "got={$url}");

// notificationUrl falls back to notificationMeta when relatedType is empty
// (ticket event with id)
$url = notificationUrl('ticket.created', '', 10);
check('fallback to meta for ticket', $url === $itsm . 'ticket.php?id=10', "got={$url}");

echo "\n=== SONUÇ ===\n";
echo "Geçen: {$passed}\n";
echo "Başarısız: {$failed}\n";
if ($failed > 0) {
    foreach ($failures as $f) echo "  - {$f}\n";
    exit(1);
}
exit(0);
