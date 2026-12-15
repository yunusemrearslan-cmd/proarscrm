<?php
/**
 * Proars IT SM - Oturum ve Yetki Kontrolü
 * CRM ile aynı oturumu kullanır: CRM'de giriş yapan yetkili kullanıcı
 * bu uygulamaya doğrudan geçebilir.
 */
require_once dirname(__DIR__) . '/config/bootstrap.php';

startSecureSession();

if (!isLoggedIn()) {
    setFlashMessage('IT SM uygulamasına geçmek için giriş yapmalısınız.', 'warning');
    redirect(CRM_URL . 'index.php');
}

$itsmPdo = getDBConnection();
$itsmStmt = $itsmPdo->prepare("SELECT id, full_name, username, email, role, is_active FROM users WHERE id = ?");
$itsmStmt->execute([$_SESSION['user_id']]);
$itsmUser = $itsmStmt->fetch();

if (!$itsmUser || !(int)$itsmUser['is_active']) {
    session_destroy();
    redirect(CRM_URL . 'index.php');
}

// Oturumdaki rol DB ile senkron kalsın (rol değişikliği anında etkili olsun)
$_SESSION['user_role'] = $itsmUser['role'];

// Sayfa bazlı yetki kontrolü her dosyada requireModuleAccess() ile yapılır.
// Burada yalnızca oturum ve aktif kullanıcı kontrol edilir.
