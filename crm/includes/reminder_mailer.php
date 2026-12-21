<?php
/**
 * Proars CRM - Süresi Geçen Bekleyen Tekliflere Otomatik Hatırlatma Maili
 *
 * Kullanıcı sisteme her giriş yaptığında bir kez çağrılır (bkz. index.php).
 * Durumu "pending" ve geçerlilik tarihi geçmiş, daha önce hatırlatma
 * gönderilmemiş teklifler için; teklif daha önce en az bir kez başarıyla
 * mail ile gönderilmişse (quote_email_logs), teklif PDF'i ve varsa bağlı
 * belgeleriyle birlikte bir hatırlatma maili gönderir.
 */

use PHPMailer\PHPMailer\PHPMailer;
use Dompdf\Dompdf;
use Dompdf\Options;

// Ortak gönderim yolu (mail_outbox kaydı dahil).
require_once __DIR__ . '/mailer.php';
require_once INCLUDES_PATH . 'functions.php';

function sendOverdueQuoteReminders(PDO $pdo): void
{
    if (!class_exists(PHPMailer::class) || !class_exists(Dompdf::class)) {
        return;
    }

    $settings = getSettings();
    $smtp_host = $settings['smtp_host'] ?? '';
    $smtp_port = intval($settings['smtp_port'] ?? 587);
    $smtp_username = $settings['smtp_username'] ?? '';
    $smtp_password = mailSmtpPassword((string)($settings['smtp_password'] ?? ''));
    $smtp_encryption = $settings['smtp_encryption'] ?? '';
    $mail_from_email = $settings['mail_from_email'] ?? $smtp_username;
    $mail_from_name = $settings['mail_from_name'] ?? ($settings['company_name'] ?? APP_NAME);
    $mail_signature = $settings['mail_signature'] ?? '';

    if (empty($smtp_host) || empty($smtp_username) || empty($smtp_password)) {
        return;
    }

    $stmt = $pdo->query("SELECT q.id FROM quotes q
                          WHERE q.status = 'pending'
                            AND q.deleted_at IS NULL
                            AND q.validity_date IS NOT NULL
                            AND q.validity_date < CURDATE()
                            AND q.reminder_sent_at IS NULL");
    $candidateIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

    foreach ($candidateIds as $quoteId) {
        try {
            sendSingleQuoteReminder(
                $pdo, (int)$quoteId, $settings,
                $smtp_host, $smtp_port, $smtp_username, $smtp_password, $smtp_encryption,
                $mail_from_email, $mail_from_name, $mail_signature
            );
        } catch (\Throwable $e) {
            // Bir teklifteki hata diğerlerinin gönderilmesini engellemesin
        }
    }
}

function sendSingleQuoteReminder(
    PDO $pdo, int $quote_id, array $settings,
    string $smtp_host, int $smtp_port, string $smtp_username, string $smtp_password, string $smtp_encryption,
    string $mail_from_email, string $mail_from_name, string $mail_signature
): void {
    // İlk başarılı gönderim tarihi olmayan (hiç mail atılmamış) tekliflere hatırlatma atılmaz
    $stmt = $pdo->prepare("SELECT MIN(created_at) FROM quote_email_logs WHERE quote_id = ? AND status = 'success'");
    $stmt->execute([$quote_id]);
    $firstSentRaw = $stmt->fetchColumn();
    if (!$firstSentRaw) {
        return;
    }

    // ------------------------------------------------------------------
    // 1. PDF OLUŞTURMA İŞLEMİ (ortak şablon: includes/quote_pdf.php)
    // ------------------------------------------------------------------
    if (!function_exists('buildQuotePdf')) {
        require_once INCLUDES_PATH . 'quote_pdf.php';
    }

    $pdfData = getQuotePdfData($pdo, $quote_id);
    if (!$pdfData) {
        return;
    }
    $quote = $pdfData['quote'];

    if (empty($quote['email'])) {
        return;
    }

    $quoteDocuments = $pdfData['quoteDocuments'];
    $pdfOutput = buildQuotePdf($pdfData, 'teklif');
    $pdfFileName = "Teklif_" . $quote['quote_no'] . ".pdf";

    // ------------------------------------------------------------------
    // 2. HATIRLATMA MAİLİ METNİ
    // ------------------------------------------------------------------
    $customerName = getCustomerDisplayName($quote);
    $firstSentDate = formatDate($firstSentRaw);
    $validityDateFormatted = formatDate($quote['validity_date']);
    $subject = $quote['quote_no'] . ' Numaralı Teklifimiz Hakkında Hatırlatma';

    $bodyText = "Sayın {$customerName},\n\n"
        . "{$quote['quote_no']} numaralı teklifimizi {$firstSentDate} tarihinde tarafınıza iletmiştik. Teklifimizin geçerlilik süresi {$validityDateFormatted} tarihi itibarıyla sona ermiş bulunmaktadır. Teklifimizi, kolayca ulaşabilmeniz için ekte tekrar gönderiyoruz.\n\n"
        . "Söz konusu teklifimizle ilgili değerlendirmenizi öğrenmek isteriz. Teklifimizi kabul ediyor musunuz, yoksa uygun bulmadığınız bir husus mu var? Olumlu ya da olumsuz görüşünüzü bizimle paylaşmanızı rica ederiz. Güncel şartlarla yeni bir teklif hazırlamamızı isterseniz de memnuniyetle yardımcı oluruz.\n\n"
        . "İlginiz için teşekkür eder, iyi çalışmalar dileriz.";

    // ------------------------------------------------------------------
    // 3. MAİL GÖNDERME İŞLEMİ
    // ------------------------------------------------------------------
    $toEmail = $quote['email'];

    $attachments = [['data' => $pdfOutput, 'name' => $pdfFileName]];
    foreach ($quoteDocuments as $doc) {
        $docBytes = documentReadBytes($doc['file_name']);
        if ($docBytes !== false) {
            $docExtension = pathinfo($doc['file_name'], PATHINFO_EXTENSION);
            $attachments[] = ['data' => $docBytes, 'name' => $doc['title'] . '.' . $docExtension];
        }
    }

    $htmlBody = nl2br(e($bodyText));

    $sent = sendMailWithSettings($pdo, [
        'to'           => $toEmail,
        'subject'      => $subject,
        'body'         => $htmlBody,
        'alt_body'     => $bodyText,
        'reply_to'     => ['email' => $mail_from_email, 'name' => $mail_from_name],
        'attachments'  => $attachments,
        'context'      => 'quote_reminder',
        'related_type' => 'quote',
        'related_id'   => $quote_id,
        'account_id'   => mailResolveDefaultAccountId($pdo),
    ]);

    $logStmt = $pdo->prepare("INSERT INTO quote_email_logs
        (quote_id, user_id, to_emails, cc_emails, subject, status, error_message)
        VALUES (?, ?, ?, ?, ?, ?, ?)");

    if ($sent) {
        $pdo->prepare("UPDATE quotes SET reminder_sent_at = NOW() WHERE id = ?")->execute([$quote_id]);
        $logStmt->execute([$quote_id, $_SESSION['user_id'] ?? null, $toEmail, '', $subject, 'success', null]);
    } else {
        $logStmt->execute([
            $quote_id, $_SESSION['user_id'] ?? null, $toEmail, '', $subject, 'error', mailLastError(),
        ]);
    }
}

// ------------------------------------------------------------------
// NEW: Contract expiry reminder (runs same as quote reminders)
// ------------------------------------------------------------------

function sendContractExpiryReminders(PDO $pdo): void
{
    if (!class_exists(PHPMailer::class) || !class_exists(Dompdf::class)) {
        return;
    }

    $settings = getSettings();
    $smtp_host = $settings['smtp_host'] ?? '';
    $smtp_port = intval($settings['smtp_port'] ?? 587);
    $smtp_username = $settings['smtp_username'] ?? '';
    $smtp_password = mailSmtpPassword((string)($settings['smtp_password'] ?? ''));
    $smtp_encryption = $settings['smtp_encryption'] ?? '';
    $mail_from_email = $settings['mail_from_email'] ?? $smtp_username;
    $mail_from_name = $settings['mail_from_name'] ?? ($settings['company_name'] ?? APP_NAME);
    $mail_signature = $settings['mail_signature'] ?? '';

    if (empty($smtp_host) || empty($smtp_username) || empty($smtp_password)) {
        return;
    }

    // Aktif sözleşmelerde bitiş tarihi geçmiş ve hatırlatma gönderilmemiş olanlar
    $stmt = $pdo->query("SELECT c.id, c.contract_no, c.customer_id, c.title, c.end_date, c.amount, c.currency, co.email, co.company_name, co.first_name, co.last_name
                         FROM contracts c
                         JOIN customers co ON c.customer_id = co.id
                         WHERE c.status = 'active'
                           AND c.end_date IS NOT NULL
                           AND c.end_date < CURDATE()
                           AND c.reminder_sent_at IS NULL");
    $candidateIds = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($candidateIds as $row) {
        try {
            sendSingleContractReminder(
                $pdo, (int)$row['id'], $row,
                $settings, $smtp_host, $smtp_port, $smtp_username, $smtp_password, $smtp_encryption,
                $mail_from_email, $mail_from_name, $mail_signature
            );
        } catch (\Throwable $e) {
            // Bir sözleşmedeki hata diğerlerinin gönderilmesini engellemesin
        }
    }
}

function sendSingleContractReminder(
    PDO $pdo, int $contract_id, array $contract,
    array $settings, string $smtp_host, int $smtp_port, string $smtp_username, string $smtp_password, string $smtp_encryption,
    string $mail_from_email, string $mail_from_name, string $mail_signature
): void {
    // Henüz başarılı hatırlatma gönderilmemişlere gönder (reminder_sent_at NULL)
    // Sözleşme eksik/iptal edilmişse gönderme

    $customerName = ($contract['last_name'] ? $contract['last_name'] . ' ' : '') . $contract['first_name'];
    $endDateFormatted = formatDate($contract['end_date']);
    $subject = $contract['contract_no'] . ' Numaralı Sözleşmeniz Hakkında Hatırlatma';

    $bodyText = "Sayın {$customerName},\n\n"
        . "{$contract['contract_no']} numaralı sözleşmenizi {$endDateFormatted} tarihinde tarafımıza iletmiştik. Sözleşmenizin son kullanma tarihi {$endDateFormatted} tarihi itibariyle geçmiş bulunmaktadadır. Sözleşme copy'sını tekrar göndermek için ekte tekrar göndermiyoruz.\n\n"
        . "Sözleşmeyi değerlendirmenizi isteriz. Sözleşmeyi uzatmak istiyor musunuz, yoksa uygun bulmadığınız bir husus mu var? Olumlu ya da olumsuz görüşünüzü bizimle paylaşmanızı rica ederiz. Güncel şartlarla yeni bir sözleşme hazırlamamızı isterseniz de memnuniyetle yardımcı oluruz.\n\n"
        . "İlginiz için teşekkür eder, iyi çalışmalar dileriz.";

    $toEmail = $contract['email'];

    $attachments = [];
    // Sözleşme PDF'si için buildContractPdf gerekirse require_once ekleyebiliriz
    // Şimdilik ek dosya eklenmeden mail gönderiliyor

    $htmlBody = nl2br(e($bodyText));

    $sent = sendMailWithSettings($pdo, [
        'to'           => $toEmail,
        'subject'      => $subject,
        'body'         => $htmlBody,
        'alt_body'     => $bodyText,
        'reply_to'     => ['email' => $mail_from_email, 'name' => $mail_from_name],
        'attachments'  => $attachments,
        'context'      => 'contract_reminder',
        'related_type' => 'contract',
        'related_id'   => $contract_id,
        'account_id'   => mailResolveDefaultAccountId($pdo),
    ]);

    // Hatırlatma gönderildiyne database'i güncelle
    if ($sent) {
        $pdo->prepare("UPDATE contracts SET reminder_sent_at = NOW() WHERE id = ?")->execute([$contract_id]);
        $pdo->prepare("INSERT INTO quote_email_logs
            (quote_id, user_id, to_emails, cc_emails, subject, status, error_message)
            VALUES (?, ?, ?, ?, ?, ?, ?)")
            ->execute([NULL, $_SESSION['user_id'] ?? null, $toEmail, '', $subject, 'success', null]);
    } else {
        $pdo->prepare("INSERT INTO quote_email_logs
            (quote_id, user_id, to_emails, cc_emails, subject, status, error_message)
            VALUES (?, ?, ?, ?, ?, ?, ?)")
            ->execute([NULL, $_SESSION['user_id'] ?? null, $toEmail, '', $subject, 'error', mailLastError()]);
    }
}
