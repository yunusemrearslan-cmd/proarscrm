<?php
/**
 * Cron job: Email queue retry + SLA breach detection + overdue invoice reminders + quote follow-ups
 *
 * Kullanım: php crm/cron/email_sla_queue.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    die("Bu script sadece komut satırı (CLI) ile çalıştırılabilir.\n");
}

$dryRun = in_array('--dry-run', $argv ?? [], true);
if ($dryRun) {
    error_log("[email_sla_queue] DRY RUN mode - no changes will be applied");
}

$root = __DIR__ . '/..';
require_once $root . '/config/app.php';
require_once $root . '/includes/functions.php';

// Load ITSM bootstrap. The ITSM application redefines several
// CRM constants (BASE_URL, INCLUDES_PATH, etc.) and calls
// error_reporting(E_ALL), which overrides the @ suppression.
// Use a temporary error handler to silence only the
// "Constant ... already defined" warnings.
$prevErrorHandler = set_error_handler(function (int $level, string $message): bool {
    if (stripos($message, 'already defined') !== false) {
        return true; // suppress constant redefinition warnings
    }
    return false; // let default handler handle all other errors
});
require_once $root . '/../itsm/config/bootstrap.php';
restore_error_handler();

try {
    $pdo = new PDO("mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . DB_NAME, DB_USER, DB_PASS);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die("Veritabanı bağlantısı kurulamadı: " . $e->getMessage() . "\n");
}

// Status tracking for cron monitoring
$cronStatus = [
    'started_at' => date('Y-m-d H:i:s'),
    'finished_at' => null,
    'dry_run' => $dryRun,
    'success_count' => 0,
    'fail_count' => 0,
    'errors' => [],
];

function cronTrackSuccess(): void {
    global $cronStatus;
    $cronStatus['success_count']++;
}

function cronTrackFailure(string $error): void {
    global $cronStatus;
    $cronStatus['fail_count']++;
    $cronStatus['errors'][] = $error;
}

// Ensure mailer is loaded
if (!function_exists('sendMailWithSettings')) {
    require_once INCLUDES_PATH . 'mailer.php';
}

// === 1. E-posta kuyruğu tekrar denemesi ===
try {
    if ($dryRun) {
        error_log("[email_sla_queue] DRY RUN: Would update mail_send_queue sending->queued");
    } else {
        $pdo->exec("UPDATE mail_send_queue SET status = 'queued', send_after = NOW(), updated_at = NOW() WHERE status = 'sending' AND updated_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE)");
    }
} catch (Throwable $e) {
    cronTrackFailure("[email_sla_queue] Sending->queued recovery error: " . $e->getMessage());
}

try {
    require_once INCLUDES_PATH . 'email_phase2.php';
    if ($dryRun) {
        error_log("[email_sla_queue] DRY RUN: Would process email send queue");
    } else {
        $result = emailProcessSendQueue($pdo, 5, 0);
        $sent = $result['sent'] ?? 0;
        $failed = $result['failed'] ?? 0;
        error_log("[email_sla_queue] Email retry: sent=$sent failed=$failed");
    }
} catch (Throwable $e) {
    cronTrackFailure("[email_sla_queue] Email retry fatal error: " . $e->getMessage());
}

// === 2. Overdue fatura hatırlatması ===
try {
    $overdueStmt = $pdo->prepare("SELECT id, invoice_no, customer_id, total_amount, due_date, total_currency, notes FROM invoices WHERE due_date < NOW() AND payment_status != 'paid' LIMIT 10");
    $overdueStmt->execute();
    $overdueInvoices = $overdueStmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($overdueInvoices as $invoice) {
        $cStmt = $pdo->prepare("SELECT company_name, first_name, last_name, email FROM customers WHERE id = ?");
        $cStmt->execute([$invoice['customer_id']]);
        $cust = $cStmt->fetch(PDO::FETCH_ASSOC);
        $custName = trim($cust['company_name'] ?? '');
        if ($custName === '') {
            $custName = trim(($cust['first_name'] ?? '') . ' ' . ($cust['last_name'] ?? ''));
        }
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
            if ($dryRun) {
                error_log("[invoice_reminder] DRY RUN: Would send reminder to " . ($cust['email'] ?? 'unknown') . " for " . $invoice['invoice_no']);
            } else {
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
                if ($sent) {
                    error_log("[invoice_reminder] Sent to " . ($cust['email'] ?? 'unknown') . " for " . $invoice['invoice_no']);
                } else {
                    error_log("[invoice_reminder] Failed to send to " . ($cust['email'] ?? 'unknown') . " for " . $invoice['invoice_no']);
                }
            }
        } catch (Throwable $e) {
            error_log("[invoice_reminder] Send error for " . $invoice['invoice_no'] . ": " . $e->getMessage());
        }
    }
} catch (Throwable $e) {
    cronTrackFailure("[email_sla_queue] Overdue invoice reminder fatal error: " . $e->getMessage());
}

// === 3. Quote follow-up hatırlatması ===
try {
    $quoteStmt = $pdo->prepare("SELECT id, quote_no, customer_id, user_id, status, validity_date, reminder_sent_at, subtotal, grand_total, currency FROM quotes WHERE status IN ('sent','pending') AND (validity_date < NOW() OR created_at < DATE_SUB(NOW(), INTERVAL 3 DAY)) AND (reminder_sent_at IS NULL OR reminder_sent_at < DATE_SUB(NOW(), INTERVAL 7 DAY)) LIMIT 10");
    $quoteStmt->execute();
    $oldQuotes = $quoteStmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($oldQuotes as $quote) {
        $cStmt = $pdo->prepare("SELECT company_name, first_name, last_name, email FROM customers WHERE id = ?");
        $cStmt->execute([$quote['customer_id']]);
        $cust = $cStmt->fetch(PDO::FETCH_ASSOC);

        $userStmt = $pdo->prepare("SELECT u.email, u.full_name FROM users u WHERE u.id = ?");
        $userStmt->execute([$quote['user_id']]);
        $user = $userStmt->fetch(PDO::FETCH_ASSOC);

        if (!empty($cust['email'])) {
            $subject = 'Tekrar: ' . $quote['quote_no'] . ' teklifi yanıt bekliyor';
            $plain = "Tekrar: " . $quote['quote_no'] . ' teklifi' . "\n\n";
            $custName = trim($cust['company_name'] ?? '');
            if ($custName === '') {
                $custName = trim(($cust['first_name'] ?? '') . ' ' . ($cust['last_name'] ?? ''));
            }
            $plain .= 'Müşteri: ' . ($custName ?: 'Müşteri bilgisi bulunamadı') . "\n";
            $plain .= 'Tehkif miktarı: ' . ($quote['subtotal'] ?? 0) . ' ' . ($quote['currency'] ?? 'TRY') . "\n";
            $plain .= 'Süre: ' . ($quote['validity_date'] ? formatDate($quote['validity_date'], 'd.m.Y') : 'Bilinmiyor') . "\n";
            $plain .= 'İlgili kullanıcı: ' . ($user['full_name'] ?: 'Bilinmiyor') . "\n";
            $url = BASE_URL . 'modules/quotes/form.php?id=' . $quote['id'] . '&action=view';
            $html = '<p><strong>Tekrar: ' . $quote['quote_no'] . ' teklifi</strong></p>'
                . '<p><strong>Müşteri:</strong> ' . ($custName ?: 'Müşteri bilgisi bulunamadı') . '</p>'
                . '<p><strong>Tehkif miktarı:</strong> ' . ($quote['subtotal'] ?? 0) . ' ' . ($quote['currency'] ?? 'TRY') . '</p>'
                . '<p><strong>Süre:</strong> ' . ($quote['validity_date'] ? formatDate($quote['validity_date'], 'd.m.Y') : 'Bilinmiyor') . '</p>'
                . '<p><strong>Atanmış:</strong> ' . ($user['full_name'] ?: 'Bilinmiyor') . '</p>'
                . '<p><a href="' . $url . '">Tehkifi görüntüle</a></p>'
                . '<p style="color:#777;font-size:12px;">Bu e-posta otomatik gönderilmiştir.</p>';
            try {
                if ($dryRun) {
                    error_log("[quote_followup] DRY RUN: Would send follow-up to " . $cust['email'] . " for " . $quote['quote_no']);
                } else {
                    $sent = sendMailWithSettings($pdo, [
                        'to'           => $cust['email'],
                        'subject'      => $subject,
                        'body'         => $html,
                        'alt_body'     => $plain,
                        'context'      => 'quotes',
                        'related_type' => 'quote',
                        'related_id'   => $quote['id'],
                        'user_id'      => 0,
                    ]);
                    if ($sent) {
                        $pdo->prepare("UPDATE quotes SET reminder_sent_at = NOW() WHERE id = ?")
                            ->execute([$quote['id']]);
                        error_log("[quote_followup] Sent to " . $cust['email'] . " for " . $quote['quote_no']);
                    } else {
                        error_log("[quote_followup] Failed to send to " . $cust['email'] . " for " . $quote['quote_no']);
                    }
                }
            } catch (Throwable $e) {
                error_log("[quote_followup] Send error for " . $quote['quote_no'] . ": " . $e->getMessage());
            }
        }
    }
} catch (Throwable $e) {
    cronTrackFailure("[email_sla_queue] Quote follow-up reminder fatal error: " . $e->getMessage());
}

// === 4. Kuyruktaki SLA e-postalarını gönder ===
try {
    $queuedStmt = $pdo->prepare("SELECT id, to_emails, subject, body FROM mail_outbox WHERE status = 'queued' AND context = 'itsm' ORDER BY created_at ASC LIMIT 10");
    $queuedStmt->execute();
    $queuedEmails = $queuedStmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($queuedEmails as $qe) {
        try {
            $sent = sendMailWithSettings($pdo, [
                'to'              => $qe['to_emails'],
                'subject'         => $qe['subject'],
                'body'            => $qe['body'],
                'context'         => 'itsm',
                'related_type'    => 'ticket',
                'related_id'      => 0,
                'user_id'         => 0,
                'resend_outbox_id' => (int)$qe['id'],
            ]);
            error_log("[sla_email_queue] " . ($sent ? 'Sent' : 'Failed') . " queued SLA email id=" . $qe['id']);
        } catch (Throwable $e) {
            error_log("[sla_email_queue] Error sending queued SLA email id=" . $qe['id'] . ": " . $e->getMessage());
        }
    }
} catch (Throwable $e) {
    cronTrackFailure("[email_sla_queue] SLA email queue processing fatal error: " . $e->getMessage());
}

// === 5. SLA uyarı ve ihlal tespiti ===
try {
    itsmMarkSlaWarnings();
    error_log("[email_sla_queue] SLA warning check completed");
} catch (Throwable $e) {
    cronTrackFailure("[email_sla_queue] SLA warning check fatal error: " . $e->getMessage());
}
try {
    itsmMarkBreaches();
    error_log("[email_sla_queue] SLA breach check completed");
} catch (Throwable $e) {
    cronTrackFailure("[email_sla_queue] SLA breach check fatal error: " . $e->getMessage());
}

// === 6. SLA ihlal e-postalarını gönder (breach tespitinden sonra kuyruğa alınanlar) ===
try {
    if ($dryRun) {
        error_log("[sla_breach_email] DRY RUN: Would send queued SLA breach emails");
    } else {
        $breachStmt = $pdo->prepare("SELECT id, to_emails, subject, body FROM mail_outbox WHERE status = 'queued' AND context = 'itsm' ORDER BY created_at ASC LIMIT 10");
        $breachStmt->execute();
        $breachEmails = $breachStmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($breachEmails as $be) {
            try {
                $sent = sendMailWithSettings($pdo, [
                    'to'              => $be['to_emails'],
                    'subject'         => $be['subject'],
                    'body'            => $be['body'],
                    'context'         => 'itsm',
                    'related_type'    => 'ticket',
                    'related_id'      => 0,
                    'user_id'         => 0,
                    'resend_outbox_id' => (int)$be['id'],
                ]);
                if ($sent) {
                    cronTrackSuccess();
                    error_log("[sla_breach_email] Sent queued SLA breach email id=" . $be['id']);
                } else {
                    cronTrackFailure("[sla_breach_email] Failed to send queued SLA breach email id=" . $be['id']);
                }
            } catch (Throwable $e) {
                cronTrackFailure("[sla_breach_email] Error sending queued SLA breach email id=" . $be['id'] . ": " . $e->getMessage());
            }
        }
    }
} catch (Throwable $e) {
    cronTrackFailure("[email_sla_queue] SLA breach email send fatal error: " . $e->getMessage());
}

// Write status file for cron monitoring
$cronStatus['finished_at'] = date('Y-m-d H:i:s');
$statusPath = __DIR__ . '/cron_status.json';
file_put_contents($statusPath, json_encode($cronStatus, JSON_PRETTY_PRINT));

// Return non-zero exit code on failure
if ($cronStatus['fail_count'] > 0) {
    error_log("[email_sla_queue] Cron completed with " . $cronStatus['fail_count'] . " error(s)");
    exit(1);
}

error_log("[email_sla_queue] Cron completed successfully\n");
exit(0);