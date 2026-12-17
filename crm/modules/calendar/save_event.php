<?php
/** -----------------------------------------------------------
 * Proars CRM - Takvim: yeni etkinlik kaydı
 *
 * Takvim formundan gelen etkinliği `activities` tablosuna yazar.
 * Kayıt böylece Aktivite Modülü'nde de görünür (activity_type,
 * due_date, start_time, end_time, customer_id, user_id, notes).
 * CSRF doğrulaması ve alan kontrolleri activities/save.php ile aynı
 * kurallara dayanır.
 * ------------------------------------------------------------ */

require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Method not allowed');
}

$back = BASE_URL . 'modules/calendar/index.php';

if (!canAccessModule('crm.activities', 'view')) {
    setFlashMessage('Etkinlik oluşturmak için aktivite yetkiniz bulunmuyor.', 'danger');
    redirect($back);
}

if (!validateCSRFToken()) {
    setFlashMessage('Güvenlik doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.', 'danger');
    redirect($back . '?open=form');
}

$pdo = getDBConnection();

$title = trim((string)($_POST['title'] ?? ''));
$activityType = (string)($_POST['activity_type'] ?? 'call');
$date = trim((string)($_POST['due_date'] ?? ''));
$start = trim((string)($_POST['start_time'] ?? ''));
$end = trim((string)($_POST['end_time'] ?? ''));
$customerId = (int)($_POST['customer_select'] ?? 0);
$ownerId = (int)($_POST['owner_id'] ?? 0);
$notes = trim((string)($_POST['notes'] ?? ''));

$validTypes = ['call', 'meeting', 'email', 'note', 'follow_up', 'reminder'];

if ($title === '' || mb_strlen($title, 'UTF-8') > 255) {
    setFlashMessage('Etkinlik konusu zorunludur (en fazla 255 karakter).', 'danger');
    redirect($back . '?open=form');
}
if (!in_array($activityType, $validTypes, true)) {
    setFlashMessage('Geçersiz etkinlik türü.', 'danger');
    redirect($back . '?open=form');
}
$dateObj = DateTime::createFromFormat('Y-m-d', $date);
if (!$dateObj || $dateObj->format('Y-m-d') !== $date) {
    setFlashMessage('Geçerli bir tarih seçin.', 'danger');
    redirect($back . '?open=form');
}
$timeRe = '/^([01]\d|2[0-3]):[0-5]\d$/';
if ($start !== '' && !preg_match($timeRe, $start)) {
    setFlashMessage('Başlangıç saati geçersiz.', 'danger');
    redirect($back . '?open=form');
}
if ($end !== '' && !preg_match($timeRe, $end)) {
    setFlashMessage('Bitiş saati geçersiz.', 'danger');
    redirect($back . '?open=form');
}
if ($start !== '' && $end !== '' && $end <= $start) {
    setFlashMessage('Bitiş saati başlangıç saatinden sonra olmalı.', 'danger');
    redirect($back . '?open=form');
}
$start = $start !== '' ? $start . ':00' : null;
$end = $end !== '' ? $end . ':00' : null;

// Sorumlu: aktif kullanıcı olmalı; değilse oturumdaki kullanıcı.
if ($ownerId <= 0) {
    $ownerId = (int)($_SESSION['user_id'] ?? 0);
}
$ownerCheck = $pdo->prepare('SELECT id FROM users WHERE id = ? AND is_active = 1 LIMIT 1');
$ownerCheck->execute([$ownerId]);
if (!$ownerCheck->fetchColumn()) {
    $ownerId = (int)($_SESSION['user_id'] ?? 0);
}
if ($ownerId <= 0) {
    setFlashMessage('Geçerli bir sorumlu seçin.', 'danger');
    redirect($back . '?open=form');
}

// Müşteri (isteğe bağlı; müşteri modülü erişimi yoksa bağlantı kurulmaz)
$customerId = ($customerId > 0 && canAccessModule('crm.customers', 'view')) ? $customerId : null;
if ($customerId !== null) {
    $cCheck = $pdo->prepare('SELECT id FROM customers WHERE id = ? LIMIT 1');
    $cCheck->execute([$customerId]);
    if (!$cCheck->fetchColumn()) {
        $customerId = null;
    }
}

// Müşterinin projesi varsa otomatik bağla (activities/save.php ile aynı kural)
$projectId = null;
if ($customerId !== null) {
    $pStmt = $pdo->prepare('SELECT id FROM projects WHERE customer_id = ? LIMIT 1');
    $pStmt->execute([$customerId]);
    $existingProject = $pStmt->fetchColumn();
    if ($existingProject) {
        $projectId = (int)$existingProject;
    }
}

$nextActivityId = (int)$pdo->query('SELECT COALESCE(MAX(id), 0) + 1 FROM activities')->fetchColumn();
$activityNo = 'ACT-' . date('Y') . '-' . str_pad((string)$nextActivityId, 6, '0', STR_PAD_LEFT);

try {
    $stmt = $pdo->prepare(
        "INSERT INTO activities
            (activity_no, activity_type, title, description, linked_type, linked_id, user_id,
             due_date, start_time, end_time, reminder_date, status, completed_at, notes,
             billable, rate, customer_id, project_id, created_at, updated_at)
         VALUES (?, ?, ?, '', 'manual', NULL, ?, ?, ?, ?, NULL, 'pending', NULL, ?, 0, 0.00, ?, ?, NOW(), NOW())"
    );
    $stmt->execute([$activityNo, $activityType, $title, $ownerId, $date, $start, $end, $notes !== '' ? $notes : null, $customerId, $projectId]);
} catch (Throwable $e) {
    error_log('[calendar/save_event] INSERT hatası: ' . $e->getMessage());
    setFlashMessage('Etkinlik kaydedilemedi. Lütfen tekrar deneyin.', 'danger');
    redirect($back . '?open=form');
}

setFlashMessage('Etkinlik oluşturuldu ve Aktivitelere eklendi.', 'success');
redirect($back);
