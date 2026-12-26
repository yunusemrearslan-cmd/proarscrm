<?php
/**
 * Proars CRM - Teklif Durum Güncelleme
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(BASE_URL . 'modules/quotes/index.php');
}

if (!validateCSRFToken()) {
    setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
    redirect(BASE_URL . 'modules/quotes/index.php');
}

$id = intval($_POST['id'] ?? 0);
$status = $_POST['status'] ?? '';

if ($id <= 0 || !array_key_exists($status, QUOTE_STATUSES)) {
    setFlashMessage('Geçersiz işlem.', 'danger');
    redirect(BASE_URL . 'modules/quotes/index.php');
}

$pdo = getDBConnection();
$stmt = $pdo->prepare('SELECT quote_no, status FROM quotes WHERE id = ? AND deleted_at IS NULL LIMIT 1');
$stmt->execute([$id]);
$quoteRow = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$quoteRow) {
    setFlashMessage('Teklif bulunamadı veya silinmiş.', 'danger');
    redirect(BASE_URL . 'modules/quotes/index.php');
}

$stmt = $pdo->prepare("UPDATE quotes SET status = ? WHERE id = ? AND deleted_at IS NULL");
$stmt->execute([$status, $id]);
auditLog('crm.quotes', 'quotes', $id, 'status_change', ['from' => $quoteRow['status'], 'to' => $status]);

// Portal kullanıcılarına e-posta bildirimi (teklif onaylandığında)
if ($status === 'approved') {
    require_once INCLUDES_PATH . 'mailer.php';
    $custStmt = $pdo->prepare('SELECT customer_id FROM quotes WHERE id = ? LIMIT 1');
    $custStmt->execute([$id]);
    $customerId = (int)$custStmt->fetchColumn();
    if ($customerId > 0) {
        $puStmt = $pdo->prepare('SELECT email, full_name FROM portal_users WHERE customer_id = ? AND is_active = 1');
        $puStmt->execute([$customerId]);
        foreach ($puStmt->fetchAll(PDO::FETCH_ASSOC) as $pu) {
            $email = trim((string)($pu['email'] ?? ''));
            if ($email === '') continue;
            $name = trim((string)($pu['full_name'] ?? ''));
            $subject = 'Teklifiniz onaylandı: ' . $quoteRow['quote_no'];
            $body = '<p>Sayın ' . htmlspecialchars($name) . ',</p>'
                . '<p><strong>' . htmlspecialchars($quoteRow['quote_no']) . '</strong> numaralı teklifiniz onaylandı.</p>'
                . '<p>Detaylar için portalınıza giriş yapabilirsiniz.</p>';
            sendMailWithSettings($pdo, [
                'to' => $email,
                'subject' => $subject,
                'body' => $body,
                'context' => 'quote',
                'related_type' => 'quote',
                'related_id' => $id,
            ]);
        }
    }
}

if ($quoteRow) {
    require_once INCLUDES_PATH . 'integrations.php';
    integrationDispatch('quote.status_changed', [
        'quote_no' => $quoteRow['quote_no'],
        'eski' => QUOTE_STATUSES[$quoteRow['status']]['label'] ?? $quoteRow['status'],
        'yeni' => QUOTE_STATUSES[$status]['label'] ?? $status,
    ]);
}

$label = QUOTE_STATUSES[$status]['label'];
setFlashMessage("Teklif durumu \"$label\" olarak güncellendi.", 'success');
redirect(BASE_URL . 'modules/quotes/view.php?id=' . $id);
