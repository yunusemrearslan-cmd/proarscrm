<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once INCLUDES_PATH . 'notifications.php';
require_once INCLUDES_PATH . 'functions.php';

$pdo = getDBConnection();
$role = (string)($_SESSION['user_role'] ?? $_SESSION['role'] ?? '');
if (!in_array($role, ['admin', 'manager'], true)) {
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
];

// Critical events that should not be disabled
$criticalEvents = ['sla.breached', 'security.login_failed', 'security.login_blocked', 'telephony.health_failed'];

$editUserId = (int)($_GET['user_id'] ?? 0);

// Handle POST: save preferences for a user
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
        $uid = (int)($_POST['user_id'] ?? 0);
        redirect(BASE_URL . 'modules/admin/notification_preferences.php' . ($uid > 0 ? '?user_id=' . $uid : ''));
    }
    $uid = (int)($_POST['user_id'] ?? 0);
    if ($uid > 0) {
        // Quiet hours validation
        $quietStart = (int)($_POST['quiet_start'] ?? 22);
        $quietEnd = (int)($_POST['quiet_end'] ?? 8);
        if ($quietStart < 0 || $quietStart > 23 || $quietEnd < 0 || $quietEnd > 23) {
            $quietStart = 22;
            $quietEnd = 8;
        }
        setUserQuietHours($pdo, $uid, $quietStart, $quietEnd);
        // Per-event preferences
        foreach (array_keys($events) as $ev) {
            $enabled = isset($_POST['pref'][$ev]) ? 1 : 0;
            setNotificationPreference($pdo, $uid, $ev, (bool)$enabled);
            // Per-channel preferences (email / in-app)
            setUserChannelEnabled($pdo, $uid, $ev, 'email', isset($_POST['chan_email'][$ev]));
            setUserChannelEnabled($pdo, $uid, $ev, 'inapp', isset($_POST['chan_inapp'][$ev]));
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
                        <div class="ms-4 mt-1 small">
                            <label class="me-3"><input type="checkbox" name="chan_email[<?= e($ev) ?>]" <?= userChannelEnabled($pdo, $editUserId, $ev, 'email') ? 'checked' : '' ?>> E-posta</label>
                            <label><input type="checkbox" name="chan_inapp[<?= e($ev) ?>]" <?= userChannelEnabled($pdo, $editUserId, $ev, 'inapp') ? 'checked' : '' ?>> Uygulama içi</label>
                        </div>
                    </div>
                <?php endforeach; ?>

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
                </div>
                <div id="quietWarning" class="alert alert-warning small mt-2 d-none">
                    <i class="bi bi-exclamation-triangle me-1"></i>
                    Sessiz saatler gece yarısını geçemez. Lütfen başlangıç ve bitiş saatlerini kontrol edin.
                </div>
                <small class="text-muted">Acil olmayan bildirimler bu saatlerde ertelenir.</small>
            </div>
            <div class="card-footer d-flex justify-content-between align-items-center">
                <button type="submit" class="btn btn-sm btn-app" id="saveBtn">
                    <i class="bi bi-check-lg me-1"></i>Kaydet
                </button>
                <small class="text-muted" id="changeCount"></small>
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

            // Quiet hours validation
            function validateQuiet() {
                var start = parseInt(document.getElementById('quietStart').value);
                var end = parseInt(document.getElementById('quietEnd').value);
                var warning = document.getElementById('quietWarning');
                // If start < end and end - start < 12, warn (half day or less)
                // If start > end, spans midnight - valid
                if (start < end && (end - start) < 1) {
                    warning.classList.remove('d-none');
                } else {
                    warning.classList.add('d-none');
                }
            }
            document.getElementById('quietStart').addEventListener('change', validateQuiet);
            document.getElementById('quietEnd').addEventListener('change', validateQuiet);
            validateQuiet();

            // Change counter
            var form = document.getElementById('prefForm');
            var initial = new FormData(form);
            form.addEventListener('change', function() {
                var current = new FormData(form);
                var changed = 0;
                for (var pair of current.entries()) {
                    var initialVal = initial.get(pair[0]);
                    if (initialVal !== pair[1]) changed++;
                }
                document.getElementById('changeCount').textContent = changed > 0 ? changed + ' değişiklik' : '';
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