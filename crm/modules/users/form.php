<?php
/**
 * Proars CRM - Kullanıcı Ekle/Düzenle
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

if (($_SESSION['user_role'] ?? '') !== 'admin') {
    setFlashMessage('Yetkiniz yok.', 'danger');
    redirect(BASE_URL . 'dashboard.php');
}

$pdo = getDBConnection();
$editId = intval($_GET['id'] ?? 0);
$user = null;
$pageTitle = 'Yeni Kullanıcı';

if ($editId > 0) {
    $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
    $stmt->execute([$editId]);
    $user = $stmt->fetch();
    if (!$user) {
        setFlashMessage('Kullanıcı bulunamadı.', 'danger');
        redirect(BASE_URL . 'modules/users/index.php');
    }
    $pageTitle = 'Kullanıcı Düzenle';
}

$departments = $pdo->query("SELECT id, name FROM departments WHERE is_active = 1 ORDER BY name")->fetchAll();
$managerStmt = $pdo->prepare("SELECT id, full_name FROM users WHERE is_active = 1 AND id <> ? ORDER BY full_name");
$managerStmt->execute([$editId]);
$managers = $managerStmt->fetchAll();

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-person-<?= $user ? 'gear' : 'plus' ?> me-2"></i><?= e($pageTitle) ?></h1>
    </div>
    <a href="index.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i> Geri</a>
</div>

<div class="row justify-content-center">
    <div class="col-lg-8">
        <div class="card">
            <div class="card-body p-4">
                <form method="POST" action="save.php">
                    <?= csrfField() ?>
                    <input type="hidden" name="id" value="<?= $editId ?>">

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label">Ad Soyad <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="full_name" value="<?= e($user['full_name'] ?? '') ?>" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Kullanıcı Adı <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="username" value="<?= e($user['username'] ?? '') ?>" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">E-posta <span class="text-danger">*</span></label>
                            <input type="email" class="form-control" name="email" value="<?= e($user['email'] ?? '') ?>" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Rol <span class="text-danger">*</span></label>
                            <select class="form-select" name="role" required>
                                <option value="user" <?= ($user['role'] ?? '') === 'user' ? 'selected' : '' ?>>Kullanıcı</option>
                                <option value="manager" <?= ($user['role'] ?? '') === 'manager' ? 'selected' : '' ?>>İşletme Yöneticisi</option>
                                <option value="admin" <?= ($user['role'] ?? '') === 'admin' ? 'selected' : '' ?>>Yönetici</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Departman</label>
                            <select class="form-select" name="department_id">
                                <option value="">— seçilmedi —</option>
                                <?php foreach ($departments as $department): ?>
                                    <option value="<?= (int)$department['id'] ?>" <?= (int)($user['department_id'] ?? 0) === (int)$department['id'] ? 'selected' : '' ?>><?= e($department['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Yönetici / Ekip lideri</label>
                            <select class="form-select" name="manager_id">
                                <option value="">— seçilmedi —</option>
                                <?php foreach ($managers as $manager): ?>
                                    <option value="<?= (int)$manager['id'] ?>" <?= (int)($user['manager_id'] ?? 0) === (int)$manager['id'] ? 'selected' : '' ?>><?= e($manager['full_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <small class="text-muted">SLA ekip lideri ve departman yöneticisi bu hiyerarşiden çözülür.</small>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Şifre <?= $user ? '' : '<span class="text-danger">*</span>' ?></label>
                            <input type="password" class="form-control" name="password" <?= $user ? '' : 'required' ?>>
                            <?php if ($user): ?>
                                <small class="text-muted">Değiştirmek istemiyorsanız boş bırakın</small>
                            <?php endif; ?>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Durum</label>
                            <div class="form-check form-switch mt-2">
                                <input class="form-check-input" type="checkbox" name="is_active" id="isActive" <?= ($user['is_active'] ?? 1) ? 'checked' : '' ?>>
                                <label class="form-check-label" for="isActive">Aktif</label>
                            </div>
                        </div>
                    </div>

                    <div class="text-end mt-4">
                        <a href="index.php" class="btn btn-outline-secondary me-2">İptal</a>
                        <button type="submit" class="btn btn-app"><i class="bi bi-check-lg me-2"></i>Kaydet</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>
