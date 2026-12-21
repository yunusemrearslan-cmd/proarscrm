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
// Mutating scripts are gated at manage level automatically, so a handler
// cannot forget the permission check. Match the verb as a whole filename
// token (delete_event, restore_revision) to avoid false positives.
$__mutating = preg_match('/(^|_)(delete|restore|remove|destroy|purge)(_|$)/i', pathinfo($__scriptName, PATHINFO_FILENAME));

// ITSM mutating endpoints use itsm.tickets manage.
if ($__scriptDir === 'itsm' && $__mutating) {
    requireModuleAccess('itsm.tickets', 'manage');
}
if (isset($__moduleByDir[$__scriptDir])) {
    [$__modKey, $__modLevel] = $__moduleByDir[$__scriptDir];
    // Skip calendar: its handlers use mixed module keys (crm.activities / crm.calendar).
    if ($__scriptDir !== 'calendar' && $__mutating) {
        $__modLevel = 'manage';
    }
    requireModuleAccess($__modKey, $__modLevel);
}
