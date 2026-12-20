<?php
/**
 * Proars CRM - Müşteri Portalı · Yeni Destek Talebi
 *
 * Talep oluşturma (tickets.create) yetkisi olmayan kullanıcıya
 * GET ve POST üzerinden 403 dönülür.
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';
require_once INCLUDES_PATH . 'portal_rbac.php';

// tickets.create yetkisi yoksa GET ve POST birlikte reddedilir
portalRequireAccess('tickets', 'create');

$pdo = getDBConnection();
$pageTitle = 'Yeni Destek Talebi';
$subject = '';
$description = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
        redirect(BASE_URL . 'ticket_new.php');
    }

    $subject     = trim((string)($_POST['subject'] ?? ''));
    $description = trim((string)($_POST['description'] ?? ''));

    if ($subject === '' || $description === '') {
        setFlashMessage('Başlık ve açıklama gerekli.', 'danger');
        redirect(BASE_URL . 'ticket_new.php');
    }

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare(
            'INSERT INTO tickets (customer_id, subject, description, created_by, status, priority)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            (int)($_SESSION['customer_id'] ?? 0),
            $subject,
            $description,
            (int)($_SESSION['user_id'] ?? 0),
            'open',
            'normal',
        ]);

        $pdo->commit();
        setFlashMessage('Destek talebi oluşturuldu.', 'success');
        redirect(BASE_URL . 'tickets.php');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('ticket_new.php talep oluşturulamadi: ' . $e->getMessage());
        setFlashMessage('Destek talebi oluşturulamadı.', 'danger');
        redirect(BASE_URL . 'ticket_new.php');
    }
}

require_once INCLUDES_PATH . 'header.php';
?>
<div class="page-header">
    <div>
        <h1><i class="bi bi-headset me-2"></i>Yeni Destek Talebi</h1>
        <p class="text-muted mb-0">Yeni bir destek talebi açın</p>
    </div>
    <a href="<?= BASE_URL ?>tickets.php" class="btn btn-outline-secondary">
        <i class="bi bi-arrow-left me-1"></i>Talepler
    </a>
</div>

<form method="POST">
    <?= csrfField() ?>
    <div class="card mb-4">
        <div class="card-body">
            <div class="mb-3">
                <label class="form-label" for="subject">Başlık</label>
                <input type="text" id="subject" name="subject" class="form-control"
                       value="<?= e($subject) ?>" maxlength="255" required>
            </div>
            <div class="mb-3">
                <label class="form-label" for="description">Açıklama</label>
                <textarea id="description" name="description" class="form-control" rows="6"
                          required><?= e($description) ?></textarea>
            </div>
            <button type="submit" class="btn btn-app">
                <i class="bi bi-plus-lg me-1"></i>Talep Oluştur
            </button>
            <a href="<?= BASE_URL ?>tickets.php" class="btn btn-outline-secondary">İptal</a>
        </div>
    </div>
</form>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>
