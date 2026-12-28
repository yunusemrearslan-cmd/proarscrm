<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once INCLUDES_PATH . 'functions.php';

$pdo = getDBConnection();
$role = (string)($_SESSION['role'] ?? '');
if (!in_array($role, ['admin', 'manager'], true)) {
    http_response_code(403);
    echo 'Yetkisiz';
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $uid = (int)($_POST['user_id'] ?? 0);
    $freq = (string)($_POST['frequency'] ?? 'daily');
    if (!in_array($freq, ['daily', 'weekly', 'none'], true)) {
        $freq = 'daily';
    }
    if ($uid > 0) {
        try {
            $pdo->prepare('UPDATE users SET digest_frequency = ? WHERE id = ?')->execute([$freq, $uid]);
        } catch (Throwable $e) {
        }
    }
    header('Location: ' . BASE_URL . 'modules/admin/digest_frequency.php?saved=1');
    exit;
}

$users = [];
try {
    $stmt = $pdo->query("SELECT id, username, email, role, digest_frequency FROM users WHERE is_active = 1 ORDER BY username");
    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
}

$pageTitle = 'Özet E-posta Sıklığı';
require_once __DIR__ . '/../../includes/header.php';
?>
<div class="container-fluid px-3 px-lg-4 py-4">
    <h1 class="h4 mb-3"><i class="bi bi-envelope me-2"></i>Özet E-posta Sıklığı</h1>
    <?php if (isset($_GET['saved'])): ?>
        <div class="alert alert-success">Kaydedildi.</div>
    <?php endif; ?>
    <p class="text-muted small">Her kullanıcı için günlük özet e-postasının sıklığını seçin. Haftalık özetler pazartesi günleri gönderilir.</p>

    <div class="table-responsive">
        <table class="table table-sm table-striped align-middle">
            <thead>
                <tr>
                    <th>Kullanıcı</th>
                    <th>E-posta</th>
                    <th>Rol</th>
                    <th>Sıklık</th>
                    <th class="text-end">Kaydet</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($users as $u): ?>
                    <tr>
                        <form method="post">
                            <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                            <td><?= e($u['username']) ?></td>
                            <td class="small"><?= e($u['email']) ?></td>
                            <td class="small"><?= e($u['role']) ?></td>
                            <td>
                                <select name="frequency" class="form-select form-select-sm">
                                    <option value="daily" <?= ($u['digest_frequency'] ?? 'daily') === 'daily' ? 'selected' : '' ?>>Günlük</option>
                                    <option value="weekly" <?= ($u['digest_frequency'] ?? '') === 'weekly' ? 'selected' : '' ?>>Haftalık</option>
                                    <option value="none" <?= ($u['digest_frequency'] ?? '') === 'none' ? 'selected' : '' ?>>Kapalı</option>
                                </select>
                            </td>
                            <td class="text-end">
                                <button type="submit" class="btn btn-sm btn-app">Kaydet</button>
                            </td>
                        </form>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>