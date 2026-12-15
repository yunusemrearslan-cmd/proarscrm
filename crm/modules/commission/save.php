<?php
/**
 * Proars CRM - Hedef / Prim kaydet
 * (user_id, period) tekil olduğu için aynı dönem tekrar kaydedilirse günceller.
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';
require_once INCLUDES_PATH . 'commission.php';

requireModuleAccess('crm.commission', 'manage');

$pdo = getDBConnection();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(BASE_URL . 'modules/commission/index.php');
}

$period = (string)($_POST['period'] ?? '');
$userId = (int)($_POST['user_id'] ?? 0);

$backUrl = BASE_URL . 'modules/commission/form.php?period=' . urlencode(commissionValidPeriod($period) ? $period : date('Y-m'))
    . ($userId > 0 ? '&user_id=' . $userId : '');

if (!validateCSRFToken()) {
    setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
    redirect($backUrl);
}

if (!commissionValidPeriod($period)) {
    setFlashMessage('Dönem YYYY-AA biçiminde olmalıdır.', 'danger');
    redirect($backUrl);
}

$stmt = $pdo->prepare('SELECT id, full_name FROM users WHERE id = ? AND is_active = 1 LIMIT 1');
$stmt->execute([$userId]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$user) {
    setFlashMessage('Geçerli ve aktif bir kullanıcı seçmelisiniz.', 'danger');
    redirect($backUrl);
}

$targetAmount = commissionParseAmount((string)($_POST['target_amount'] ?? ''));
$rate = (float)str_replace(',', '.', (string)($_POST['commission_rate'] ?? '0'));
$bonusAmount = commissionParseAmount((string)($_POST['bonus_amount'] ?? ''));
$notes = trim((string)($_POST['notes'] ?? ''));

if ($targetAmount < 0 || $bonusAmount < 0) {
    setFlashMessage('Tutarlar negatif olamaz.', 'danger');
    redirect($backUrl);
}
if ($rate < 0 || $rate > 100) {
    setFlashMessage('Prim oranı 0 ile 100 arasında olmalıdır.', 'danger');
    redirect($backUrl);
}
if ($targetAmount <= 0) {
    setFlashMessage('Hedef ciro sıfırdan büyük olmalıdır.', 'danger');
    redirect($backUrl);
}

$notes = $notes !== '' ? mb_substr($notes, 0, 255) : null;
$rate = round($rate, 2);

$existingStmt = $pdo->prepare('SELECT * FROM sales_targets WHERE user_id = ? AND period = ? LIMIT 1');
$existingStmt->execute([$userId, $period]);
$existing = $existingStmt->fetch(PDO::FETCH_ASSOC);

$pdo->prepare(
    'INSERT INTO sales_targets (user_id, period, target_amount, commission_rate, bonus_amount, notes, created_by, created_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
     ON DUPLICATE KEY UPDATE target_amount = VALUES(target_amount), commission_rate = VALUES(commission_rate),
                             bonus_amount = VALUES(bonus_amount), notes = VALUES(notes), updated_at = NOW()'
)->execute([$userId, $period, $targetAmount, $rate, $bonusAmount, $notes, (int)($_SESSION['user_id'] ?? 0)]);

$newId = $existing ? (int)$existing['id'] : (int)$pdo->lastInsertId();
$newValues = [
    'user_id' => $userId,
    'period' => $period,
    'target_amount' => $targetAmount,
    'commission_rate' => $rate,
    'bonus_amount' => $bonusAmount,
];

if ($existing) {
    auditLog('crm.commission', 'sales_targets', $newId, 'update', $newValues, [
        'target_amount' => (float)$existing['target_amount'],
        'commission_rate' => (float)$existing['commission_rate'],
        'bonus_amount' => (float)$existing['bonus_amount'],
        'notes' => $existing['notes'],
    ]);
    setFlashMessage($user['full_name'] . ' hedefi güncellendi.', 'success');
} else {
    auditLog('crm.commission', 'sales_targets', $newId, 'create', $newValues);
    setFlashMessage($user['full_name'] . ' için hedef tanımlandı.', 'success');
}

redirect(BASE_URL . 'modules/commission/index.php?period=' . urlencode($period));
