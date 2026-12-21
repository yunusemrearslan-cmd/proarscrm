<?php
/** Proars CRM - Çağrı detayı (salt okunur kayıt + notlar + olay geçmişi) */
$pageTitle = 'Çağrı Detayı';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'calls.php';

$pdo = getDBConnection();
$userId = (int)$_SESSION['user_id'];
$role = (string)($_SESSION['user_role'] ?? 'user');
$canManage = canAccessModule('crm.calls', 'manage');
$id = (int)($_GET['id'] ?? 0);
$call = $id > 0 ? callsGet($pdo, $id) : null;

if (!$call) {
    setFlashMessage('Çağrı bulunamadı.', 'danger');
    redirect(BASE_URL . 'modules/calls/index.php');
}
if (!callsCanAccess($call, $userId, $role)) {
    http_response_code(403);
    echo '<!DOCTYPE html><html lang="tr"><head><meta charset="UTF-8"><title>Yetkisiz Erişim</title></head><body><h1>Yetkisiz Erişim</h1><p>Bu çağrı kaydına erişim yetkiniz yok.</p></body></html>';
    exit;
}

$notesStmt = $pdo->prepare('SELECT n.*, u.full_name AS author_name FROM call_notes n LEFT JOIN users u ON u.id = n.author_user_id WHERE n.call_id = ? ORDER BY n.id ASC');
$notesStmt->execute([$id]);
$notes = $notesStmt->fetchAll(PDO::FETCH_ASSOC);

$eventsStmt = $pdo->prepare('SELECT e.*, u.full_name AS user_name FROM call_events e LEFT JOIN users u ON u.id = e.user_id WHERE e.call_id = ? ORDER BY e.id ASC');
$eventsStmt->execute([$id]);
$events = $eventsStmt->fetchAll(PDO::FETCH_ASSOC);

$partsStmt = $pdo->prepare('SELECT * FROM call_participants WHERE call_id = ? ORDER BY id ASC');
$partsStmt->execute([$id]);
$participants = $partsStmt->fetchAll(PDO::FETCH_ASSOC);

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
$linkedLabels = callsAllowedLinkTypes();
$linkedUrl = '';
if ($call['linked_type'] === 'customer' && $call['linked_id']) $linkedUrl = BASE_URL . 'modules/customers/view.php?id=' . (int)$call['linked_id'];
elseif ($call['linked_type'] === 'quote' && $call['linked_id']) $linkedUrl = BASE_URL . 'modules/quotes/view.php?id=' . (int)$call['linked_id'];
elseif ($call['linked_type'] === 'order' && $call['linked_id']) $linkedUrl = BASE_URL . 'modules/orders/view.php?id=' . (int)$call['linked_id'];
elseif (($call['linked_type'] === 'ticket' || !empty($call['ticket_id'])) && ($call['linked_id'] || $call['ticket_id'])) $linkedUrl = ITSM_URL . 'ticket.php?id=' . (int)($call['ticket_id'] ?: $call['linked_id']);

require_once INCLUDES_PATH . 'header.php';
?>
<div class="calls-page">
<div class="page-header">
    <div>
        <div class="small text-muted mb-1"><a href="index.php" class="text-decoration-none"><i class="bi bi-arrow-left me-1"></i>Çağrı Merkezi</a> · <?= e($call['call_no']) ?></div>
        <h1><i class="bi bi-telephone me-2"></i><?= e($num ?: 'Bilinmeyen numara') ?></h1>
        <p class="text-muted mb-0"><?= e($call['customer_name'] ?: 'Müşteri eşleşmedi') ?> · <?= formatDate($call['started_at'], 'd.m.Y H:i') ?></p>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <?php if ($canManage && $call['status'] !== 'ended'): ?>
        <button type="button" class="btn btn-app" data-call-open="<?= (int)$call['id'] ?>"><i class="bi bi-window-stack me-1"></i>Çağrı Penceresini Aç</button>
        <?php endif; ?>
        <?php if ($canManage && !empty($call['customer_id'])): ?>
        <button type="button" class="btn btn-outline-primary" data-call-start="1"
                data-call-customer="<?= (int)$call['customer_id'] ?>"
                data-call-phone="<?= e($call['customer_id'] && $call['direction'] === 'inbound' ? ($call['from_number'] ?? '') : ($call['to_number'] ?? '')) ?>"
                data-call-linked-type="customer" data-call-linked-id="<?= (int)$call['customer_id'] ?>">
            <i class="bi bi-telephone-outbound me-1"></i>Tekrar Ara
        </button>
        <?php endif; ?>
        <?php if ($canManage): ?>
        <form method="POST" action="delete.php" class="d-inline" onsubmit="return confirm('Bu çağrı silinecek. Silinenler listesinden geri yükleyebilirsiniz. Emin misiniz?')">
            <?= csrfField() ?>
            <input type="hidden" name="id" value="<?= (int)$call['id'] ?>">
            <button type="submit" class="btn btn-outline-danger"><i class="bi bi-trash me-1"></i>Sil</button>
        </form>
        <?php endif; ?>
        <a href="index.php" class="btn btn-outline-secondary"><i class="bi bi-list me-1"></i>Liste</a>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-5">
        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-info-circle me-2"></i>Çağrı Bilgileri</div>
            <div class="card-body">
                <table class="table table-borderless table-sm mb-0">
                    <tr><th class="text-muted" style="width:150px;">Çağrı No</th><td><?= e($call['call_no']) ?></td></tr>
                    <tr><th class="text-muted">Yön</th><td><span class="badge bg-<?= $call['direction'] === 'inbound' ? 'success' : 'primary' ?>"><?= $call['direction'] === 'inbound' ? 'Gelen' : 'Giden' ?></span></td></tr>
                    <tr><th class="text-muted">Numara</th><td><strong><?= e($num ?: '—') ?></strong></td></tr>
                    <tr><th class="text-muted">Dahili</th><td><?= e($call['extension'] ?: '—') ?></td></tr>
                    <tr><th class="text-muted">Müşteri</th><td>
                        <?php if (!empty($call['customer_id'])): ?><a href="<?= BASE_URL ?>modules/customers/view.php?id=<?= (int)$call['customer_id'] ?>"><?= e($call['customer_name']) ?></a>
                        <?php else: ?><span class="text-muted">Eşleşmedi</span><?php endif; ?>
                    </td></tr>
                    <tr><th class="text-muted">Bağlı Kayıt</th><td>
                        <?= e($linkedLabels[$call['linked_type']] ?? $call['linked_type']) ?><?= $call['linked_id'] ? ' #' . (int)$call['linked_id'] : '' ?>
                        <?php if ($linkedUrl !== ''): ?> · <a href="<?= e($linkedUrl) ?>" target="_blank" rel="noopener">Aç</a><?php endif; ?>
                    </td></tr>
                    <tr><th class="text-muted">Ajan</th><td><?= e($call['agent_name'] ?: '—') ?></td></tr>
                    <tr><th class="text-muted">Durum</th><td><span class="badge bg-<?= $statusBadges[$call['status']] ?? 'secondary' ?>"><?= e($statusLabels[$call['status']] ?? $call['status']) ?></span></td></tr>
                    <tr><th class="text-muted">Kapanış</th><td>
                        <?php if (!empty($call['outcome_label'])): ?><span class="badge bg-<?= e($call['outcome_badge'] ?: 'secondary') ?>"><?= e($call['outcome_label']) ?></span><?php else: ?><span class="text-muted">—</span><?php endif; ?>
                    </td></tr>
                    <tr><th class="text-muted">Süre</th><td><?= e(callsFormatDuration((int)$call['duration_seconds'])) ?></td></tr>
                    <tr><th class="text-muted">Santral</th><td><?= e($call['provider']) ?></td></tr>
                    <tr><th class="text-muted">Aktivite</th><td>
                        <?php if (!empty($call['activity_id'])): ?><a href="<?= BASE_URL ?>modules/activities/detail.php?id=<?= (int)$call['activity_id'] ?>">Aktiviteyi Gör</a><?php else: ?>—<?php endif; ?>
                    </td></tr>
                <?php if (canAccessModule('itsm.tickets', 'manage') && empty($call['ticket_id']) && !empty($call['customer_id'])): ?>
                <a href="<?= ITSM_URL ?>ticket_new.php?call_id=<?= (int)$call['id'] ?>" target="_blank" rel="noopener" class="btn btn-outline-primary btn-sm mt-3"><i class="bi bi-headset me-1"></i>ITSM Çağrısı Oluştur</a>
                <?php endif; ?>
                <?php if (!empty($call['ticket_id'])): ?>
                <div class="mt-3"><a href="<?= ITSM_URL ?>ticket.php?id=<?= (int)$call['ticket_id'] ?>" target="_blank" rel="noopener" class="btn btn-outline-success btn-sm"><i class="bi bi-headset me-1"></i>ITSM Çağrısı: <?= e($call['ticket_no'] ?: ('#' . (int)$call['ticket_id'])) ?></a></div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-lg-7">
        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-journal-text me-2"></i>Görüşme Notları</span>
                <span class="small text-muted">Notlar silinmez; yalnız eklenir ve güncellenir.</span>
            </div>
            <div class="card-body">
                <?php if (!$notes): ?>
                    <p class="text-muted mb-0">Henüz görüşme notu girilmemiş.</p>
                <?php else: ?>
                    <?php foreach ($notes as $n): ?>
                    <div class="mb-3 pb-3 border-bottom">
                        <div class="small text-muted mb-1"><?= e($n['author_name'] ?: 'Kullanıcı') ?> · <?= formatDate($n['updated_at'], 'd.m.Y H:i') ?></div>
                        <div class="call-detail-pre"><?= e($n['body'] ?: '—') ?></div>
                    </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($participants): ?>
        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-people me-2"></i>Aktarma / İlave Arama Katılımcıları</div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-sm mb-0 align-middle">
                        <thead><tr><th>Rol</th><th>Numara / Dahili</th><th>Katılım</th><th>Ayrılma</th></tr></thead>
                        <tbody>
                        <?php foreach ($participants as $p): ?>
                            <tr>
                                <td><span class="badge bg-secondary"><?= e(['transfer' => 'Aktarılan', 'consult' => 'Danışma', 'third' => 'İlave katılımcı'][$p['role']] ?? $p['role']) ?></span></td>
                                <td><?= e($p['number'] ?: '—') ?></td>
                                <td class="small text-muted"><?= formatDate($p['joined_at'], 'd.m.Y H:i:s') ?></td>
                                <td class="small text-muted"><?= $p['left_at'] ? formatDate($p['left_at'], 'd.m.Y H:i:s') : '—' ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <div class="card">
            <div class="card-header"><i class="bi bi-clock-history me-2"></i>Olay Geçmişi</div>
            <div class="card-body">
                <?php if (!$events): ?>
                    <p class="text-muted mb-0">Olay kaydı yok.</p>
                <?php else: ?>
                    <?php foreach ($events as $ev): ?>
                    <div class="d-flex gap-3 mb-2">
                        <div class="small text-muted text-nowrap" style="min-width:130px;"><?= formatDate($ev['created_at'], 'd.m.Y H:i:s') ?></div>
                        <div>
                            <span class="fw-semibold small"><?= e($eventLabels[$ev['event_type']] ?? $ev['event_type']) ?></span>
                            <?php if (!empty($ev['user_name'])): ?><span class="small text-muted">· <?= e($ev['user_name']) ?></span><?php endif; ?>
                            <?php if (!empty($ev['message'])): ?><div class="small" style="white-space:pre-line;"><?= e($ev['message']) ?></div><?php endif; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
</div>
<?php require_once INCLUDES_PATH . 'footer.php'; ?>
