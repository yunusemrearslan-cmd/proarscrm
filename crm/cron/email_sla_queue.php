<?php
/** 
 * Cron job: Email queue retry + SLA breach detection
 * 
 * Kullanım: php crm/cron/email_sla_queue.php
 * 
 * - Tekrar deneme (retry): expired mail_send_queue kayıtlarını işler,
 *   SMTP hatalarına göre transient/permanent ayırıp eksponensiyel geri çekme ile
 *   tekrar kuyruğa alınır; max 4 deneme.
 * - SLA ihlali (breach): ITSM ticket'larda resolve_due_at < NOW && NOT paused &&
 *   NOT resolved/closed/ cancelled; assignee ve yöneticiye e-polar gönderir.
 * 
 * Cron örneği (5 dakikada bir):
 *   0,5,10,15,20,25,30,35,40,45,50,55 * * * * php /path/to/crm/cron/email_sla_queue.php >> /var/log/email_sla.log 2>&1
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    die("Bu script sadece komut satırı (CLI) ile çalıştırılabilir.\n");
}

// Proars CRM bootstrap
$root = __DIR__ . '/..';
require_once $root . '/config/app.php';
require_once $root . '/includes/functions.php';

// ITSM bootstrap (sla_engine ve ilgili sabitler için) - sabitler zaten tanımlıysa sessizce geç
@require_once $root . '/../itsm/config/bootstrap.php';

// PDO bağlantısı
try {
    $pdo = new PDO("mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . DB_NAME, DB_USER, DB_PASS);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die("Veritabanı bağlantısı kurulamadı: " . $e->getMessage() . "\n");
}

// === 1. E-posta kuyruğu tekrar denemesi ===
// 5 dakikadan eski 'sending' kayıtları kuyruğa geri al
try {
    $pdo->exec("UPDATE mail_send_queue SET status = 'queued', send_after = NOW(), updated_at = NOW() WHERE status = 'sending' AND updated_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE)");
} catch (Throwable $e) {
    error_log("[email_sla_queue] Sending->queued recovery error: " . $e->getMessage());
}

// Expired 'queued' kayıtları gönder (limit 5, budgetsuz = süresiz)
try {
    require_once INCLUDES_PATH . 'email_phase2.php';
    $result = emailProcessSendQueue($pdo, 5, 0); // limit=5, no budget timeout
    $sent = $result['sent'] ?? 0;
    $failed = $result['failed'] ?? 0;
    error_log("[email_sla_queue] Email retry: sent=$sent failed=$failed");
} catch (Throwable $e) {
    error_log("[email_sla_queue] Email retry fatal error: " . $e->getMessage());
}

// Ensure mailer is loaded
if (!function_exists('sendMailWithSettings')) {
    require_once INCLUDES_PATH . 'mailer.php';
}

// === 3. Overdue fatura hatırlatması ===
try {
    $overdueStmt = $pdo->prepare("SELECT id, invoice_no, customer_id, total_amount, due_date, total_currency, notes FROM invoices WHERE due_date < NOW() AND payment_status != 'paid' LIMIT 10");
    $overdueStmt->execute();
    $overdueInvoices = $overdueStmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($overdueInvoices as $invoice) {
        $cStmt = $pdo->prepare("SELECT company_name, first_name, last_name, email FROM customers WHERE id = ?");
        $cStmt->execute([$invoice['customer_id']]);
        $cust = $cStmt->fetch(PDO::FETCH_ASSOC);
        $custName = trim(($cust['company_name'] ?? '') ?: (($cust['first_name'] ?? '') . ' ' . ($cust['last_name'] ?? '')));
        $subject = 'Fatura ödeme hatırlatması: ' . $invoice['invoice_no'];
        $plain = "Fatura " . $invoice['invoice_no'] . " ödeme vadesi geçmiştir.\n\n";
        $plain .= 'Müşteri: ' . ($custName ?: 'Müşteri bilgisi bulunamadı') . "\n";
        $plain .= 'Borç miktarı: ' . ($invoice['total_amount'] ?? 0) . ' ' . ($invoice['total_currency'] ?? 'TRY') . "\n";
        $plain .= 'Vade tarihi: ' . ($invoice['due_date'] ? formatDate($invoice['due_date'], 'd.m.Y') : 'Bilinmiyor') . "\n";
        $plain .= 'Notlar: ' . ($invoice['notes'] ?: 'Not yok') . "\n";
        $url = BASE_URL . 'modules/purchase/invoice.php?id=' . $invoice['id'] . '&action=view';
        $html = '<p><strong>Fatura ' . $invoice['invoice_no'] . ' ödeme vadesi geçmiştir.</strong></p>'
            . '<p><strong>Müşteri:</strong> ' . ($custName ?: 'Müşteri bilgisi bulunamadı') . '</p>'
            . '<p><strong>Borç miktarı:</strong> ' . ($invoice['total_amount'] ?? 0) . ' ' . ($invoice['total_currency'] ?? 'TRY') . '</p>'
            . '<p><strong>Vade tarihi:</strong> ' . ($invoice['due_date'] ? formatDate($invoice['due_date'], 'd.m.Y') : 'Bilinmiyor') . '</p>'
            . '<p><a href="' . $url . '">Faturayı görüntüle</a></p>'
            . '<p style="color:#777;font-size:12px;">Bu e-posta otomatik gönderilmiştir.</p>';
        try {
            $sent = sendMailWithSettings($pdo, [
                'to'           => $cust['email'] ?? '',
                'subject'      => $subject,
                'body'         => $html,
                'alt_body'     => $plain,
                'context'      => 'purchase',
                'related_type' => 'invoice',
                'related_id'   => $invoice['id'],
                'user_id'      => 0,
            ]);
            error_log("[invoice_reminder] Sent to " . ($cust['email'] ?? 'unknown') . " for " . $invoice['invoice_no']);
        } catch (Throwable $e) {
            error_log("[invoice_reminder] Send error for " . $invoice['invoice_no'] . ": " . $e->getMessage());
        }
    }
} catch (Throwable $e) {
    error_log("[email_sla_queue] Overdue invoice reminder fatal error: " . $e->getMessage());
}

// === 2. SLA uyarı ve ihlal tespiti ===
try {
    itsmMarkSlaWarnings();
    error_log("[email_sla_queue] SLA warning check completed");
} catch (Throwable $e) {
    error_log("[email_sla_queue] SLA warning check fatal error: " . $e->getMessage());
}
try {
    itsmMarkBreaches();
    error_log("[email_sla_queue] SLA breach check completed");
} catch (Throwable $e) {
    error_log("[email_sla_queue] SLA breach check fatal error: " . $e->getMessage());
}

error_log("Cron email_sla_queue tamamlandı.\n");
exit(0);