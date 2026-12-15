<?php
/**
 * Proars CRM - Çıkış
 */
require_once __DIR__ . '/config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'audit.php';

if (!empty($_SESSION['user_id'])) {
    auditLog('crm.auth', 'users', (int)$_SESSION['user_id'], 'logout', ['username' => $_SESSION['username'] ?? null]);
}

$_SESSION = [];

if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000,
        $params['path'], $params['domain'],
        $params['secure'], $params['httponly']
    );
}

session_destroy();

header('Location: ' . BASE_URL . 'index.php');
exit;
