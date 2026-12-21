<?php
/**
 * Proars CRM - Oturum Kontrol Middleware
 * Bu dosya, korumalı sayfalara dahil edilerek giriş kontrolü sağlar
 */

startSecureSession();

// Giriş kontrolü
if (!isLoggedIn()) {
    setFlashMessage('Bu sayfaya erişmek için giriş yapmalısınız.', 'warning');
    redirect(BASE_URL . 'index.php');
}

// Kullanıcı aktiflik kontrolü
$pdo = getDBConnection();
$stmt = $pdo->prepare("SELECT is_active FROM users WHERE id = ?");
$stmt->execute([$_SESSION['user_id']]);
$user = $stmt->fetch();

if (!$user || !$user['is_active']) {
    session_destroy();
    redirect(BASE_URL . 'index.php');
}

// Modül bazlı yetki kontrolü (Admin Kontrol > Yetki Yönetimi)
$__moduleByDir = [
    'quotes'    => ['crm.quotes', 'view'],
    'customers' => ['crm.customers', 'view'],
    'products'  => ['crm.products', 'view'],
    'contracts' => ['crm.contracts', 'view'],
    'invoices'  => ['crm.orders', 'view'],
    'demo'      => ['crm.demo', 'view'],
    'documents' => ['crm.documents', 'view'],
    'users'     => ['crm.users', 'manage'],
    'settings'  => ['crm.settings', 'manage'],
    'audit'     => ['crm.audit', 'view'],
    'integrations' => ['crm.integrations', 'manage'],
    'commission'   => ['crm.commission', 'view'],
    'kvkk'         => ['crm.kvkk', 'view'],
    'activities' => ['crm.activities', 'view'],
    'orders'    => ['crm.orders', 'manage'],
    'purchase'  => ['crm.purchase', 'manage'],
    'calendar'  => ['crm.calendar', 'view'],
    'email'     => ['crm.email', 'view'],
    'calls'     => ['crm.calls', 'view'],
];
$__scriptDir = basename(dirname($_SERVER['SCRIPT_NAME'] ?? ''));
$__scriptName = basename($_SERVER['SCRIPT_NAME'] ?? '');
// ITSM mutating endpoints are gated automatically so a handler cannot forget them.
$__itsmTokens = preg_split('/[^a-z0-9]+/i', pathinfo($__scriptName, PATHINFO_FILENAME));
if ($__scriptDir === 'itsm' && array_intersect(array_map('strtolower', $__itsmTokens ?: []), ['delete','restore','remove','destroy','purge'])) {
    requireModuleAccess('itsm.tickets', 'manage');
}
if (isset($__moduleByDir[$__scriptDir])) {
    [$__modKey, $__modLevel] = $__moduleByDir[$__scriptDir];
    // Mutating endpoints always require manage. Match whole filename tokens
    // (e.g. delete.php, delete_event.php) to avoid false positives like
    // 'deleted_items_report.php'.
    $__nameTokens = preg_split('/[^a-z0-9]+/i', pathinfo($__scriptName, PATHINFO_FILENAME));
    $__isMutating = (bool) array_intersect(array_map('strtolower', $__nameTokens ?: []), ['delete','restore','remove','destroy','purge']);
    // Skip calendar: its handlers use mixed module keys (crm.activities / crm.calendar).
    if ($__scriptDir !== 'calendar' && $__isMutating) {
        $__modLevel = 'manage';
    }
    requireModuleAccess($__modKey, $__modLevel);
}
