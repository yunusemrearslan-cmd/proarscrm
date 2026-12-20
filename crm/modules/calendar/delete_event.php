<?php
/** -----------------------------------------------------------
 * Proars CRM - Takvim: aktivite kaydını sil / arşivle
 *
 * Silme kuralı Aktivite Modülü ile aynıdır: activityArchive()
 * kaydı 'cancelled' yapar, completed_at'i temizler ve deleted_at
 * ile yumuşak siler. Yazma için crm.activities manage yetkisi,
 * CSRF doğrulaması ve POST isteği gerekir. Başarılı silme audit_log'a yazılır.
 * ------------------------------------------------------------ */

require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'activities.php';
require_once INCLUDES_PATH . 'audit.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Method not allowed');
}

$back = BASE_URL . 'modules/calendar/index.php';

requireModuleAccess('crm.activities', 'manage');

if (!validateCSRFToken()) {
    setFlashMessage('Güvenlik doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.', 'danger');
    redirect($back);
}

$activityId = (int)($_POST['activity_id'] ?? 0);
if ($activityId <= 0) {
    setFlashMessage('Geçersiz aktivite kaydı.', 'danger');
    redirect($back);
}

$pdo = getDBConnection();

$before = null;
try {
    $beforeStmt = $pdo->prepare('SELECT activity_no, title, activity_type, linked_type, linked_id, due_date, status, user_id, deleted_at
        FROM activities WHERE id = ? LIMIT 1');
    $beforeStmt->execute([$activityId]);
    $before = $beforeStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($before === null) {
        setFlashMessage('Aktivite bulunamadı.', 'danger');
        redirect($back);
    }
    if (!empty($before['deleted_at'])) {
        setFlashMessage('Bu aktivite zaten silinmiş.', 'warning');
        redirect($back);
    }
    $changed = activityArchive($pdo, [$activityId]);
} catch (Throwable $e) {
    error_log('[calendar/delete_event] arşivleme hatası: ' . $e->getMessage());
    setFlashMessage('Aktivite silinemedi. Lütfen tekrar deneyin.', 'danger');
    redirect($back);
}

if ($changed > 0) {
    auditLog('crm.activities', 'activities', $activityId, 'delete',
        ['status' => 'cancelled'],
        $before ?? ['id' => $activityId]);
    setFlashMessage('Aktivite iptal edildi ve arşivlendi.', 'success');
} else {
    setFlashMessage('Aktivite bulunamadı veya zaten arşivlenmiş.', 'warning');
}
redirect($back);
