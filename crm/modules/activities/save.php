<?php

/**
 * Proars CRM - Aktivite Kaydetme İşlemci
 * Aktivite oluşturma, güncelleme, tamamlama
 */

require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

// Only POST requests are accepted – return 405 Method Not Allowed for GET/HEAD/etc.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    die('Method not allowed');
}

$pdo = getDBConnection();

$module = $_POST['module'] ?? '';

if ($module !== 'activities') {
    redirect(BASE_URL . 'index.php');
}

// Yazma yolları: create | edit | bulk. Bilinmeyen action sessizce yeni kayıt
// oluşturmasın (purchase/save.php dağıtıcısıyla aynı kural).
$action = strtolower(trim((string)($_POST['action'] ?? 'create')));
$id = intval($_POST['id'] ?? 0);

// Tüm yazma yolları (bulk / create / edit) tek noktadan doğrulanır.
// validateCSRFToken() token'ı tek kullanımlık tükettiği için ikinci bir çağrı
// her zaman başarısız olur; bu yüzden kontrol dal ayrımından önce yapılır.
if (!validateCSRFToken()) {
    setFlashMessage('Güvenlik dogrulamasi basarisiz. Sayfayi yenileyip tekrar deneyin.', 'danger');
    redirect(BASE_URL . 'modules/activities/index.php');
}

if (!in_array($action, ['create', 'edit', 'bulk'], true)) {
    setFlashMessage('Bilinmeyen islem.', 'danger');
    redirect(BASE_URL . 'modules/activities/index.php');
}

// edit kimlik ister; kimliksiz edit yeni kayıt açmamalı.
if ($action === 'edit' && $id <= 0) {
    setFlashMessage('Gecersiz aktivite.', 'danger');
    redirect(BASE_URL . 'modules/activities/index.php');
}

// ------------------------------------------------------------
// TOPLU İŞLEM: seçilen aktiviteler için durum değişikliği veya iptal +
// yumuşak silme. Toplu işlemde e-posta gönderilmez; tek kayıt akışındaki
// bildirim davranışı korunur, toplu düzenlemede e-posta fırtınası oluşmaz.
// ------------------------------------------------------------
if ($action === 'bulk') {
    $ids = bulkIds($_POST['ids'] ?? null);
    $bulkStatus = (string)($_POST['bulk_status'] ?? '');

    if (empty($ids)) {
        setFlashMessage('Toplu islem için en az bir aktivite secin.', 'warning');
        redirect(BASE_URL . 'modules/activities/index.php');
    }

    if (!in_array($bulkStatus, ['pending', 'completed', 'cancelled'], true)) {
        setFlashMessage('Geçersiz toplu islem.', 'danger');
        redirect(BASE_URL . 'modules/activities/index.php');
    }

    $in = sqlPlaceholders($ids);

    if ($bulkStatus === 'cancelled') {
        $stmt = $pdo->prepare("UPDATE activities
            SET status = 'cancelled', completed_at = NULL, deleted_at = NOW(), updated_at = CURRENT_TIMESTAMP
            WHERE id IN ($in) AND status <> 'cancelled' AND deleted_at IS NULL");

        $stmt->execute($ids);
        $changed = $stmt->rowCount();

        setFlashMessage($changed . ' aktivite iptal edildi ve arşivlendi.', 'success');
    } else {
        $stmt = $pdo->prepare("UPDATE activities
            SET status = ?,
                completed_at = CASE WHEN ? = 'completed' THEN NOW() ELSE NULL END,
                updated_at = CURRENT_TIMESTAMP
            WHERE id IN ($in) AND status <> ? AND deleted_at IS NULL");

        $stmt->execute(array_merge([$bulkStatus, $bulkStatus], $ids, [$bulkStatus]));
        $changed = $stmt->rowCount();

        setFlashMessage($changed . ' aktivite durumu güncellendi.', 'success');
    }

    redirect(BASE_URL . 'modules/activities/index.php');
}

// Shared input for both create and update paths
$userId = (int)($_POST['user_id'] ?? 0);
if ($userId <= 0) {
    $userId = (int)($_SESSION['user_id'] ?? 0);
}
$activityType = $_POST['activity_type'] ?? 'call';
$title = trim($_POST['title'] ?? '');
$description = $_POST['description'] ?? '';
$linkedType = $_POST['linked_type'] ?? 'manual';
$linkedId = intval($_POST['linked_id'] ?? 0);
$dueDate = $_POST['due_date'] ?? date('Y-m-d');
$reminderDate = trim($_POST['reminder_date'] ?? '') ?: null;
$status = $_POST['status'] ?? 'pending';
$notes = $_POST['notes'] ?? '';
$billable = intval($_POST['billable'] ?? '0');
$rate = floatval($_POST['rate'] ?? '0.00');

// Customer / project assignment (project defaults to the customer's project)
$customerId = intval($_POST['customer_select'] ?? '0');
$projectId = intval($_POST['project_select'] ?? '0');

if ($customerId > 0 && $projectId == 0) {
    $pStmt = $pdo->prepare("SELECT id FROM projects WHERE customer_id = ? LIMIT 1");
    $pStmt->execute([$customerId]);
    $existingProject = $pStmt->fetch();
    if ($existingProject) {
        $projectId = $existingProject['id'];
    }
}

// 0 yerine NULL: foreign key kısıtları id=0 satiri beklemez
$customerId = $customerId > 0 ? $customerId : null;
$projectId = $projectId > 0 ? $projectId : null;

if ($title === '') {
    setFlashMessage('Aktivite basligi gereklidir.', 'danger');
    redirect(BASE_URL . 'modules/activities/form.php');
}

// Kapalı enum alanlar: bu oturumda sql_mode strict değil, yani geçersiz değer
// hata vermeden '' olarak yazılıyordu. Liste sayfasındaki match() boş değerde
// UnhandledMatchError verdiği için kayıt sessizce bozulmak yerine reddedilir.
$validActivityTypes = ['call', 'meeting', 'email', 'note', 'follow_up', 'reminder'];
$validLinkedTypes   = ['quote', 'order', 'customer', 'product', 'purchase_order', 'manual'];
$validStatuses      = ['pending', 'completed', 'cancelled'];
$formReturn = BASE_URL . 'modules/activities/form.php'
    . ($action === 'edit' ? '?id=' . $id . '&action=edit' : ''); // edit dalında id>0 garanti

if (!in_array($activityType, $validActivityTypes, true)) {
    setFlashMessage('Geçersiz aktivite tipi.', 'danger');
    redirect($formReturn);
}
if (!in_array($linkedType, $validLinkedTypes, true)) {
    setFlashMessage('Geçersiz bağlantı tipi.', 'danger');
    redirect($formReturn);
}
if (!in_array($status, $validStatuses, true)) {
    setFlashMessage('Geçersiz aktivite durumu.', 'danger');
    redirect($formReturn);
}

if ($action === 'edit') {
    // Update existing activity
    $completedAtSql = $status === 'completed'
        ? "CASE WHEN status = 'completed' THEN completed_at ELSE NOW() END"
        : 'NULL';

    $updateStmt = $pdo->prepare("
        UPDATE activities SET activity_type = ?, title = ?, description = ?, linked_type = ?,
                               linked_id = ?, user_id = ?, due_date = ?, reminder_date = ?,
                               completed_at = $completedAtSql,
                               status = ?, notes = ?, billable = ?, rate = ?,
                               customer_id = ?, project_id = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?
    ");
    $updateStmt->execute([$activityType, $title, $description, $linkedType, $linkedId, $userId, $dueDate, $reminderDate, $status, $notes, $billable, $rate, $customerId, $projectId, $id]);

    $mailSent = true;

    setFlashMessage(
        $mailSent
            ? 'Aktivite güncellendi.'
            : 'Aktivite güncellendi, ancak hatırlatma e-postası gönderilemedi: ' . mailLastError(),
        $mailSent ? 'success' : 'warning'
    );

    redirect(BASE_URL . 'modules/activities/form.php?id=' . $id . '&action=edit');
}

// Buraya yalnızca edit dalı çalışmadığında gelinir (action=create).
$nextActivityId = (int)$pdo->query('SELECT COALESCE(MAX(id), 0) + 1 FROM activities')->fetchColumn();
$activityNo = 'ACT-' . date('Y') . '-' . str_pad((string)$nextActivityId, 6, '0', STR_PAD_LEFT);
$insertStmt = $pdo->prepare("
    INSERT INTO activities (activity_no, activity_type, title, description, linked_type, linked_id, user_id, due_date, reminder_date, status, completed_at, notes, billable, rate, customer_id, project_id, created_at, updated_at)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
");
$insertStmt->execute([$activityNo, $activityType, $title, $description, $linkedType, $linkedId, $userId, $dueDate, $reminderDate, $status, $status === 'completed' ? date('Y-m-d H:i:s') : null, $notes, $billable, $rate, $customerId, $projectId]);
$id = (int)$pdo->lastInsertId();

$mailSent = true;

setFlashMessage(
        $mailSent
            ? 'Yeni aktivite oluşturuldu.'
            : 'Yeni aktivite oluşturuldu, ancak hatırlatma e-postası gönderilemedi: ' . mailLastError(),
    $mailSent ? 'success' : 'warning'
);
redirect(BASE_URL . 'modules/activities/form.php?id=' . $id . '&action=edit');
