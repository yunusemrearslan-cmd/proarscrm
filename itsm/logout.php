<?php
/**
 * Proars IT SM - Çıkış
 * CRM ile aynı oturumu kullandığı için buradan çıkmak her iki uygulamayı da kapatır.
 */
require_once __DIR__ . '/config/bootstrap.php';
startSecureSession();

$_SESSION = [];

if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000,
        $params['path'], $params['domain'],
        $params['secure'], $params['httponly']
    );
}

session_destroy();

header('Location: ' . CRM_URL . 'index.php');
exit;
