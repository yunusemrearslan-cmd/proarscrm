<?php
/**
 * Proars CRM - IT SM SLA Eskalasyon Ayarları
 *
 * Atanan kişi → ekip lideri → departman yöneticisi zinciri; her seviyenin
 * eşiği çağrının SLA penceresinin yüzdesidir. Kayıt
 * settings.itsm_sla_escalation_config içine yazılır.
 */
$pageTitle = 'SLA Eskalasyonu';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'sla_escalation.php';

$pdo = getDBConnection();
$config = itsmEscalationConfig();
$levels = $config['levels'];
$users = $pdo->query("SELECT id, full_name FROM users WHERE is_active = 1 ORDER BY full_name")->fetchAll(PDO::FETCH_ASSOC);
$lastRun = (string)getSetting('itsm_escalation_last_run', '');

$recentStmt = $pdo->query("SELECT e.*, t.ticket_no, t.subject
                           FROM ticket_escalations e
                           JOIN tickets t ON t.id = e.ticket_id
                           ORDER BY e.created_at DESC, e.id DESC
                           LIMIT 15");
$recent = $recentStmt->fetchAll(PDO::FETCH_ASSOC);

$statusLabels = ['sent' => ['Bildirildi', 'success'], 'failed' => ['Gönderilemedi', 'danger'], 'skipped' => ['Atlandı', 'secondary']];

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-diagram-2 me-2"></i>SLA Eskalasyonu</h1>
        <div class="page-subtitle">Atanan kişi → ekip lideri → departman yöneticisi · eşikler SLA penceresinin yüzdesidir</div>
    </div>
    <a href="<?= ITSM_URL ?>index.php" class="btn btn-outline-secondary"><i class="bi bi-speedometer2 me-1"></i> Servis Paneli</a>
</div>

<?php $unassignedUserLevels = array_filter($levels, static fn(array $level): bool => $level['recipient'] === 'user' && empty($level['user_id'])); ?>
<?php if ($unassignedUserLevels): ?>
<div class="alert alert-warning">
    <i class="bi bi-exclamation-triangle me-1"></i>
    Belirli kullanıcı seçilen seviyelerde kullanıcı alanı boş. Kaydetmeden önce bir kullanıcı seçin.
</div>
<?php endif; ?>

<form method="POST" action="save.php">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="itsm_escalation">

    <div class="card mb-3">
        <div class="card-header d-flex justify-content-between align-items-center">
            <span><i class="bi bi-list-ol me-2"></i>Eskalasyon Seviyeleri</span>
            <div class="form-check form-switch">
                <input class="form-check-input" type="checkbox" name="enabled" id="escalationEnabled" value="1" <?= $config['enabled'] ? 'checked' : '' ?>>
                <label class="form-check-label small" for="escalationEnabled">Eskalasyon açık</label>
            </div>
        </div>
        <div class="card-body">
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead>
                        <tr>
                            <th style="width:70px;">Seviye</th>
                            <th>Ad</th>
                            <th style="width:170px;">Eşik (SLA %)</th>
                            <th style="width:170px;">Alıcı</th>
                            <th>Kullanıcı / Kural</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($levels as $index => $level): ?>
                        <tr>
                            <td>
                                <span class="badge bg-dark"><?= (int)$level['level'] ?></span>
                                <input type="hidden" name="levels[<?= $index ?>][level]" value="<?= (int)$level['level'] ?>">
                            </td>
                            <td><input type="text" class="form-control" name="levels[<?= $index ?>][label]" value="<?= e($level['label']) ?>" maxlength="60" required></td>
                            <td><input type="number" class="form-control" name="levels[<?= $index ?>][threshold_pct]" value="<?= e((string)(float)$level['threshold_pct']) ?>" min="1" max="1000" step="1" required></td>
                            <td>
                                <select class="form-select js-escalation-recipient" name="levels[<?= $index ?>][recipient]">
                                    <option value="assignee" <?= $level['recipient'] === 'assignee' ? 'selected' : '' ?>>Atanan kişi</option>
                                    <option value="team_lead" <?= $level['recipient'] === 'team_lead' ? 'selected' : '' ?>>Ekip lideri</option>
                                    <option value="department_manager" <?= $level['recipient'] === 'department_manager' ? 'selected' : '' ?>>Departman yöneticisi</option>
                                    <option value="user" <?= $level['recipient'] === 'user' ? 'selected' : '' ?>>Belirli kullanıcı (manuel)</option>
                                </select>
                            </td>
                            <td>
                                <select class="form-select js-escalation-user" name="levels[<?= $index ?>][user_id]">
                                    <option value=""><?= e(itsmEscalationRecipientAutoLabel($level['recipient'])) ?></option>
                                    <?php foreach ($users as $user): ?>
                                        <option value="<?= (int)$user['id'] ?>" <?= (int)$level['user_id'] === (int)$user['id'] ? 'selected' : '' ?>><?= e($user['full_name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <div class="form-text"><?= e(itsmEscalationRecipientRuleLabel($level['recipient'])) ?></div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="form-text mt-3">
                %50 = SLA süresinin yarısı. Atanan kişi çağrının sorumlusuna gider. Ekip lideri atanan
                kullanıcının yöneticisine, yönetici yoksa departman yöneticisine gider. Departman yöneticisi
                ekip liderinin yöneticisine, yönetici yoksa departman yöneticisine gider. Atanan kişi yoksa
                2. ve 3. seviyeler aktif bir yöneticiye (önce işletme yöneticisi, sonra sistem yöneticisi)
                gider. Departman ve yönetici atamalarını Kullanıcılar formundan yönetin. Alıcı bulunamazsa
                seviye “atlandı” olarak kaydedilir; alıcı tanımlandığında yeniden denenir. Eşik geçen tüm
                seviyeler aynı turda bildirilir.
            </div>
        </div>
    </div>

    <div class="d-flex gap-2 mb-4 align-items-center">
        <button type="submit" class="btn btn-app btn-lg"><i class="bi bi-check-lg me-1"></i> Kaydet</button>
        <a href="itsm_escalation.php" class="btn btn-outline-secondary btn-lg">Geri al</a>
        <span class="small text-muted ms-2">Son çalışma: <?= $lastRun !== '' ? e(formatDate($lastRun, 'd.m.Y H:i')) : 'henüz çalışmadı' ?></span>
    </div>
</form>

<div class="card">
    <div class="card-header"><i class="bi bi-clock-history me-2"></i>Son Eskalasyonlar</div>
    <div class="card-body p-0">
        <?php if (empty($recent)): ?>
            <div class="p-4 text-muted small">Henüz eskalasyon kaydı yok.</div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead><tr><th>Çağrı</th><th>Seviye</th><th>Alıcı</th><th>Durum</th><th>Tarih</th></tr></thead>
                    <tbody>
                    <?php foreach ($recent as $row): ?>
                        <?php [$statusText, $statusColor] = $statusLabels[$row['status']] ?? [$row['status'], 'secondary']; ?>
                        <tr>
                            <td>
                                <a href="<?= ITSM_URL ?>ticket.php?id=<?= (int)$row['ticket_id'] ?>" class="text-decoration-none">
                                    <?= e($row['ticket_no']) ?>
                                </a>
                                <div class="small text-muted"><?= e(mb_substr($row['subject'], 0, 60)) ?></div>
                            </td>
                            <td class="small"><?= (int)$row['level'] ?>. <?= e($row['level_label']) ?></td>
                            <td class="small"><?= e($row['recipient_email'] !== '' ? $row['recipient_email'] : '—') ?></td>
                            <td><span class="badge bg-<?= e($statusColor) ?>"><?= e($statusText) ?></span></td>
                            <td class="small text-muted"><?= e(formatDate($row['created_at'], 'd.m.Y H:i')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<script>
document.querySelectorAll('.js-escalation-recipient').forEach(function (recipientSelect) {
    var row = recipientSelect.closest('tr');
    var userSelect = row ? row.querySelector('.js-escalation-user') : null;
    if (!userSelect) return;
    function syncUserSelect() {
        var manual = recipientSelect.value === 'user';
        userSelect.disabled = !manual;
        userSelect.required = manual;
    }
    recipientSelect.addEventListener('change', syncUserSelect);
    syncUserSelect();
});
</script>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>
