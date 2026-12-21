<?php
/**
 * Proars IT SM - E-posta → Çağrı hesapları
 *
 * IMAP hesabı tanımlar, bağlantıyı test eder ve yeni e-postaları çağrıya
 * dönüştürür. Parola ekranda gösterilmez; boş bırakılırsa korunur.
 */
require_once __DIR__ . '/includes/auth.php';
require_once INCLUDES_PATH . 'email_module.php';
require_once INCLUDES_PATH . 'audit.php';
require_once __DIR__ . '/includes/mail_to_ticket.php';
requireModuleAccess('itsm.tickets', 'manage');

$pdo = getDBConnection();
$pageTitle = 'E-posta → Çağrı';

$categories = $pdo->query('SELECT id, name FROM ticket_categories WHERE is_active = 1 ORDER BY sort_order')->fetchAll();
$encryptions = ['ssl' => 'SSL/TLS (993)', 'tls' => 'STARTTLS (143)', 'none' => 'Şifresiz (düz)'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
        redirect(ITSM_URL . 'mail_accounts.php');
    }

    $action = $_POST['action'] ?? '';
    $accountId = (int)($_POST['id'] ?? 0);

    $stmt = $pdo->prepare('SELECT * FROM mail_accounts WHERE id = ?');
    $stmt->execute([$accountId]);
    $account = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($action === 'delete' && $account) {
        $pdo->beginTransaction();
        try {
            $actorId = (int)($_SESSION['user_id'] ?? 0) ?: null;
            emailAccountDetachMessages($pdo, $account, $actorId);
            $pdo->prepare('DELETE FROM mail_accounts WHERE id = ?')->execute([$accountId]);
            auditLog('itsm.mail', 'mail_accounts', $accountId, 'delete');
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            setFlashMessage('E-posta hesabı silinemedi. Lütfen tekrar deneyin.', 'danger');
            redirect(ITSM_URL . 'mail_accounts.php');
        }
        setFlashMessage('E-posta hesabı silindi. Mailler kullanıcı klasörlerinde kaldı.', 'success');
        redirect(ITSM_URL . 'mail_accounts.php');
    }

    if ($action === 'toggle' && $account) {
        $pdo->prepare('UPDATE mail_accounts SET is_active = 1 - is_active, updated_at = NOW() WHERE id = ?')->execute([$accountId]);
        setFlashMessage('Hesap durumu değiştirildi.', 'success');
        redirect(ITSM_URL . 'mail_accounts.php');
    }

    if ($action === 'test' && $account) {
        try {
            $client = ImapMailbox::fromAccount($account);
            $client->connect();
            $uidvalidity = $client->selectFolder();
            $client->logout();
            $pdo->prepare('UPDATE mail_accounts SET last_checked_at = NOW(), last_status = ?, updated_at = NOW() WHERE id = ?')
                ->execute(['Bağlantı başarılı (UIDVALIDITY ' . $uidvalidity . ')', $accountId]);
            setFlashMessage('Bağlantı başarılı: ' . $account['host'] . ' / ' . $account['folder'], 'success');
        } catch (Throwable $e) {
            $plainPass = secretDecrypt((string)($account['password'] ?? ''));
            $errMsg = secretScrub($e->getMessage(), [$plainPass]);
            $pdo->prepare('UPDATE mail_accounts SET last_checked_at = NOW(), last_status = ?, updated_at = NOW() WHERE id = ?')
                ->execute(['Bağlantı hatası: ' . mb_substr($errMsg, 0, 200), $accountId]);
            setFlashMessage('Bağlantı kurulamadı: ' . $errMsg, 'danger');
        }
        redirect(ITSM_URL . 'mail_accounts.php');
    }

    if ($action === 'fetch' && $account) {
        try {
            $stats = mailFetchAccount($pdo, $account);
            setFlashMessage('E-postalar işlendi — ' . mailStatsText($stats)
                . ($stats['errors'] ? ' (' . implode('; ', array_slice($stats['errors'], 0, 3)) . ')' : ''), $stats['errors'] ? 'warning' : 'success');
        } catch (Throwable $e) {
            $plainPass = secretDecrypt((string)($account['password'] ?? ''));
            setFlashMessage('E-postalar çekilemedi: ' . secretScrub($e->getMessage(), [$plainPass]), 'danger');
        }
        redirect(ITSM_URL . 'mail_accounts.php');
    }

    if ($action === 'save') {
        $form = [
            'name' => trim((string)($_POST['name'] ?? '')),
            'host' => trim((string)($_POST['host'] ?? '')),
            'port' => (int)($_POST['port'] ?? 993),
            'encryption' => (string)($_POST['encryption'] ?? 'ssl'),
            'username' => trim((string)($_POST['username'] ?? '')),
            'password' => (string)($_POST['password'] ?? ''),
            'folder' => trim((string)($_POST['folder'] ?? 'INBOX')) ?: 'INBOX',
            'category_id' => (int)($_POST['category_id'] ?? 0),
            'default_priority' => (string)($_POST['default_priority'] ?? 'normal'),
            'is_active' => isset($_POST['is_active']) ? 1 : 0,
        ];

        if ($form['name'] === '' || $form['host'] === '' || $form['username'] === '') {
            setFlashMessage('Hesap adı, sunucu ve kullanıcı adı zorunludur.', 'danger');
            redirect(ITSM_URL . 'mail_accounts.php');
        }
        if ($form['port'] <= 0 || $form['port'] > 65535) {
            $form['port'] = $form['encryption'] === 'ssl' ? 993 : 143;
        }
        if (!array_key_exists($form['encryption'], $encryptions)) {
            $form['encryption'] = 'ssl';
        }
        if (!array_key_exists($form['default_priority'], itsmPriorityLabels())) {
            $form['default_priority'] = 'normal';
        }
        if ($form['category_id'] > 0 && !array_filter($categories, static fn($c) => (int)$c['id'] === $form['category_id'])) {
            $form['category_id'] = 0;
        }

        if ($account) {
            if ($form['password'] === '') {
                $pdo->prepare('UPDATE mail_accounts SET name = ?, host = ?, port = ?, encryption = ?, username = ?, folder = ?,
                                                       category_id = ?, default_priority = ?, is_active = ?, updated_at = NOW() WHERE id = ?')
                    ->execute([$form['name'], $form['host'], $form['port'], $form['encryption'], $form['username'], $form['folder'],
                        $form['category_id'] ?: null, $form['default_priority'], $form['is_active'], $accountId]);
            } else {
                $encryptedPassword = secretEncrypt((string)$form['password']);
                $pdo->prepare('UPDATE mail_accounts SET name = ?, host = ?, port = ?, encryption = ?, username = ?, password = ?, folder = ?,
                                                       category_id = ?, default_priority = ?, is_active = ?, updated_at = NOW() WHERE id = ?')
                    ->execute([$form['name'], $form['host'], $form['port'], $form['encryption'], $form['username'], $encryptedPassword, $form['folder'],
                        $form['category_id'] ?: null, $form['default_priority'], $form['is_active'], $accountId]);
            }
            setFlashMessage('E-posta hesabı güncellendi.', 'success');
        } else {
            if ($form['password'] === '') {
                setFlashMessage('Yeni hesap için parola zorunludur.', 'danger');
                redirect(ITSM_URL . 'mail_accounts.php');
            }
            $encryptedPassword = secretEncrypt((string)$form['password']);
            $pdo->prepare('INSERT INTO mail_accounts (name, host, port, encryption, username, password, folder, category_id,
                                                      default_priority, is_active, created_at)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())')
                ->execute([$form['name'], $form['host'], $form['port'], $form['encryption'], $form['username'], $encryptedPassword,
                    $form['folder'], $form['category_id'] ?: null, $form['default_priority'], $form['is_active']]);
            setFlashMessage('E-posta hesabı eklendi.', 'success');
        }
        redirect(ITSM_URL . 'mail_accounts.php');
    }
}

$accounts = $pdo->query('SELECT a.*, c.name AS category_name,
                                (SELECT COUNT(*) FROM ticket_emails e WHERE e.account_id = a.id) AS mail_count
                         FROM mail_accounts a
                         LEFT JOIN ticket_categories c ON c.id = a.category_id
                         ORDER BY a.is_active DESC, a.name')->fetchAll();

$recentEmails = $pdo->query("SELECT e.*, t.ticket_no, t.subject AS ticket_subject
                             FROM ticket_emails e
                             JOIN tickets t ON t.id = e.ticket_id
                             ORDER BY e.id DESC LIMIT 15")->fetchAll();

$editingId = (int)($_GET['edit'] ?? 0);
$editing = null;
foreach ($accounts as $row) {
    if ((int)$row['id'] === $editingId) {
        $editing = $row;
    }
}
$form = $editing ?? ['name' => '', 'host' => '', 'port' => 993, 'encryption' => 'ssl', 'username' => '', 'folder' => 'INBOX',
    'category_id' => 0, 'default_priority' => 'normal', 'is_active' => 1];
$priorityLabels = itsmPriorityLabels();

require_once __DIR__ . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-envelope-arrow-down me-2"></i>E-posta → Çağrı</h1>
        <p class="text-muted mb-0">IMAP kutusundaki yeni e-postaları otomatik çağrıya dönüştürün; yanıtlar aynı çağrıya işlenir.</p>
    </div>
    <a href="<?= ITSM_URL ?>tickets.php" class="btn btn-outline-secondary"><i class="bi bi-headset me-1"></i> Çağrılar</a>
</div>

<div class="row g-4">
    <div class="col-lg-5">
        <div class="card">
            <div class="card-header">
                <i class="bi bi-inbox me-2"></i><?= $editing ? 'Hesabı düzenle' : 'Yeni e-posta hesabı' ?>
            </div>
            <div class="card-body">
                <form method="POST" action="mail_accounts.php" autocomplete="off">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="save">
                    <input type="hidden" name="id" value="<?= (int)($editing['id'] ?? 0) ?>">

                    <div class="mb-3">
                        <label class="form-label">Hesap adı <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="name" required value="<?= e($form['name']) ?>"
                               placeholder="Destek kutusu">
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-8">
                            <label class="form-label">IMAP sunucu <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="host" required value="<?= e($form['host']) ?>" placeholder="mail.ornek.com">
                        </div>
                        <div class="col-4">
                            <label class="form-label">Port</label>
                            <input type="number" class="form-control" name="port" min="1" max="65535" value="<?= (int)$form['port'] ?>">
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Şifreleme</label>
                        <select class="form-select" name="encryption">
                            <?php foreach ($encryptions as $value => $label): ?>
                                <option value="<?= e($value) ?>" <?= $form['encryption'] === $value ? 'selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Kullanıcı adı <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="username" required value="<?= e($form['username']) ?>" autocomplete="off">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Parola <?= $editing ? '' : '<span class="text-danger">*</span>' ?></label>
                        <input type="password" class="form-control" name="password" autocomplete="new-password"
                               <?= $editing ? 'placeholder="Boş bırakılırsa değişmez"' : '' ?>>
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label class="form-label">Klasör</label>
                            <input type="text" class="form-control" name="folder" value="<?= e($form['folder']) ?>">
                        </div>
                        <div class="col-6">
                            <label class="form-label">Öncelik</label>
                            <select class="form-select" name="default_priority">
                                <?php foreach ($priorityLabels as $value => $label): ?>
                                    <option value="<?= e($value) ?>" <?= $form['default_priority'] === $value ? 'selected' : '' ?>><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Kategori</label>
                        <select class="form-select" name="category_id">
                            <option value="0">Kategori yok</option>
                            <?php foreach ($categories as $category): ?>
                                <option value="<?= (int)$category['id'] ?>" <?= (int)$form['category_id'] === (int)$category['id'] ? 'selected' : '' ?>>
                                    <?= e($category['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="is_active" id="isActive" value="1" <?= (int)$form['is_active'] === 1 ? 'checked' : '' ?>>
                        <label class="form-check-label" for="isActive">Hesap aktif (otomatik çekime dahil)</label>
                    </div>

                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-app"><i class="bi bi-check-lg me-1"></i><?= $editing ? 'Güncelle' : 'Hesabı ekle' ?></button>
                        <?php if ($editing): ?>
                            <a href="mail_accounts.php" class="btn btn-outline-secondary">Vazgeç</a>
                        <?php endif; ?>
                    </div>
                </form>
            </div>
        </div>

        <div class="card mt-4">
            <div class="card-header"><i class="bi bi-terminal me-2"></i>Otomatik çekim (cron)</div>
            <div class="card-body small text-muted">
                Sunucuda zamanlanmış görev olarak çalıştırın:
                <pre class="mb-0 mt-2 bg-light p-2 rounded"><code>php <?= e(ITSM_PATH) ?>mail_fetch.php</code></pre>
            </div>
        </div>
    </div>

    <div class="col-lg-7">
        <div class="card">
            <div class="card-header"><i class="bi bi-mailbox me-2"></i>Hesaplar</div>
            <div class="card-body p-0">
                <?php if (!$accounts): ?>
                    <div class="p-4 text-center text-muted small">Henüz e-posta hesabı tanımlanmadı.</div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table mb-0 align-middle">
                            <thead>
                                <tr><th>Hesap</th><th>Sunucu</th><th>Son durum</th><th class="text-end">İşlem</th></tr>
                            </thead>
                            <tbody>
                            <?php foreach ($accounts as $account): ?>
                                <tr>
                                    <td>
                                        <div class="fw-semibold"><?= e($account['name']) ?>
                                            <?php if (!(int)$account['is_active']): ?><span class="badge bg-secondary ms-1">Pasif</span><?php endif; ?>
                                        </div>
                                        <div class="text-muted small"><?= e($account['username']) ?> · <?= (int)$account['mail_count'] ?> e-posta
                                            <?php if ($account['category_name']): ?> · <?= e($account['category_name']) ?><?php endif; ?>
                                        </div>
                                    </td>
                                    <td class="small">
                                        <?= e($account['host']) ?>:<?= (int)$account['port'] ?>
                                        <div class="text-muted"><?= strtoupper(e($account['encryption'])) ?> · <?= e($account['folder']) ?></div>
                                    </td>
                                    <td class="small">
                                        <?php if ($account['last_checked_at']): ?>
                                            <div><?= formatDate($account['last_checked_at'], 'd.m.Y H:i') ?></div>
                                            <div class="<?= str_starts_with((string)$account['last_status'], 'Hata') || str_starts_with((string)$account['last_status'], 'Bağlantı hatası') ? 'text-danger' : 'text-muted' ?>">
                                                <?= e(mb_substr((string)$account['last_status'], 0, 80)) ?>
                                            </div>
                                        <?php else: ?>
                                            <span class="text-muted">Hiç kontrol edilmedi</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end text-nowrap">
                                        <form method="POST" class="d-inline">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="fetch">
                                            <input type="hidden" name="id" value="<?= (int)$account['id'] ?>">
                                            <button class="btn btn-sm btn-app" title="Şimdi e-postaları çek"><i class="bi bi-arrow-repeat"></i></button>
                                        </form>
                                        <form method="POST" class="d-inline">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="test">
                                            <input type="hidden" name="id" value="<?= (int)$account['id'] ?>">
                                            <button class="btn btn-sm btn-outline-secondary" title="Bağlantıyı test et"><i class="bi bi-plug"></i></button>
                                        </form>
                                        <form method="POST" class="d-inline">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="toggle">
                                            <input type="hidden" name="id" value="<?= (int)$account['id'] ?>">
                                            <button class="btn btn-sm btn-outline-secondary" title="Durumu değiştir"><i class="bi bi-power"></i></button>
                                        </form>
                                        <a href="mail_accounts.php?edit=<?= (int)$account['id'] ?>" class="btn btn-sm btn-outline-secondary" title="Düzenle"><i class="bi bi-pencil"></i></a>
                                        <form method="POST" class="d-inline" onsubmit="return confirm('Hesap silinsin mi? İşlenmiş e-posta kayıtları çağrılarda kalır.')">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="id" value="<?= (int)$account['id'] ?>">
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

        <div class="card mt-4">
            <div class="card-header"><i class="bi bi-clock-history me-2"></i>Son işlenen e-postalar</div>
            <div class="card-body p-0">
                <?php if (!$recentEmails): ?>
                    <div class="p-4 text-center text-muted small">Henüz e-posta işlenmedi.</div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm mb-0 align-middle">
                            <thead><tr><th>Çağrı</th><th>Gönderen</th><th>Konu</th><th>Tarih</th></tr></thead>
                            <tbody>
                            <?php foreach ($recentEmails as $email): ?>
                                <tr>
                                    <td><a href="ticket.php?id=<?= (int)$email['ticket_id'] ?>" class="text-decoration-none"><?= e($email['ticket_no']) ?></a></td>
                                    <td class="small"><?= e($email['from_email']) ?></td>
                                    <td class="small"><?= e(mb_substr((string)$email['subject'], 0, 60)) ?></td>
                                    <td class="small text-nowrap"><?= $email['received_at'] ? formatDate($email['received_at'], 'd.m.Y H:i') : formatDate($email['created_at'], 'd.m.Y H:i') ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
