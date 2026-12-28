<?php
/**
 * Proars CRM · Cron: teklif ve sözleşme hatırlatmaları (yalnız CLI)
 *
 * Çalıştırma: php crm/cron_reminders.php
 *
 * SMTP ayarları eksikse reminder_mailer.php hiç mail göndermez.
 * Tekrarlı gönderim reminder_sent_at sütunuyla engellenir.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    die("Bu script sadece komut satırı (CLI) ile çalıştırılabilir.\n");
}

require_once __DIR__ . '/config/app.php';

try {
    $pdo = new PDO(
        'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4',
        DB_USER,
        DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
} catch (PDOException $e) {
    error_log('Cron hatırlatıcılar: DB bağlantı hatası: ' . $e->getMessage());
    exit(1);
}

require_once INCLUDES_PATH . 'reminder_mailer.php';
require_once INCLUDES_PATH . 'notifications.php';

try {
    sendOverdueQuoteReminders($pdo);
    sendContractExpiryReminders($pdo);
} catch (Throwable $e) {
    error_log('Cron hatırlatıcılar: ' . $e->getMessage());
    exit(1);
}

// Contract expiry notifications via notify()
try {
    $staffRecipients = crmStaffRecipients($pdo);
    $stmt = $pdo->query("SELECT id, contract_no, end_date, created_by FROM contracts WHERE status = 'active' AND end_date IS NOT NULL AND end_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY) AND (reminder_sent_at IS NULL OR reminder_sent_at < DATE_SUB(NOW(), INTERVAL 7 DAY))");
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
        notify('contract.expiring', ['id' => (int)$c['id'], 'contract_no' => $c['contract_no'], 'end_date' => $c['end_date'], 'recipient_ids' => [(int)($c['created_by'] ?? 0)]], $staffRecipients);
        $pdo->prepare("UPDATE contracts SET reminder_sent_at = NOW() WHERE id = ?")->execute([(int)$c['id']]);
    }
} catch (Throwable $e) {
    error_log('Contract expiry check: ' . $e->getMessage());
}

// Invoice overdue notifications via notify()
try {
    $staffRecipients = crmStaffRecipients($pdo);
    $stmt = $pdo->query("SELECT id, invoice_no, due_date, total_amount, total_currency FROM invoices WHERE due_date IS NOT NULL AND due_date < CURDATE() AND payment_status != 'paid' AND status NOT IN ('cancelled','paid') AND (reminder_sent_at IS NULL OR reminder_sent_at < DATE_SUB(NOW(), INTERVAL 7 DAY))");
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $inv) {
        notify('invoice.overdue', ['id' => (int)$inv['id'], 'invoice_no' => $inv['invoice_no'], 'due_date' => $inv['due_date'], 'total_amount' => $inv['total_amount'], 'total_currency' => $inv['total_currency']], $staffRecipients);
        $pdo->prepare("UPDATE invoices SET reminder_sent_at = NOW() WHERE id = ?")->execute([(int)$inv['id']]);
    }
} catch (Throwable $e) {
    error_log('Invoice overdue check: ' . $e->getMessage());
}

error_log('Cron hatırlatıcılar: tamamlandı.');
exit(0);
