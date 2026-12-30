<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once INCLUDES_PATH . 'notifications.php';
require_once INCLUDES_PATH . 'functions.php';

$pdo = getDBConnection();
$role = (string)($_SESSION['user_role'] ?? $_SESSION['role'] ?? '');
$sessionUserId = (int)($_SESSION['user_id'] ?? 0);
$isAdmin = in_array($role, ['admin', 'manager'], true);
// Non-admins may only view/edit their own preferences (self-service).
if (!$isAdmin && $sessionUserId <= 0) {
    http_response_code(403);
    echo 'Yetkisiz';
    exit;
}

// All known events (event key => Turkish label)
$events = [
    'ticket.created' => 'Yeni talep oluşturuldu',
    'invoice.paid' => 'Fatura ödendi',
    'invoice.overdue' => 'Fatura vadesi geçti',
    'contract.created' => 'Yeni sözleşme oluşturuldu',
    'contract.updated' => 'Sözleşme güncellendi',
    'contract.expiring' => 'Sözleşme süresi doluyor',
    'customer.created' => 'Yeni müşteri oluşturuldu',
    'order.updated' => 'Sipariş güncellendi',
    'security.login_failed' => 'Başarısız giriş denemesi',
    'security.login_blocked' => 'Pasif hesapla giriş',
    'sla.breached' => 'SLA ihlali',
    'telephony.health_failed' => 'Telefon sağlık kontrolü başarısız',
    'telephony.health_reminder' => 'Telefon sağlık hatırlatması',
    'telephony.health_recovery' => 'Telefon sağlık kontrolü toparlandı',
    'backup.failed' => 'Yedekleme başarısız',
    'job.health_failed' => 'Zamanlanmış iş sağlık kontrolü başarısız',
];

// Event descriptions for tooltips
$eventDescriptions = [
    'ticket.created' => 'Yeni bir destek talebi oluşturulduğunda bildirim gönderir',
    'invoice.paid' => 'Fatura ödendiğinde bildirim gönderir',
    'invoice.overdue' => 'Fatura vadesi geçtiğinde bildirim gönderir',
    'contract.created' => 'Yeni sözleşme oluşturulduğunda bildirim gönderir',
    'contract.updated' => 'Sözleşme güncellendiğinde bildirim gönderir',
    'contract.expiring' => 'Sözleşme süresi dolmak üzere olduğunda bildirim gönderir',
    'customer.created' => 'Yeni müşteri eklendiğinde bildirim gönderir',
    'order.updated' => 'Sipariş güncellendiğinde bildirim gönderir',
    'security.login_failed' => 'Başarısız giriş denemesi olduğunda bildirim gönderir (güvenlik)',
    'security.login_blocked' => 'Pasif hesapla giriş denemesi olduğunda bildirim gönderir (güvenlik)',
    'sla.breached' => 'SLA ihlali olduğunda bildirim gönderir (kritik)',
    'telephony.health_failed' => 'Telefon sağlık kontrolü başarısız olduğunda bildirim gönderir',
    'telephony.health_reminder' => 'Telefon sağlık kontrolü hatırlatması gönderir',
    'telephony.health_recovery' => 'Telefon sağlık kontrolü toparlandığında bildirim gönderir',
    'backup.failed' => 'Yedekleme başarısız olduğunda bildirim gönderir',
    'job.health_failed' => 'Zamanlanmış iş sağlık kontrolü başarısız olduğunda bildirim gönderir',
];

// Critical events that should not be disabled
$criticalEvents = ['sla.breached', 'security.login_failed', 'security.login_blocked', 'telephony.health_failed', 'backup.failed', 'job.health_failed'];

$editUserId = (int)($_GET['user_id'] ?? 0);
if (!$isAdmin && $sessionUserId > 0) {
    $editUserId = $sessionUserId;
}

// Handle POST: save preferences for a user
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
        $uid = $isAdmin ? (int)($_POST['user_id'] ?? 0) : $sessionUserId;
        redirect(BASE_URL . 'modules/admin/notification_preferences.php' . ($uid > 0 ? '?user_id=' . $uid : ''));
    }
    $uid = $isAdmin ? (int)($_POST['user_id'] ?? 0) : $sessionUserId;
    if ($uid > 0) {
        // Quiet hours validation
        $quietStart = (int)($_POST['quiet_start'] ?? 22);
        $quietEnd = (int)($_POST['quiet_end'] ?? 8);
        if ($quietStart < 0 || $quietStart > 23 || $quietEnd < 0 || $quietEnd > 23) {
            $quietStart = 22;
            $quietEnd = 8;
        }
        $tz = trim((string)($_POST['timezone'] ?? ''));
        if ($tz === '') {
            $tz = null;
        }
        setUserQuietHours($pdo, $uid, $quietStart, $quietEnd, $tz);
        // Per-event preferences
        foreach (array_keys($events) as $ev) {
            $enabled = isset($_POST['pref'][$ev]) ? 1 : 0;
            setNotificationPreference($pdo, $uid, $ev, (bool)$enabled);
        }
        // Digest mode preference
        $digestMode = (string)($_POST['digest_mode'] ?? 'none');
        if (!in_array($digestMode, ['none', 'hourly', 'daily'], true)) {
            $digestMode = 'none';
        }
        try {
            $pdo->prepare("INSERT INTO notification_preferences (user_id, event, enabled, digest_mode) VALUES (?, '__digest__', 1, ?) ON DUPLICATE KEY UPDATE digest_mode = VALUES(digest_mode)")
                ->execute([$uid, $digestMode]);
        } catch (Throwable $e) {
        }

    }
    header('Location: ' . BASE_URL . 'modules/admin/notification_preferences.php?user_id=' . $uid . '&saved=1');
    exit;
}

// Load user list
$users = [];
try {
    $stmt = $pdo->query("SELECT id, username, email, role FROM users WHERE is_active = 1 ORDER BY username");
    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
}

// Load selected user's preferences
$prefs = [];
$quietStart = 22;
$quietEnd = 8;
$quietTz = date_default_timezone_get();
$digestMode = 'none';
$selectedUser = null;
if ($editUserId > 0) {
    foreach ($users as $u) {
        if ((int)$u['id'] === $editUserId) {
            $selectedUser = $u;
            break;
        }
    }
    if ($selectedUser) {
        try {
            $stmt = $pdo->prepare('SELECT event, enabled FROM notification_preferences WHERE user_id = ?');
            $stmt->execute([$editUserId]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $prefs[$r['event']] = (bool)$r['enabled'];
            }
        } catch (Throwable $e) {
        }
        $qh = userQuietHours($pdo, $editUserId);
        if ($qh) {
            $quietStart = $qh[0];
            $quietEnd = $qh[1];
        }
        $quietTz = ($qh && isset($qh[2]) && $qh[2]) ? $qh[2] : date_default_timezone_get();
        // Load digest mode
        $digestMode = 'none';
        try {
            $dmStmt = $pdo->prepare("SELECT digest_mode FROM notification_preferences WHERE user_id = ? AND event = '__digest__' LIMIT 1");
            $dmStmt->execute([$editUserId]);
            $dm = $dmStmt->fetchColumn();
            if (is_string($dm) && in_array($dm, ['none', 'hourly', 'daily'], true)) {
                $digestMode = $dm;
            }
        } catch (Throwable $e) {
        }
    }
}

// Search filter
$searchQuery = trim((string)($_GET['q'] ?? ''));
$filteredUsers = $users;
if ($searchQuery !== '') {
    $filteredUsers = array_values(array_filter($users, function ($u) use ($searchQuery) {
        $q = mb_strtolower($searchQuery, 'UTF-8');
        return str_contains(mb_strtolower($u['username'], 'UTF-8'), $q)
            || str_contains(mb_strtolower($u['email'] ?? '', 'UTF-8'), $q)
            || str_contains(mb_strtolower($u['role'] ?? '', 'UTF-8'), $q);
    }));
}

$pageTitle = 'Bildirim Tercihleri (Yönetici)';
require_once __DIR__ . '/../../includes/header.php';
?>
<div class="container-fluid px-3 px-lg-4 py-4">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h1 class="h4 mb-0"><i class="bi bi-sliders me-2"></i>Bildirim Tercihleri (Yönetici)</h1>
        <a href="<?= BASE_URL ?>modules/admin/notification_dead_letter.php" class="btn btn-sm btn-outline-secondary">
            <i class="bi bi-exclamation-triangle me-1"></i> Başarısız Bildirimler
        </a>
    </div>
    <?php if (isset($_GET['saved'])): ?>
        <div class="alert alert-success alert-dismissible fade show">
            <i class="bi bi-check-circle me-1"></i> Kullanıcı bildirim tercihleri kaydedildi.
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <?php if ($selectedUser): ?>
        <p class="text-muted small mb-3">
            <a href="<?= BASE_URL ?>modules/admin/notification_preferences.php" class="text-decoration-none">&larr; Kullanıcı listesine dön</a>
            &nbsp;&middot;&nbsp; <strong><?= e($selectedUser['username']) ?></strong> (<?= e($selectedUser['email']) ?>)
        </p>

        <form method="post" class="card" id="prefForm">
            <input type="hidden" name="user_id" value="<?= (int)$selectedUser['id'] ?>">
            <?= csrfField() ?>
            <div class="card-body">
                <hr>
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <h6 class="mb-0">Olay bazlı bildirimler</h6>
                    <div class="btn-group btn-group-sm">
                        <button type="button" class="btn btn-outline-secondary" id="selectAll">Tümünü seç</button>
                        <button type="button" class="btn btn-outline-secondary" id="deselectAll">Tümünü kaldır</button>
                    </div>
                </div>
                <p class="text-muted small mb-2">
                    <i class="bi bi-info-circle me-1"></i>
                    Kritik olaylar (SLA ihlali, güvenlik, telefon sağlık) devre dışı bırakılmamalıdır.
                </p>
                <?php foreach ($events as $ev => $label): ?>
                    <?php $on = $prefs[$ev] ?? true; ?>
                    <?php $isCritical = in_array($ev, $criticalEvents, true); ?>
                    <div class="form-check form-switch mb-2" title="<?= e($eventDescriptions[$ev] ?? '') ?>">
                        <input class="form-check-input" type="checkbox" name="pref[<?= e($ev) ?>]" id="pref_<?= e($ev) ?>" <?= $on ? 'checked' : '' ?> <?= $isCritical ? 'data-critical="1"' : '' ?>>
                        <label class="form-check-label" for="pref_<?= e($ev) ?>">
                            <?= e($label) ?>
                            <?php if ($isCritical): ?>
                                <span class="badge bg-danger-subtle text-danger small">Kritik</span>
                            <?php endif; ?>
                        </label>
                        <small class="d-block text-muted ms-4"><?= e($eventDescriptions[$ev] ?? '') ?></small>

                    </div>
                <?php endforeach; ?>

                <hr>
                <h6 class="mb-2">E-posta özet modu (Digest)</h6>
                <div class="mb-3">
                    <select name="digest_mode" class="form-select form-select-sm" style="max-width:200px;">
                        <option value="none" <?= $digestMode === 'none' ? 'selected' : '' ?>>Anında gönder (yok)</option>
                        <option value="hourly" <?= $digestMode === 'hourly' ? 'selected' : '' ?>>Saatlik özet</option>
                        <option value="daily" <?= $digestMode === 'daily' ? 'selected' : '' ?>>Günlük özet</option>
                    </select>
                </div>

                <hr>
                <h6 class="mb-2">Sessiz saatler</h6>
                <div class="row g-2">
                    <div class="col-auto">
                        <label class="form-label small">Başlangıç</label>
                        <select name="quiet_start" class="form-select form-select-sm" id="quietStart">
                            <?php for ($h = 0; $h < 24; $h++): ?>
                                <option value="<?= $h ?>" <?= $h === $quietStart ? 'selected' : '' ?>><?= sprintf('%02d:00', $h) ?></option>
                            <?php endfor; ?>
                        </select>
                    </div>
                    <div class="col-auto">
                        <label class="form-label small">Bitiş</label>
                        <select name="quiet_end" class="form-select form-select-sm" id="quietEnd">
                            <?php for ($h = 0; $h < 24; $h++): ?>
                                <option value="<?= $h ?>" <?= $h === $quietEnd ? 'selected' : '' ?>><?= sprintf('%02d:00', $h) ?></option>
                            <?php endfor; ?>
                        </select>
                    </div>
                    <div class="col-auto">
                        <label class="form-label small">Saat dilimi</label>
                        <select name="timezone" class="form-select form-select-sm select2-tz" id="quietTz">
                            <option value=""><?= e(date_default_timezone_get()) ?> (varsayılan)</option>
                            <?php
                            $tzGroups = [];
                            foreach (DateTimeZone::listIdentifiers() as $tzId) {
                                $parts = explode('/', $tzId, 2);
                                $group = count($parts) > 1 ? $parts[0] : 'General';
                                $tzGroups[$group][] = $tzId;
                            }
                            ksort($tzGroups);
                            foreach ($tzGroups as $group => $ids): ?>
                                <optgroup label="<?= e($group) ?>">
                                    <?php foreach ($ids as $tzId): ?>
                                        <option value="<?= e($tzId) ?>" <?= $tzId === $quietTz ? 'selected' : '' ?>><?= e($tzId) ?></option>
                                    <?php endforeach; ?>
                                </optgroup>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <small class="text-muted">Acil olmayan bildirimler bu saatlerde ertelenir.</small>
            </div>
            <div class="card-footer d-flex justify-content-between align-items-center">
                <!-- Saat dilimi Select2, app.js'te başlatıldı -->
                <button type="submit" class="btn btn-sm btn-app" id="saveBtn">
                    <i class="bi bi-check-lg me-1"></i>Kaydet
                </button>
            </div>
        </form>

        <script>
        document.addEventListener('DOMContentLoaded', function() {
            // Select all / deselect all
            document.getElementById('selectAll').addEventListener('click', function() {
                document.querySelectorAll('#prefForm input[type="checkbox"]').forEach(function(cb) {
                    cb.checked = true;
                });
            });
            document.getElementById('deselectAll').addEventListener('click', function() {
                document.querySelectorAll('#prefForm input[type="checkbox"]').forEach(function(cb) {
                    if (cb.dataset.critical !== '1') {
                        cb.checked = false;
                    }
                });
            });

        });
        </script>
    <?php else: ?>
        <div class="mb-3">
            <input type="text" class="form-control form-control-sm" id="userSearch" placeholder="Kullanıcı ara (isim, e-posta, rol)..." value="<?= e($searchQuery) ?>">
        </div>
        <p class="text-muted small">Bir kullanıcı seçerek sessiz saatlerini ve bildirim tercihlerini yönetin.</p>
        <div class="table-responsive">
            <table class="table table-sm table-striped align-middle" id="userTable">
                <thead>
                    <tr>
                        <th>Kullanıcı</th>
                        <th>E-posta</th>
                        <th>Rol</th>
                        <th class="text-end">Düzenle</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($filteredUsers as $u): ?>
                        <tr data-username="<?= e(mb_strtolower($u['username'], 'UTF-8')) ?>" data-email="<?= e(mb_strtolower($u['email'] ?? '', 'UTF-8')) ?>" data-role="<?= e(mb_strtolower($u['role'] ?? '', 'UTF-8')) ?>">
                            <td><?= e($u['username']) ?></td>
                            <td class="small"><?= e($u['email']) ?></td>
                            <td class="small"><?= e($u['role']) ?></td>
                            <td class="text-end">
                                <a href="<?= BASE_URL ?>modules/admin/notification_preferences.php?user_id=<?= (int)$u['id'] ?>" class="btn btn-sm btn-outline-secondary">Düzenle</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <script>
        document.addEventListener('DOMContentLoaded', function() {
            var searchInput = document.getElementById('userSearch');
            if (!searchInput) return;
            searchInput.addEventListener('input', function() {
                var q = this.value.toLowerCase();
                var rows = document.querySelectorAll('#userTable tbody tr');
                rows.forEach(function(row) {
                    var username = row.dataset.username || '';
                    var email = row.dataset.email || '';
                    var role = row.dataset.role || '';
                    row.style.display = (username.includes(q) || email.includes(q) || role.includes(q)) ? '' : 'none';
                });
            });
        });
        </script>
    <?php endif; ?>
</div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>