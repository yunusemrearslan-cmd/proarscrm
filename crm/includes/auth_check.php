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
$stmt = $pdo->prepare("SELECT is_active, role FROM users WHERE id = ?");
$stmt->execute([$_SESSION['user_id']]);
$user = $stmt->fetch();

if (!$user || !$user['is_active']) {
    session_destroy();
    redirect(BASE_URL . 'index.php');
}
// Rol değişiklikleri aktif oturumda anında etkili olsun.
$_SESSION['user_role'] = (string)($user['role'] ?? 'user');

// Modül bazlı yetki kontrolü (Admin Kontrol > Yetki Yönetimi)
// POST istekleri kendi yetki kontrollerini (requirePostModuleAccess) kendi içinde yapar.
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
    'orders'    => ['crm.orders', 'view'],
    'purchase'  => ['crm.purchase', 'manage'],
    'calendar'  => ['crm.calendar', 'view'],
    'email'     => ['crm.email', 'view'],
    'calls'     => ['crm.calls', 'view'],
];
$__scriptDir = basename(dirname($_SERVER['SCRIPT_NAME'] ?? ''));
if (PHP_SAPI !== 'cli' && $_SERVER['REQUEST_METHOD'] === 'GET' && isset($__moduleByDir[$__scriptDir])) {
    [$__modKey, $__modLevel] = $__moduleByDir[$__scriptDir];
    requireModuleAccess($__modKey, $__modLevel);
}
