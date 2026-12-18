<?php
/** -----------------------------------------------------------
 * Proars CRM - Takvim: aktivite kaydını sil / arşivle
 *
 * Silme kuralı Aktivite Modülü ile aynıdır: activityArchive()
 * kaydı 'cancelled' yapar, completed_at'i temizler ve deleted_at
 * ile yumuşak siler. Yazma için crm.activities manage yetkisi,
 * CSRF doğrulaması ve POST isteği gerekir.
 * ------------------------------------------------------------ */

require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'activities.php';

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

try {
    $changed = activityArchive($pdo, [$activityId]);
} catch (Throwable $e) {
    error_log('[calendar/delete_event] arşivleme hatası: ' . $e->getMessage());
    setFlashMessage('Aktivite silinemedi. Lütfen tekrar deneyin.', 'danger');
    redirect($back);
}

if ($changed > 0) {
    setFlashMessage('Aktivite iptal edildi ve arşivlendi.', 'success');
} else {
    setFlashMessage('Aktivite bulunamadı veya zaten arşivlenmiş.', 'warning');
}
redirect($back);
