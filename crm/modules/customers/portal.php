<?php
/**
 * Proars CRM - Müşteri portal hesabı yönetimi
 *
 * Her müşteri için en fazla bir portal hesabı: e-posta + parola ile giriş,
 * yalnızca kendi teklif/sipariş/sözleşmelerini görür.
 */
$pageTitle = 'Portal Erişimi';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';
requireModuleAccess('crm.customers', 'manage');
require_once INCLUDES_PATH . 'portal_rbac.php';

$pdo = getDBConnection();
$customerId = intval($_GET['customer_id'] ?? $_POST['customer_id'] ?? 0);

$stmt = $pdo->prepare('SELECT * FROM customers WHERE id = ? AND deleted_at IS NULL');
$stmt->execute([$customerId]);
$customer = $stmt->fetch();

if (!$customer) {
    setFlashMessage('Müşteri bulunamadı.', 'danger');
    redirect(BASE_URL . 'modules/customers/index.php');
}

$backUrl = BASE_URL . 'modules/customers/portal.php?customer_id=' . $customerId;
$roleCatalog = portalRoleCatalog();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requirePostModuleAccess('crm.customers', $backUrl, 'manage');

    $action = $_POST['action'] ?? 'save';

    if ($action === 'delete') {
        $pdo->prepare('DELETE FROM portal_users WHERE customer_id = ?')->execute([$customerId]);
        auditLog('crm.customers', 'portal_users', $customerId, 'delete');
        setFlashMessage('Portal hesabı silindi.', 'success');
        redirect($backUrl);
    }

    if ($action === 'toggle') {
        $oldStmt = $pdo->prepare('SELECT id, is_active FROM portal_users WHERE customer_id = ? LIMIT 1');
        $oldStmt->execute([$customerId]);
        $oldAccount = $oldStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $pdo->prepare('UPDATE portal_users SET is_active = 1 - is_active, updated_at = NOW() WHERE customer_id = ?')
            ->execute([$customerId]);
        if ($oldAccount) {
            auditLog(
                'crm.customers',
                'portal_users',
                (int)$oldAccount['id'],
                'status_change',
                ['is_active' => (int)$oldAccount['is_active'] === 1 ? 0 : 1],
                ['is_active' => (int)$oldAccount['is_active']]
            );
        }
        setFlashMessage('Portal hesabı durumu değiştirildi.', 'success');
        redirect($backUrl);
    }

    // Kaydet / güncelle
    $email = is_string($_POST['email'] ?? null) ? mb_strtolower(trim($_POST['email'])) : '';
    $fullName = is_string($_POST['full_name'] ?? null) ? trim($_POST['full_name']) : '';
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    $role = is_string($_POST['role'] ?? null) ? trim($_POST['role']) : '';

    if ($role === '' || !isset($roleCatalog[$role])) {
        setFlashMessage('Geçersiz portal rolü seçildi.', 'danger');
        redirect($backUrl);
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        setFlashMessage('Geçerli bir e-posta adresi girin.', 'danger');
        redirect($backUrl);
    }
    if (mb_strlen($email) > 150) {
        setFlashMessage('E-posta en fazla 150 karakter olabilir.', 'danger');
        redirect($backUrl);
    }
    if (mb_strlen($fullName) > 150) {
        setFlashMessage('Ad Soyad en fazla 150 karakter olabilir.', 'danger');
        redirect($backUrl);
    }

    $stmt = $pdo->prepare('SELECT id FROM portal_users WHERE email = ? AND customer_id <> ?');
    $stmt->execute([$email, $customerId]);
    if ($stmt->fetchColumn()) {
        setFlashMessage('Bu e-posta başka bir portal hesabında kullanılıyor.', 'danger');
        redirect($backUrl);
    }

    $stmt = $pdo->prepare('SELECT id, role, email, full_name FROM portal_users WHERE customer_id = ?');
    $stmt->execute([$customerId]);
    $existing = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $existingId = (int)($existing['id'] ?? 0);
    $storedRole = (string)($existing['role'] ?? 'viewer');
    $existingRole = isset($roleCatalog[$storedRole]) ? $storedRole : 'viewer';

    if ($existingId > 0) {
        if ($password !== '' && mb_strlen($password) < 8) {
            setFlashMessage('Parola en az 8 karakter olmalıdır.', 'danger');
            redirect($backUrl);
        }

        try {
            $pdo->beginTransaction();
            $sql = 'UPDATE portal_users SET email = ?, full_name = ?, role = ?';
            $params = [$email, $fullName, $role];
            if ($password !== '') {
                $sql .= ', password_hash = ?';
                $params[] = password_hash($password, PASSWORD_DEFAULT);
            }
            $sql .= ', updated_at = NOW() WHERE id = ?';
            $params[] = $existingId;
            $pdo->prepare($sql)->execute($params);

            if ($existingRole !== $role) {
                $logged = portalRbacHistoryLog($pdo, 'user_role', [
                    'role_key'        => $role,
                    'portal_user_id'  => $existingId,
                    'customer_id'     => $customerId,
                    'target_label'    => ($fullName !== '' ? $fullName : $email) . ' (' . $email . ')',
                    'summary'         => portalRoleLabel($existingRole) . ' → ' . portalRoleLabel($role),
                    'before_data'     => ['role' => $existingRole],
                    'after_data'      => ['role' => $role],
                    'changed_by'      => (int)($_SESSION['user_id'] ?? 0),
                    'changed_by_name' => (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? ''),
                ]);
                if (!$logged) {
                    $pdo->rollBack();
                    setFlashMessage('Rol değişikliği geçmişe kaydedilemediği için hesap güncellenmedi.', 'danger');
                    redirect($backUrl);
                }
                auditLog(
                    'crm.customers',
                    'portal_users',
                    $existingId,
                    'permission_change',
                    ['role' => $role],
                    ['role' => $existingRole]
                );
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Portal hesabı güncellenemedi: ' . $e->getMessage());
            setFlashMessage(
                $e instanceof PDOException && (string)$e->getCode() === '23000'
                    ? 'Bu e-posta başka bir portal hesabında kullanılıyor.'
                    : 'Portal hesabı güncellenemedi.',
                'danger'
            );
            redirect($backUrl);
        }
        setFlashMessage($password !== '' ? 'Portal hesabı güncellendi ve parola yenilendi.' : 'Portal hesabı güncellendi.', 'success');
    } else {
        if (mb_strlen($password) < 8) {
            setFlashMessage('Yeni hesap için en az 8 karakterli bir parola girin.', 'danger');
            redirect($backUrl);
        }
        try {
            $pdo->beginTransaction();
            $pdo->prepare('INSERT INTO portal_users (customer_id, email, password_hash, full_name, role, is_active, created_at)
                           VALUES (?, ?, ?, ?, ?, 1, NOW())')
                ->execute([$customerId, $email, password_hash($password, PASSWORD_DEFAULT), $fullName, $role]);
            $newPortalUserId = (int)$pdo->lastInsertId();
            $logged = portalRbacHistoryLog($pdo, 'user_role', [
                'role_key'        => $role,
                'portal_user_id'  => $newPortalUserId,
                'customer_id'     => $customerId,
                'target_label'    => ($fullName !== '' ? $fullName : $email) . ' (' . $email . ')',
                'summary'         => '— → ' . portalRoleLabel($role),
                'before_data'     => ['role' => null],
                'after_data'      => ['role' => $role],
                'changed_by'      => (int)($_SESSION['user_id'] ?? 0),
                'changed_by_name' => (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? ''),
            ]);
            if (!$logged) {
                $pdo->rollBack();
                setFlashMessage('Rol değişikliği geçmişe kaydedilemediği için hesap oluşturulmadı.', 'danger');
                redirect($backUrl);
            }
            auditLog(
                'crm.customers',
                'portal_users',
                $newPortalUserId,
                'permission_change',
                ['role' => $role],
                ['role' => null]
            );
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Portal hesabı oluşturulamadı: ' . $e->getMessage());
            setFlashMessage(
                $e instanceof PDOException && (string)$e->getCode() === '23000'
                    ? 'Bu e-posta başka bir portal hesabında kullanılıyor.'
                    : 'Portal hesabı oluşturulamadı.',
                'danger'
            );
            redirect($backUrl);
        }
        setFlashMessage('Portal hesabı oluşturuldu. Giriş bilgilerini müşteriye iletebilirsiniz.', 'success');
    }

    redirect($backUrl);
}

$stmt = $pdo->prepare('SELECT * FROM portal_users WHERE customer_id = ? LIMIT 1');
$stmt->execute([$customerId]);
$portalUser = $stmt->fetch(PDO::FETCH_ASSOC);

$portalUrl = str_replace('/crm/', '/portal/', BASE_URL);
$customerName = getCustomerDisplayName($customer);
$suggestedEmail = mb_strtolower((string)($customer['email'] ?? ''));

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-person-badge me-2"></i>Portal Erişimi</h1>
        <div class="page-subtitle"><?= e($customerName) ?></div>
    </div>
    <div class="d-flex gap-2">
        <a href="<?= e($portalUrl) ?>" class="btn btn-outline-secondary" target="_blank" rel="noopener">
            <i class="bi bi-box-arrow-up-right me-1"></i>Portalı aç
        </a>
        <a href="view.php?id=<?= $customerId ?>" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Müşteri</a>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-7">
        <div class="card">
            <div class="card-header"><i class="bi bi-key me-2"></i><?= $portalUser ? 'Hesabı güncelle' : 'Yeni portal hesabı' ?></div>
            <div class="card-body">
                <form method="POST" action="portal.php?customer_id=<?= $customerId ?>" autocomplete="off">
                    <?= csrfField() ?>
                    <input type="hidden" name="customer_id" value="<?= $customerId ?>">
                    <input type="hidden" name="action" value="save">

                    <div class="mb-3">
                        <label class="form-label">Giriş e-postası <span class="text-danger">*</span></label>
                        <input type="email" class="form-control" name="email" required
                               value="<?= e($portalUser['email'] ?? $suggestedEmail) ?>">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Ad Soyad (portalda görünen)</label>
                        <input type="text" class="form-control" name="full_name"
                               value="<?= e($portalUser['full_name'] ?? $customer['contact_person'] ?? '') ?>">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Portal rolü</label>
                        <select class="form-select" name="role">
                            <?php $storedRole = (string)($portalUser['role'] ?? 'viewer'); ?>
                            <?php $selectedRole = isset($roleCatalog[$storedRole]) ? $storedRole : 'viewer'; ?>
                            <?php foreach ($roleCatalog as $roleKey => $roleInfo): ?>
                                <option value="<?= e($roleKey) ?>" <?= $selectedRole === $roleKey ? 'selected' : '' ?>>
                                    <?= e($roleInfo['label']) ?> — <?= e($roleInfo['description'] ?? '') ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text">Rol değişikliği yetki geçmişine kaydedilir ve Portal Rolleri sayfasından geri alınabilir.</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Parola <?= $portalUser ? '' : '<span class="text-danger">*</span>' ?></label>
                        <input type="password" class="form-control" name="password" <?= $portalUser ? '' : 'required' ?> minlength="8">
                        <div class="form-text">
                            <?= $portalUser ? 'Boş bırakırsanız mevcut parola korunur.' : 'En az 8 karakter.' ?>
                            Parolayı müşteriye güvenli bir kanaldan iletin.
                        </div>
                    </div>

                    <button type="submit" class="btn btn-app">
                        <i class="bi bi-check-lg me-1"></i><?= $portalUser ? 'Güncelle' : 'Hesap oluştur' ?>
                    </button>
                </form>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-info-circle me-2"></i>Hesap durumu</div>
            <div class="card-body">
                <?php if ($portalUser): ?>
                    <div class="d-flex justify-content-between mb-2">
                        <span class="text-muted">Durum</span>
                        <span class="badge bg-<?= (int)$portalUser['is_active'] === 1 ? 'success' : 'secondary' ?>">
                            <?= (int)$portalUser['is_active'] === 1 ? 'Aktif' : 'Devre dışı' ?>
                        </span>
                    </div>
                    <div class="d-flex justify-content-between mb-2">
                        <span class="text-muted">E-posta</span>
                        <span><?= e($portalUser['email']) ?></span>
                    </div>
                    <div class="d-flex justify-content-between mb-2">
                        <span class="text-muted">Rol</span>
                        <?php $displayRole = (string)($portalUser['role'] ?? 'viewer'); ?>
                        <span><?= e(portalRoleLabel(isset($roleCatalog[$displayRole]) ? $displayRole : 'viewer')) ?></span>
                    </div>
                    <div class="d-flex justify-content-between mb-3">
                        <span class="text-muted">Son giriş</span>
                        <span><?= $portalUser['last_login_at'] ? date('d.m.Y H:i', strtotime($portalUser['last_login_at'])) : 'Hiç giriş yapmadı' ?></span>
                    </div>
                    <div class="d-flex gap-2">
                        <form method="POST" action="portal.php?customer_id=<?= $customerId ?>" class="d-inline">
                            <?= csrfField() ?>
                            <input type="hidden" name="customer_id" value="<?= $customerId ?>">
                            <input type="hidden" name="action" value="toggle">
                            <button type="submit" class="btn btn-sm btn-outline-secondary">
                                <?= (int)$portalUser['is_active'] === 1 ? 'Devre dışı bırak' : 'Yeniden etkinleştir' ?>
                            </button>
                        </form>
                        <form method="POST" action="portal.php?customer_id=<?= $customerId ?>" class="d-inline"
                              onsubmit="return confirm('Portal hesabı silinsin mi? Müşteri artık giriş yapamaz.')">
                            <?= csrfField() ?>
                            <input type="hidden" name="customer_id" value="<?= $customerId ?>">
                            <input type="hidden" name="action" value="delete">
                            <button type="submit" class="btn btn-sm btn-outline-danger">Hesabı sil</button>
                        </form>
                    </div>
                <?php else: ?>
                    <p class="text-muted mb-0">
                        Bu müşteri için henüz portal hesabı yok. Soldaki formla oluşturduğunuzda müşteri
                        <code><?= e($portalUrl) ?></code> adresinden giriş yapabilir.
                    </p>
                <?php endif; ?>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><i class="bi bi-shield-check me-2"></i>Erişim kapsamı</div>
            <div class="card-body small text-muted">
                Portal hesabı yalnızca bu müşterinin kendi tekliflerini, siparişlerini, sözleşmelerini ve destek taleplerini görüntüler;
                başka müşteri kaydına erişemez. İşlem yetkileri seçilen role göre belirlenir.
            </div>
        </div>
    </div>
</div>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>
