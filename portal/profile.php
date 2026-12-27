<?php
/** 
 * Proars CRM - Müşteri Profil Sayfası 
 * 
 * Logged-in müşteriler: 
 *   - Profil bilgilerini güncelleyebilir 
 *   - Siparişlerini görebilir/filtreleyebilir 
 *   - Ticket açabilir/güncelleyebilir 
 *   - Ticket'ları status ve tarih aralığıyla filtreleyebilir 
 */

require_once __DIR__ . '/includes/bootstrap.php';
require_once INCLUDES_PATH . 'audit.php';

$user = portalRequireAccess('profile', 'view');
$pdo = getDBConnection();
$customerId = (int)$user['customer_id'];
$canEditProfile = portalCan('profile', 'update');
$canOrdersView = portalCan('orders', 'view');
$orderCaps = $canOrdersView ? portalModuleActionCapabilities('orders') : [];
$showOrderActions = !empty(array_filter($orderCaps));
$canTicketsView = portalCan('tickets', 'view');
$canTicketsCreate = portalCan('tickets', 'create');

if (!portalGuardWriteRequest(static function (): void {
    // Yetki kontrolü CSRF'den önce gelir: yetkisiz işlem her durumda 403 döner
    if (isset($_POST['ticket_action'])) {
        portalRequireAccess('tickets', 'create');
    } else {
        portalRequireAccess('profile', 'update');
    }
})) {
    setFlashMessage('Güvenlik doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.', 'danger');
    redirect('profile.php');
}


// ---- Profile form with validation ---
$profileErrors = [];
$fullName = trim((string)($user['full_name'] ?? ''));
$company = trim((string)($user['company_name'] ?? ''));
$email = trim((string)($user['email'] ?? ''));

// Get filter parameters from query string
$orderStatus = $_GET['order_status'] ?? '';
$orderSearch = $_GET['order_q'] ?? '';
$ticketStatus = $_GET['ticket_status'] ?? '';
$ticketDateFrom = $_GET['ticket_date_from'] ?? '';
$ticketDateTo = $_GET['ticket_date_to'] ?? '';

// Handle profile update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['ticket_action'])) {
    $newFullName = trim((string)($_POST['full_name'] ?? ''));
    $newCompany = trim((string)($_POST['company_name'] ?? ''));
    $newEmail = trim((string)($_POST['email'] ?? ''));

    // Validate full name (yazma yok; önce doğrulama)
    if ($newFullName === '') {
        $profileErrors['full_name'] = 'İsim zorunludur.';
    } elseif (strlen($newFullName) < 3) {
        $profileErrors['full_name'] = 'İsim en az 3 karakter olmalıdır.';
    }

    // Validate company name (optional but if provided, min 2 chars)
    if ($newCompany !== '' && strlen($newCompany) < 2) {
        $profileErrors['company_name'] = 'Firma adı en az 2 karakter olmalıdır.';
    }

    // Validate email (optional format check) - önce tamamlanmalı
    if ($newEmail !== '') {
        if (!filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
            $profileErrors['email'] = 'Geçersiz e-posta formatı.';
        } else {
            $check = $pdo->prepare('SELECT id FROM portal_users WHERE email = ? AND id != ?');
            $check->execute([$newEmail, (int)$user['id']]);
            if ($check->fetch()) {
                $profileErrors['email'] = 'Bu e-posta zaten kullanımda.';
            }
        }
    }

    // Doğrulama başarılıysa yaz; başarısızsa isim/firma DB'ye yazılmaz.
    if (empty($profileErrors)) {
        try {
            $pdo->beginTransaction();
            if ($newFullName !== '' && $newFullName !== $fullName) {
                $pdo->prepare('UPDATE portal_users SET full_name = ?, updated_at = NOW() WHERE id = ?')
                    ->execute([$newFullName, (int)$user['id']]);
            }
            if ($newCompany !== '' && $newCompany !== $company) {
                $pdo->prepare('UPDATE customers SET company_name = ? WHERE id = ?')
                    ->execute([$newCompany, $customerId]);
            }
            if ($newEmail !== '' && $newEmail !== $email) {
                $pdo->prepare('UPDATE portal_users SET email = ?, updated_at = NOW() WHERE id = ?')
                    ->execute([$newEmail, (int)$user['id']]);
            }
            $pdo->commit();
            $fullName = $newFullName;
            $company = $newCompany !== '' ? $newCompany : $company;
            $email = $newEmail !== '' ? $newEmail : $email;
            setFlashMessage('Profil bilgileriniz güncellendi.', 'success');
            redirect('profile.php');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[portal-profile] ' . $e->getMessage());
            $profileErrors['general'] = 'Profil bilgileriniz güncellenemedi.';
        }
    }
}

// ---- Orders with filtering ---
$orders = [];
if ($canOrdersView) {
    $orders = portalOrderList($pdo, $customerId, $orderStatus, $orderSearch);
}

// ---- Tickets with filtering ---
$openTickets = [];
if ($canTicketsView) {
    $openTickets = portalTicketList($pdo, $customerId, $ticketStatus, $ticketDateFrom, $ticketDateTo);
}

// Handle ticket creation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ticket_action'])) {
    $ticketAction = $_POST['ticket_action'];

    if ($ticketAction === 'create') {
        $subject = trim($_POST['subject'] ?? '');
        $description = trim($_POST['description'] ?? '');

        if ($subject === '' || $description === '') {
            setFlashMessage('Konu ve açıklama zorunludur.', 'warning');
        } else {
            do {
                $ticketNo = 'SRV-' . date('Ymd') . '-' . str_pad((string)random_int(0, 9999), 4, '0', STR_PAD_LEFT);
                $checkNo = $pdo->prepare('SELECT 1 FROM tickets WHERE ticket_no = ? LIMIT 1');
                $checkNo->execute([$ticketNo]);
            } while ($checkNo->fetchColumn());
            $stmt = $pdo->prepare('INSERT INTO tickets (ticket_no, customer_id, subject, description, channel, priority, status, assigned_user_id, created_by) VALUES (?, ?, ?, ?, "phone", "normal", "new", null, ?)');
            $stmt->execute([$ticketNo, $customerId, $subject, $description, (int)$user['id']]);

            $ticketId = (int)$pdo->lastInsertId();
            auditLog('portal.tickets', 'tickets', $ticketId, 'create', [
                'ticket_no' => $ticketNo,
                'subject' => $subject,
                'customer_id' => $customerId,
            ], null, (int)$user['id']);

            setFlashMessage('Yeni ticket oluşturuldu: ' . $ticketNo, 'success');
        }
    }

    redirect('profile.php');
}
?>

<?php portalHeader('Profil & Hesabım', 'profile'); ?>

<div class="row g-4">

    <!-- Left column: Profile & Orders -->
    <div class="col-lg-5">

        <!-- Profile card -->
        <div class="card">
            <div class="card-header"><i class="bi bi-person me-2"></i>Profil Bilgileri</div>
            <div class="card-body">
                <?php if (!empty($profileErrors)): ?>
                    <div class="alert alert-danger">
                        <ul class="mb-0">
                            <?php foreach ($profileErrors as $err): ?>
                                <li><?= e($err) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>

                <?php if (!$canEditProfile): ?>
                    <div class="alert alert-secondary small mb-3">Rolünüz profil bilgilerini değiştirmeye izin vermiyor.</div>
                <?php endif; ?>
                <form method="POST" class="row g-3">
                    <?= csrfField() ?>
                    <div class="col-12">
                        <label class="form-label">Tam Adı <span class="text-danger">*</span></label>
                        <input type="text" name="full_name" class="form-control" value="<?= e($fullName) ?>" <?= $canEditProfile ? 'required' : 'readonly' ?>>
                    </div>
                    <div class="col-12">
                        <label class="form-label">Firma İsmi</label>
                        <input type="text" name="company_name" class="form-control" value="<?= e($company) ?>" <?= $canEditProfile ? '' : 'readonly' ?>>
                    </div>
                    <div class="col-12">
                        <label class="form-label">E-posta</label>
                        <input type="email" name="email" class="form-control" value="<?= e($email) ?>" <?= $canEditProfile ? '' : 'readonly' ?>>
                    </div>
                    <?php if ($canEditProfile): ?>
                    <button class="btn btn-primary w-100 mt-3"><i class="bi bi-check2-circle me-1"></i>Kaydet</button>
                    <?php endif; ?>
                </form>
            </div>
        </div>


<!-- Orders card -->
<?php if ($canOrdersView): ?>
<div class="card mt-4">
    <div class="card-header"><i class="bi bi-receipt me-2"></i>Siparişlerim</div>
    <div class="card-body">
        <div class="text-muted small"><?= count($orders) ?> sipariş</div>

        <!-- Order status filter -->
        <form method="GET" action="profile.php" class="row g-2 mb-3">
            <input type="hidden" name="ticket_status" value="<?= e($ticketStatus) ?>">
            <input type="hidden" name="ticket_date_from" value="<?= e($ticketDateFrom) ?>">
            <input type="hidden" name="ticket_date_to" value="<?= e($ticketDateTo) ?>">
            <div class="col-6 col-sm-4 col-lg-3">
                <select class="form-select form-select-sm" name="order_status" onchange="this.form.submit()">
                    <option value="">Tümü</option>
                    <?php foreach (orderStatusLabels() as $key => $label): ?>
                        <option value="<?= $key ?>" <?= $orderStatus === $key ? 'selected' : '' ?>>
                            <?= e($label) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-sm-4 col-lg-3">
                <input type="text" class="form-control form-control-sm" name="order_q" placeholder="Ara..." value="<?= e($orderSearch) ?>" aria-label="Sipariş arama">
            </div>
        </form>

        <?php if (empty($orders)): ?>
            <div class="p-3 text-center text-muted">Henüz sipariş bulunmuyor.</div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table mb-0 align-middle portal-orders-stack">
                    <thead>
                        <tr>
                            <th>Sipariş No</th>
                            <th>Tarih</th>
                            <th>Termin</th>
                            <th class="text-end">Tutar</th>
                            <th>Durum</th>
                            <?php if ($showOrderActions): ?><th class="text-end">İşlem</th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($orders as $order): ?>
                            <tr>
                                <td data-label="Sipariş No" class="fw-semibold"><?= e($order['order_no']) ?></td>
                                <td data-label="Tarih" class="small text-nowrap"><?= $order['order_date'] ? date('d.m.Y', strtotime($order['order_date'])) : '-' ?></td>
                                <td data-label="Termin" class="small text-nowrap"><?= $order['due_date'] ? date('d.m.Y', strtotime($order['due_date'])) : '-' ?></td>
                                <td data-label="Tutar" class="text-end text-nowrap"><?= e(formatMoney((float)$order['total_amount'], (string)($order['total_currency'] ?? 'TL'))) ?></td>
                                <td data-label="Durum"><span class="badge bg-<?= e(orderStatusBadge((string)$order['status'])) ?>"><?= e(orderStatusLabel((string)$order['status'])) ?></span></td>
                                <?php if ($showOrderActions): ?>
                                <td data-label="İşlem" class="text-end text-nowrap portal-order-actions-cell">
                                    <?= portalOrderActionButtons($order, $orderCaps) ?: '<span class="text-muted small">—</span>' ?>
                                </td>
                                <?php endif; ?>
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

    <!-- Right column: Tickets -->
    <div class="col-lg-7">

        <!-- Tickets card -->
        <?php if ($canTicketsView): ?>
        <div class="card">
            <div class="card-header"><i class="bi bi-chat-text me-2"></i>Açık Ticketlar</div>
            <div class="card-body">
                <div class="text-muted small"><?= count($openTickets) ?> ticket</div>

                <!-- Ticket status filter -->
                <form method="GET" action="profile.php" class="row g-2 mb-3">
                    <input type="hidden" name="order_status" value="<?= e($orderStatus) ?>">
                    <input type="hidden" name="order_q" value="<?= e($orderSearch) ?>">
                    <div class="col-6">
                        <select class="form-select form-select-sm" name="ticket_status" onchange="this.form.submit()">
                            <option value="">Tümü</option>
                            <?php
                            $allStatuses = [
                                'new' => 'Yeni',
                                'open' => 'Açık',
                                'pending' => 'Beklemede',
                                'in_progress' => 'İşlemede',
                                'resolved' => 'Çözüldü',
                                'closed' => 'Kapalı',
                                'cancelled' => 'İptal',
                            ];
                            foreach ($allStatuses as $key => $label): 
                                $selected = $ticketStatus === $key ? 'selected' : '';
                            ?>
                            <option value="<?= $key ?>" <?= $selected ?>>
                                <?= e($label) ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6">
                        <div class="small">
                            <input type="date" class="form-control form-control-sm" name="ticket_date_from" value="<?= e($ticketDateFrom) ?>" aria-label="Başlangıç tarihi" onchange="this.form.submit()">
                            <span class="mx-2">-</span>
                            <input type="date" class="form-control form-control-sm" name="ticket_date_to" value="<?= e($ticketDateTo) ?>" aria-label="Bitiş tarihi" onchange="this.form.submit()">
                        </div>
                    </div>
                </form>

                <?php if (empty($openTickets)): ?>
                    <div class="p-3 text-center text-muted">Aktif ticket bulunmuyor.</div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table mb-0 align-middle">
                            <thead>
                                <tr>
                                    <th>Konu</th>
                                    <th>Tarih</th>
                                    <th>Durum</th>
                                    <th class="text-end">Atanan</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($openTickets as $t): 
                                    $statusLabel = itsmStatusLabels()[$t['status']] ?? $t['status'];
                                    $statusBadge = itsmStatusBadges()[$t['status']] ?? 'secondary';
                                ?>
                                    <tr>
                                        <td>
                                            <a href="ticket_detail.php?id=<?= (int)$t['id'] ?>" class="text-decoration-none fw-semibold"><?= e($t['subject']) ?></a>
                                            <div class="small text-muted"><?= e($t['ticket_no']) ?></div>
                                        </td>
                                        <td class="small text-nowrap"><?= date('d.m.Y H:i', strtotime($t['created_at'])) ?></td>
                                        <td><span class="badge bg-<?= e($statusBadge) ?>"><?= e($statusLabel) ?></span></td>
                                        <td class="small text-end"><?= !empty($t['assignee']) ? e($t['assignee']) : 'Atanmadı' ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- Create new ticket card -->
        <?php if ($canTicketsCreate): ?>
        <div class="card mt-4">
            <div class="card-header"><i class="bi bi-plus-circle me-2"></i>Yeni Ticket Oluştur</div>
            <div class="card-body">
                <form method="POST" action="profile.php">
                    <?= csrfField() ?>
                    <input type="hidden" name="ticket_action" value="create">
                    <div class="row g-3">
                        <div class="col-12">
                            <label class="form-label small">Konu <span class="text-danger">*</span></label>
                            <input type="text" name="subject" class="form-control" required>
                        </div>
                        <div class="col-12">
                            <label class="form-label small">Açıklama <span class="text-danger">*</span></label>
                            <textarea name="description" class="form-control" rows="3" required></textarea>
                        </div>
                        <button class="btn btn-primary w-100 mt-2"><i class="bi bi-send me-1"></i>Ticket Oluştur</button>
                    </div>
                </form>
            </div>
        </div>
        <?php endif; ?>

    </div>

</div>

<?php portalFooter(); ?>