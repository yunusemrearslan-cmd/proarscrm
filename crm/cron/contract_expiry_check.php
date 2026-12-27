<?php
/**
 * Proars CRM · Cron: sözleşmelerin süresi dolmadan 30 gün önce bildirim
 *
 * Çalıştırma: php crm/cron/contract_expiry_check.php
 *
 * Aktif sözleşmelerde bitiş tarihi önümüzdeki 30 gün içinde olanlar için
 * notify('contract.expiring', ...) çağrılır; hatırlatma gönderilenler
 * reminder_sent_at sütunuyla işaretlenir.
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
    error_log('Contract expiry check: DB bağlantı hatası: ' . $e->getMessage());
    exit(1);
}

try {
    $stmt = $pdo->query("SELECT id, contract_no, end_date, created_by
                          FROM contracts
                          WHERE status = 'active'
                            AND end_date IS NOT NULL
                            AND end_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY)
                            AND (reminder_sent_at IS NULL OR reminder_sent_at < DATE_SUB(NOW(), INTERVAL 7 DAY))");
    $contracts = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $count = 0;
    foreach ($contracts as $c) {
        try {
            notify('contract.expiring', [
                'id' => (int)$c['id'],
                'contract_no' => $c['contract_no'],
                'end_date' => $c['end_date'],
                'created_by' => (int)($c['created_by'] ?? 0),
            ], []);
            $pdo->prepare("UPDATE contracts SET reminder_sent_at = NOW() WHERE id = ?")
                ->execute([(int)$c['id']]);
            $count++;
        } catch (Throwable $e) {
            error_log('Contract expiry check: ' . $e->getMessage());
        }
    }
    error_log("Contract expiry check: {$count} sözleşme için bildirim gönderildi.");
} catch (Throwable $e) {
    error_log('Contract expiry check: ' . $e->getMessage());
    exit(1);
}

exit(0);
