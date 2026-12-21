<?php
/**
 * Proars IT SM - SLA & AI Ayarları
 * - Öncelik matrisi (Etki x Aciliyet), SLA süreleri, çalışma saatleri
 * - AI sağlayıcı yapılandırması (OpenAI uyumlu; anahtar koda yazılmaz)
 */
require_once __DIR__ . '/includes/auth.php';
require_once INCLUDES_PATH . 'audit.php';
requireModuleAccess('itsm.settings', 'manage');

$pdo = getDBConnection();
$pageTitle = 'SLA & AI Ayarları';

$testResult = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
        redirect(ITSM_URL . 'settings.php');
    }
    $action = $_POST['action'] ?? '';

    if ($action === 'save_ai') {
        $enabled = isset($_POST['ai_enabled']) ? '1' : '0';
        $baseUrl = trim((string)($_POST['ai_base_url'] ?? ''));
        $model = trim((string)($_POST['ai_model'] ?? ''));
        $timeout = max(3, min(120, (int)($_POST['ai_timeout'] ?? 20)));
        if ($baseUrl !== '' && !preg_match('#^https?://#i', $baseUrl)) {
            setFlashMessage('AI bağlantı adresi http:// veya https:// ile başlamalıdır.', 'danger');
            redirect(ITSM_URL . 'settings.php');
        }
        updateSetting('itsm_ai_enabled', $enabled, 'itsm');
        updateSetting('itsm_ai_base_url', rtrim($baseUrl, '/'), 'itsm');
        updateSetting('itsm_ai_model', $model, 'itsm');
        updateSetting('itsm_ai_timeout', (string)$timeout, 'itsm');
        $newKey = trim((string)($_POST['ai_api_key'] ?? ''));
        if (!empty($_POST['ai_clear_key'])) {
            updateSetting('itsm_ai_api_key', '', 'itsm');
        } elseif ($newKey !== '') {
            updateSetting('itsm_ai_api_key', secretEncrypt($newKey), 'itsm');
        }
        setFlashMessage('AI ayarları kaydedildi.' . ($newKey !== '' ? ' API anahtarı güncellendi.' : ''), 'success');
        auditLog('itsm.settings', 'itsm_settings', 0, 'ai_save', ['key_changed' => $newKey !== '']);
        redirect(ITSM_URL . 'settings.php');
    }

    if ($action === 'test_ai') {
        $res = itsmAiChat([
            ['role' => 'system', 'content' => 'Yanıt olarak yalnızca OK yaz.'],
            ['role' => 'user', 'content' => 'Bağlantı testi.'],
        ], 'assist', null, ['max_tokens' => 10]);
        if ($res['ok']) {
            $testResult = ['ok' => true, 'message' => 'AI bağlantısı başarılı. Model yanıt verdi.'];
        } else {
            $testResult = ['ok' => false, 'message' => $res['error'] ?? 'AI bağlantısı kurulamadı.'];
        }
    }

    if ($action === 'save_sla') {
        $days = array_values(array_filter(array_map('intval', (array)($_POST['work_days'] ?? [])), static fn($d) => $d >= 1 && $d <= 7));
        if (!$days) {
            $days = [1, 2, 3, 4, 5];
        }
        sort($days);
        $start = preg_match('/^\d{2}:\d{2}$/', (string)($_POST['work_start'] ?? '')) ? (string)$_POST['work_start'] : '09:00';
        $end = preg_match('/^\d{2}:\d{2}$/', (string)($_POST['work_end'] ?? '')) ? (string)$_POST['work_end'] : '17:00';
        if ($end <= $start) {
            $end = '17:00';
        }
        $holidays = array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', (string)($_POST['holidays'] ?? ''))), static fn($d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)));
        $warnPct = max(1, min(99, (int)($_POST['warn_pct'] ?? 80)));
        updateSetting('itsm_sla_working_days', implode(',', $days), 'itsm');
        updateSetting('itsm_sla_working_hours', $start . '-' . $end, 'itsm');
        updateSetting('itsm_sla_holidays', implode(',', $holidays), 'itsm');
        updateSetting('itsm_sla_warn_pct', (string)$warnPct, 'itsm');

        $matrix = (array)($_POST['matrix'] ?? []);
        $mStmt = $pdo->prepare("INSERT INTO itsm_priority_matrix (impact, urgency, priority) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE priority = VALUES(priority)");
        foreach ([1, 2, 3] as $imp) {
            foreach ([1, 2, 3] as $urg) {
                $pr = (string)($matrix[$imp][$urg] ?? 'normal');
                if (array_key_exists($pr, itsmPriorityLabels())) {
                    $mStmt->execute([$imp, $urg, $pr]);
                }
            }
        }
        $policies = (array)($_POST['policy'] ?? []);
        $pStmt = $pdo->prepare("INSERT INTO sla_policies (priority, response_minutes, resolve_minutes) VALUES (?, ?, ?)
                                ON DUPLICATE KEY UPDATE response_minutes = VALUES(response_minutes), resolve_minutes = VALUES(resolve_minutes)");
        foreach (array_keys(itsmPriorityLabels()) as $pr) {
            if (isset($policies[$pr])) {
                $resp = max(1, (int)($policies[$pr]['response'] ?? 60));
                $res = max(1, (int)($policies[$pr]['resolve'] ?? 240));
                $pStmt->execute([$pr, $resp, $res]);
            }
        }
        setFlashMessage('SLA ayarları kaydedildi. Yeni biletler bu kurallarla hesaplanır.', 'success');
        auditLog('itsm.settings', 'itsm_settings', 0, 'sla_save');
        redirect(ITSM_URL . 'settings.php');
    }

    if ($action === 'backfill') {
        $updated = 0;
        $rows = $pdo->query("SELECT * FROM tickets WHERE (response_due_at IS NULL OR resolve_due_at IS NULL) AND deleted_at IS NULL")->fetchAll();
        foreach ($rows as $t) {
            $priority = in_array($t['priority'], ['low', 'normal', 'high', 'critical'], true) ? $t['priority'] : 'normal';
            $base = strtotime((string)($t['created_at'] ?? date('Y-m-d H:i:s'))) ?: time();
            [$respDue, $resDue] = itsmSlaComputeDue($priority, $base);
            $pausedSec = max(0, (int)($t['sla_paused_seconds'] ?? 0));
            if ($pausedSec > 0) {
                $respDue = date('Y-m-d H:i:s', strtotime($respDue) + $pausedSec);
                $resDue = date('Y-m-d H:i:s', strtotime($resDue) + $pausedSec);
            }
            $pdo->prepare("UPDATE tickets SET response_due_at = COALESCE(response_due_at, ?), resolve_due_at = COALESCE(resolve_due_at, ?) WHERE id = ?")
                ->execute([$respDue, $resDue, (int)$t['id']]);
            itsmSlaLogEvent($pdo, (int)$t['id'], 'calculated', 'backfill|' . $priority);
            $updated++;
        }
        setFlashMessage($updated > 0 ? $updated . ' çağrının SLA süreleri hesaplandı.' : 'Eksik SLA kaydı yok; tüm çağrılar güncel.', 'success');
        redirect(ITSM_URL . 'settings.php');
    }
}

$ai = itsmAiSettings();
$keyFromEnv = itsmAiEnv('ITSM_AI_API_KEY') !== null;
$keyPresent = $ai['api_key'] !== '';
$matrix = itsmPriorityMatrixRaw();
$workHours = itsmSlaWorkHours();
$warnPct = (int)getSetting('itsm_sla_warn_pct', '80');
$policyRows = [];
foreach ($pdo->query("SELECT * FROM sla_policies")->fetchAll() as $r) {
    $policyRows[$r['priority']] = $r;
}
$dayNames = [1 => 'Pzt', 2 => 'Sal', 3 => 'Çar', 4 => 'Per', 5 => 'Cum', 6 => 'Cmt', 7 => 'Paz'];
$priorityLabels = itsmPriorityLabels();
try {
    $aiLogs = $pdo->query("SELECT * FROM itsm_ai_logs ORDER BY id DESC LIMIT 10")->fetchAll();
} catch (Throwable $e) {
    $aiLogs = [];
}

require_once __DIR__ . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-sliders2 me-2"></i>SLA &amp; AI Ayarları</h1>
        <p class="text-muted mb-0">Öncelik matrisi, SLA çalışma saatleri ve AI sağlayıcı yapılandırması</p>
    </div>
</div>

<?php if ($testResult !== null): ?>
<div class="alert alert-<?= $testResult['ok'] ? 'success' : 'warning' ?>">
    <i class="bi bi-<?= $testResult['ok'] ? 'check-circle' : 'exclamation-triangle' ?> me-1"></i><?= e($testResult['message']) ?>
</div>
<?php endif; ?>

<div class="row g-4">
    <div class="col-lg-6">
        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-robot me-2"></i>AI Entegrasyonu</span>
                <span class="badge bg-<?= itsmAiConfigured() ? 'success' : 'secondary' ?>"><?= itsmAiConfigured() ? 'Hazır' : 'Yapılandırılmadı' ?></span>
            </div>
            <div class="card-body">
                <form method="POST">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="save_ai">
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="ai_enabled" id="ai_enabled" value="1" <?= $ai['enabled'] ? 'checked' : '' ?>>
                        <label class="form-check-label" for="ai_enabled">AI özelliklerini etkinleştir <span class="small text-muted">(kategori/departman önerisi, AI Asistan)</span></label>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="ai_base_url">Bağlantı adresi (OpenAI uyumlu)</label>
                        <input type="text" name="ai_base_url" id="ai_base_url" class="form-control" value="<?= e($ai['base_url']) ?>" placeholder="https://api.openai.com/v1">
                        <div class="form-text">Anahtar ve model endpoint'inizle birlikte kullanılır. Örn. https://api.openai.com/v1, https://openrouter.ai/api/v1, yerel uyumlu sunucu.</div>
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-md-6">
                            <label class="form-label" for="ai_model">Model adı</label>
                            <input type="text" name="ai_model" id="ai_model" class="form-control" value="<?= e($ai['model']) ?>" placeholder="gpt-4o-mini">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="ai_timeout">Zaman aşımı (sn)</label>
                            <input type="number" name="ai_timeout" id="ai_timeout" class="form-control" min="3" max="120" value="<?= (int)$ai['timeout'] ?>">
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="ai_api_key">API anahtarı</label>
                        <input type="password" name="ai_api_key" id="ai_api_key" class="form-control" autocomplete="new-password" placeholder="<?= $keyPresent ? '•••••••• (kayıtlı, değiştirmek için yeni anahtar girin)' : 'API anahtarını girin' ?>">
                        <div class="form-text">
                            <?php if ($keyFromEnv): ?><i class="bi bi-shield-lock me-1"></i>Anahtar ortam değişkeni (<code>ITSM_AI_API_KEY</code>) üzerinden geliyor; buraya yazmanız gerekmez.
                            <?php elseif ($keyPresent): ?><i class="bi bi-shield-check me-1"></i>Anahtar veritabanında saklı; ekranda gösterilmez.
                            <?php else: ?>Anahtar yok. Değer yalnızca ayarlar tablosunda saklanır, koda yazılmaz.
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php if ($keyPresent && !$keyFromEnv): ?>
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="ai_clear_key" id="ai_clear_key" value="1">
                        <label class="form-check-label" for="ai_clear_key">Kayıtlı API anahtarını sil</label>
                    </div>
                    <?php endif; ?>
                    <?php if ($keyFromEnv): ?>
                    <div class="form-text mb-3">Ortam değişkeni tanımlı olduğu için ayarlardaki anahtar yerine ortam değişkeni kullanılır.</div>
                    <?php endif; ?>
                    <div class="d-flex gap-2 flex-wrap">
                        <button type="submit" class="btn btn-app"><i class="bi bi-check-lg me-1"></i> AI Ayarlarını Kaydet</button>
                        <button type="submit" name="action" value="test_ai" class="btn btn-outline-secondary"><i class="bi bi-plug me-1"></i> Bağlantıyı Test Et</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><i class="bi bi-clock-history me-2"></i>Son AI Çağrıları</div>
            <div class="card-body p-0">
                <?php if (empty($aiLogs)): ?>
                    <div class="p-4 text-muted">Henüz AI çağrısı yapılmadı.</div>
                <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-app align-middle mb-0">
                        <thead><tr><th>Özellik</th><th>Durum</th><th>Süre</th><th>Tarih</th></tr></thead>
                        <tbody>
                        <?php foreach ($aiLogs as $log): ?>
                        <tr>
                            <td class="small"><?= $log['feature'] === 'classify' ? 'Sınıflandırma' : 'Asistan' ?><?= $log['ticket_id'] ? ' · #' . (int)$log['ticket_id'] : '' ?></td>
                            <td><span class="badge bg-<?= $log['status'] === 'ok' ? 'success' : ($log['status'] === 'disabled' ? 'secondary' : 'warning') ?>"><?= e(['ok' => 'Başarılı', 'error' => 'Hata', 'disabled' => 'Kapalı'][$log['status']] ?? $log['status']) ?></span></td>
                            <td class="small"><?= (int)$log['latency_ms'] ?> ms</td>
                            <td class="small text-muted"><?= formatDate($log['created_at'], 'd.m.Y H:i') ?></td>
                        </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <form method="POST">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="save_sla">
            <div class="card mb-4">
                <div class="card-header"><i class="bi bi-clock me-2"></i>SLA Çalışma Saatleri</div>
                <div class="card-body">
                    <div class="mb-3">
                        <label class="form-label d-block">Çalışma günleri</label>
                        <div class="d-flex gap-3 flex-wrap">
                            <?php foreach ($dayNames as $d => $label): ?>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="work_days[]" id="wd_<?= $d ?>" value="<?= $d ?>" <?= in_array($d, $workHours['days'], true) ? 'checked' : '' ?>>
                                <label class="form-check-label" for="wd_<?= $d ?>"><?= e($label) ?></label>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label class="form-label" for="work_start">Başlangıç</label>
                            <input type="time" name="work_start" id="work_start" class="form-control" value="<?= e($workHours['start']) ?>">
                        </div>
                        <div class="col-6">
                            <label class="form-label" for="work_end">Bitiş</label>
                            <input type="time" name="work_end" id="work_end" class="form-control" value="<?= e($workHours['end']) ?>">
                        </div>
                    </div>
                    <div class="row g-2">
                        <div class="col-md-8">
                            <label class="form-label" for="holidays">Tatil günleri</label>
                            <input type="text" name="holidays" id="holidays" class="form-control" value="<?= e(implode(',', $workHours['holidays'])) ?>" placeholder="2026-01-01, 2026-04-23">
                            <div class="form-text">YYYY-AA-GG biçiminde, virgülle ayırın.</div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label" for="warn_pct">Uyarı eşiği (%)</label>
                            <input type="number" name="warn_pct" id="warn_pct" class="form-control" min="1" max="99" value="<?= (int)$warnPct ?>">
                            <div class="form-text">SLA süresinin bu yüzdesi dolunca "yaklaşıyor" olur.</div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="card mb-4">
                <div class="card-header"><i class="bi bi-grid-3x3-gap me-2"></i>Öncelik Matrisi (Etki × Aciliyet)</div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-app align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>Etki \ Aciliyet</th>
                                    <?php foreach (itsmMatrixUrgencyLabels() as $u => $ul): ?><th><?= e($ul) ?></th><?php endforeach; ?>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach (itsmMatrixImpactLabels() as $imp => $impL): ?>
                                <tr>
                                    <th scope="row" class="small"><?= e($impL) ?></th>
                                    <?php foreach (itsmMatrixUrgencyLabels() as $urg => $urgL): ?>
                                    <td>
                                        <select name="matrix[<?= $imp ?>][<?= $urg ?>]" class="form-select form-select-sm" aria-label="Etki <?= $imp ?> Aciliyet <?= $urg ?>">
                                            <?php foreach ($priorityLabels as $pk => $pl): ?>
                                            <option value="<?= $pk ?>" <?= ($matrix[$imp . '-' . $urg] ?? 'normal') === $pk ? 'selected' : '' ?>><?= e($pl) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </td>
                                    <?php endforeach; ?>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div class="card mb-4">
                <div class="card-header"><i class="bi bi-hourglass-split me-2"></i>SLA Süreleri (çalışma dakikası)</div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-app align-middle mb-0">
                            <thead><tr><th>Öncelik</th><th>Yanıt (dk)</th><th>Çözüm (dk)</th></tr></thead>
                            <tbody>
                            <?php foreach ($priorityLabels as $pk => $pl): $row = $policyRows[$pk] ?? ['response_minutes' => 240, 'resolve_minutes' => 1440]; ?>
                            <tr>
                                <td><span class="badge bg-<?= itsmPriorityBadges()[$pk] ?? 'secondary' ?>"><?= e($pl) ?></span></td>
                                <td><input type="number" name="policy[<?= $pk ?>][response]" class="form-control form-control-sm" min="1" value="<?= (int)$row['response_minutes'] ?>"></td>
                                <td><input type="number" name="policy[<?= $pk ?>][resolve]" class="form-control form-control-sm" min="1" value="<?= (int)$row['resolve_minutes'] ?>"></td>
                            </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <button type="submit" class="btn btn-app w-100"><i class="bi bi-check-lg me-1"></i> SLA Ayarlarını Kaydet</button>
        </form>

        <div class="card mt-4">
            <div class="card-header"><i class="bi bi-arrow-repeat me-2"></i>Eski Kayıtlar İçin SLA Hesaplama</div>
            <div class="card-body">
                <p class="small text-muted mb-3">SLA bitiş tarihi eksik olan çağrılar için süreleri çalışma saatlerine göre hesaplar. Mevcut bitiş tarihlerine dokunmaz.</p>
                <form method="POST">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="backfill">
                    <button type="submit" class="btn btn-outline-primary w-100"><i class="bi bi-calculator me-1"></i> Eksik SLA'ları Hesapla</button>
                </form>
                <div class="form-text mt-2">Toplu tarama ve ihlal işaretleme için: <code>php itsm/sla_worker.php</code></div>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
