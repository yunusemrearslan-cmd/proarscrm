<?php
/**
 * Proars CRM - Satın Talep'e Tedarikçi E-postası Gönder
 *
 * form.php bu dosyaya POST yollar: id (PO no), to_email (tedarikçi e-postası).
 * Gönderim öncesi: supplier_email boşsa mailing yapmadan uyarı kaydedilir.
 * Gönderim yapılıyorsa: sendMailWithSettings ile mail_outbox'a kaydedilir.
 */

require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
requireModuleAccess('crm.purchase', 'manage');
require_once INCLUDES_PATH . 'mailer.php';

$pdo = getDBConnection();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(BASE_URL . 'modules/purchase/index.php');
}

// PO ID'si
$poId = intval($_POST['id'] ?? 0);
if ($poId <= 0) {
    die('Geçersiz PO ID.');
}

if (!validateCSRFToken()) {
    setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
    redirect(BASE_URL . 'modules/purchase/form.php?id=' . $poId . '&action=edit');
}

// PO verilerini yükle
$stmt = $pdo->prepare('SELECT * FROM purchase_orders WHERE id = ?');
$stmt->execute([$poId]);
$po = $stmt->fetch();
if (!$po) {
    die('PO bulunamadı.');
}

// Tedarikçi e-posta adresi (PO kaydı ve form input'ından)
$supplierEmail = trim($_POST['to_email'] ?? ($po['supplier_email'] ?? ''));

// UYARI: Eğer supplier_email boşsa, mailing yapmadan uyarı logla ve outbox'a 'skipped' kaydı oluştur
if ($supplierEmail === '') {
    $subject = 'PO Gönderimi - ' . $po['po_no'];
    $body = '<p>Sipariş ' . e($po['po_no']) . ' için tedarikçi e-posta adresi belirtilmemiş.</p>' .
            '<p>Gönderim iptal edildi. Lütfen PO düzenle sayfasından tedarikçi e-postasını giriniz.</p>';

    // Uyarıyı error_log'a kaydet
    error_log('[send_po] Uyarı: PO #' . $poId . ' ('.$po['po_no'].') için supplier_email boş, mailing atlandı.');

    // mail_outbox'a 'skipped' kaydı oluştur (audit trails için)
    try {
        $stmt = $pdo->prepare("INSERT INTO mail_outbox
            (to_emails, cc_emails, subject, body, status, error_message, context, related_type, related_id, user_id, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())");
        $stmt->execute([
            mb_substr($supplierEmail, 0, 1000),
            null,
            mb_substr($subject, 0, 255),
            $body,
            'skipped',
            'Supplier email address is missing for PO ' . $po['po_no'],
            'po_send',
            'purchase_order',
            $poId,
            (int)($_SESSION['user_id'] ?? 0),
        ]);
    } catch (Throwable $e) {
        error_log('[send_po] mail_outbox kaydı yazılamadı: ' . $e->getMessage());
    }

    // Kullanıcıya uyarı ver ve formu tekrar göster
    $_SESSION['flash_message'] = ['type' => 'warning', 'text' => 'Tedarikçi e-posta adresi belirtilmemiş, e-posta gönderilmedi.'];
    $_SESSION['flash_keep'] = true;
    header('Location: ' . BASE_URL . 'modules/purchase/form.php?id=' . $poId . '&action=edit');
    exit;
}

// E-posta varsa, sendMailWithSettings ile gönder
$subject = 'Sipariş Onayı - ' . $po['po_no'];
$currency = (string)($po['currency'] ?? 'TRY');
$amount = number_format((float)($po['grand_total'] ?? 0), 2, ',', '.') . ' ' . $currency;

$htmlBody = '<h3>Sipariş Bilgileri</h3>'.
    '<p><strong>Sipariş:</strong> ' . e($po['po_no']) . '</p>'.
    '<p><strong>Tedarikçi:</strong> ' . e((string)($po['supplier_name'] ?? '-')) . '</p>'.
    '<p><strong>Tutar:</strong> ' . e($amount) . '</p>'.
    '<p><strong>Durum:</strong> ' . e($po['status'] ?? '') . '</p>'.
    '<p><a href="'. BASE_URL . 'modules/purchase/form.php?id=' . $poId . '" style="display:inline-block;padding:10px 22px;background:#2563eb;color:#fff;text-decoration:none;border-radius:8px;">'
    . 'PO Sayfasına Git</a></p>';

// SMTP varsa gönder, yoksa atla
$smtpHost = $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'smtp_host'")->fetchColumn() ?? '';
if ($smtpHost !== '') {
    $ok = sendMailWithSettings($pdo, [
        'to'       => [$supplierEmail],
        'subject'  => $subject,
        'body'     => $htmlBody,
        'alt_body' => 'Sipariş Bilgileri - ' . $po['po_no'] . '. Toplam: ' . $amount . '. Detaylar için PO sayfasına gidin.',
        'context'  => 'po_send',
        'related_type' => 'purchase_order',
        'related_id'   => $poId,
    ]);

    if ($ok) {
        $_SESSION['flash_message'] = ['type' => 'success', 'text' => 'E-posta başarıyla gönderildi.'];
    } else {
        $_SESSION['flash_message'] = ['type' => 'danger', 'text' => 'E-posta gönderilirken hata oluştu.'];
    }
} else {
    // SMTP konfigürsüz: henüz gönderme yapma, outbox'a skipped kaydı ama uyarı ver
    error_log('[send_po] SMTP konfigürsüz, PO #' . $poId . ' için mailing atlandı.');

    try {
        $stmt = $pdo->prepare("INSERT INTO mail_outbox
            (to_emails, cc_emails, subject, body, status, error_message, context, related_type, related_id, user_id, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())");
        $stmt->execute([
            mb_substr($supplierEmail, 0, 1000),
            null,
            mb_substr($subject, 0, 255),
            $htmlBody,
            'skipped',
            'SMTP configuration not found',
            'po_send',
            'purchase_order',
            $poId,
            (int)($_SESSION['user_id'] ?? 0),
        ]);
    } catch (Throwable $e) {
        error_log('[send_po] mail_outbox kaydı yazılamadı: ' . $e->getMessage());
    }

    $_SESSION['flash_message'] = ['type' => 'warning', 'text' => 'SMTP yapılandırması bulunamadı, e-posta gönderilemedi.'];
}

// Sayfaya geri yönlendir
header('Location: ' . BASE_URL . 'modules/purchase/form.php?id=' . $poId . '&action=edit');
exit;