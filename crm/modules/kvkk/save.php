<?php
/**
 * Proars CRM - KVKK başvurusu kaydet
 * due_at her zaman kabul tarihinden +30 gün olarak yeniden hesaplanır.
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';
require_once INCLUDES_PATH . 'kvkk.php';
require_once INCLUDES_PATH . 'notifications.php';

$pdo = getDBConnection();

requirePostModuleAccess('crm.kvkk', BASE_URL . 'modules/kvkk/index.php', 'manage');

$id = (int)($_POST['id'] ?? 0);
$backUrl = BASE_URL . 'modules/kvkk/form.php' . ($id > 0 ? '?id=' . $id : '');

$types = kvkkRequestTypes();
$statuses = kvkkRequestStatuses();
$channels = kvkkChannels();

$subjectName = trim((string)($_POST['subject_name'] ?? ''));
$subjectEmail = trim((string)($_POST['subject_email'] ?? ''));
$requestType = (string)($_POST['request_type'] ?? 'access');
$channel = (string)($_POST['channel'] ?? 'email');
$receivedAt = (string)($_POST['received_at'] ?? '');
$status = (string)($_POST['status'] ?? 'open');
$resolution = trim((string)($_POST['resolution'] ?? ''));
$customerId = (int)($_POST['customer_id'] ?? 0);

if ($subjectName === '') {
    setFlashMessage('Veri sahibi adı zorunludur.', 'danger');
    redirect($backUrl);
}
if ($subjectEmail !== '' && !filter_var($subjectEmail, FILTER_VALIDATE_EMAIL)) {
    setFlashMessage('Geçerli bir e-posta adresi girin.', 'danger');
    redirect($backUrl);
}
// --- Closed-enum validation for request type, channel and status ---
if (!array_key_exists($requestType, $types) || !array_key_exists($channel, $channels) || !array_key_exists($status, $statuses)) {
    setFlashMessage('Geçersiz talep türü, kanal veya durum.', 'danger');
    redirect($backUrl);
}

$receivedDate = DateTime::createFromFormat('!Y-m-d', $receivedAt);
if (!$receivedDate || $receivedDate->format('Y-m-d') !== $receivedAt) {
    setFlashMessage('Kabul tarihi geçerli değil.', 'danger');
    redirect($backUrl);
}
if ($receivedDate > new DateTime('today')) {
    setFlashMessage('Kabul tarihi bugünden ileri olamaz.', 'danger');
    redirect($backUrl);
}

if ($customerId > 0) {
    $stmt = $pdo->prepare('SELECT id FROM customers WHERE id = ? LIMIT 1');
    $stmt->execute([$customerId]);
    if (!$stmt->fetchColumn()) {
        $customerId = 0;
    }
}

$dueAt = kvkkDueDate($receivedAt);
$closedAt = kvkkIsOpen($status) ? null : date('Y-m-d H:i:s');
$values = [
    'customer_id' => $customerId > 0 ? $customerId : null,
    'subject_name' => mb_substr($subjectName, 0, 150),
    'subject_email' => $subjectEmail !== '' ? mb_substr($subjectEmail, 0, 150) : null,
    'request_type' => $requestType,
    'channel' => $channel,
    'received_at' => $receivedAt,
    'due_at' => $dueAt,
    'status' => $status,
    'resolution' => $resolution !== '' ? mb_substr($resolution, 0, 2000) : null,
];

if ($id > 0) {
    $stmt = $pdo->prepare('SELECT * FROM kvkk_requests WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $existing = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$existing) {
        setFlashMessage('Başvuru bulunamadı.', 'danger');
        redirect(BASE_URL . 'modules/kvkk/index.php');
    }

    $pdo->prepare('UPDATE kvkk_requests SET customer_id = ?, subject_name = ?, subject_email = ?, request_type = ?, channel = ?,
                                          received_at = ?, due_at = ?, status = ?, resolution = ?, closed_at = ?, updated_at = NOW()
                   WHERE id = ?')
        ->execute([
            $values['customer_id'], $values['subject_name'], $values['subject_email'], $values['request_type'], $values['channel'],
            $values['received_at'], $values['due_at'], $values['status'], $values['resolution'], $closedAt, $id,
        ]);
    auditLog('crm.kvkk', 'kvkk_requests', $id, 'update', $values, [
        'subject_name' => $existing['subject_name'],
        'request_type' => $existing['request_type'],
        'received_at' => $existing['received_at'],
        'status' => $existing['status'],
    ]);
    setFlashMessage('Başvuru güncellendi.', 'success');
} else {
    $pdo->prepare('INSERT INTO kvkk_requests (customer_id, subject_name, subject_email, request_type, channel, received_at, due_at,
                                              status, resolution, closed_at, created_by, created_at)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())')
        ->execute([
            $values['customer_id'], $values['subject_name'], $values['subject_email'], $values['request_type'], $values['channel'],
            $values['received_at'], $values['due_at'], $values['status'], $values['resolution'], $closedAt,
            (int)($_SESSION['user_id'] ?? 0),
        ]);
    $id = (int)$pdo->lastInsertId();
    auditLog('crm.kvkk', 'kvkk_requests', $id, 'create', $values);
    setFlashMessage('Başvuru kaydedildi. Son yanıt tarihi: ' . formatDate($dueAt), 'success');
}

if (in_array($status, ['closed', 'done', 'completed'], true) && function_exists('resolveNotifications')) {
    resolveNotifications($pdo, 'kvkk', $id);
}

redirect(BASE_URL . 'modules/kvkk/index.php');
