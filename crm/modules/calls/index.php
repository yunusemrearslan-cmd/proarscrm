<?php
/** Proars CRM - Çağrı Merkezi listesi ve hızlı arama */
$pageTitle = 'Çağrı Merkezi';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'calls.php';
requireModuleAccess('crm.calls', 'view');

$pdo = getDBConnection();
$userId = (int)$_SESSION['user_id'];
$role = (string)($_SESSION['user_role'] ?? 'user');
$canManage = canAccessModule('crm.calls', 'manage');
$isAdmin = $role === 'admin';

$showDeleted = (string)($_GET['deleted'] ?? '') === '1';

$q = trim((string)($_GET['q'] ?? ''));
$statusFilter = (string)($_GET['status'] ?? 'all');
$direction = (string)($_GET['direction'] ?? '');
$outcomeFilter = (int)($_GET['outcome'] ?? 0);

$where = [];
$params = [];
if ($showDeleted) {
    $where[] = 'c.deleted_at IS NOT NULL';
} else {
    $where[] = 'c.deleted_at IS NULL';
}
if (!$isAdmin) {
    $where[] = '(c.agent_user_id = ? OR c.agent_user_id IS NULL OR c.created_by = ?)';
    $params[] = $userId;
    $params[] = $userId;
}
if (in_array($statusFilter, ['ringing', 'answered', 'held', 'ended'], true)) {
    $where[] = 'c.status = ?';
    $params[] = $statusFilter;
}
if (in_array($direction, ['inbound', 'outbound'], true)) {
    $where[] = 'c.direction = ?';
    $params[] = $direction;
}
if ($outcomeFilter > 0) {
    $where[] = 'c.outcome_id = ?';
    $params[] = $outcomeFilter;
}
if ($q !== '') {
    $like = '%' . $q . '%';
    $digits = preg_replace('/\D+/', '', $q);
    $where[] = "(c.call_no LIKE ? OR c.from_number LIKE ? OR c.to_number LIKE ? OR c.interaction_note LIKE ? OR cu.company_name LIKE ? OR CONCAT(COALESCE(cu.first_name,''), ' ', COALESCE(cu.last_name,'')) LIKE ?" . (strlen($digits) >= 3 ? ' OR c.from_number LIKE ? OR c.to_number LIKE ?' : '') . ')';
    array_push($params, $like, $like, $like, $like, $like, $like);
    if (strlen($digits) >= 3) {
        array_push($params, '%' . $digits . '%', '%' . $digits . '%');
    }
}
$sql = "SELECT c.*, cu.customer_type AS cu_type, cu.company_name AS cu_company, cu.first_name AS cu_first, cu.last_name AS cu_last,
        co.label AS outcome_label, co.badge AS outcome_badge, u.full_name AS agent_name, t.ticket_no AS ticket_no
    FROM calls c
    LEFT JOIN customers cu ON cu.id = c.customer_id
    LEFT JOIN call_outcomes co ON co.id = c.outcome_id
    LEFT JOIN users u ON u.id = c.agent_user_id
    LEFT JOIN tickets t ON t.id = c.ticket_id";
if ($where) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}
$sql .= ' ORDER BY c.id DESC LIMIT 100';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$calls = $stmt->fetchAll(PDO::FETCH_ASSOC);
$outcomes = callsOutcomes($pdo, false);
$pageCsrf = callsCsrfToken();
$deletedTotal = (int)$pdo->query("SELECT COUNT(*) FROM calls WHERE deleted_at IS NOT NULL")->fetchColumn();

$statusLabels = ['ringing' => 'Aranıyor', 'answered' => 'Görüşmede', 'held' => 'Beklemede', 'ended' => 'Sonlandı'];
$statusBadges = ['ringing' => 'warning text-dark', 'answered' => 'success', 'held' => 'info', 'ended' => 'secondary'];

require_once INCLUDES_PATH . 'header.php';
?>
<div class="calls-page">
<div class="page-header">
    <div>
        <h1><i class="bi bi-telephone-fill me-2"></i>Çağrı Merkezi</h1>
        <p class="text-muted mb-0"><?= count($calls) ?> çağrı listeleniyor<?= $isAdmin ? '' : ' · kendi ve atanmamış çağrılarınız' ?></p>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <a href="<?= BASE_URL ?>modules/activities/index.php" class="btn btn-outline-secondary"><i class="bi bi-check2-square me-1"></i>Aktiviteler</a>
        <?php if (canAccessModule('crm.softphone', 'manage')): ?>
        <a href="<?= BASE_URL ?>modules/softphone/index.php" class="btn btn-outline-success"><i class="bi bi-headset me-1"></i>WebRTC Telefon</a>
        <?php endif; ?>
        <?php if ($isAdmin): ?>
        <a href="<?= BASE_URL ?>modules/calls/settings.php" class="btn btn-outline-primary"><i class="bi bi-gear me-1"></i>Santral Ayarları</a>
        <?php endif; ?>
        <a href="index.php<?= $showDeleted ? '' : '?deleted=1' ?>" class="btn btn-outline-secondary"><i class="bi bi-archive me-1"></i> Silinenler (<?= (int)$deletedTotal ?>)</a>
    </div>
</div>

<?php if ($canManage): ?>
<div class="card mb-4">
    <div class="card-header"><i class="bi bi-dialpad me-2"></i>Müşteri Ara ve Hızlı Arama</div>
    <div class="card-body">
        <div class="row g-3">
            <div class="col-lg-7">
                <label class="form-label small fw-semibold" for="callSearch">Müşteri, kişi, firma veya telefon ara</label>
                <div class="quick-dial">
                    <input type="search" class="form-control" id="callSearch" placeholder="Örn. Acme, Ayşe Yılmaz veya 0532..." autocomplete="off">
                    <div class="search-results" id="callSearchResults"></div>
                </div>
            </div>
            <div class="col-lg-5">
                <label class="form-label small fw-semibold" for="callQuickPhone">Numara girerek ara</label>
                <div class="quick-dial">
                    <div class="d-flex gap-2">
                        <input type="tel" class="form-control" id="callQuickPhone" placeholder="Örn. 0532 000 00 00" autocomplete="off">
                        <button type="button" class="btn btn-primary text-nowrap" id="callQuickDial"><i class="bi bi-telephone me-1"></i>Ara</button>
                    </div>
                    <div class="form-text">Arama kaydı otomatik oluşturulur ve aktivite olarak eklenir.</div>
                </div>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<div class="card mb-4">
    <div class="card-body">
        <form method="GET" class="row g-2 align-items-end">
            <?php if ($showDeleted): ?><input type="hidden" name="deleted" value="1"><?php endif; ?>
            <div class="col-md-4">
                <label class="form-label small" for="fq">Ara</label>
                <input type="text" class="form-control form-control-sm" id="fq" name="q" value="<?= e($q) ?>" placeholder="Çağrı no, numara, müşteri, not...">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small" for="fstatus">Durum</label>
                <select class="form-select form-select-sm" id="fstatus" name="status">
                    <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>Tümü</option>
                    <?php foreach ($statusLabels as $k => $l): ?>
                    <option value="<?= e($k) ?>" <?= $statusFilter === $k ? 'selected' : '' ?>><?= e($l) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small" for="fdirection">Yön</label>
                <select class="form-select form-select-sm" id="fdirection" name="direction">
                    <option value="">Tümü</option>
                    <option value="inbound" <?= $direction === 'inbound' ? 'selected' : '' ?>>Gelen</option>
                    <option value="outbound" <?= $direction === 'outbound' ? 'selected' : '' ?>>Giden</option>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small" for="foutcome">Kapanış</label>
                <select class="form-select form-select-sm" id="foutcome" name="outcome">
                    <option value="0">Tümü</option>
                    <?php foreach ($outcomes as $o): ?>
                    <option value="<?= (int)$o['id'] ?>" <?= $outcomeFilter === (int)$o['id'] ? 'selected' : '' ?>><?= e($o['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2 d-flex gap-2">
                <button type="submit" class="btn btn-sm btn-primary flex-fill"><i class="bi bi-search me-1"></i>Filtrele</button>
                <a href="index.php" class="btn btn-sm btn-outline-secondary" title="Temizle"><i class="bi bi-x-lg"></i></a>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-body p-0">
        <?php if (!$calls): ?>
        <div class="p-5 text-center text-muted">
            <i class="bi bi-telephone fs-1 d-block mb-2 opacity-50"></i>
            <?= $showDeleted ? 'Silinen çağrı yok.' : 'Bu filtreyle çağrı kaydı bulunamadı.' ?>
        </div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th>Tarih</th>
                        <th>Yön</th>
                        <th>Numara</th>
                        <th>Müşteri</th>
                        <th>Ajan</th>
                        <th>Durum</th>
                        <th>Kapanış</th>
                        <th>Not</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($calls as $c):
                    $cname = getCustomerDisplayName([
                        'customer_type' => $c['cu_type'] ?? '', 'company_name' => $c['cu_company'] ?? '',
                        'first_name' => $c['cu_first'] ?? '', 'last_name' => $c['cu_last'] ?? '',
                    ]);
                    $num = $c['direction'] === 'inbound' ? $c['from_number'] : $c['to_number'];
                    ?>
                    <tr>
                        <td class="text-nowrap small text-muted"><?= formatDate($c['started_at'], 'd.m.Y H:i') ?><div class="text-muted"><?= e($c['call_no']) ?></div></td>
                        <td><span class="badge bg-<?= $c['direction'] === 'inbound' ? 'success' : 'primary' ?>"><?= $c['direction'] === 'inbound' ? 'Gelen' : 'Giden' ?></span></td>
                        <td class="text-nowrap"><?= e($num ?: '—') ?></td>
                        <td>
                            <?php if (!empty($c['customer_id'])): ?>
                            <a href="<?= BASE_URL ?>modules/customers/view.php?id=<?= (int)$c['customer_id'] ?>" class="text-decoration-none fw-semibold"><?= e($cname) ?></a>
                            <?php else: ?><span class="text-muted">—</span><?php endif; ?>
                            <?php if (!empty($c['ticket_id'])): ?><div class="small"><a href="<?= ITSM_URL ?>ticket.php?id=<?= (int)$c['ticket_id'] ?>" target="_blank" rel="noopener"><?= e($c['ticket_no'] ?: ('#' . (int)$c['ticket_id'])) ?></a></div><?php endif; ?>
                        </td>
                        <td class="small"><?= e($c['agent_name'] ?: '—') ?></td>
                        <td><span class="badge bg-<?= $statusBadges[$c['status']] ?? 'secondary' ?>"><?= e($statusLabels[$c['status']] ?? $c['status']) ?></span></td>
                        <td><?php if (!empty($c['outcome_label'])): ?><span class="badge bg-<?= e($c['outcome_badge'] ?: 'secondary') ?>"><?= e($c['outcome_label']) ?></span><?php else: ?><span class="text-muted">—</span><?php endif; ?></td>
                        <td class="mini-note small"><?= e($c['interaction_note'] ?: '—') ?></td>
                        <td class="text-end text-nowrap">
                            <a href="detail.php?id=<?= (int)$c['id'] ?>" class="btn btn-sm btn-outline-secondary" title="Detay"><i class="bi bi-eye"></i></a>
                            <?php if ($canManage && $c['status'] !== 'ended'): ?>
                            <button type="button" class="btn btn-sm btn-outline-primary" data-call-open="<?= (int)$c['id'] ?>" title="Çağrı penceresi"><i class="bi bi-telephone"></i></button>
                            <?php endif; ?>
                            <?php if ($canManage): ?>
                            <?php if ($showDeleted): ?>
                            <form method="POST" action="restore.php" class="d-inline" onsubmit="return confirm('Bu çağrı geri yüklenecek. Emin misiniz?')">
                                <?= csrfField() ?>
                                <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-outline-success" title="Geri Yükle"><i class="bi bi-arrow-counterclockwise"></i></button>
                            </form>
                            <?php else: ?>
                            <form method="POST" action="delete.php" class="d-inline" onsubmit="return confirm('Bu çağrı silinecek. Silinenler listesinden geri yükleyebilirsiniz. Emin misiniz?')">
                                <?= csrfField() ?>
                                <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger" title="Sil"><i class="bi bi-trash"></i></button>
                            </form>
                            <?php endif; ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>
</div>

<?php if ($canManage): ?>
<script>
(function () {
    var token = <?= json_encode($pageCsrf) ?>;
    var apiUrl = <?= json_encode(BASE_URL . 'modules/calls/api.php') ?>;
    var input = document.getElementById('callSearch');
    var box = document.getElementById('callSearchResults');
    var timer = null;
    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]; }); }
    function render(list) {
        if (!list.length) { box.innerHTML = '<div class="small text-muted p-2">Sonuç bulunamadı.</div>'; return; }
        box.innerHTML = list.map(function (r) {
            return '<div class="search-result"><div><div class="fw-semibold">' + esc(r.name) + '</div><div class="small text-muted">' + esc(r.phone || 'Telefon yok') + '</div></div>' +
                '<button type="button" class="btn btn-sm btn-outline-primary text-nowrap" data-call-start="1" data-call-customer="' + (r.customer_id || '') + '" data-call-contact="' + (r.contact_id || '') + '" data-call-phone="' + esc(r.phone || '') + '">' +
                '<i class="bi bi-telephone me-1"></i>' + (r.phone ? 'Ara' : 'Seç') + '</button></div>';
        }).join('');
    }
    if (input) {
        input.addEventListener('input', function () {
            clearTimeout(timer);
            var q = input.value.trim();
            if (q.length < 2) { box.innerHTML = ''; return; }
            timer = setTimeout(function () {
                fetch(apiUrl, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' }, body: new URLSearchParams({ action: 'search', csrf_token: token, q: q }).toString() })
                    .then(function (r) { return r.json(); })
                    .then(function (j) { if (j.ok) { render(j.results || []); } })
                    .catch(function () {});
            }, 300);
        });
    }
    var quickBtn = document.getElementById('callQuickDial');
    if (quickBtn) {
        quickBtn.addEventListener('click', function () {
            var phone = document.getElementById('callQuickPhone').value.trim();
            if (!phone) { document.getElementById('callQuickPhone').focus(); return; }
            if (window.ProarsCalls) { window.ProarsCalls.start({ phone: phone }); }
        });
    }
})();
</script>
<?php endif; ?>
<?php require_once INCLUDES_PATH . 'footer.php'; ?>
