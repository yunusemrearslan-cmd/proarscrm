<?php
/** Proars CRM - E-posta: elle / otomatik IMAP senkronizasyon ucu (AJAX, JSON) */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'email_module.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

if (!canAccessModule('crm.email', 'view')) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Bu modüle erişim yetkiniz yok.'], JSON_UNESCAPED_UNICODE);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Yalnızca POST desteklenir.'], JSON_UNESCAPED_UNICODE);
    exit;
}
if (!validateCSRFToken(false)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Güvenlik doğrulaması başarısız.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$pdo = getDBConnection();
$userId = emailCurrentUserId();
$isAdmin = emailIsAdmin();
$accounts = emailVisibleAccounts($pdo, $userId, $isAdmin);
$accountId = (int)($_POST['account_id'] ?? 0);
$auto = !empty($_POST['auto']);

$targets = [];
foreach ($accounts as $acc) {
    if ((int)($acc['is_active'] ?? 0) !== 1) continue;
    if ($accountId > 0 && (int)$acc['id'] !== $accountId) continue;
    if ($auto && !emailAccountSyncDue($acc)) continue;
    $targets[] = $acc;
}

$results = emailSyncAccounts($pdo, $targets, true, false);

$lastSync = null;
$lastStatus = '';
$firstErrorStatus = '';
$hasError = false;
$totalNew = 0;
foreach ($results as $r) {
    $totalNew += (int)$r['new'];
    if (!$r['ok']) {
        $hasError = true;
        if ($firstErrorStatus === '') $firstErrorStatus = (string)$r['status'];
    }
    if ($r['last_checked_at'] && (!$lastSync || strcmp($r['last_checked_at'], $lastSync) > 0)) {
        $lastSync = $r['last_checked_at'];
    }
    $lastStatus = (string)$r['status'];
}
if ($hasError && $firstErrorStatus !== '') {
    $lastStatus = $firstErrorStatus;
}
if ($lastSync === null) {
    foreach ($accounts as $acc) {
        $lc = (string)($acc['last_checked_at'] ?? '');
        if ($lc !== '' && (!$lastSync || strcmp($lc, $lastSync) > 0)) {
            $lastSync = $lc;
            $lastStatus = (string)($acc['last_status'] ?? '');
        }
    }
}

echo json_encode([
    'ok' => !$hasError,
    'new' => $totalNew,
    'results' => $results,
    'last_sync' => $lastSync,
    'last_sync_label' => $lastSync ? date('d.m.Y H:i', strtotime($lastSync)) : null,
    'status' => $lastStatus !== '' ? $lastStatus : 'Senkronize edildi',
    'csrf_token' => generateCSRFToken(),
], JSON_UNESCAPED_UNICODE);
