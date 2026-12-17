<?php
/**
 * Proars CRM - Entegrasyonlar
 *
 * Giden webhook / Slack / Teams entegrasyonları, olay abonelikleri, test
 * gönderimi ve teslim geçmişi (tekrar deneme dahil).
 */
$pageTitle = 'Entegrasyonlar';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';
require_once INCLUDES_PATH . 'integrations.php';

$pdo = getDBConnection();
$events = integrationEvents();
$types = integrationTypeLabels();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
        redirect(BASE_URL . 'modules/integrations/index.php');
    }

    $action = $_POST['action'] ?? '';
    $id = (int)($_POST['id'] ?? 0);

    $stmt = $pdo->prepare('SELECT * FROM integrations WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $integration = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($action === 'delete' && $integration) {
        $pdo->prepare('DELETE FROM integrations WHERE id = ?')->execute([$id]);
        auditLog('crm.integrations', 'integrations', $id, 'delete', null, ['name' => $integration['name'], 'type' => $integration['type']]);
        setFlashMessage('Entegrasyon silindi.', 'success');
        redirect(BASE_URL . 'modules/integrations/index.php');
    }

    if ($action === 'toggle' && $integration) {
        $pdo->prepare('UPDATE integrations SET is_active = 1 - is_active, updated_at = NOW() WHERE id = ?')->execute([$id]);
        auditLog('crm.integrations', 'integrations', $id, 'update', ['is_active' => 1 - (int)$integration['is_active']], ['is_active' => (int)$integration['is_active']]);
        setFlashMessage('Entegrasyon durumu değiştirildi.', 'success');
        redirect(BASE_URL . 'modules/integrations/index.php');
    }

    if (($action === 'test' || $action === 'retry') && $integration) {
        $result = $action === 'test'
            ? integrationSendTest($id)
            : integrationRetry((int)($_POST['delivery_id'] ?? 0));

        if ($result === null) {
            setFlashMessage('Teslim kaydı bulunamadı.', 'danger');
        } elseif ($result['ok']) {
            setFlashMessage('Gönderim başarılı (HTTP ' . $result['code'] . ', ' . $result['delivery_id'] . ' numaralı kayıt).', 'success');
        } else {
            setFlashMessage('Gönderim başarısız: ' . $result['error'], 'danger');
        }
        redirect(BASE_URL . 'modules/integrations/index.php?edit=' . $id);
    }

    if ($action === 'save') {
        $form = [
            'name' => trim((string)($_POST['name'] ?? '')),
            'type' => (string)($_POST['type'] ?? 'webhook'),
            'endpoint_url' => trim((string)($_POST['endpoint_url'] ?? '')),
            'secret' => (string)($_POST['secret'] ?? ''),
            'events' => array_values(array_intersect((array)($_POST['events'] ?? []), array_keys($events))),
            'is_active' => isset($_POST['is_active']) ? 1 : 0,
        ];

        if ($form['name'] === '' || !integrationValidUrl($form['endpoint_url'])) {
            setFlashMessage('Ad zorunludur ve adres geçerli bir http/https URL olmalıdır.', 'danger');
            redirect(BASE_URL . 'modules/integrations/index.php' . ($id > 0 ? '?edit=' . $id : ''));
        }
        if (!array_key_exists($form['type'], $types)) {
            $form['type'] = 'webhook';
        }
        if (!$form['events']) {
            setFlashMessage('En az bir olay seçmelisiniz.', 'danger');
            redirect(BASE_URL . 'modules/integrations/index.php' . ($id > 0 ? '?edit=' . $id : ''));
        }

        $eventsJson = json_encode($form['events'], JSON_UNESCAPED_UNICODE);

        if ($integration) {
            $secret = $form['secret'] !== '' ? secretEncrypt($form['secret']) : $integration['secret'];
            if (isset($_POST['secret_clear'])) {
                $secret = null;
            }
            $pdo->prepare('UPDATE integrations SET name = ?, type = ?, endpoint_url = ?, secret = ?, events = ?, is_active = ?, updated_at = NOW() WHERE id = ?')
                ->execute([$form['name'], $form['type'], $form['endpoint_url'], $secret, $eventsJson, $form['is_active'], $id]);
            auditLog('crm.integrations', 'integrations', $id, 'update', [
                'name' => $form['name'], 'type' => $form['type'], 'endpoint_url' => $form['endpoint_url'],
                'events' => $form['events'], 'is_active' => $form['is_active'],
            ], [
                'name' => $integration['name'], 'type' => $integration['type'], 'endpoint_url' => $integration['endpoint_url'],
                'events' => integrationSubscribedEvents($integration), 'is_active' => (int)$integration['is_active'],
            ]);
            setFlashMessage('Entegrasyon güncellendi.', 'success');
        } else {
            $secret = $form['secret'] !== '' ? secretEncrypt($form['secret']) : null;
            $pdo->prepare('INSERT INTO integrations (name, type, endpoint_url, secret, events, is_active, created_at)
                           VALUES (?, ?, ?, ?, ?, ?, NOW())')
                ->execute([$form['name'], $form['type'], $form['endpoint_url'], $secret, $eventsJson, $form['is_active']]);
            $newId = (int)$pdo->lastInsertId();
            auditLog('crm.integrations', 'integrations', $newId, 'create', [
                'name' => $form['name'], 'type' => $form['type'], 'endpoint_url' => $form['endpoint_url'],
                'events' => $form['events'], 'is_active' => $form['is_active'],
            ]);
            setFlashMessage('Entegrasyon eklendi.', 'success');
        }

        redirect(BASE_URL . 'modules/integrations/index.php');
    }
}

$integrations = $pdo->query('SELECT i.*,
                                    (SELECT COUNT(*) FROM integration_deliveries d WHERE d.integration_id = i.id) AS delivery_count,
                                    (SELECT COUNT(*) FROM integration_deliveries d WHERE d.integration_id = i.id AND d.status = \'failed\') AS failed_count
                             FROM integrations i ORDER BY i.is_active DESC, i.name')->fetchAll(PDO::FETCH_ASSOC);

$editingId = (int)($_GET['edit'] ?? 0);
$editing = null;
foreach ($integrations as $row) {
    if ((int)$row['id'] === $editingId) {
        $editing = $row;
    }
}

$form = $editing ?? ['name' => '', 'type' => 'webhook', 'endpoint_url' => '', 'events' => '[]', 'is_active' => 1, 'secret' => ''];
$formEvents = integrationSubscribedEvents($form);
$hasSecret = !empty($editing['secret']);

$deliveries = [];
if ($editing) {
    $stmt = $pdo->prepare('SELECT * FROM integration_deliveries WHERE integration_id = ? ORDER BY id DESC LIMIT 25');
    $stmt->execute([(int)$editing['id']]);
    $deliveries = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-plug me-2"></i>Entegrasyonlar</h1>
        <p class="text-muted mb-0">Teklif ve çağrı olaylarını webhook, Slack veya Teams'e otomatik iletin.</p>
    </div>
    <?php if ($editing): ?>
        <a href="<?= BASE_URL ?>modules/integrations/index.php" class="btn btn-outline-secondary"><i class="bi bi-plus-lg me-1"></i>Yeni entegrasyon</a>
    <?php endif; ?>
</div>

<div class="row g-4">
    <div class="col-lg-5">
        <div class="card">
            <div class="card-header"><i class="bi bi-sliders me-2"></i><?= $editing ? 'Entegrasyonu düzenle' : 'Yeni entegrasyon' ?></div>
            <div class="card-body">
                <form method="POST" action="index.php" autocomplete="off">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="save">
                    <input type="hidden" name="id" value="<?= (int)($editing['id'] ?? 0) ?>">

                    <div class="mb-3">
                        <label class="form-label">Ad <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="name" required value="<?= e($form['name']) ?>" placeholder="Örn. Slack #destek">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Tür</label>
                        <select class="form-select" name="type">
                            <?php foreach ($types as $value => $label): ?>
                                <option value="<?= e($value) ?>" <?= $form['type'] === $value ? 'selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Adres (URL) <span class="text-danger">*</span></label>
                        <input type="url" class="form-control" name="endpoint_url" required value="<?= e($form['endpoint_url']) ?>"
                               placeholder="https://hooks.example.com/...">
                        <div class="form-text">Yalnızca http/https adresleri kabul edilir.</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">İmza anahtarı (secret)</label>
                        <input type="password" class="form-control" name="secret" autocomplete="new-password"
                               placeholder="<?= $hasSecret ? 'Kayıtlı — boş bırakılırsa korunur' : 'İsteğe bağlı' ?>">
                        <?php if ($hasSecret): ?>
                            <div class="form-check mt-1">
                                <input class="form-check-input" type="checkbox" name="secret_clear" id="secretClear" value="1">
                                <label class="form-check-label small" for="secretClear">Kayıtlı anahtarı sil</label>
                            </div>
                        <?php endif; ?>
                        <div class="form-text">Doluysa istekler <code>X-Proars-Signature: sha256=…</code> başlığıyla imzalanır.</div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">Olaylar <span class="text-danger">*</span></label>
                        <?php foreach ($events as $key => $label): ?>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="events[]" value="<?= e($key) ?>"
                                       id="evt_<?= e(str_replace('.', '_', $key)) ?>" <?= in_array($key, $formEvents, true) ? 'checked' : '' ?>>
                                <label class="form-check-label" for="evt_<?= e(str_replace('.', '_', $key)) ?>">
                                    <?= e($label) ?> <span class="text-muted small"><code><?= e($key) ?></code></span>
                                </label>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="is_active" id="isActive" value="1" <?= (int)$form['is_active'] === 1 ? 'checked' : '' ?>>
                        <label class="form-check-label" for="isActive">Aktif (olaylar gönderilsin)</label>
                    </div>

                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-app"><i class="bi bi-check-lg me-1"></i><?= $editing ? 'Güncelle' : 'Ekle' ?></button>
                        <?php if ($editing): ?>
                            <a href="index.php" class="btn btn-outline-secondary">Vazgeç</a>
                        <?php endif; ?>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="col-lg-7">
        <div class="card">
            <div class="card-header"><i class="bi bi-list-check me-2"></i>Tanımlı entegrasyonlar</div>
            <div class="card-body p-0">
                <?php if (!$integrations): ?>
                    <div class="p-4 text-center text-muted small">Henüz entegrasyon tanımlanmadı.</div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table mb-0 align-middle">
                            <thead><tr><th>Entegrasyon</th><th>Olaylar</th><th>Durum</th><th class="text-end">İşlem</th></tr></thead>
                            <tbody>
                            <?php foreach ($integrations as $integration): ?>
                                <?php $subscribed = integrationSubscribedEvents($integration); ?>
                                <tr>
                                    <td>
                                        <div class="fw-semibold">
                                            <?= e($integration['name']) ?>
                                            <?php if (!(int)$integration['is_active']): ?><span class="badge bg-secondary ms-1">Pasif</span><?php endif; ?>
                                        </div>
                                        <div class="small text-muted text-truncate" style="max-width:280px;">
                                            <?= e($types[$integration['type']] ?? $integration['type']) ?> · <?= e($integration['endpoint_url']) ?>
                                        </div>
                                        <?php if ($integration['last_status']): ?>
                                            <div class="small <?= str_starts_with((string)$integration['last_status'], 'Hata') ? 'text-danger' : 'text-success' ?>">
                                                <?= e(mb_substr((string)$integration['last_status'], 0, 60)) ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="small">
                                        <?php foreach ($subscribed as $eventKey): ?>
                                            <span class="badge bg-light text-dark"><?= e($events[$eventKey] ?? $eventKey) ?></span>
                                        <?php endforeach; ?>
                                        <div class="text-muted mt-1"><?= (int)$integration['delivery_count'] ?> gönderim
                                            <?php if ((int)$integration['failed_count'] > 0): ?>
                                                · <span class="text-danger"><?= (int)$integration['failed_count'] ?> hatalı</span>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td class="small">
                                        <?= $integration['last_run_at'] ? formatDate($integration['last_run_at'], 'd.m.Y H:i') : '<span class="text-muted">Hiç gönderilmedi</span>' ?>
                                    </td>
                                    <td class="text-end text-nowrap">
                                        <form method="POST" class="d-inline">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="test">
                                            <input type="hidden" name="id" value="<?= (int)$integration['id'] ?>">
                                            <button class="btn btn-sm btn-app" title="Test gönderimi"><i class="bi bi-send"></i></button>
                                        </form>
                                        <a href="index.php?edit=<?= (int)$integration['id'] ?>" class="btn btn-sm btn-outline-secondary" title="Düzenle"><i class="bi bi-pencil"></i></a>
                                        <form method="POST" class="d-inline">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="toggle">
                                            <input type="hidden" name="id" value="<?= (int)$integration['id'] ?>">
                                            <button class="btn btn-sm btn-outline-secondary" title="Durumu değiştir"><i class="bi bi-power"></i></button>
                                        </form>
                                        <form method="POST" class="d-inline" onsubmit="return confirm('Entegrasyon ve teslim geçmişi silinsin mi?')">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="id" value="<?= (int)$integration['id'] ?>">
                                            <button class="btn btn-sm btn-outline-danger" title="Sil"><i class="bi bi-trash"></i></button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($editing): ?>
            <div class="card mt-4">
                <div class="card-header"><i class="bi bi-clock-history me-2"></i>Son teslimler · <?= e($editing['name']) ?></div>
                <div class="card-body p-0">
                    <?php if (!$deliveries): ?>
                        <div class="p-4 text-center text-muted small">Henüz gönderim yapılmadı.</div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-sm mb-0 align-middle">
                                <thead><tr><th>Zaman</th><th>Olay</th><th>Sonuç</th><th>Süre</th><th class="text-end">İşlem</th></tr></thead>
                                <tbody>
                                <?php foreach ($deliveries as $delivery): ?>
                                    <tr>
                                        <td class="small text-nowrap"><?= formatDate($delivery['created_at'], 'd.m.Y H:i:s') ?></td>
                                        <td class="small"><code><?= e($delivery['event']) ?></code></td>
                                        <td class="small">
                                            <span class="badge bg-<?= $delivery['status'] === 'success' ? 'success' : 'danger' ?>">
                                                <?= $delivery['status'] === 'success' ? 'Başarılı' : 'Hatalı' ?>
                                            </span>
                                            <span class="text-muted"><?= $delivery['response_code'] ? 'HTTP ' . (int)$delivery['response_code'] : '' ?></span>
                                            <?php if ($delivery['status'] !== 'success' && $delivery['response_body']): ?>
                                                <div class="text-danger text-truncate" style="max-width:240px;"><?= e($delivery['response_body']) ?></div>
                                            <?php endif; ?>
                                        </td>
                                        <td class="small text-nowrap"><?= (int)$delivery['duration_ms'] ?> ms</td>
                                        <td class="text-end">
                                            <form method="POST" class="d-inline">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="retry">
                                                <input type="hidden" name="id" value="<?= (int)$editing['id'] ?>">
                                                <input type="hidden" name="delivery_id" value="<?= (int)$delivery['id'] ?>">
                                                <button class="btn btn-sm btn-outline-secondary" title="Tekrar gönder"><i class="bi bi-arrow-repeat"></i></button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>
