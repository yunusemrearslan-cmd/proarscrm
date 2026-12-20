<?php

/**
 * Proars CRM - Aktivite Kaydetme İşlemci
 * Aktivite oluşturma, güncelleme, tamamlama
 */

require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'activities.php';
require_once INCLUDES_PATH . 'audit.php';

// Only POST requests are accepted – return 405 Method Not Allowed for GET/HEAD/etc.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    die('Method not allowed');
}

requireModuleAccess('crm.activities', 'manage');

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

    if ($bulkStatus === 'cancelled') {
        // Arşiv öncesi durumları al; audit eski değerler için kullanılır.
        $beforeRows = [];
        $in = implode(',', array_fill(0, count($ids), '?'));
        $beforeStmt = $pdo->prepare("SELECT id, activity_no, title, activity_type, linked_type, linked_id, due_date, status, user_id, deleted_at
            FROM activities WHERE id IN ($in) AND deleted_at IS NULL");
        $beforeStmt->execute($ids);
        foreach ($beforeStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $beforeRows[(int)$row['id']] = $row;
        }
        $changed = activityArchive($pdo, $ids);
        // Yalnızca gerçekten arşivlenen kayıtlar için denetim yaz.
        $afterStmt = $pdo->prepare("SELECT id FROM activities WHERE id IN ($in) AND deleted_at IS NOT NULL");
        $afterStmt->execute($ids);
        foreach ($afterStmt->fetchAll(PDO::FETCH_ASSOC) as $afterRow) {
            $id = (int)$afterRow['id'];
            if (isset($beforeRows[$id])) {
                auditLog('crm.activities', 'activities', $id, 'delete',
                    ['status' => 'cancelled'], $beforeRows[$id]);
            }
        }
        setFlashMessage($changed . ' aktivite iptal edildi ve arşivlendi.', 'success');
    } else {
        $in = sqlPlaceholders($ids);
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

$formReturn = BASE_URL . 'modules/activities/form.php'
    . ($action === 'edit' ? '?id=' . $id . '&action=edit' : '');

// Düzenlemede formda olmayan alanlar (müşteri, proje, bağlantı, sorumlu,
// hatırlatma vb.) sıfırlanmasın; gönderilmeyenler mevcut kayıttan korunur.
$existing = null;
if ($action === 'edit') {
    $stmt = $pdo->prepare('SELECT * FROM activities WHERE id = ? AND deleted_at IS NULL LIMIT 1');
    $stmt->execute([$id]);
    $existing = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$existing) {
        setFlashMessage('Aktivite bulunamadı.', 'danger');
        redirect(BASE_URL . 'modules/activities/index.php');
    }
}

$postedUserId = (int)($_POST['user_id'] ?? 0);
$userId = 0;
if ($postedUserId > 0) {
    $uCheck = $pdo->prepare('SELECT id FROM users WHERE id = ? AND is_active = 1 LIMIT 1');
    $uCheck->execute([$postedUserId]);
    if ($uCheck->fetchColumn()) {
        $userId = $postedUserId;
    }
}
if ($userId <= 0 && $existing !== null) {
    $userId = (int)$existing['user_id'];
}
if ($userId <= 0) {
    $userId = (int)($_SESSION['user_id'] ?? 0);
}
if ($userId <= 0) {
    setFlashMessage('Geçerli bir sorumlu seçin.', 'danger');
    redirect($formReturn);
}

$activityType = (string)($_POST['activity_type'] ?? ($existing['activity_type'] ?? 'call'));
$title = trim((string)($_POST['title'] ?? ''));
$description = array_key_exists('description', $_POST)
    ? (string)$_POST['description']
    : (string)($existing['description'] ?? '');
$linkedType = array_key_exists('linked_type', $_POST)
    ? (string)$_POST['linked_type']
    : (string)($existing['linked_type'] ?? 'manual');
$linkedId = array_key_exists('linked_id', $_POST)
    ? intval($_POST['linked_id'])
    : (int)($existing['linked_id'] ?? 0);

$dueDateRaw = array_key_exists('due_date', $_POST)
    ? trim((string)$_POST['due_date'])
    : (string)($existing['due_date'] ?? date('Y-m-d'));
$dueDate = $dueDateRaw !== '' ? $dueDateRaw : null;

$startRaw = array_key_exists('start_time', $_POST)
    ? (string)$_POST['start_time']
    : ($existing['start_time'] ?? null);
$endRaw = array_key_exists('end_time', $_POST)
    ? (string)$_POST['end_time']
    : ($existing['end_time'] ?? null);
$startTime = activityNormalizeTime($startRaw);
if ($startTime === false) {
    $startTime = null;
}
$endTime = activityNormalizeTime($endRaw);
if ($endTime === false) {
    $endTime = null;
}
if ($startTime === null || ($endTime !== null && $endTime <= $startTime)) {
    $endTime = null;
}

$reminderDate = array_key_exists('reminder_date', $_POST)
    ? (trim((string)$_POST['reminder_date']) ?: null)
    : ($existing['reminder_date'] ?? null);
$status = (string)($_POST['status'] ?? ($existing['status'] ?? 'pending'));
$notes = array_key_exists('notes', $_POST)
    ? (string)$_POST['notes']
    : (string)($existing['notes'] ?? '');
$billable = array_key_exists('billable', $_POST)
    ? intval($_POST['billable'])
    : (int)($existing['billable'] ?? 0);
$rate = array_key_exists('rate', $_POST)
    ? floatval($_POST['rate'])
    : (float)($existing['rate'] ?? 0.00);

// Customer / project assignment (project defaults to the customer's project)
$customerId = array_key_exists('customer_select', $_POST)
    ? intval($_POST['customer_select'])
    : (int)($existing['customer_id'] ?? 0);
$projectId = array_key_exists('project_select', $_POST)
    ? intval($_POST['project_select'])
    : (int)($existing['project_id'] ?? 0);

if ($customerId > 0) {
    $cCheck = $pdo->prepare('SELECT id FROM customers WHERE id = ? LIMIT 1');
    $cCheck->execute([$customerId]);
    if (!$cCheck->fetchColumn()) {
        $customerId = 0;
    }
}
if ($projectId > 0) {
    $pCheck = $pdo->prepare('SELECT id FROM projects WHERE id = ? LIMIT 1');
    $pCheck->execute([$projectId]);
    if (!$pCheck->fetchColumn()) {
        $projectId = 0;
    }
}
if ($customerId > 0 && $projectId === 0) {
    $pStmt = $pdo->prepare('SELECT id FROM projects WHERE customer_id = ? LIMIT 1');
    $pStmt->execute([$customerId]);
    $existingProject = $pStmt->fetchColumn();
    if ($existingProject) {
        $projectId = (int)$existingProject;
    }
}

// 0 yerine NULL: foreign key kısıtları id=0 satiri beklemez
$customerId = $customerId > 0 ? $customerId : null;
$projectId = $projectId > 0 ? $projectId : null;

if ($title === '') {
    setFlashMessage('Aktivite basligi gereklidir.', 'danger');
    redirect($formReturn);
}
if ($dueDate !== null) {
    $dateObj = DateTime::createFromFormat('Y-m-d', $dueDate);
    if (!$dateObj || $dateObj->format('Y-m-d') !== $dueDate) {
        setFlashMessage('Geçerli bir tarih seçin.', 'danger');
        redirect($formReturn);
    }
}

// Kapalı enum alanlar: bu oturumda sql_mode strict değil, yani geçersiz değer
// hata vermeden '' olarak yazılıyordu. Liste sayfasındaki match() boş değerde
// UnhandledMatchError verdiği için kayıt sessizce bozulmak yerine reddedilir.
$validActivityTypes = activityTypes();
$validLinkedTypes   = activityLinkedTypes();
$validStatuses      = array_keys(activityStatusLabels());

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

$isCreate = $action !== 'edit';

if ($action === 'edit') {
    $completedAtSql = $status === 'completed'
        ? "CASE WHEN status = 'completed' THEN completed_at ELSE NOW() END"
        : 'NULL';

    try {
        $updateStmt = $pdo->prepare("
            UPDATE activities SET activity_type = ?, title = ?, description = ?, linked_type = ?,
                                   linked_id = ?, user_id = ?, due_date = ?, start_time = ?, end_time = ?, reminder_date = ?,
                                   completed_at = $completedAtSql,
                                   status = ?, notes = ?, billable = ?, rate = ?,
                                   customer_id = ?, project_id = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?
        ");
        if (!$updateStmt->execute([$activityType, $title, $description, $linkedType, $linkedId, $userId, $dueDate, $startTime, $endTime, $reminderDate, $status, $notes, $billable, $rate, $customerId, $projectId, $id])) {
            throw new RuntimeException($updateStmt->errorInfo[2] ?? 'Bilinmeyen veri tabanı hatası.');
        }
    } catch (Throwable $e) {
        error_log('[activities/save] UPDATE hatası: ' . $e->getMessage());
        setFlashMessage('Aktivite güncellenemedi. Lütfen tekrar deneyin.', 'danger');
        redirect($formReturn);
    }
} else {
    // Buraya yalnızca edit dalı çalışmadığında gelinir (action=create).
    $activityNo = activityNextNumber($pdo);
    try {
        $insertStmt = $pdo->prepare("
            INSERT INTO activities (activity_no, activity_type, title, description, linked_type, linked_id, user_id, due_date, start_time, end_time, reminder_date, status, completed_at, notes, billable, rate, customer_id, project_id, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
        ");
        if (!$insertStmt->execute([$activityNo, $activityType, $title, $description, $linkedType, $linkedId, $userId, $dueDate, $startTime, $endTime, $reminderDate, $status, $status === 'completed' ? date('Y-m-d H:i:s') : null, $notes, $billable, $rate, $customerId, $projectId])) {
            throw new RuntimeException($insertStmt->errorInfo[2] ?? 'Bilinmeyen veri tabanı hatası.');
        }
        $id = (int)$pdo->lastInsertId();
    } catch (Throwable $e) {
        error_log('[activities/save] INSERT hatası: ' . $e->getMessage());
        setFlashMessage('Aktivite kaydedilemedi. Lütfen tekrar deneyin.', 'danger');
        redirect(BASE_URL . 'modules/activities/form.php');
    }
}

$reminderSent = true;
$mailError = '';
try {
    $reminderSent = sendActivityReminderEmail($pdo, $id, $status);
} catch (Throwable $e) {
    $reminderSent = false;
    $mailError = $e->getMessage();
}
if (!$reminderSent && $mailError === '') {
    $mailError = mailLastError();
}

$doneText = $isCreate ? 'Yeni aktivite oluşturuldu.' : 'Aktivite güncellendi.';
if ($reminderSent) {
    setFlashMessage($doneText, 'success');
} else {
    setFlashMessage(
        rtrim($doneText, '.') . ', ancak hatırlatma e-postası gönderilemedi: '
            . ($mailError !== '' ? $mailError : 'bilinmeyen hata.'),
        'warning'
    );
}
redirect(BASE_URL . 'modules/activities/form.php?id=' . $id . '&action=edit');
