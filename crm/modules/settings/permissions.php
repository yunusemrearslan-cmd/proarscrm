<?php
/**
 * Proars CRM - Admin Kontrol · Modül ve Yetki Yönetimi
 * Tüm modülleri global olarak açar/kapatır ve kullanıcı bazlı
 * none / view / manage yetkisi tanımlar.
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';

if (($_SESSION['user_role'] ?? '') !== 'admin') {
    setFlashMessage('Bu sayfaya yalnızca sistem yöneticisi erişebilir.', 'danger');
    redirect(BASE_URL . 'dashboard.php');
}

$pdo = getDBConnection();
$modules = appModules();
$accessLevels = ['none' => 'Yok', 'view' => 'Görüntüle', 'manage' => 'Yönet'];

// Kaydedilemez modüller (yönetici kendini kilitlemesin)
$protectedModules = ['crm.settings'];

$users = $pdo->query("SELECT id, full_name, username, role, is_active FROM users ORDER BY (role = 'admin') DESC, full_name ASC")->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
        redirect(BASE_URL . 'modules/settings/permissions.php');
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'modules') {
        $enabled = $_POST['enabled'] ?? [];
        $stmt = $pdo->prepare("UPDATE app_modules SET is_enabled = ? WHERE module_key = ?");
        $changes = [];
        foreach ($modules as $key => $module) {
            if (in_array($key, $protectedModules, true)) {
                continue;
            }
            $newValue = isset($enabled[$key]) ? 1 : 0;
            if ((int)$module['is_enabled'] !== $newValue) {
                $changes[$key] = ['önce' => (int)$module['is_enabled'], 'sonra' => $newValue];
            }
            $stmt->execute([$newValue, $key]);
        }
        if ($changes) {
            auditLog('crm.permissions', 'app_modules', 0, 'module_toggle', ['modüller' => $changes]);
        }
        setFlashMessage('Modül durumları güncellendi.', 'success');
        redirect(BASE_URL . 'modules/settings/permissions.php');
    }

    if ($action === 'permissions') {
        $matrix = $_POST['perm'] ?? [];
        $stmt = $pdo->prepare("INSERT INTO user_module_permissions (user_id, module_key, access) VALUES (?, ?, ?)
                               ON DUPLICATE KEY UPDATE access = VALUES(access)");
        $existing = [];
        foreach ($pdo->query('SELECT user_id, module_key, access FROM user_module_permissions')->fetchAll(PDO::FETCH_ASSOC) as $perm) {
            $existing[(int)$perm['user_id']][$perm['module_key']] = $perm['access'];
        }
        $changes = [];
        $saved = 0;
        foreach ($users as $u) {
            if ($u['role'] === 'admin') {
                continue; // admin her zaman tam yetkili
            }
            $userId = (int)$u['id'];
            foreach ($modules as $key => $module) {
                $value = $matrix[$userId][$key] ?? null;
                if (!array_key_exists($value ?? '', $accessLevels)) {
                    continue;
                }
                $stmt->execute([$userId, $key, $value]);
                $saved++;
                $previous = $existing[$userId][$key] ?? 'varsayılan';
                if ($previous !== $value) {
                    $changes[$u['username']][$key] = ['önce' => $previous, 'sonra' => $value];
                }
            }
        }
        if ($changes) {
            auditLog('crm.permissions', 'user_module_permissions', 0, 'permission_change', ['değişiklikler' => $changes]);
        }
        setFlashMessage('Kullanıcı yetkileri kaydedildi (' . $saved . ' modül ataması).', 'success');
        redirect(BASE_URL . 'modules/settings/permissions.php');
    }
}

$pageTitle = 'Admin Kontrol · Modüller ve Yetkiler';
require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-shield-lock me-2"></i>Admin Kontrol</h1>
        <p class="text-muted mb-0">Tüm modüllerin durumu ve kullanıcı bazlı yetkiler</p>
    </div>
    <a href="<?= ITSM_URL ?>" target="_blank" rel="noopener" class="btn btn-outline-primary">
        <i class="bi bi-tools me-1"></i> IT SM Uygulaması <i class="bi bi-box-arrow-up-right ms-1 small"></i>
    </a>
</div>

<div class="alert alert-info small">
    <i class="bi bi-info-circle me-1"></i>
    Yönetici (<strong>admin</strong>) rolündeki kullanıcılar her zaman tüm modüllerde tam yetkilidir.
    <strong>İşletme Yöneticisi</strong> rolü varsayılan olarak raporları görür ve IT SM çağrılarını yönetir.
    Kullanıcı rolü için IT SM ve rapor modülleri varsayılan olarak kapalıdır; buradan açabilirsiniz.
    Modül kapatıldığında o modül menüden kalkar ve sayfalara erişim engellenir.
</div>

<!-- Modül durumları -->
<div class="card mb-4">
    <div class="card-header"><i class="bi bi-grid-3x3-gap me-2"></i>Modül Durumları</div>
    <form method="POST">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="modules">
        <div class="card-body">
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Modül</th>
                            <th>Kapsam</th>
                            <th class="text-end">Durum</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($modules as $key => $module): ?>
                        <tr>
                            <td>
                                <strong><?= e($module['label']) ?></strong>
                                <div class="small text-muted"><code><?= e($key) ?></code></div>
                            </td>
                            <td>
                                <span class="badge bg-<?= $module['scope'] === 'itsm' ? 'info' : 'secondary' ?>">
                                    <?= $module['scope'] === 'itsm' ? 'IT SM' : 'CRM' ?>
                                </span>
                            </td>
                            <td class="text-end">
                                <?php if (in_array($key, $protectedModules, true)): ?>
                                    <span class="badge bg-primary">Zorunlu açık</span>
                                <?php else: ?>
                                <div class="form-check form-switch d-inline-block">
                                    <input class="form-check-input" type="checkbox" role="switch" name="enabled[<?= e($key) ?>]"
                                           id="mod_<?= e($key) ?>" <?= (int)$module['is_enabled'] === 1 ? 'checked' : '' ?>>
                                    <label class="form-check-label small" for="mod_<?= e($key) ?>">Açık</label>
                                </div>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <div class="card-footer text-end">
            <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg me-1"></i>Modül Durumlarını Kaydet</button>
        </div>
    </form>
</div>

<!-- Kullanıcı yetkileri -->
<div class="card mb-4">
    <div class="card-header"><i class="bi bi-people me-2"></i>Kullanıcı Yetkileri</div>
    <form method="POST">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="permissions">
        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0" style="min-width: 980px;">
                    <thead>
                        <tr>
                            <th style="min-width:180px;">Kullanıcı</th>
                            <?php foreach ($modules as $key => $module): ?>
                            <th class="text-center small" title="<?= e($key) ?>"><?= e(str_replace(['CRM · ', 'IT SM · '], '', $module['label'])) ?></th>
                            <?php endforeach; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($users as $u): ?>
                        <tr>
                            <td>
                                <strong><?= e($u['full_name']) ?></strong>
                                <div class="small text-muted">
                                    @<?= e($u['username']) ?> · <?= e(roleLabel($u['role'])) ?>
                                    <?php if ((int)$u['is_active'] !== 1): ?><span class="badge bg-warning text-dark">Pasif</span><?php endif; ?>
                                </div>
                            </td>
                            <?php foreach ($modules as $key => $module): ?>
                            <td class="text-center">
                                <?php if ($u['role'] === 'admin'): ?>
                                    <span class="badge bg-primary" title="Admin tüm modüllerde tam yetkili"><i class="bi bi-shield-check"></i></span>
                                <?php else: ?>
                                    <select class="form-select form-select-sm" name="perm[<?= (int)$u['id'] ?>][<?= e($key) ?>]">
                                        <?php $current = userModuleAccess((int)$u['id'], $key, $u['role']); ?>
                                        <?php foreach ($accessLevels as $lvl => $label): ?>
                                        <option value="<?= $lvl ?>" <?= $current === $lvl ? 'selected' : '' ?>><?= e($label) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                <?php endif; ?>
                            </td>
                            <?php endforeach; ?>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="form-text mt-2">
                <strong>Yok:</strong> modül görünmez. <strong>Görüntüle:</strong> listeyi/detayı okur, değiştiremez.
                <strong>Yönet:</strong> kayıt ekler, güncelleme/atama yapar.
            </div>
        </div>
        <div class="card-footer text-end">
            <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg me-1"></i>Yetkileri Kaydet</button>
        </div>
    </form>
</div>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>
