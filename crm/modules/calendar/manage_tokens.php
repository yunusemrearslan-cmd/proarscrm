<?php
/** Proars CRM - Takvim aboneliği: kullanıcı tokenlerini yönetir
 *
 * (token oluştur, iptal et, listele)
 *
 * Bu sayfa crm.calendar manage yetkisi ister. Token URL'leri yalnızca ilgili
 * kullanıcıya ait olur ve iptal edilebilir.
 */

require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
requireModuleAccess('crm.calendar', 'manage');
require_once INCLUDES_PATH . 'calendar_feed.php';

$pdo = getDBConnection();

$userId = (int)($_SESSION['user_id'] ?? 0);
$userName = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Kullanıcı');

// ─── POST actions ──────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.', 'danger');
        redirect(BASE_URL . 'modules/calendar/manage_tokens.php');
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'create') {
        $allowedType = in_array($_POST['allowed_type'] ?? '', ['activities', 'pos', 'both'], true)
            ? $_POST['allowed_type']
            : 'both';

        try {
            $created = calendarCreateSubscription($pdo, $userId, $allowedType);

            // Adres, token'ın izin verdiği türü açıkça taşır; türsüz istek 'both'
            // sayılır ve kısıtlı bir token'da 403 dönerdi.
            $feedUrls = calendarFeedUrls(
                BASE_URL . 'modules/calendar/ics_generator.php',
                ['token' => $created['token'], 'allowed_type' => $created['allowed_type']]
            );
            $rawUrl = $feedUrls[$created['allowed_type']] ?? '';
            if ($rawUrl === '') {
                throw new RuntimeException('Takvim abonelik bağlantısı üretilemedi.');
            }
            $_SESSION['calendar_new_feed_url'] = $rawUrl;
        } catch (Throwable $e) {
            error_log('[calendar/manage_tokens] abonelik oluşturulamadı: ' . $e->getMessage());
            setFlashMessage('Abonelik bağlantısı oluşturulamadı. Lütfen tekrar deneyin.', 'danger');
        }
        redirect(BASE_URL . 'modules/calendar/manage_tokens.php');
    }

    if ($action === 'revoke') {
        $targetId = (int)($_POST['subscription_id'] ?? 0);
        if ($targetId > 0) {
            $pdo->prepare('UPDATE calendar_subscriptions SET revoked_at = CURRENT_TIMESTAMP WHERE id = ? AND user_id = ?')
                ->execute([$targetId, $userId]);
            setFlashMessage('Abonelik bağlantısı iptal edildi.', 'info');
        }
        redirect(BASE_URL . 'modules/calendar/manage_tokens.php');
    }
}

// ─── Liste ─────────────────────────────────────────────────────────────
$subscriptions = $pdo->prepare(
    'SELECT id, allowed_type, created_at, last_used_at, revoked_at
     FROM calendar_subscriptions
     WHERE user_id = ?
     ORDER BY created_at DESC'
);
$subscriptions->execute([$userId]);
$subs = $subscriptions->fetchAll(PDO::FETCH_ASSOC);

require_once INCLUDES_PATH . 'header.php';
$newFeedUrl = (string)($_SESSION['calendar_new_feed_url'] ?? '');
unset($_SESSION['calendar_new_feed_url']);
?>
<?php if ($newFeedUrl !== ''): ?>
<div class="alert alert-success alert-dismissible fade show" role="alert">
    <div class="pe-4">
        Yeni aboneliğe ilişkin bağlantı oluşturuldu. Bu bağlantıyı kimseyle paylaşmayın; bu bağlantıya sahip olan kişi aboneliğinizi kullanabilir.
    </div>
    <label class="form-label mt-2 mb-1" for="newSubscriptionFeedUrl">Abonelik bağlantısı</label>
    <input type="text" class="form-control" id="newSubscriptionFeedUrl" value="<?= e($newFeedUrl) ?>" readonly onclick="this.select()" onfocus="this.select()">
    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Kapat"></button>
</div>
<?php endif; ?>
<div class="page-header">
    <div>
        <h1><i class="bi bi-arrow-repeat me-2"></i>Takvim aboneliği</h1>
        <div class="page-subtitle"><?= e($userName) ?>’nin .ics bağlantıları</div>
    </div>
</div>

<div class="card mb-4">
    <div class="card-body">
        <p class="mb-3">
            Takvim bağlantılarını bu sayfadan oluşturabilir veya iptal edebilirsiniz.
            Yeni bağlantı oluşturduğunuzda önceki aktif bağlantı geçersiz olur.
            Her bağlantı yalnızca sizin için geçerli ve sizinle sınırlıdır.
            Bu bağlantıyı kimseyle paylaşmayın; bağlantıyı alan kişi aboneliğinizi kullanabilir.
        </p>

        <form method="post" class="row g-3 align-items-end">
            <?php echo csrfField(); ?>
            <div class="col-12 col-sm-6">
                <label class="form-label small" for="allowed_type">Hangi verileri paylaşacaksınız?</label>
                <select name="allowed_type" id="allowed_type" class="form-select">
                    <option value="both">Aktiviteler ve PO’lar</option>
                    <option value="activities">Sadece aktiviteler</option>
                    <option value="pos">Sadece PO’lar</option>
                </select>
            </div>
            <div class="col-12 col-sm-6 d-grid">
                <button type="submit" name="action" value="create" class="btn btn-primary">Yeni aboneliğe ilişkin bağlantı oluştur</button>
            </div>
        </form>
    </div>
</div>

<?php if (!empty($subs)): ?>
<div class="card">
    <div class="card-body p-0">
        <table class="table table-hover mb-0">
            <thead class="table-light">
                <tr>
                    <th>Oluşturulma</th>
                    <th>İzinli veri</th>
                    <th>Aktif</th>
                    <th>Son kullanım</th>
                    <th style="width:300px">Bağlantı</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($subs as $s): ?>
                <?php
                    $isActive = empty($s['revoked_at']);
                ?>
                <tr>
                    <td class="text-nowrap"><?= e(date('d.m.Y H:i', strtotime($s['created_at']))) ?></td>
                    <td>
                        <?php if ($s['allowed_type'] === 'both'): ?>
                            Aktiviteler ve PO’lar
                        <?php elseif ($s['allowed_type'] === 'activities'): ?>
                            Sadece aktiviteler
                        <?php else: ?>
                            Sadece PO’lar
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($isActive): ?>
                            <span class="badge bg-success">Aktif</span>
                        <?php else: ?>
                            <span class="badge bg-secondary">İptal edildi
                                <?php if ($s['revoked_at']): ?>
                                    · <?= e(date('d.m.Y H:i', strtotime($s['revoked_at']))) ?>
                                <?php endif; ?>
                            </span>
                        <?php endif; ?>
                    </td>
                    <td class="text-nowrap">
                        <?php if ($s['last_used_at']): ?>
                            <?= e(date('d.m.Y H:i', strtotime($s['last_used_at']))) ?>
                        <?php else: ?>
                            <span class="text-muted">Henüz kullanılmadı</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($isActive): ?>
                            <div class="small text-muted mb-2">Bağlantı güvenlik nedeniyle yalnızca oluşturulduğu anda gösterilir. Yeni bağlantı oluşturmak için yukarıdaki formu kullanın.</div>
                            <form method="post" class="d-inline">
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="action" value="revoke">
                                <input type="hidden" name="subscription_id" value="<?= (int)$s['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger"
                                        onclick="return confirm('Bu aboneliği iptal etmek istediğinize emin misiniz?')">
                                    İptal et
                                </button>
                            </form>
                        <?php else: ?>
                            <span class="text-muted">İptal edilmiş bağlantı.</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php else: ?>
<div class="card">
    <div class="card-body text-center text-muted py-4">
        Henüz aboneliğiniz yok. Yukarıdaki formla yeni bir bağlantı oluşturun.
    </div>
</div>
<?php endif; ?>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>