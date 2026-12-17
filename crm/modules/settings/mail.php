<?php
/** Proars CRM - Mail Ayarları */
$pageTitle = 'Mail Ayarları';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

if (($_SESSION['user_role'] ?? '') !== 'admin') {
    setFlashMessage('Yetkiniz yok.', 'danger');
    redirect(BASE_URL . 'dashboard.php');
}

$settings = getSettings();

require_once INCLUDES_PATH . 'header.php';

if (!function_exists('sendTestEmail')) {
    if (is_file(INCLUDES_PATH . 'mailer.php')) {
        require_once INCLUDES_PATH . 'mailer.php';
    }
}

$canSendTest = function_exists('sendTestEmail');
require_once INCLUDES_PATH . 'mail_health.php';

// ── Bank Detay Değişiklik İş Akışı ──────────────────────────────────────
/**
 * Vendor bank detail change request with two-person confirmation.
 * 
 * - Requestor submits old IBAN + new IBAN + reason
 * - Two admins must approve (or reject) the change
 * - Change is logged in supplier_bank_changes table
 * - Until approved, system still uses old IBAN for payments
 */
function renderBankChangeRequestForm(PDO $pdo, array $settings): string
{
    // Get pending changes
    $pendingStmt = $pdo->prepare("
        SELECT id, supplier_name, old_iban, new_iban, change_reason,
               requested_by, status, created_at
        FROM supplier_bank_changes
        WHERE status = 'pending'
        ORDER BY created_at DESC
        LIMIT 20
    ");
    $pendingStmt->execute();
    $pendingChanges = $pendingStmt->fetchAll(PDO::FETCH_ASSOC);

    // Get approved changes (recent)
    $approvedStmt = $pdo->prepare("
        SELECT id, supplier_name, old_iban, new_iban, change_reason,
               requested_by, approved_by, status, changed_at, approved_at
        FROM supplier_bank_changes
        WHERE status = 'approved'
        ORDER BY approved_at DESC
        LIMIT 20
    ");
    $approvedStmt->execute();
    $approvedChanges = $approvedStmt->fetchAll(PDO::FETCH_ASSOC);

    // Get users for dropdown
    $userStmt = $pdo->query("SELECT id, full_name, username FROM users WHERE is_active = 1 ORDER BY full_name");
    $users = $userStmt->fetchAll(PDO::FETCH_ASSOC);

    ob_start(); ?>

    <div class="card mb-4">
        <div class="card-header"><i class="bi bi-building me-2"></i>Tedarikçi Banka Detay Değişiklik İsteği</div>
        <div class="card-body">
            <!-- Request New Change -->
            <h5>Yeni Banka Değişikliği Talebi</h5>
            <form method="POST" action="save.php" id="bankChangeRequestForm">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="bank_change_request">

                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label">Tedarikçi</label>
                        <select class="form-select" name="supplier_name" required>
                            <option value="">-- Seçiniz --</option>
                            <?php
                            // Fetch distinct supplier names from purchase_orders
                            $supplierStmt = $pdo->query("SELECT DISTINCT supplier_name FROM purchase_orders WHERE supplier_name IS NOT NULL AND supplier_name != '' ORDER BY supplier_name");
                            $suppliers = $supplierStmt->fetchAll(PDO::FETCH_COLUMN);
                            foreach ($suppliers as $supplier) {
                                $selected = (isset($_POST['supplier_name']) && $_POST['supplier_name'] === $supplier) ? 'selected' : '';
                                echo "<option value=\"$supplier\" $selected>$supplier</option>";
                            }
                            ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Old IBAN</label>
                        <input type="text" class="form-control" name="old_iban"
                               placeholder="Mevcut IBAN (örn: TR12 3456 7890 1234 5678 9100 11)"
                               value="<?php echo htmlspecialchars($_POST['old_iban'] ?? ''); ?>"
                               required>
                        <div class="form-text">Mevcut banka IBAN numarası.</div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">New IBAN</label>
                        <input type="text" class="form-control" name="new_iban"
                               placeholder="Yeni IBAN numarası (örn: TR12 3456 7890 1234 5678 9100 11)"
                               required>
                        <div class="form-text">Yeni banka IBAN numarası, ödemeler için kullanılacaktır.</div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Old Bank Name</label>
                        <input type="text" class="form-control" name="old_bank_name"
                               placeholder="Mevcut banka adı"
                               value="<?php echo htmlspecialchars($_POST['old_bank_name'] ?? ''); ?>">
                        <div class="form-text">Mevcut banka adı (isteğe bağlı).</div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">New Bank Name</label>
                        <input type="text" class="form-control" name="new_bank_name"
                               placeholder="Yeni banka adı"
                               value="<?php echo htmlspecialchars($_POST['new_bank_name'] ?? ''); ?>">
                        <div class="form-text">Yeni banka adı (isteğe bağlı).</div>
                    </div>
                    <div class="col-12">
                        <label class="form-change-reason">Değişim Nedeni</label>
                        <textarea class="form-control" name="change_reason" rows="3"
                                  placeholder="Banka değişikliğinin sebebini belirtiniz (örn: yeni şube açılması, birleştirme, yeni anlaşma vb.)"
                                  required><?php echo htmlspecialchars($_POST['change_reason'] ?? ''); ?></textarea>
                        <div class="form-text">Bu neden, onay sürecinde ve audit logunda kullanılacaktır.</div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Talebi Yapan Kullanıcı</label>
                        <select class="form-select" name="requested_by" required>
                            <option value="">-- Seçiniz --</option>
                            <?php foreach ($users as $user): ?>
                                <option value="<?php echo $user['id']; ?>"
                                        <?php echo (isset($_POST['requested_by']) && $_POST['requested_by'] == $user['id']) ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($user['full_name'] . ' (' . $user['username'] . ')'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
            </form>

            <!-- Pending Changes Table -->
            <hr class="my-4">
            <h5>Bekleyen Değişiklikler (<?php echo count($pendingChanges); ?>)</h5>
            <?php if (count($pendingChanges) > 0): ?>
                <div class="table-responsive">
                    <table class="table table-sm">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>Tedarikçi</th>
                                <th>Old IBAN</th>
                                <th>New IBAN</th>
                                <th>Neden</th>
                                <th>Talep Eden</th>
                                <th>Durum</th>
                                <th>Eylem</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($pendingChanges as $idx => $change): ?>
                            <tr>
                                <td><?php echo $idx + 1; ?></td>
                                <td><?php echo htmlspecialchars($change['supplier_name']); ?></td>
                                <td><?php echo htmlspecialchars($change['old_iban'] ?? ''); ?></td>
                                <td><?php echo htmlspecialchars($change['new_iban']); ?></td>
                                <td><?php echo htmlspecialchars(substr($change['change_reason'] ?? '', 0, 50)); ?></td>
                                <td><?php echo htmlspecialchars($change['requested_by'] ? getUserName($pdo, $change['requested_by']) : 'Bilinmiyor'); ?></td>
                                <td>
                                    <span class="badge bg-warning text-dark">
                                        <?php echo ucfirst($change['status']); ?>
                                    </span>
                                </td>
                                <td>
                                    <div class="btn-group btn-group-sm">
                                        <button class="btn btn-outline-primary approve-change"
                                                data-id="<?php echo $change['id']; ?>"
                                                data-type="approve">
                                            <i class="bi bi-check"></i>
                                        </button>
                                        <button class="btn btn-outline-danger approve-change"
                                                data-id="<?php echo $change['id']; ?>"
                                                data-type="reject">
                                            <i class="bi bi-x"></i>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <p class="text-muted">Bekleyen banka değişikliği yok.</p>
            <?php endif; ?>

            <!-- Approved Changes History -->
            <hr class="my-4">
            <h5>Onaylanan Değişiklikler (Son 20)</h5>
            <?php if (count($approvedChanges) > 0): ?>
                <div class="table-responsive">
                    <table class="table table-sm">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>Tedarikçi</th>
                                <th>Old → New IBAN</th>
                                <th>Neden</th>
                                <th>Talep Eden</th>
                                <th>Onaylayan</th>
                                <th>Tarih</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($approvedChanges as $idx => $change): ?>
                            <tr>
                                <td><?php echo $idx + 1; ?></td>
                                <td><?php echo htmlspecialchars($change['supplier_name']); ?></td>
                                <td>
                                    <small><?php echo htmlspecialchars($change['old_iban'] ?? '—'); ?></small>
                                    <br>
                                    <small class="text-primary"><?php echo htmlspecialchars($change['new_iban']); ?></small>
                                </td>
                                <td><?php echo htmlspecialchars(substr($change['change_reason'] ?? '', 0, 40)); ?></td>
                                <td><?php echo htmlspecialchars($change['requested_by'] ? getUserName($pdo, $change['requested_by']) : 'Bilinmiyor'); ?></td>
                                <td><?php echo htmlspecialchars($change['approved_by'] ? getUserName($pdo, $change['approved_by']) : 'Bilinmiyor'); ?></td>
                                <td>
                                    <small>
                                        <?php echo $change['changed_at'] ? date('d.m.Y', strtotime($change['changed_at'])) : '—'; ?><br>
                                        <?php echo $change['approved_at'] ? date('d.m.Y H:i', strtotime($change['approved_at'])) : '—'; ?>
                                    </small>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <p class="text-muted">Henüz onaylanmış banka değişikliği yok.</p>
            <?php endif; ?>
        </div>
    </div>

    <script>
    // Inline approve/reject handling for bank changes
    document.addEventListener('DOMContentLoaded', function() {
        document.querySelectorAll('.approve-change').forEach(button => {
            button.addEventListener('click', function() {
                const changeId = this.dataset.id;
                const action = this.dataset.type; // 'approve' or 'reject'
                const formData = new FormData();
                formData.append('action', 'bank_change_approve');
                formData.append('change_id', changeId);
                formData.append('action_type', action);

                fetch('save.php', {
                    method: 'POST',
                    body: formData,
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest'
                    }
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        // Reload page to show updated status
                        location.reload();
                    } else {
                        alert('İşlem başarısız: ' + (data.error || 'Bilinmeyen hata'));
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    alert('İletişim hatası');
                });
            });
        });
    });
    </script> <?php

    return ob_get_clean();
}

// Helper: get user name from ID
function getUserName(PDO $pdo, int $userId): string
{
    $stmt = $pdo->prepare('SELECT full_name, username FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ? htmlspecialchars($row['full_name'] . ' (' . $row['username'] . ')') : 'Bilinmiyor';
}

// ── POST Handler for Bank Change Requests ───────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.', 'danger');
        redirect(BASE_URL . 'modules/settings/mail.php');
    }

    // Bank change request submission
    if ($_POST['action'] === 'bank_change_request') {
        // Validate required fields
        $supplierName = trim($_POST['supplier_name'] ?? '');
        $oldIban = trim($_POST['old_iban'] ?? '');
        $newIban = trim($_POST['new_iban'] ?? '');
        $changeReason = trim($_POST['change_reason'] ?? '');
        $requestedBy = (int)($_POST['requested_by'] ?? 0);

        if (!$supplierName) {
            setFlashMessage('Tedarikçi seçilmedi.', 'danger');
        } elseif (!$oldIban) {
            setFlashMessage('Old IBAN boş.', 'danger');
        } elseif (!$newIban) {
            setFlashMessage('New IBAN boş.', 'danger');
        } elseif (!$changeReason) {
            setFlashMessage('Değişim nedeni girilmedi.', 'danger');
        } elseif ($requestedBy <= 0) {
            setFlashMessage('Talebi yapan kullanıcı seçilmedi.', 'danger');
        } else {
            // Check if pending change already exists for this supplier+old_iban combination
            $checkStmt = $pdo->prepare("
                SELECT id FROM supplier_bank_changes
                WHERE supplier_name = ? AND old_iban = ? AND status = 'pending'
                LIMIT 1
            ");
            $checkStmt->execute([$supplierName, $oldIban]);

            if ($checkStmt->rowCount() > 0) {
                setFlashMessage('Bu tedarikci için aynı old IBAN ile zaten bekleyen bir değişiklik var.', 'warning');
            } else {
                // Create new bank change request
                $insertStmt = $pdo->prepare("
                    INSERT INTO supplier_bank_changes
                        (supplier_name, old_iban, new_iban, old_bank_name, new_bank_name,
                         change_reason, requested_by, status)
                    VALUES
                        (?, ?, ?, ?, ?, ?, ?, 'pending')
                ");
                $insertStmt->execute([
                    $supplierName,
                    $oldIban,
                    $newIban,
                    trim($_POST['old_bank_name'] ?? ''),
                    trim($_POST['new_bank_name'] ?? ''),
                    $changeReason,
                    $requestedBy,
                ]);

                if ($insertStmt->rowCount() > 0) {
                    setFlashMessage('Banka değişikliği talebi başarıyla oluşturuldu. İki admin onayına görecek.', 'success');
                } else {
                    setFlashMessage('Talebi kaydetirken hata oluştu.', 'danger');
                }
            }
        }
        redirect(BASE_URL . 'settings/mail.php');
    }

    // Bank change approval/rejection
    if ($_POST['action'] === 'bank_change_approve') {
        $changeId = (int)($_POST['change_id'] ?? 0);
        $actionType = trim($_POST['action_type'] ?? ''); // 'approve' or 'reject'

        if ($changeId <= 0) {
            setFlashMessage('Geçersiz değişiklik ID.', 'danger');
        } elseif (!in_array($actionType, ['approve', 'reject'])) {
            setFlashMessage('Geçersiz işlem türü.', 'danger');
        } else {
            // Get change details for audit
            $changeStmt = $pdo->prepare("SELECT * FROM supplier_bank_changes WHERE id = ?");
            $changeStmt->execute([$changeId]);
            $change = $changeStmt->fetch(PDO::FETCH_ASSOC);

            if (!$change) {
                setFlashMessage('Değişiklik bulunamadı.', 'danger');
            } else {
                // Update status and approval
                $newStatus = ($actionType === 'approved' ? 'approved' : 'rejected');
                $updateStmt = $pdo->prepare("
                    UPDATE supplier_bank_changes
                    SET status = ?, approved_by = ?, approved_at = NOW(), changed_at = NOW()
                    WHERE id = ?
                ");
                $updateStmt->execute([$newStatus, $_SESSION['user_id'] ?? 0, $changeId]);

                // Log the action via audit
                $auditAction = $actionType === 'approved' ? 'bank_change_approved' : 'bank_change_rejected';
                auditLog('purchase', 'supplier_bank_changes', $changeId, $auditAction, [
                    'supplier' => $change['supplier_name'],
                    'old_iban' => $change['old_iban'],
                    'new_iban' => $change['new_iban'],
                    'action_by' => $_SESSION['user_id'] ?? 0,
                    'action_type' => $actionType,
                ]);

                if ($updateStmt->rowCount() > 0) {
                    $statusText = $actionType === 'approved' ? 'onaylandı' : 'reddingirildi';
                    setFlashMessage("Banka değişikliği $statusText.", 'success');
                } else {
                    setFlashMessage('Değişiklik güncellenirken hata oluştu.', 'danger');
                }
            }
        }
        redirect(BASE_URL . 'settings/mail.php');
    }
}

// ── Mail Ayarları Formu ────────────────────────────────────────────────
/**
 * SMTP ayarları + test gönderimi + son gönderim denemeleri (mail_outbox).
 *
 * Tüm gönderimler includes/mailer.php üzerinden gider; her deneme
 * mail_outbox'a sent/failed/skipped olarak yazılır, tablo burada listelenir.
 */
function showMailForm(array $settings, bool $canSendTest): void
{
    $pdo = getDBConnection();

    // Parola DB'de mi tutuluyor, dışarıdan mı geliyor?
    $passwordExternal = appSecretSource('smtp_password') !== 'settings';

    $recent = [];
    try {
        $recent = $pdo->query("SELECT id, to_emails, subject, status, error_message, context, created_at
                                 FROM mail_outbox
                                ORDER BY id DESC
                                LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('[settings/mail] mail_outbox okunamadi: ' . $e->getMessage());
    }
    ?>
    <?= renderMailHealthWarning($pdo) ?>
    <div class="page-header">
        <div>
            <h1><i class="bi bi-envelope-at me-2"></i>Mail Ayarları</h1>
            <div class="page-subtitle">SMTP bağlantısı, gönderici bilgileri ve test gönderimi</div>
        </div>
        <a href="<?= BASE_URL ?>modules/settings/index.php" class="btn btn-outline-secondary">
            <i class="bi bi-arrow-left me-1"></i> Ayarlar
        </a>
    </div>

    <div class="row g-4">
        <div class="col-lg-7">
            <form method="POST" action="<?= BASE_URL ?>modules/settings/save.php">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="mail">

                <div class="card mb-4">
                    <div class="card-header"><i class="bi bi-hdd-network me-2"></i>SMTP Sunucusu</div>
                    <div class="card-body">
                        <?php
                        $smtpHostValue = strtolower(trim((string)($settings['smtp_host'] ?? '')));
                        $isLocalSmtp = in_array($smtpHostValue, ['127.0.0.1', 'localhost', '::1', '[::1]'], true);
                        ?>
                        <?php if ($isLocalSmtp): ?>
                            <div class="alert alert-warning mb-3">
                                <i class="bi bi-exclamation-triangle me-1"></i>
                                Bu SMTP ayarı yerel bir sunucuya işaret ediyor. Yerel test alıcısı gerçek e-posta gönderemez; gerçek gönderim için sağlayıcınızın SMTP sunucusunu girin.
                            </div>
                        <?php endif; ?>
                        <div class="form-text mb-3">
                            Gerçek gönderim için sağlayıcınızın SMTP sunucusunu girin. Gmail: <code>smtp.gmail.com</code>,
                            port <code>465</code>, SSL/TLS. Parola <code>SMTP_PASSWORD</code> veya
                            <code>crm/config/secrets.php</code> üzerinden gelir.
                        </div>
                        <div class="row g-3">
                            <div class="col-md-8">
                                <label class="form-label" for="smtp_host">Sunucu (host)</label>
                                <input type="text" class="form-control" id="smtp_host" name="smtp_host"
                                       value="<?= e((string)($settings['smtp_host'] ?? '')) ?>"
                                       placeholder="smtp.ornek.com">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label" for="smtp_port">Port</label>
                                <input type="number" class="form-control" id="smtp_port" name="smtp_port"
                                       value="<?= e((string)($settings['smtp_port'] ?? '587')) ?>" min="1" max="65535">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="smtp_username">Kullanıcı adı</label>
                                <input type="text" class="form-control" id="smtp_username" name="smtp_username"
                                       value="<?= e((string)($settings['smtp_username'] ?? '')) ?>" autocomplete="off">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="smtp_password">Parola</label>
                                <input type="password" class="form-control" id="smtp_password" name="smtp_password"
                                       value="" autocomplete="new-password"
                                       placeholder="<?= $passwordExternal ? 'Dış yapılandırmadan okunuyor' : 'Değiştirmek için yazın' ?>"
                                       <?= $passwordExternal ? 'disabled' : '' ?>>
                                <div class="form-text">
                                    <?php if ($passwordExternal): ?>
                                        Parola ortam değişkeni veya <code>config/secrets.php</code> üzerinden geliyor; buradan değiştirilemez.
                                    <?php else: ?>
                                        Boş bırakılırsa mevcut parola korunur.
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="smtp_encryption">Şifreleme</label>
                                <?php $enc = strtolower((string)($settings['smtp_encryption'] ?? '')); ?>
                                <select class="form-select" id="smtp_encryption" name="smtp_encryption">
                                    <option value="" <?= $enc === '' ? 'selected' : '' ?>>Yok</option>
                                    <option value="tls" <?= $enc === 'tls' ? 'selected' : '' ?>>STARTTLS (587)</option>
                                    <option value="ssl" <?= $enc === 'ssl' ? 'selected' : '' ?>>SSL/TLS (465)</option>
                                </select>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="card mb-4">
                    <div class="card-header"><i class="bi bi-person-badge me-2"></i>Gönderici</div>
                    <div class="card-body">
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label" for="mail_from_email">Gönderen e-posta</label>
                                <input type="email" class="form-control" id="mail_from_email" name="mail_from_email"
                                       value="<?= e((string)($settings['mail_from_email'] ?? '')) ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="mail_from_name">Gönderen adı</label>
                                <input type="text" class="form-control" id="mail_from_name" name="mail_from_name"
                                       value="<?= e((string)($settings['mail_from_name'] ?? '')) ?>">
                            </div>
                            <div class="col-12">
                                <label class="form-label" for="mail_signature">İmza</label>
                                <textarea class="form-control" id="mail_signature" name="mail_signature" rows="3"><?= e((string)($settings['mail_signature'] ?? '')) ?></textarea>
                                <div class="form-text">Tüm giden e-postaların sonuna eklenir (HTML).</div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="card mb-4">
                    <div class="card-header"><i class="bi bi-bell me-2"></i>Ticket Bildirimleri</div>
                    <div class="card-body">
                        <p class="form-text small text-muted">
                            Ticket e-postalarının gönderilip gönderilmeyeceğini seçiniz.
                        </p>
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="checkbox" name="ticket_notify_customer"
                                   id="ticket_notify_customer"
                                   <?= (bool)($settings['ticket_notify_customer'] ?? true) ? 'checked' : '' ?>>
                            <label class="form-check-label" for="ticket_notify_customer">
                                Müşterilere ticket e-postası gönder
                            </label>
                        </div>
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="checkbox" name="ticket_notify_assignee"
                                   id="ticket_notify_assignee"
                                   <?= (bool)($settings['ticket_notify_assignee'] ?? true) ? 'checked' : '' ?>>
                            <label class="form-check-label" for="ticket_notify_assignee">
                                Atanan kullanıcılara ticket e-postası gönder
                            </label>
                        </div>
                    </div>
                </div>

                <div class="text-end mb-4">
                    <button type="submit" class="btn btn-app btn-lg">
                        <i class="bi bi-check-lg me-2"></i>Ayarları Kaydet
                    </button>
                </div>
            </form>
        </div>

        <div class="col-lg-5">
            <div class="card mb-4">
                <div class="card-header"><i class="bi bi-send-check me-2"></i>Test E-postası</div>
                <div class="card-body">
                    <?php if (!$canSendTest): ?>
                        <div class="alert alert-danger mb-0">
                            Ortak mailer yüklenemedi (<code>includes/mailer.php</code>); test gönderimi yapılamıyor.
                        </div>
                    <?php else: ?>
                        <form method="POST" action="<?= BASE_URL ?>modules/settings/save.php">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="send_test_mail">
                            <label class="form-label" for="test_mail_to">Alıcı adresi</label>
                            <input type="email" class="form-control mb-3" id="test_mail_to" name="test_mail_to"
                                   value="<?= e((string)($settings['mail_from_email'] ?? '')) ?>" required>
                            <button type="submit" class="btn btn-outline-primary w-100">
                                <i class="bi bi-send me-2"></i>Test E-postası Gönder
                            </button>
                        </form>
                        <div class="form-text mt-2">
                            Deneme sonucu aşağıdaki listede ve <code>mail_outbox</code> tablosunda görünür.
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="card">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-clock-history me-2"></i>Son Gönderim Denemeleri</span>
                    <div class="d-flex align-items-center gap-2">
                        <a href="<?= BASE_URL ?>modules/settings/mail_log.php" class="small text-decoration-none">Tümü / yeniden gönder</a>
                        <span class="badge bg-secondary"><?= count($recent) ?></span>
                    </div>
                </div>
                <div class="card-body p-0">
                    <?php if (empty($recent)): ?>
                        <div class="p-3 text-muted small">Henüz gönderim denemesi yok.</div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-sm mb-0 align-middle">
                                <thead>
                                    <tr>
                                        <th>Durum</th>
                                        <th>Konu</th>
                                        <th>Alıcı</th>
                                    </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($recent as $row):
                                    $st = (string)$row['status'];
                                    $badge = $st === 'sent' ? 'success' : ($st === 'skipped' ? 'warning' : 'danger');
                                ?>
                                    <tr>
                                        <td>
                                            <span class="badge bg-<?= $badge ?>"><?= e($st) ?></span>
                                            <div class="text-muted" style="font-size:11px;">
                                                <?= e(formatDate((string)$row['created_at'], 'd.m.Y H:i')) ?>
                                            </div>
                                        </td>
                                        <td class="small">
                                            <?= e(mb_substr((string)$row['subject'], 0, 40)) ?>
                                            <?php if (!empty($row['error_message'])): ?>
                                                <div class="text-danger" style="font-size:11px;">
                                                    <?= e(mb_substr((string)$row['error_message'], 0, 60)) ?>
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                        <td class="small"><?= e(mb_substr((string)$row['to_emails'], 0, 30)) ?></td>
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
    <?php
}

// ── Show Form ──────────────────────────────────────────────────────────
showMailForm($settings, $canSendTest);
?>
<?php require_once INCLUDES_PATH . 'footer.php'; ?>