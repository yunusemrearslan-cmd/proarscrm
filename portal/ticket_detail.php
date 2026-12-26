<?php
/**
 * Proars CRM - Müşteri Portalı: Ticket Detayı
 *
 * Logged-in müşterinin kendi ticket'ının detaylı görünümü.
 * Not ekleme, durumu ve tarih bilgileri.
 */

require_once __DIR__ . '/includes/bootstrap.php';

$user = portalRequireAccess('tickets', 'view');
$pdo = getDBConnection();
$customerId = (int)($user['customer_id'] ?? 0);
$ticketId = (int)($_GET['id'] ?? 0);

// Validate ticket belongs to this customer
$ticketStmt = $pdo->prepare("SELECT t.*, c.company_name, u.full_name AS assigned_user_name FROM tickets t JOIN customers c ON c.id = t.customer_id LEFT JOIN users u ON u.id = t.assigned_user_id WHERE t.id = ? AND t.customer_id = ? LIMIT 1");
$ticketStmt->execute([$ticketId, $customerId]);
$ticket = $ticketStmt->fetch(PDO::FETCH_ASSOC);

if (!$ticket) {
    setFlashMessage('Ticket bulunamadı veya erişim izniniz yok.', 'danger');
    redirect('tickets.php');
}

// POST, PUT, DELETE: tek yetki ve CSRF kapısı; not yalnız POST ile eklenir
if (!portalGuardWriteRequest(static function (): void {
    portalRequireAccess('tickets', 'update');
})) {
    setFlashMessage('Güvenlik doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.', 'danger');
    redirect('ticket_detail.php?id=' . $ticketId);
}

// Handle note addition
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_note') {
    $message = trim($_POST['message'] ?? '');

    if ($message === '') {
        setFlashMessage('Not metni boş olamaz.', 'warning');
    } else {
        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("INSERT INTO ticket_events (ticket_id, user_id, type, message, is_internal) VALUES (?, NULL, 'note', ?, 0)");
            $stmt->execute([$ticketId, $message]); // 0 = external note (visible to customer)

            // Update first_response_at if this is the first note for this ticket
            $checkStmt = $pdo->prepare("SELECT COUNT(*) FROM ticket_events WHERE ticket_id = ? AND type = 'note'");
            $checkStmt->execute([$ticketId]);
            $noteCount = (int)$checkStmt->fetchColumn();

            if ($noteCount === 1) {
                $pdo->prepare("UPDATE tickets SET first_response_at = NOW() WHERE id = ?")->execute([$ticketId]);
            }

            // Atanan kullanıcıya bildirim
            try {
                if (is_file(__DIR__ . '/../crm/includes/notifications.php')) {
                    require_once __DIR__ . '/../crm/includes/notifications.php';
                    if (function_exists('notify') && !empty($ticket['assigned_user_id'])) {
                        $uStmt = $pdo->prepare('SELECT email, full_name FROM users WHERE id = ? LIMIT 1');
                        $uStmt->execute([(int)$ticket['assigned_user_id']]);
                        $uRow = $uStmt->fetch(PDO::FETCH_ASSOC);
                        if ($uRow && !empty($uRow['email'])) {
                            notify('ticket.reply', ['id' => $ticketId], [['email' => $uRow['email'], 'name' => $uRow['full_name']]]);
                        }
                    }
                }
            } catch (Throwable $e) {
            }

            $pdo->commit();
            setFlashMessage('Not eklendi.', 'success');
        } catch (Throwable $e) {
            $pdo->rollBack();
            error_log('[portal-ticket-detail-note] ' . $e->getMessage());
            setFlashMessage('Not eklenirken hata oluştu.', 'danger');
        }
    }

    redirect('ticket_detail.php?id=' . $ticketId);
}

// Get ticket events (notes and status changes) - internal notes are hidden from customers
$eventsStmt = $pdo->prepare("
    SELECT te.*, u.full_name AS user_name
    FROM ticket_events te
    LEFT JOIN users u ON u.id = te.user_id
    WHERE te.ticket_id = ? AND te.is_internal = 0
    ORDER BY te.created_at ASC, te.id ASC
");
$eventsStmt->execute([$ticketId]);
$events = $eventsStmt->fetchAll(PDO::FETCH_ASSOC);

// Get ticket notes specifically (visible to customer = is_internal=0)
$notesStmt = $pdo->prepare("
    SELECT te.*, u.full_name AS user_name
    FROM ticket_events te
    LEFT JOIN users u ON u.id = te.user_id
    WHERE te.ticket_id = ? AND te.is_internal = 0
    ORDER BY te.created_at ASC
");
$notesStmt->execute([$ticketId]);
$notes = $notesStmt->fetchAll(PDO::FETCH_ASSOC);

// Not ekleme yalnızca "Yönet" yetkisi olan rollere açıktır
$canAddNote = portalCan('tickets', 'update');
$eventLabels = ['create' => 'Oluşturuldu', 'note' => 'Not', 'status' => 'Durum', 'assign' => 'Atama', 'mail' => 'Mail', 'time' => 'Süre', 'resolve' => 'Çözüm', 'escalation' => 'Eskalasyon', 'field' => 'Saha', 'relation' => 'İlişki', 'ai' => 'AI', 'sla' => 'SLA'];
?>

<?php portalHeader($ticket['ticket_no'], 'tickets'); ?>

<div class="container pb-4">
    <div class="row g-4">

        <!-- Left column: Ticket info & status -->
        <div class="col-lg-4">
            <!-- Ticket status card -->
            <div class="card status-card">
                <div class="card-header"><i class="bi bi-headset me-2"></i>Ticket Bilgileri</div>
                <div class="card-body">
                    <div class="mb-3">
                        <strong>Ticket No:</strong> <?= e($ticket['ticket_no']) ?>
                    </div>
                    <div class="mb-3">
                        <strong>Konu:</strong> <?= e($ticket['subject']) ?>
                    </div>
                    <div class="mb-3">
                        <strong>Priorite:</strong> <?= e(itsmPriorityLabels()[$ticket['priority']] ?? $ticket['priority']) ?>
                    </div>
                    <div class="mb-3">
                        <strong>Oluşturulma:</strong> <?= formatDate($ticket['created_at'], 'd.m.Y H:i') ?>
                    </div>
                    <div class="mb-3">
                        <strong>Son Yanıt:</strong> <?= $ticket['first_response_at'] ? formatDate($ticket['first_response_at'], 'd.m.Y H:i') : 'Henüz yanıt verilmemiş' ?>
                    </div>
                    <div class="mb-3">
                        <strong>Çözümlendi:</strong> <?= $ticket['resolved_at'] ? formatDate($ticket['resolved_at'], 'd.m.Y H:i') : 'Henüz çözümlenmemiş' ?>
                    </div>
                </div>
            </div>

            <!-- Ticket details card -->
            <div class="card">
                <div class="card-header"><i class="bi bi-info-circle me-2"></i>Detaylar</div>
                <div class="card-body small">
                    <p class="mb-2"><strong>Açıklama:</strong> <?= nl2br(e($ticket['description'] ?? 'Açıklama girilmemiş')) ?></p>
                    <p class="mb-2"><strong>Kanal:</strong> <?= e(itsmChannelLabels()[$ticket['channel']] ?? $ticket['channel']) ?></p>
                    <p class="mb-2"><strong>Müşteri:</strong> <?= e(getCustomerDisplayName($ticket)) ?></p>
                    <p class="mb-2"><strong>Atanan:</strong> <?= !empty($ticket['assigned_user_name']) ? e($ticket['assigned_user_name']) : 'Atanmadı' ?></p>
                </div>
            </div>
        </div>

        <!-- Right column: Activity & Notes -->
        <div class="col-lg-8">

            <!-- Notes card -->
            <div class="card mb-4">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-card-text me-2"></i>Notlar</span>
                    <span class="small text-muted">Toplam: <?= count($notes) ?> not</span>
                </div>
                <div class="card-body">
                    <?php if (empty($notes)): ?>
                        <p class="text-muted small">Henüz nota eklenmemiş.</p>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-sm table-hover mb-0">
                                <thead>
                                    <tr>
                                        <th>Tarih</th>
                                        <th>Kullanıcı</th>
                                        <th>Açıklama</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($notes as $note): ?>
                                        <tr class="note-row">
                                            <td class="small text-muted"><?= formatDate($note['created_at'], 'd.m.H:i') ?></td>
                                            <td class="small text-muted"><?= e($note['user_name'] ?? 'Müşteri') ?></td>
                                            <td class="small" style="white-space:pre-line;">
                                                <?= !empty($note['message']) ? e($note['message']) : 'Durum değişimi' ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>

                    <!-- Add note form -->
                    <?php if ($canAddNote): ?>
                    <form method="POST" action="ticket_detail.php?id=<?= (int)$ticketId ?>" class="mt-3">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="add_note">
                        <div class="row g-2">
                            <div class="col-12">
                                <textarea name="message" class="form-control" rows="2" placeholder="Notunuzu yazın..." required></textarea>
                            </div>
                            <div class="col-12">
                                <button class="btn btn-primary w-100" type="submit"><i class="bi bi-send me-1"></i>Not Ekle</button>
                            </div>
                        </div>
                    </form>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Events/Status changes card -->
            <div class="card">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-clock-history me-2"></i>Tarih Çizelgesi</span>
                    <span class="small text-muted"><?= count($events) ?> kayıt</span>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-sm table-hover mb-0">
                            <thead>
                                <tr>
                                    <th scope="col">Tarih</th>
                                    <th scope="col">Kullanıcı</th>
                                    <th scope="col">İşlem</th>
                                    <th scope="col" class="text-end">Detay</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($events as $ev): ?>
                                    <tr>
                                        <td class="small text-muted"><?= formatDate($ev['created_at'], 'd.m.H:i') ?></td>
                                        <td class="small text-muted"><?= e($ev['user_name'] ?? 'Müşteri') ?></td>
                                        <td class="small">
                                            <span class="badge bg-<?= $ev['type'] === 'note' ? 'info' : 'secondary' ?>">
                                                <?= e($eventLabels[$ev['type']] ?? $ev['type']) ?>
                                            </span>
                                        </td>
                                        <td class="small text-end">
                                            <?php if (!empty($ev['message'])): ?>
                                                <div style="white-space:pre-line;"><?= !empty($ev['message']) ? e($ev['message']) : '' ?></div>
                                            <?php endif; ?>
                                            <?php if (!empty($ev['old_value']) || !empty($ev['new_value'])): ?>
                                                <small class="text-muted"><?= e((itsmStatusLabels()[$ev['old_value']] ?? (string)$ev['old_value']) . ' → ' . (itsmStatusLabels()[$ev['new_value']] ?? (string)$ev['new_value'])) ?></small>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

        </div>

    </div>
</div>

<?php portalFooter(); ?>