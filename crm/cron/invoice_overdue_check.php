<?php
/**
 * Proars CRM · Cron: vadesi geçmiş faturalar için bildirim
 *
 * Çalıştırma: php crm/cron/invoice_overdue_check.php
 *
 * Ödeme durumu 'paid' olmayan ve vade tarihi geçmiş faturalar için
 * notify('invoice.overdue', ...) çağrılır.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    die("Bu script sadece komut satırı (CLI) ile çalıştırılabilir.\n");
}

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/functions.php';
require_once INCLUDES_PATH . 'notifications.php';

try {
    $pdo = new PDO(
        'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4',
        DB_USER,
        DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
} catch (PDOException $e) {
    error_log('Invoice overdue check: DB bağlantı hatası: ' . $e->getMessage());
    exit(1);
}

try {
    $stmt = $pdo->query("SELECT id, invoice_no, customer_id, due_date, total_amount, total_currency
                          FROM invoices
                          WHERE due_date IS NOT NULL
                            AND due_date < CURDATE()
                            AND payment_status != 'paid'
                            AND status NOT IN ('cancelled','paid')");
    $invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $count = 0;
    foreach ($invoices as $inv) {
        try {
            notify('invoice.overdue', [
                'id' => (int)$inv['id'],
                'invoice_no' => $inv['invoice_no'],
                'due_date' => $inv['due_date'],
                'total_amount' => $inv['total_amount'],
                'total_currency' => $inv['total_currency'],
            ], []);
            $count++;
        } catch (Throwable $e) {
            error_log('Invoice overdue check: ' . $e->getMessage());
        }
    }
    error_log("Invoice overdue check: {$count} fatura için bildirim gönderildi.");
} catch (Throwable $e) {
    error_log('Invoice overdue check: ' . $e->getMessage());
    exit(1);
}

exit(0);
