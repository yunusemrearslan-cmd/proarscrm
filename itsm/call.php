<?php
/** Proars IT SM - Çağrı detayı */
require_once __DIR__ . '/includes/auth.php';
requireModuleAccess('itsm.calls', 'view');
require_once INCLUDES_PATH . 'calls.php';

$pdo = getDBConnection();
$userId = (int)$_SESSION['user_id'];
$role = (string)($_SESSION['user_role'] ?? 'user');
$canManage = canAccessModule('itsm.calls', 'manage');
$id = (int)($_GET['id'] ?? 0);
$call = $id > 0 ? callsGet($pdo, $id) : null;
if (!$call) {
    setFlashMessage('Çağrı bulunamadı.', 'danger');
    redirect(ITSM_URL . 'calls.php');
}
if (!callsCanAccess($call, $userId, $role)) {
    http_response_code(403);
    echo '<!DOCTYPE html><html lang="tr"><head><meta charset="UTF-8"><title>Yetkisiz Erişim</title></head><body><h1>Yetkisiz Erişim</h1><p>Bu çağrı kaydına erişim yetkiniz yok.</p></body></html>';
    exit;
}
$stmt = $pdo->prepare('SELECT n.*, u.full_name AS author_name FROM call_notes n LEFT JOIN users u ON u.id = n.author_user_id WHERE n.call_id = ? ORDER BY n.id ASC');
$stmt->execute([$id]);
$notes = $stmt->fetchAll(PDO::FETCH_ASSOC);
$stmt = $pdo->prepare('SELECT e.*, u.full_name AS user_name FROM call_events e LEFT JOIN users u ON u.id = e.user_id WHERE e.call_id = ? ORDER BY e.id ASC');
$stmt->execute([$id]);
$events = $stmt->fetchAll(PDO::FETCH_ASSOC);
$stmt = $pdo->prepare('SELECT * FROM call_participants WHERE call_id = ? ORDER BY id ASC');
$stmt->execute([$id]);
$participants = $stmt->fetchAll(PDO::FETCH_ASSOC);
$statusLabels = ['ringing' => 'Aranıyor', 'answered' => 'Görüşmede', 'held' => 'Beklemede', 'ended' => 'Sonlandı'];
$statusBadges = ['ringing' => 'warning text-dark', 'answered' => 'success', 'held' => 'info', 'ended' => 'secondary'];
$eventLabels = [
    'created' => 'Kayıt oluşturuldu', 'dialing' => 'Arama başlatıldı', 'incoming' => 'Gelen arama',
    'answered' => 'Cevaplandı', 'hold' => 'Bekletme', 'unhold' => 'Bekletmeden alındı',
    'mute' => 'Sessiz alındı', 'unmute' => 'Sessizden çıkarıldı', 'dtmf' => 'Tuş takımı', 'note' => 'Görüşme notu',
    'outcome' => 'Kapanış durumu', 'link' => 'Kayıt bağlantısı', 'ended' => 'Çağrı sonlandı',
    'transfer_blind' => 'Kör aktarım', 'transfer_consult' => 'Danışma araması', 'transfer_complete' => 'Danışmalı aktarım',
    'transfer_cancel' => 'Danışma iptali', 'add_call' => 'İlave arama', 'ticket_created' => 'ITSM çağrısı oluşturuldu',
    'originate_failed' => 'Arama başlatılamadı', 'control_failed' => 'İşlem hatası', 'claimed' => 'Çağrı üstlenildi',
    'recovered' => 'Otomatik kapatıldı', 'transfer_consult_ready' => 'Danışma hedefi cevaplandı',
    'add_call_ready' => 'İlave arama cevaplandı',
];
$num = $call['direction'] === 'inbound' ? $call['from_number'] : $call['to_number'];
$pageTitle = 'Çağrı ' . $call['call_no'];
require_once __DIR__ . '/includes/header.php';
?>
<div class="calls-page">
<div class="page-header">
    <div>
        <div class="small text-muted mb-1"><a href="<?= ITSM_URL ?>calls.php" class="text-decoration-none"><i class="bi bi-arrow-left me-1"></i>Çağrı Merkezi</a> · <?= e($call['call_no']) ?></div>
        <h1><i class="bi bi-telephone me-2"></i><?= e($num ?: 'Bilinmeyen numara') ?></h1>
        <p class="text-muted mb-0"><?= e($call['customer_name'] ?: 'Müşteri eşleşmedi') ?> · <?= formatDate($call['started_at'], 'd.m.Y H:i') ?></p>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <?php if ($canManage && $call['status'] !== 'ended'): ?>
        <button type="button" class="btn btn-app" data-call-open="<?= (int)$call['id'] ?>"><i class="bi bi-window-stack me-1"></i>Çağrı Penceresini Aç</button>
        <?php endif; ?>
        <?php if (canAccessModule('itsm.tickets', 'manage') && empty($call['ticket_id']) && !empty($call['customer_id'])): ?>
        <a href="<?= ITSM_URL ?>ticket_new.php?call_id=<?= (int)$call['id'] ?>" class="btn btn-outline-primary"><i class="bi bi-headset me-1"></i>ITSM Çağrısı Oluştur</a>
        <?php elseif (!empty($call['ticket_id']) && canAccessModule('itsm.tickets', 'view')): ?>
        <a href="<?= ITSM_URL ?>ticket.php?id=<?= (int)$call['ticket_id'] ?>" class="btn btn-outline-success"><i class="bi bi-headset me-1"></i><?= e($call['ticket_no'] ?: ('#' . (int)$call['ticket_id'])) ?></a>
        <?php endif; ?>
    </div>
</div>
<div class="row g-4">
    <div class="col-lg-5">
        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-info-circle me-2"></i>Çağrı Bilgileri</div>
            <div class="card-body">
                <table class="table table-borderless table-sm mb-0">
                    <tr><th class="text-muted" style="width:140px;">Çağrı No</th><td><?= e($call['call_no']) ?></td></tr>
                    <tr><th class="text-muted">Yön</th><td><span class="badge bg-<?= $call['direction'] === 'inbound' ? 'success' : 'primary' ?>"><?= $call['direction'] === 'inbound' ? 'Gelen' : 'Giden' ?></span></td></tr>
                    <tr><th class="text-muted">Numara</th><td><strong><?= e($num ?: '—') ?></strong></td></tr>
                    <tr><th class="text-muted">Müşteri</th><td><?= e($call['customer_name'] ?: 'Eşleşmedi') ?></td></tr>
                    <tr><th class="text-muted">Ajan</th><td><?= e($call['agent_name'] ?: '—') ?></td></tr>
                    <tr><th class="text-muted">Durum</th><td><span class="badge bg-<?= $statusBadges[$call['status']] ?? 'secondary' ?>"><?= e($statusLabels[$call['status']] ?? $call['status']) ?></span></td></tr>
                    <tr><th class="text-muted">Kapanış</th><td><?php if (!empty($call['outcome_label'])): ?><span class="badge bg-<?= e($call['outcome_badge'] ?: 'secondary') ?>"><?= e($call['outcome_label']) ?></span><?php else: ?><span class="text-muted">—</span><?php endif; ?></td></tr>
                    <tr><th class="text-muted">Süre</th><td><?= e(callsFormatDuration((int)$call['duration_seconds'])) ?></td></tr>
                    <tr><th class="text-muted">Aktivite</th><td><?= !empty($call['activity_id']) ? '#' . (int)$call['activity_id'] : '—' ?></td></tr>
                </table>
            </div>
        </div>
    </div>
    <div class="col-lg-7">
        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-journal-text me-2"></i>Görüşme Notları</div>
            <div class="card-body">
                <?php if (!$notes): ?><p class="text-muted mb-0">Henüz görüşme notu girilmemiş.</p><?php endif; ?>
                <?php foreach ($notes as $n): ?>
                <div class="mb-3 pb-3 border-bottom">
                    <div class="small text-muted mb-1"><?= e($n['author_name'] ?: 'Kullanıcı') ?> · <?= formatDate($n['updated_at'], 'd.m.Y H:i') ?></div>
                    <div class="call-detail-pre"><?= e($n['body'] ?: '—') ?></div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php if ($participants): ?>
        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-people me-2"></i>Aktarma / İlave Arama Katılımcıları</div>
            <div class="card-body p-0"><div class="table-responsive"><table class="table table-sm mb-0"><thead><tr><th>Rol</th><th>Numara / Dahili</th><th>Katılım</th><th>Ayrılma</th></tr></thead><tbody>
            <?php foreach ($participants as $p): ?><tr><td><?= e(['transfer' => 'Aktarılan', 'consult' => 'Danışma', 'third' => 'İlave katılımcı'][$p['role']] ?? $p['role']) ?></td><td><?= e($p['number'] ?: '—') ?></td><td class="small text-muted"><?= formatDate($p['joined_at'], 'd.m.Y H:i:s') ?></td><td class="small text-muted"><?= $p['left_at'] ? formatDate($p['left_at'], 'd.m.Y H:i:s') : '—' ?></td></tr><?php endforeach; ?>
            </tbody></table></div></div>
        </div>
        <?php endif; ?>
        <div class="card">
            <div class="card-header"><i class="bi bi-clock-history me-2"></i>Olay Geçmişi</div>
            <div class="card-body">
                <?php foreach ($events as $ev): ?>
                <div class="d-flex gap-3 mb-2">
                    <div class="small text-muted text-nowrap" style="min-width:130px;"><?= formatDate($ev['created_at'], 'd.m.Y H:i:s') ?></div>
                    <div><span class="fw-semibold small"><?= e($eventLabels[$ev['event_type']] ?? $ev['event_type']) ?></span><?php if (!empty($ev['user_name'])): ?><span class="small text-muted"> · <?= e($ev['user_name']) ?></span><?php endif; ?><?php if (!empty($ev['message'])): ?><div class="small"><?= e($ev['message']) ?></div><?php endif; ?></div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
</div>
</div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
