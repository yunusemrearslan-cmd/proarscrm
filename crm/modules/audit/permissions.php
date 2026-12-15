<?php
/**
 * Proars CRM - Yetki & Denetim İzi · Yetki Matrisi
 *
 * Kim hangi modüle hangi seviyede erişiyor (anlık, salt-okunur) ve son
 * yetki değişiklikleri. Düzenleme tek yerden yapılır: Admin Kontrol.
 */
$pageTitle = 'Yetki Matrisi';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';

$pdo = getDBConnection();
$modules = appModules();
$users = $pdo->query("SELECT id, full_name, username, role, is_active FROM users
                      ORDER BY (role = 'admin') DESC, full_name ASC")->fetchAll();

$accessLabels = ['none' => 'Yok', 'view' => 'Görüntüle', 'manage' => 'Yönet'];
$accessBadges = ['none' => 'secondary', 'view' => 'info', 'manage' => 'success'];

// Yetki değişiklikleri (son 20)
$stmt = $pdo->prepare("SELECT a.*, u.full_name
                       FROM audit_log a
                       LEFT JOIN users u ON u.id = a.user_id
                       WHERE a.action IN ('permission_change', 'module_toggle', 'create', 'update', 'delete')
                         AND a.module_key IN ('crm.permissions', 'crm.users')
                       ORDER BY a.id DESC LIMIT 20");
$stmt->execute();
$history = $stmt->fetchAll(PDO::FETCH_ASSOC);

$actionLabels = auditActionLabels();

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-diagram-3 me-2"></i>Yetki Matrisi</h1>
        <p class="text-muted mb-0">Kullanıcı × modül erişim seviyeleri ve son değişiklikler</p>
    </div>
    <div class="d-flex gap-2">
        <a href="<?= BASE_URL ?>modules/audit/index.php" class="btn btn-outline-secondary"><i class="bi bi-clock-history me-1"></i>Denetim İzi</a>
        <a href="<?= BASE_URL ?>modules/settings/permissions.php" class="btn btn-app"><i class="bi bi-pencil-square me-1"></i>Yetkileri Düzenle</a>
    </div>
</div>

<div class="row g-3 mb-4">
    <?php
    $counts = ['admin' => 0, 'manager' => 0, 'user' => 0, 'passive' => 0];
    foreach ($users as $u) {
        $counts[$u['role']] = ($counts[$u['role']] ?? 0) + 1;
        if ((int)$u['is_active'] !== 1) {
            $counts['passive']++;
        }
    }
    $cards = [
        ['Yönetici', $counts['admin'], 'primary', 'shield-check'],
        ['İşletme Yöneticisi', $counts['manager'], 'info', 'briefcase'],
        ['Kullanıcı', $counts['user'], 'secondary', 'person'],
        ['Pasif hesap', $counts['passive'], 'warning', 'person-slash'],
    ];
    ?>
    <?php foreach ($cards as [$label, $count, $color, $icon]): ?>
        <div class="col-6 col-lg-3">
            <div class="card h-100">
                <div class="card-body">
                    <div class="text-muted small text-uppercase"><?= e($label) ?></div>
                    <div class="d-flex align-items-center justify-content-between">
                        <span class="fs-3 fw-bold"><?= (int)$count ?></span>
                        <i class="bi bi-<?= e($icon) ?> fs-4 text-<?= e($color) ?>"></i>
                    </div>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<div class="card mb-4">
    <div class="card-header"><i class="bi bi-grid-3x3-gap me-2"></i>Erişim Matrisi</div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0" style="min-width: 900px;">
                <thead>
                    <tr>
                        <th style="min-width:200px;">Kullanıcı</th>
                        <?php foreach ($modules as $key => $module): ?>
                            <th class="text-center small" title="<?= e($module['label']) ?>">
                                <?= e(str_replace(['CRM · ', 'IT SM · '], '', $module['label'])) ?>
                                <?php if ((int)$module['is_enabled'] !== 1): ?>
                                    <div class="text-danger" style="font-size:.62rem;">kapalı</div>
                                <?php endif; ?>
                            </th>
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
                            <?php $access = userModuleAccess((int)$u['id'], $key, $u['role']); ?>
                            <td class="text-center">
                                <?php if ((int)$module['is_enabled'] !== 1): ?>
                                    <span class="text-muted">–</span>
                                <?php else: ?>
                                    <span class="badge bg-<?= e($accessBadges[$access] ?? 'secondary') ?>" title="<?= e($module['label']) ?>: <?= e($accessLabels[$access] ?? $access) ?>">
                                        <?= e(['none' => '∅', 'view' => 'G', 'manage' => 'Y'][$access] ?? '?') ?>
                                    </span>
                                <?php endif; ?>
                            </td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <div class="card-footer small text-muted">
        <strong>G</strong> görüntüleme, <strong>Y</strong> yönetim, <strong>∅</strong> erişim yok, <strong>–</strong> modül kapalı.
        Değişiklikler yalnızca <a href="<?= BASE_URL ?>modules/settings/permissions.php">Admin Kontrol</a> ekranından yapılır ve burada iz bırakır.
    </div>
</div>

<div class="card">
    <div class="card-header"><i class="bi bi-clock-history me-2"></i>Son yetki ve kullanıcı işlemleri</div>
    <div class="card-body p-0">
        <?php if (!$history): ?>
            <div class="p-4 text-center text-muted small">Henüz yetki veya kullanıcı işlemi kaydedilmedi.</div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-sm mb-0 align-middle">
                    <thead><tr><th>Zaman</th><th>Kullanıcı</th><th>İşlem</th><th>Kayıt</th><th>Detay</th></tr></thead>
                    <tbody>
                    <?php foreach ($history as $row): ?>
                        <tr>
                            <td class="small text-nowrap"><?= formatDate($row['created_at'], 'd.m.Y H:i') ?></td>
                            <td class="small"><?= e($row['full_name'] ?? 'Sistem') ?></td>
                            <td><span class="badge bg-<?= e(auditActionBadge((string)$row['action'])) ?>"><?= e($actionLabels[$row['action']] ?? $row['action']) ?></span></td>
                            <td class="small"><code><?= e($row['table_name']) ?></code></td>
                            <td class="small text-muted">
                                <?php $new = auditDecode($row['new_values']); ?>
                                <?= e(mb_substr(implode(', ', array_map(
                                    static fn($k, $v) => $k . '=' . (is_scalar($v) ? $v : json_encode($v, JSON_UNESCAPED_UNICODE)),
                                    array_keys($new),
                                    array_values($new)
                                )), 0, 110)) ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>
