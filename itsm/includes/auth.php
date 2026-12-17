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

// Fallback guard: kullanıcının açabileceği hiçbir IT SM sayfası yoksa
// sayfa kendi requireModuleAccess() çağrısını unutsa bile erişimi engelle.
if (itsmLandingPage() === null) {
    http_response_code(403);
    echo '<!DOCTYPE html><html lang="tr"><head><meta charset="UTF-8"><title>Yetkisiz Erişim | ' . e(APP_BRAND) . '</title>'
        . '<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"></head>'
        . '<body class="bg-light"><div class="container py-5"><div class="card shadow-sm"><div class="card-body p-4">'
        . '<h1 class="h4 text-danger"><i class="bi bi-shield-lock me-2"></i>Yetkisiz Erişim</h1>'
        . '<p class="mb-3">IT SM uygulaması için yetkiniz bulunmuyor.</p>'
        . '<a class="btn btn-primary" href="' . e(CRM_URL) . 'dashboard.php">CRM Paneline Dön</a>'
        . '</div></div></div></body></html>';
    exit;
}

// Sayfa bazlı yetki kontrolü her dosyada requireModuleAccess() ile yapılır.
