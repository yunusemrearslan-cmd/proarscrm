<?php
/**
 * Portal login page
 *
 * Provides a simple form to log in with a portal_users account.
 * On success, sets $_SESSION['portal_customer_id'] for the duration of the visit.
 * The guard in auth_check.php (when module=portal) will redirect unauthenticated users.
 */

// Bootstrap – reuse the project's core bootstrap
require_once __DIR__ . '/../../config/app.php';
startSecureSession();

// -----------------------------------------------------------------
// If the form was submitted, try to authenticate
// -----------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !validateCSRFToken()) {
    $error = 'Güvenlik doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email    = trim($_POST['email'] ?? '');
    $password = trim($_POST['password'] ?? '');

    if (empty($email) || empty($password)) {
        $error = 'Lütfen e‑posta ve şifre girin.';
    } else {
        // Look up the portal user
        $pdo = getDBConnection();
        $stmt = $pdo->prepare('SELECT id, user_id, password_hash FROM portal_users WHERE email = ?');
        $stmt->execute([$email]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($user && password_verify($password, $user['password_hash'])) {
            // Store the customer identifier in the session.
            // We assume the associated user record has a customer_id column.
            // Adjust the line below if your schema uses a different column name.
            $_SESSION['portal_customer_id'] = $user['user_id']; // placeholder; replace with actual customer_id lookup if needed
            // Optional: record last login
            $pdo->prepare('UPDATE portal_users SET last_login = NOW() WHERE id = ?')->execute([$user['id']]);
            // Redirect back to the referring page or the portal dashboard
            $referer = $_SERVER['HTTP_REFERER'] ?? 'modules/portal/dashboard.php';
            header('Location: ' . $referer);
            exit;
        } else {
            $error = 'E‑posta veya şifre hatalı.';
        }
    }
}
?>

<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <title>Portaal Giriş</title>
    <style>
        body {font-family: Arial, sans-serif; max-width: 400px; margin: 2rem auto;}
        .form-group {margin-bottom: 1rem;}
        label {display: block; margin-bottom: 0.3rem;}
        input {width: 100%; padding: 0.5rem; box-sizing: border-box;}
        button {width: 100%; padding: 0.5rem; margin-top: 1rem;}
        .error {color: #b00; margin-bottom: 1rem;}
    </style>
</head>
<body>

<h2>Portaal Girişi</h2>

<?php if (isset($error)): ?>
    <p class="error"><?= htmlspecialchars($error) ?></p>
<?php endif; ?>

<form method="post" action="">
    <?= csrfField() ?>
    <div class="form-group">
        <label for="email">E‑posta</label>
        <input type="email" id="email" name="email" required>
    </div>
    <div class="form-group">
        <label for="password">Şifre</label>
        <input type="password" id="password" name="password" required>
    </div>
    <button type="submit">Giriş Yap</button>
</form>

<p>Hesabınız yoksa <a href="?module=portal/register"> kayıt ol</a> ya da yöneticinize ulaşın.</p>

</body>
</html>
