<?php
/**
 * Proars CRM - Müşteri Portalı · Modül ve İşlem Yetki Yönetimi
 *
 * Portal modülleri için işlem bazlı yetkileri (Görüntüleme, Onaylama, Talep Oluşturma,
 * Değiştirme, İşlem Yapma) rol bazında tanımlar.
 * Portal kullanıcılarına rol ataması müşteri kartındaki
 * "Portal Erişimi" ekranından yapılır.
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';
require_once INCLUDES_PATH . 'portal_rbac.php';

$pdo = getDBConnection();
$roleStmt = $pdo->prepare('SELECT role FROM users WHERE id = ? AND is_active = 1 LIMIT 1');
$roleStmt->execute([(int)($_SESSION['user_id'] ?? 0)]);
$currentRole = (string)$roleStmt->fetchColumn();
if ($currentRole !== 'admin') {
    $_SESSION['user_role'] = $currentRole !== '' ? $currentRole : 'user';
    setFlashMessage('Bu sayfaya yalnızca sistem yöneticisi erişebilir.', 'danger');
    redirect(BASE_URL . 'dashboard.php');
}

$roles = portalRoleCatalog();
$modules = portalModules();
$capabilities = portalCapabilities();
$portalRolesUrl = BASE_URL . 'modules/settings/portal_roles.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
        redirect($portalRolesUrl);
    }

    $action = (string)($_POST['action'] ?? '');
    if ($action === 'revert') {
        $historyId = (int)($_POST['history_id'] ?? 0);
        $revertResult = portalRbacHistoryRevert(
            $pdo,
            $historyId,
            (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Yönetici')
        );
        setFlashMessage($revertResult['message'], $revertResult['ok'] ? 'success' : 'warning');
        redirect($portalRolesUrl);
    }

    if ($action === 'save') {
        $input = is_array($_POST['perm'] ?? null) ? $_POST['perm'] : [];
        $submittedVersion = trim((string)($_POST['matrix_version'] ?? ''));
        try {
            $pdo->beginTransaction();
            portalLockRolePermissionMatrix($pdo);
            $before = portalRolePermissionMatrix($pdo);
            $currentVersion = portalRolePermissionMatrixVersion($pdo, $before);
            if ($submittedVersion === '' || !hash_equals($currentVersion, $submittedVersion)) {
                $pdo->rollBack();
                setFlashMessage('Rol yetki matrisi başka bir yönetici tarafından değiştirildi. Lütfen sayfayı yenileyip tekrar deneyin.', 'warning');
                redirect($portalRolesUrl);
            }
            $saved = portalApplyRolePermissionMatrix($pdo, $input);
            if ($saved === 0) {
                $pdo->rollBack();
                setFlashMessage('Portal rol yetkileri kaydedilemedi.', 'danger');
                redirect($portalRolesUrl);
            }
            $after = portalRolePermissionMatrix($pdo);

            $changes = [];
            foreach ($after as $roleKey => $modulePerms) {
                foreach ($modulePerms as $moduleKey => $caps) {
                    foreach ($caps as $capability => $allowed) {
                        $previous = !empty($before[$roleKey][$moduleKey][$capability]);
                        if ($previous !== (bool)$allowed) {
                            $changes[$roleKey][$moduleKey][$capability] = [
                                'önce'  => $previous ? 'var' : 'yok',
                                'sonra' => $allowed ? 'var' : 'yok',
                            ];
                        }
                    }
                }
            }
            if ($changes) {
                $logged = portalRbacHistoryLog($pdo, 'permissions', [
                    'target_label'    => 'Rol yetki matrisi',
                    'summary'         => portalPermissionChangeSummary($before, $after),
                    'before_data'     => $before,
                    'after_data'      => $after,
                    'changed_by'      => (int)($_SESSION['user_id'] ?? 0),
                    'changed_by_name' => (string)($_SESSION['full_name'] ?? ''),
                ]);
                if (!$logged) {
                    $pdo->rollBack();
                    setFlashMessage('Rol yetki değişiklikleri geçmişe kaydedilemediği için kaydedilmedi.', 'danger');
                    redirect($portalRolesUrl);
                }
                auditLog(
                    'portal.permissions',
                    'portal_role_capabilities',
                    0,
                    'permission_change',
                    ['değişiklikler' => $changes, 'sonra' => $after],
                    ['önce' => $before]
                );
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Portal rol yetkileri kaydedilemedi: ' . $e->getMessage());
            setFlashMessage('Portal rol yetkileri kaydedilemedi.', 'danger');
            redirect($portalRolesUrl);
        }
        setFlashMessage('Portal rol yetkileri kaydedildi (' . $saved . ' yetki hücresi).', 'success');
    }

    redirect($portalRolesUrl);
}

$matrix = portalRolePermissionMatrix($pdo);
$matrixVersion = portalRolePermissionMatrixVersion($pdo, $matrix);
$history = portalRbacHistoryList($pdo, 50);

$pageTitle = 'Portal Rolleri ve Yetkileri';
require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-person-vcard me-2"></i>Portal Rolleri</h1>
        <p class="text-muted mb-0">Müşteri portalında her rolün hangi modülde hangi işlemleri yapabileceğini yönetin</p>
    </div>
    <a href="<?= BASE_URL ?>modules/customers/index.php" class="btn btn-outline-secondary">
        <i class="bi bi-people me-1"></i>Müşteriler
    </a>
</div>

<div class="alert alert-info small">
    <i class="bi bi-info-circle me-1"></i>
    Yetkisi olmayan (<strong>Görüntüleme</strong> kapalı) modüller portal menüsünde görünmez ve doğrudan adresle
    açılmaya çalışıldığında <strong>403</strong> yetkisiz erişim yanıtı döner.
    <strong>Onaylama</strong> bekleyen siparişi onaylama, <strong>Talep Oluşturma</strong> yeni destek talebi açma,
    <strong>Değiştirme</strong> talebe not ekleme, sevk edilen siparişi teslim alma ve profil güncelleme yetkisi verir.
    <strong>İşlem Yapma</strong> seçildiğinde sipariş iptali dahil modüldeki tüm işlemler (görüntüleme dahil) serbest olur.
    Kullanıcıya rol ataması, müşteri kartındaki <strong>Portal Erişimi</strong> ekranından yapılır.
    <strong>Panel</strong> modülünde görüntüleme her rolde açık kalır.
</div>

<form method="POST">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="matrix_version" value="<?= e($matrixVersion) ?>">

    <?php foreach ($roles as $roleKey => $role): ?>
    <div class="card mb-4">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span><i class="bi bi-shield-lock me-2"></i><?= e($role['label']) ?></span>
            <span class="small text-muted fw-normal"><?= e($role['description']) ?></span>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table align-middle mb-0 table-mobile-cards<?= $roleKey === 'viewer' ? ' table-subtle' : '' ?>" style="min-width: 100%;">
                    <thead>
                        <tr>
                            <th style="min-width:220px;">Modül</th>
                            <?php foreach ($capabilities as $capabilityKey => $capability): ?>
                            <th class="text-center small" title="<?= e($capability['description']) ?>">
                                <?= e($capability['label']) ?>
                            </th>
                            <?php endforeach; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($modules as $moduleKey => $module): ?>
                        <tr>
                            <td data-label="Modül">
                                <div class="fw-semibold"><i class="bi <?= e($module['icon']) ?> me-1"></i><?= e($module['label']) ?></div>
                                <div class="small text-muted"><?= e($module['description']) ?></div>
                            </td>
                            <?php foreach ($capabilities as $capabilityKey => $capability): ?>
                            <td class="text-center" data-label="<?= e($capability['label']) ?>">
                                <?php if (!in_array($capabilityKey, $module['capabilities'], true)): ?>
                                    <span class="text-muted" title="Bu modülde geçerli değil">—</span>
                                <?php else: ?>
                                    <?php $checked = !empty($matrix[$roleKey][$moduleKey][$capabilityKey]); ?>
                                    <?php if ($moduleKey === 'dashboard' && $capabilityKey === 'view'): ?>
                                        <input type="hidden" name="perm[<?= e($roleKey) ?>][<?= e($moduleKey) ?>][<?= e($capabilityKey) ?>]" value="1">
                                        <input type="checkbox" class="form-check-input m-0" checked disabled
                                               aria-label="<?= e($role['label'] . ' · ' . $module['label'] . ' · ' . $capability['label']) ?>">
                                    <?php else: ?>
                                        <input type="checkbox" class="form-check-input m-0"
                                               name="perm[<?= e($roleKey) ?>][<?= e($moduleKey) ?>][<?= e($capabilityKey) ?>]"
                                               value="1" <?= $checked ? 'checked' : '' ?>
                                               aria-label="<?= e($role['label'] . ' · ' . $module['label'] . ' · ' . $capability['label']) ?>">
                                    <?php endif; ?>
                                <?php endif; ?>
                            </td>
                            <?php endforeach; ?>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <?php endforeach; ?>

    <div class="card mb-4">
        <div class="card-header"><i class="bi bi-list-check me-2"></i>İşlem Açıklamaları</div>
        <div class="card-body">
            <div class="row g-3 small">
                <?php foreach ($capabilities as $capability): ?>
                <div class="col-md-6">
                    <strong><?= e($capability['label']) ?>:</strong>
                    <?= e($capability['description']) ?>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="card-footer text-end">
            <button type="submit" class="btn btn-app"><i class="bi bi-check-lg me-1"></i>Portal Yetkilerini Kaydet</button>
        </div>
    </div>
</form>

<div class="card mb-4">
    <div class="card-header"><i class="bi bi-clock-history me-2"></i>Yetki ve Rol Geçmişi</div>
    <div class="card-body p-0">
        <?php if (empty($history)): ?>
            <div class="p-4 text-center text-muted small">Henüz yetki değişikliği veya rol ataması kaydı yok.</div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0 table-mobile-cards" style="min-width: 100%;">
                    <thead>
                        <tr>
                            <th>Tarih</th>
                            <th>İşlem</th>
                            <th>Hedef</th>
                            <th>Değişiklik</th>
                            <th>Yapan</th>
                            <th>IP</th>
                            <th>Durum</th>
                            <th class="text-end">Aksiyon</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($history as $entry): ?>
                            <?php
                            $entryType = (string)($entry['event_type'] ?? '');
                            $beforeData = json_decode((string)($entry['before_data'] ?? ''), true);
                            $afterData = json_decode((string)($entry['after_data'] ?? ''), true);
                            $hasBefore = is_array($beforeData) && !empty($beforeData);
                            $hasAfter = is_array($afterData) && !empty($afterData);
                            $isReverted = !empty($entry['reverted_at']);
                            $canRevert = !$isReverted && $hasBefore && in_array($entryType, ['permissions', 'user_role'], true);
                            $formatAuditData = static function (array $data): string {
                                $encoded = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
                                return $encoded !== false ? $encoded : '';
                            };
                            ?>
                            <tr>
                                <td class="small text-nowrap" data-label="Tarih">
                                    <?= $entry['created_at'] ? date('d.m.Y H:i', strtotime((string)$entry['created_at'])) : '-' ?>
                                </td>
                                <td data-label="İşlem">
                                    <?php if ($entryType === 'permissions'): ?>
                                        <span class="badge bg-primary">Yetki değişikliği</span>
                                    <?php elseif ($entryType === 'user_role'): ?>
                                        <span class="badge bg-info text-dark">Kullanıcı rolü</span>
                                    <?php else: ?>
                                        <span class="badge bg-secondary"><?= e($entryType) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="small" data-label="Hedef"><?= e((string)($entry['target_label'] ?? '-')) ?></td>
                                <td class="small" data-label="Değişiklik">
                                    <?= nl2br(e((string)($entry['summary'] ?? '-'))) ?>
                                    <?php if ($hasBefore || $hasAfter): ?>
                                    <details class="mt-1">
                                        <summary class="text-muted small">Önceki / yeni değerler</summary>
                                        <?php if ($hasBefore): ?>
                                            <div class="fw-semibold small mt-2">Önceki değerler</div>
                                            <pre class="small bg-light p-2 rounded mb-2" style="white-space:pre-wrap;max-height:240px;overflow:auto;"><?= e($formatAuditData($beforeData)) ?></pre>
                                        <?php endif; ?>
                                        <?php if ($hasAfter): ?>
                                            <div class="fw-semibold small">Yeni değerler</div>
                                            <pre class="small bg-light p-2 rounded mb-0" style="white-space:pre-wrap;max-height:240px;overflow:auto;"><?= e($formatAuditData($afterData)) ?></pre>
                                        <?php endif; ?>
                                    </details>
                                    <?php endif; ?>
                                </td>
                                <td class="small text-nowrap" data-label="Yapan"><?= e((string)($entry['changed_by_name'] ?? '-')) ?></td>
                                <td class="small text-nowrap" data-label="IP"><?= e((string)($entry['ip_address'] ?? '-')) ?></td>
                                <td class="small" data-label="Durum">
                                    <?php if ($isReverted): ?>
                                        <span class="badge bg-secondary">Geri alındı</span>
                                        <div class="text-muted">
                                            <?= $entry['reverted_at'] ? date('d.m.Y H:i', strtotime((string)$entry['reverted_at'])) : '' ?>
                                            <?= !empty($entry['reverted_by_name']) ? ' · ' . e((string)$entry['reverted_by_name']) : '' ?>
                                            <?= !empty($entry['reverted_by_ip']) ? ' · IP: ' . e((string)$entry['reverted_by_ip']) : '' ?>
                                        </div>
                                    <?php else: ?>
                                        <span class="badge bg-success">Aktif</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end" data-label="Aksiyon">
                                    <?php if ($canRevert): ?>
                                    <form method="POST" action="portal_roles.php" class="d-inline"
                                          onsubmit="return confirm('Bu değişiklik geri alınsın mı?')">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="revert">
                                        <input type="hidden" name="history_id" value="<?= (int)$entry['id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-warning">
                                            <i class="bi bi-arrow-counterclockwise me-1"></i>Geri al
                                        </button>
                                    </form>
                                    <?php else: ?>
                                        <span class="text-muted small">—</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
    <div class="card-footer small text-muted">
        Yetki matrisi kayıtları tüm rolleri önceki hâline döndürür. Kullanıcı rolü kayıtları, ilgili portal hesabına önceki rolü yeniden atar.
        Son 50 kayıt gösterilir.
    </div>
</div>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>
