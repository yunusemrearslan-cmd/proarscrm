<?php
/**
 * Proars CRM - Müşteri Kaydetme Handler
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';

$result = saveRecord('crm.customers', BASE_URL . 'modules/customers/index.php', 'manage', 'customers', function () {
    $pdo = getDBConnection();
$id = intval($_POST['id'] ?? 0);
$type = $_POST['customer_type'] ?? 'corporate';

$data = [
    'customer_type'  => $type,
    'company_name'   => $type === 'corporate' ? trim($_POST['company_name'] ?? '') : null,
    'tax_office'     => $type === 'corporate' ? trim($_POST['tax_office'] ?? '') : null,
    'tax_no'         => $type === 'corporate' ? trim($_POST['tax_no'] ?? '') : null,
    'first_name'     => $type === 'individual' ? trim($_POST['first_name'] ?? '') : null,
    'last_name'      => $type === 'individual' ? trim($_POST['last_name'] ?? '') : null,
    'tc_no'          => $type === 'individual' ? trim($_POST['tc_no'] ?? '') : null,
    'address'        => trim($_POST['address'] ?? ''),
    'city'           => trim($_POST['city'] ?? ''),
    'district'       => trim($_POST['district'] ?? ''),
    'phone'          => trim($_POST['phone'] ?? ''),
    'email'          => trim($_POST['email'] ?? ''),
    'notes'          => trim($_POST['notes'] ?? '')
];

// Doğrulama
if ($type === 'corporate' && empty($data['company_name'])) {
    setFlashMessage('Firma ünvanı gereklidir.', 'danger');
    redirect(BASE_URL . 'modules/customers/form.php' . ($id ? '?id=' . $id : ''));
}
if ($type === 'individual' && (empty($data['first_name']) || empty($data['last_name']))) {
    setFlashMessage('Ad ve soyad gereklidir.', 'danger');
    redirect(BASE_URL . 'modules/customers/form.php' . ($id ? '?id=' . $id : ''));
}

$wasUpdate = $id > 0;

// Fetch old values for audit log
$oldValues = null;
if ($wasUpdate) {
    $oldStmt = $pdo->prepare('SELECT * FROM customers WHERE id = ? AND deleted_at IS NULL');
    $oldStmt->execute([$id]);
    $oldValues = $oldStmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

try {
    $pdo->beginTransaction();

if ($id > 0) {
    $fields = [];
    $values = [];
    foreach ($data as $key => $val) {
        $fields[] = "$key = ?";
        $values[] = $val;
    }
    $values[] = $id;
    $stmt = $pdo->prepare("UPDATE customers SET " . implode(', ', $fields) . " WHERE id = ?");
    $stmt->execute($values);
} else {
    $columns = implode(', ', array_keys($data));
    $placeholders = implode(', ', array_fill(0, count($data), '?'));
    $stmt = $pdo->prepare("INSERT INTO customers ($columns) VALUES ($placeholders)");
    $stmt->execute(array_values($data));
    $id = $pdo->lastInsertId();
}

// Yetkili Kişileri Kaydet
// Önce mevcutları sil
$stmtDeleteContacts = $pdo->prepare("DELETE FROM customer_contacts WHERE customer_id = ?");
$stmtDeleteContacts->execute([$id]);

// Yenileri ekle
if (isset($_POST['contacts']) && is_array($_POST['contacts']) && isset($_POST['contacts']['name_surname'])) {
    $names = $_POST['contacts']['name_surname'];
    $titles = $_POST['contacts']['title'] ?? [];
    $emails = $_POST['contacts']['email'] ?? [];
    $phones = $_POST['contacts']['phone'] ?? [];
    $uids = $_POST['contacts']['uid'] ?? [];
    $primaryUid = $_POST['primary_contact_uid'] ?? '';

    $stmtInsertContact = $pdo->prepare("INSERT INTO customer_contacts (customer_id, name_surname, title, email, phone, is_primary) VALUES (?, ?, ?, ?, ?, ?)");
    
    foreach ($names as $index => $name) {
        $name = trim($name);
        if (!empty($name)) {
            $title = trim($titles[$index] ?? '');
            $email = trim($emails[$index] ?? '');
            $phone = trim($phones[$index] ?? '');
            $uid = $uids[$index] ?? '';
            $is_primary = ($uid === $primaryUid && !empty($uid)) ? 1 : 0;

            $stmtInsertContact->execute([$id, $name, $title, $email, $phone, $is_primary]);
        }
    }
}

    $pdo->commit();

    if (!$wasUpdate) {
        require_once INCLUDES_PATH . 'notifications.php';
        $custName = trim(($data['first_name'] ?? '') . ' ' . ($data['last_name'] ?? ''));
        notify('customer.created', ['id' => (int)$id, 'name' => $custName], []);
    }

    return [
        'id' => (int)$id,
        'action' => $wasUpdate ? 'update' : 'create',
        'data' => $data,
        'old' => $oldValues,
    ];
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Müşteri kaydetme hatası: ' . $e->getMessage());
    setFlashMessage('Müşteri kaydedilirken bir hata oluştu.', 'danger');
    redirect(BASE_URL . 'modules/customers/form.php' . ($id ? '?id=' . $id : ''));
}

});

$wasUpdate = ($result['action'] ?? '') === 'update';
setFlashMessage($wasUpdate ? 'Müşteri güncellendi.' : 'Yeni müşteri eklendi.', 'success');
redirect(BASE_URL . 'modules/customers/index.php');
