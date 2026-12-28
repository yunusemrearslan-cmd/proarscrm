<?php
/**
 * Proars CRM - Sözleşme Kaydetme / Yenileme / İptal / Silme
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
requirePostModuleAccess('crm.contracts', BASE_URL . 'modules/contracts/index.php', 'manage');
require_once INCLUDES_PATH . 'audit.php';

require_once INCLUDES_PATH . 'contracts.php';
require_once INCLUDES_PATH . 'notifications.php';

$pdo = getDBConnection();
$action = $_POST['action'] ?? 'save';
$id = intval($_POST['id'] ?? 0);
$listUrl = BASE_URL . 'modules/contracts/index.php';

$loadContract = static function (PDO $pdo, int $id): ?array {
    $stmt = $pdo->prepare('SELECT * FROM contracts WHERE id = ?');
    $stmt->execute([$id]);

    return $stmt->fetch() ?: null;
};

$userName = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? '');

// ---------- Yenileme ----------
if ($action === 'renew') {
    $contract = $loadContract($pdo, $id);
    if (!$contract) {
        setFlashMessage('Sözleşme bulunamadı.', 'danger');
        redirect($listUrl);
    }

    $result = renewContract(
        $pdo,
        $contract,
        $_POST['end_date'] ?? null,
        isset($_POST['amount']) && $_POST['amount'] !== '' ? (float)$_POST['amount'] : null,
        (int)($_SESSION['user_id'] ?? 0),
        $userName
    );

    if (!$result['ok']) {
        setFlashMessage($result['error'], 'danger');
        redirect(BASE_URL . 'modules/contracts/form.php?id=' . $id . '&renew=1');
    }

    if (function_exists('resolveNotifications')) {
        resolveNotifications($pdo, 'contract', $id);
    }
    setFlashMessage('Sözleşme yenilendi: yeni dönem ' . date('d.m.Y', strtotime($result['start_date'])) . ' – ' . date('d.m.Y', strtotime($result['end_date'])) . '.', 'success');
    redirect($listUrl);
}

// ---------- İptal ----------
if ($action === 'cancel') {
    $contract = $loadContract($pdo, $id);
    if (!$contract) {
        setFlashMessage('Sözleşme bulunamadı.', 'danger');
        redirect($listUrl);
    }

    $pdo->prepare("UPDATE contracts SET status = 'cancelled', updated_at = NOW() WHERE id = ?")->execute([$id]);
    if (function_exists('resolveNotifications')) {
        resolveNotifications($pdo, 'contract', $id);
    }
    setFlashMessage($contract['contract_no'] . ' iptal edildi.', 'success');
    redirect($listUrl);
}

// ---------- Silme ----------
if ($action === 'delete') {
    $contract = $loadContract($pdo, $id);
    if (!$contract) {
        setFlashMessage('Sözleşme bulunamadı.', 'danger');
        redirect($listUrl);
    }

    // Audit history is intentionally kept when a contract is deleted.
    if (function_exists('resolveNotifications')) {
        resolveNotifications($pdo, 'contract', $id);
    }
    $pdo->prepare('DELETE FROM contracts WHERE id = ?')->execute([$id]);
    setFlashMessage($contract['contract_no'] . ' silindi.', 'success');
    redirect($listUrl);
}

// ---------- Kaydet (yeni / düzenle) ----------
$contractNo = trim($_POST['contract_no'] ?? '');
$customerId = intval($_POST['customer_id'] ?? 0);
$title = trim($_POST['title'] ?? '');
$type = $_POST['contract_type'] ?? 'hizmet';
$startDate = $_POST['start_date'] ?? '';
$endDate = $_POST['end_date'] ?? '';
$renewalMonths = max(1, min(120, intval($_POST['renewal_months'] ?? 12)));
$amount = max(0, (float)($_POST['amount'] ?? 0));
$currency = in_array($_POST['currency'] ?? '', ['TRY', 'USD', 'EUR'], true) ? $_POST['currency'] : 'TRY';
$autoRenew = isset($_POST['auto_renew']) ? 1 : 0;
$notes = trim($_POST['notes'] ?? '');

$backUrl = BASE_URL . 'modules/contracts/form.php' . ($id > 0 ? '?id=' . $id : '');

if ($contractNo === '') {
    $contractNo = nextContractNo($pdo);
}
if (!array_key_exists($type, contractTypeLabels())) {
    $type = 'hizmet';
}
if ($customerId <= 0 || $title === '') {
    setFlashMessage('Müşteri ve başlık zorunludur.', 'danger');
    redirect($backUrl);
}
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
    setFlashMessage('Başlangıç ve bitiş tarihleri geçerli olmalıdır.', 'danger');
    redirect($backUrl);
}
if ($endDate <= $startDate) {
    setFlashMessage('Bitiş tarihi başlangıçtan sonra olmalıdır.', 'danger');
    redirect($backUrl);
}

$stmt = $pdo->prepare('SELECT id FROM contracts WHERE contract_no = ? AND id <> ?');
$stmt->execute([$contractNo, $id]);
if ($stmt->fetchColumn()) {
    setFlashMessage('Bu sözleşme numarası zaten kullanımda.', 'danger');
    redirect($backUrl);
}

if ($id > 0) {
    $pdo->prepare('UPDATE contracts SET contract_no = ?, customer_id = ?, title = ?, contract_type = ?, start_date = ?,
                                          end_date = ?, renewal_months = ?, amount = ?, currency = ?, auto_renew = ?,
                                          notes = ?, updated_at = NOW()
                   WHERE id = ?')
        ->execute([$contractNo, $customerId, $title, $type, $startDate, $endDate, $renewalMonths, $amount, $currency, $autoRenew, $notes, $id]);
    auditLog('crm.contracts', 'contracts', $id, 'update',
        ['contract_no' => $contractNo, 'customer_id' => $customerId, 'title' => $title],
        null,
        (int)($_SESSION['user_id'] ?? 0));
    notify('contract.updated', ['id' => $id, 'contract_no' => $contractNo], []);
    setFlashMessage('Sözleşme güncellendi.', 'success');
} else {
    $pdo->prepare('INSERT INTO contracts (contract_no, customer_id, title, contract_type, start_date, end_date,
                                          renewal_months, amount, currency, auto_renew, status, notes, created_by, created_at)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'active\', ?, ?, NOW())')
        ->execute([$contractNo, $customerId, $title, $type, $startDate, $endDate, $renewalMonths, $amount, $currency, $autoRenew, $notes, (int)($_SESSION['user_id'] ?? 0)]);
    $newId = (int)$pdo->lastInsertId();
    auditLog('crm.contracts', 'contracts', $newId, 'create',
        ['contract_no' => $contractNo, 'customer_id' => $customerId, 'title' => $title, 'status' => 'active'],
        null,
        (int)($_SESSION['user_id'] ?? 0));
    notify('contract.created', ['id' => $newId, 'contract_no' => $contractNo], []);
    setFlashMessage('Sözleşme oluşturuldu.', 'success');
}

redirect($listUrl);
