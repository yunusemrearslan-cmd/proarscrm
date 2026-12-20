<?php
/**
 * Proars CRM - Invoice payment release endpoint.
 *
 * POST only with CSRF token:
 *   action=release           -> runs three-way match + duplicate check,
 *                               releases when clear, otherwise creates a
 *                               manager exception request
 *   action=approve_exception -> manager/admin approves and releases payment
 *   action=reject_exception  -> manager/admin rejects exception
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
requireModuleAccess('crm.purchase', 'manage');
require_once INCLUDES_PATH . 'invoice_controls.php';

$pdo = getDBConnection();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Bu işlem yalnızca POST ile yapılabilir.');
}

$invoiceId = (int)($_POST['invoice_id'] ?? 0);
$backUrl = $invoiceId > 0
    ? BASE_URL . 'modules/invoices/view.php?id=' . $invoiceId
    : BASE_URL . 'modules/purchase/index.php';

if (!validateCSRFToken()) {
    setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
    redirect($backUrl);
}

$userId = (int)($_SESSION['user_id'] ?? 0);
$role = (string)($_SESSION['user_role'] ?? $_SESSION['role'] ?? 'user');
$action = strtolower(trim((string)($_POST['action'] ?? 'release')));
$note = trim((string)($_POST['note'] ?? ''));

if ($action === 'release') {
    if ($invoiceId <= 0) {
        setFlashMessage('Geçersiz fatura.', 'danger');
        redirect($backUrl);
    }
    $result = invoiceReleasePayment($pdo, $invoiceId, $userId, $role, $note);
    if (!empty($result['ok'])) {
        setFlashMessage($result['message'] ?? 'Ödeme serbest bırakıldı.', 'success');
    } elseif (!empty($result['requires_approval'])) {
        setFlashMessage($result['error'] ?? 'Yönetici onayı gerekiyor.', 'warning');
    } else {
        setFlashMessage($result['error'] ?? 'Ödeme serbest bırakılamadı.', 'danger');
    }
    redirect($backUrl);
}

if (in_array($action, ['approve_exception', 'reject_exception'], true)) {
    $exceptionId = (int)($_POST['exception_id'] ?? 0);
    $decision = $action === 'approve_exception' ? 'approve' : 'reject';
    $result = invoiceExceptionReview($pdo, $exceptionId, $userId, $role, $decision, $note);
    if (!empty($result['ok'])) {
        setFlashMessage($result['message'] ?? 'İstisna işlemi tamamlandı.', 'success');
        if (!empty($result['invoice_id'])) {
            $backUrl = BASE_URL . 'modules/invoices/view.php?id=' . (int)$result['invoice_id'];
        }
    } else {
        setFlashMessage($result['error'] ?? 'İstisna işlemi tamamlanamadı.', 'danger');
    }
    redirect($backUrl);
}

setFlashMessage('Geçersiz işlem.', 'danger');
redirect($backUrl);
