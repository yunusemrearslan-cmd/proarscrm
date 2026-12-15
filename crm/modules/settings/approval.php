<?php
/**
 * Proars CRM - Satın Alma Onay Akışı (görsel yapılandırma)
 *
 * Adımlar sürükle-bırak ile sıralanır; her adımda tutar bandı, onaylayıcı
 * ve eskale süresi tanımlanır. Kayıt settings.po_workflow_config içine yazılır
 * (kod değişikliği gerekmez).
 */
$pageTitle = 'Satın Alma Onay Akışı';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'approval_workflow.php';

$pdo = getDBConnection();
$steps = poWorkflowSteps();
$users = $pdo->query("SELECT id, full_name FROM users WHERE is_active = 1 ORDER BY full_name")->fetchAll(PDO::FETCH_ASSOC);
$currency = getSetting('default_currency', 'TRY');

$pendingStmt = $pdo->query("SELECT * FROM purchase_orders
                            WHERE (approval_status IS NULL OR approval_status <> 'approved')
                              AND status NOT IN ('received', 'cancelled')
                              AND deleted_at IS NULL
                            ORDER BY created_at ASC LIMIT 25");
$pending = [];
foreach ($pendingStmt->fetchAll(PDO::FETCH_ASSOC) as $po) {
    $state = poApprovalState($pdo, $po);
    if ($state['required']) {
        $pending[] = ['po' => $po, 'state' => $state];
    }
}

$money = static fn(float $value): string => number_format($value, 2, ',', '.') . ' ' . $currency;

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-diagram-3 me-2"></i>Satın Alma Onay Akışı</h1>
        <div class="page-subtitle">Adımları sürükleyerek sıralayın · tutar bandı · onaylayıcı · eskale süresi</div>
    </div>
    <a href="../purchase/index.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i> Satın Alma</a>
</div>

<form method="POST" action="save.php" id="workflowForm">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="approval">
    <input type="hidden" name="step_order" id="stepOrder" value="<?= e(implode(',', array_column($steps, 'id'))) ?>">

    <div class="card mb-3">
        <div class="card-body">
            <label class="form-label fw-semibold">Onay eşiği (<?= e($currency) ?>)</label>
            <input type="number" step="0.01" min="0" class="form-control" name="threshold"
                   value="<?= e((string)poApprovalThreshold()) ?>">
            <div class="form-text">
                Bu tutarın altındaki siparişler onay akışına girmez (0 = eşik yok).
                Eşik sunucu tarafında saklanır; sipariş formundan gönderilen tutar ya da eşik değerleri dikkate alınmaz.
            </div>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-header d-flex justify-content-between align-items-center">
            <span><i class="bi bi-list-check me-2"></i>Onay Adımları</span>
            <button type="button" class="btn btn-sm btn-app" id="addStep"><i class="bi bi-plus-lg me-1"></i> Adım ekle</button>
        </div>
        <div class="card-body">
            <div id="steps" class="d-flex flex-column gap-2"></div>
            <div class="form-text mt-3">
                Tutarı bir adımın bandına giren sipariş, listedeki sırayla o bandın <strong>tüm</strong> adımlarını geçer.
                Aynı banda iki adım koyarsanız (ör. 0 – boş) sıralı çift onay uygulanır.
                Siparişin kendi <code>approval_threshold</code> değeri değil, yukarıdaki <strong>onay eşiği</strong> ayarı geçerlidir.
                Onaylayıcı kişi seçilmezse adımın rolü geçerlidir (admin = yönetici).
            </div>
        </div>
    </div>

    <div class="d-flex gap-2 mb-4">
        <button type="submit" class="btn btn-app btn-lg"><i class="bi bi-check-lg me-1"></i> Akışı kaydet</button>
        <a href="approval.php" class="btn btn-outline-secondary btn-lg">Geri al</a>
    </div>
</form>

<div class="card">
    <div class="card-header"><i class="bi bi-hourglass-split me-2"></i>Bekleyen Onaylar</div>
    <div class="card-body p-0">
        <?php if (empty($pending)): ?>
            <div class="empty-state">
                <div class="empty-state-icon"><i class="bi bi-check2-circle"></i></div>
                <h5>Bekleyen onay yok</h5>
                <p>Onay akışına takılan satın alma siparişi bulunmuyor.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead>
                        <tr>
                            <th>PO</th>
                            <th>Tedarikçi</th>
                            <th class="text-end">Tutar</th>
                            <th>Adım</th>
                            <th>Onaylayıcı</th>
                            <th class="text-end">Durum</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($pending as $item): ?>
                        <?php $state = $item['state']; $po = $item['po']; ?>
                        <tr>
                            <td><a href="../purchase/form.php?id=<?= (int)$po['id'] ?>" class="text-decoration-none fw-semibold"><?= e($po['po_no']) ?></a></td>
                            <td><?= e($po['supplier_name']) ?></td>
                            <td class="text-end"><?= e($money((float)$po['grand_total'])) ?></td>
                            <td><?= e($state['current']['label'] ?? '-') ?></td>
                            <td><?= e($state['approver_name'] !== '' ? $state['approver_name'] : ($state['approver_role'] === 'admin' ? 'Yönetici (rol)' : 'Kullanıcı (rol)')) ?></td>
                            <td class="text-end">
                                <?php if ($state['overdue']): ?>
                                    <span class="badge bg-danger"><?= $state['escalated'] ? 'Eskale edildi' : 'Gecikti' ?></span>
                                <?php else: ?>
                                    <span class="badge bg-warning text-dark">Bekliyor</span>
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

<template id="stepTemplate">
    <div class="card step-card" draggable="true">
        <div class="card-body">
            <div class="d-flex align-items-center gap-2 mb-2">
                <span class="step-handle text-muted" style="cursor:grab;"><i class="bi bi-grip-vertical"></i></span>
                <span class="badge bg-secondary step-no"></span>
                <input type="text" class="form-control form-control-sm step-label" name="" placeholder="Adım adı (ör. Finans onayı)">
                <button type="button" class="btn btn-sm btn-outline-danger remove-step"><i class="bi bi-trash"></i></button>
            </div>
            <div class="row g-2">
                <div class="col-md-3">
                    <label class="form-label small mb-1">Alt tutar (>)</label>
                    <input type="number" step="0.01" min="0" class="form-control form-control-sm step-min" name="">
                </div>
                <div class="col-md-3">
                    <label class="form-label small mb-1">Üst tutar (≤, boş = sınırsız)</label>
                    <input type="number" step="0.01" min="0" class="form-control form-control-sm step-max" name="">
                </div>
                <div class="col-md-3">
                    <label class="form-label small mb-1">Onaylayıcı kişi</label>
                    <select class="form-select form-select-sm step-user" name="">
                        <option value="">Rol geçerli</option>
                        <?php foreach ($users as $user): ?>
                            <option value="<?= (int)$user['id'] ?>"><?= e($user['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label small mb-1">Rol</label>
                    <select class="form-select form-select-sm step-role" name="">
                        <option value="admin">Yönetici</option>
                        <option value="user">Kullanıcı</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label small mb-1">Eskale süresi (saat, 0 = yok)</label>
                    <input type="number" min="0" class="form-control form-control-sm step-hours" name="">
                </div>
                <div class="col-md-3">
                    <label class="form-label small mb-1">Eskale edilecek kişi</label>
                    <select class="form-select form-select-sm step-escalate" name="">
                        <option value="">Yok</option>
                        <?php foreach ($users as $user): ?>
                            <option value="<?= (int)$user['id'] ?>"><?= e($user['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
        </div>
    </div>
</template>

<script>
(function () {
    var stepsEl = document.getElementById('steps');
    var template = document.getElementById('stepTemplate');
    var orderInput = document.getElementById('stepOrder');
    var counter = 0;

    function indexFields(card, stepId) {
        card.dataset.stepId = stepId;
        var map = {
            'step-label': 'label', 'step-min': 'min_amount', 'step-max': 'max_amount',
            'step-user': 'approver_user_id', 'step-role': 'approver_role',
            'step-hours': 'escalate_hours', 'step-escalate': 'escalate_user_id'
        };
        Object.keys(map).forEach(function (cls) {
            var el = card.querySelector('.' + cls);
            if (el) { el.name = 'steps[' + stepId + '][' + map[cls] + ']'; }
        });
    }

    function syncOrder() {
        var ids = [];
        stepsEl.querySelectorAll('.step-card').forEach(function (card, i) {
            ids.push(card.dataset.stepId);
            var badge = card.querySelector('.step-no');
            if (badge) { badge.textContent = i + 1; }
        });
        orderInput.value = ids.join(',');
    }

    function buildStep(data) {
        var card = template.content.firstElementChild.cloneNode(true);
        var stepId = data.id || ('st' + Date.now().toString(36) + (counter++));
        indexFields(card, stepId);
        card.querySelector('.step-label').value = data.label || '';
        card.querySelector('.step-min').value = data.min_amount || 0;
        card.querySelector('.step-max').value = (data.max_amount === null || data.max_amount === undefined) ? '' : data.max_amount;
        card.querySelector('.step-user').value = data.approver_user_id || '';
        card.querySelector('.step-role').value = data.approver_role || 'admin';
        card.querySelector('.step-hours').value = data.escalate_hours || 0;
        card.querySelector('.step-escalate').value = data.escalate_user_id || '';
        return card;
    }

    function addStep(data) {
        stepsEl.appendChild(buildStep(data || {}));
        syncOrder();
    }

    stepsEl.addEventListener('click', function (event) {
        var remove = event.target.closest('.remove-step');
        if (!remove) { return; }
        if (stepsEl.querySelectorAll('.step-card').length <= 1) {
            alert('En az bir onay adımı gerekli.');
            return;
        }
        remove.closest('.step-card').remove();
        syncOrder();
    });

    // Sürükle-bırak sıralama
    var dragging = null;
    stepsEl.addEventListener('dragstart', function (event) {
        var card = event.target.closest('.step-card');
        if (!card) { return; }
        dragging = card;
        card.classList.add('opacity-50');
        event.dataTransfer.effectAllowed = 'move';
        try { event.dataTransfer.setData('text/plain', card.dataset.stepId); } catch (e) {}
    });
    stepsEl.addEventListener('dragover', function (event) {
        event.preventDefault();
        if (!dragging) { return; }
        var target = event.target.closest('.step-card');
        if (!target || target === dragging) { return; }
        var rect = target.getBoundingClientRect();
        var after = (event.clientY - rect.top) > rect.height / 2;
        stepsEl.insertBefore(dragging, after ? target.nextSibling : target);
    });
    stepsEl.addEventListener('dragend', function () {
        if (dragging) { dragging.classList.remove('opacity-50'); }
        dragging = null;
        syncOrder();
    });

    document.getElementById('addStep').addEventListener('click', function () { addStep(); });

    <?php foreach ($steps as $step): ?>
    addStep(<?= json_encode($step, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>);
    <?php endforeach; ?>
})();
</script>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>
