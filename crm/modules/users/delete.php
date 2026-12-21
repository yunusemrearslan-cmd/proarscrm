<?php
/**
 * Proars CRM - Kullanıcı Silme
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

if (($_SESSION['user_role'] ?? '') !== 'admin') {
    redirect(BASE_URL . 'dashboard.php');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(BASE_URL . 'modules/users/index.php');
}

if (!validateCSRFToken()) {
    setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
    redirect(BASE_URL . 'modules/users/index.php');
}

$id = intval($_POST['id'] ?? 0);

if ($id <= 0 || $id == $_SESSION['user_id']) {
    setFlashMessage('Kendinizi silemezsiniz.', 'danger');
    redirect(BASE_URL . 'modules/users/index.php');
}

$pdo = getDBConnection();
require_once INCLUDES_PATH . 'audit.php';

// Teklif kontrolü
$stmt = $pdo->prepare("SELECT COUNT(*) as cnt FROM quotes WHERE user_id = ?");
$stmt->execute([$id]);
if ($stmt->fetch()['cnt'] > 0) {
    setFlashMessage('Bu kullanıcının teklifleri var, silinemez. Pasif yapabilirsiniz.', 'danger');
    redirect(BASE_URL . 'modules/users/index.php');
}

$stmt = $pdo->prepare('SELECT full_name, username, email, role, is_active FROM users WHERE id = ?');
$stmt->execute([$id]);
$before = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

// Çağrı kayıtları silinmez; silinen kullanıcının çağrıları işlemi yapan yöneticiye devredilir,
// geçerli hedef yoksa havuza alınır. Devir, kullanıcı silinmeden önce yapılır (aktivite FK).
require_once INCLUDES_PATH . 'calls.php';
$pdo->beginTransaction();
try {
    callsTransferOwnership($pdo, $id, (int)$_SESSION['user_id']);
    $pdo->prepare('DELETE FROM user_telephony WHERE user_id = ?')->execute([$id]);
    $stmt = $pdo->prepare("DELETE FROM users WHERE id = ?");
    $stmt->execute([$id]);
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[crm.users] kullanıcı silme hatası: ' . $e->getMessage());
    setFlashMessage('Kullanıcı silinemedi. Bağlı kayıtları devredin veya kullanıcıyı pasif yapın.', 'danger');
    redirect(BASE_URL . 'modules/users/index.php');
}
auditLog('crm.users', 'users', $id, 'delete', null, $before);
setFlashMessage('Kullanıcı silindi.', 'success');
redirect(BASE_URL . 'modules/users/index.php');
