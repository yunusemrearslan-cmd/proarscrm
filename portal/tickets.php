<?php
/**
 * Proars CRM - Müşteri Portalı: Ticket Listesi
 *
 * Logged-in müşteriler kendi ticketlerini görebilir, detaylarına bakabilir ve not ekleyebilir.
 */

require_once __DIR__ . '/includes/bootstrap.php';

$user = portalRequireAccess('tickets', 'view');
$pdo = getDBConnection();
$customerId = (int)$user['customer_id'];
$canCreateTicket = portalCan('tickets', 'create');

// POST, PUT, DELETE: tek yetki kapısı; not yalnız POST ile eklenir
if (in_array($_SERVER['REQUEST_METHOD'], ['POST', 'PUT', 'DELETE'], true)) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        parse_str((string)file_get_contents('php://input'), $_POST);
    }
    portalRequireAccess('tickets', 'update');
    if (!validateCSRFToken($_SERVER['REQUEST_METHOD'] === 'POST')) {
        setFlashMessage('Güvenlik doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.', 'danger');
        redirect('tickets.php');
    }
}

// Handle note creation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ticket_id']) && isset($_POST['action']) && $_POST['action'] === 'add_note') {
    $ticketId = (int)$_POST['ticket_id'];
    $own = $pdo->prepare('SELECT id FROM tickets WHERE id = ? AND customer_id = ? LIMIT 1');
    $own->execute([$ticketId, $customerId]);
    if (!$own->fetchColumn()) {
        setFlashMessage('Ticket bulunamadı veya erişim izniniz yok.', 'danger');
        redirect('tickets.php');
    }

    $message = trim($_POST['message'] ?? '');

    if ($message === '') {
        setFlashMessage('Not metni boş olamaz.', 'warning');
    } else {
        try {
            $pdo->beginTransaction();
            // Add note to ticket_events (portal notes are always visible to customer)
            $stmt = $pdo->prepare("INSERT INTO ticket_events (ticket_id, user_id, type, message, is_internal) VALUES (?, NULL, 'note', ?, 0)");
            $stmt->execute([$ticketId, $message]);

            // Update first_response_at if this is the first note
            $checkStmt = $pdo->prepare("SELECT COUNT(*) FROM ticket_events WHERE ticket_id = ? AND type = 'note'");
            $checkStmt->execute([$ticketId]);
            $noteCount = (int)$checkStmt->fetchColumn();

            if ($noteCount === 1) {
                $pdo->prepare("UPDATE tickets SET first_response_at = NOW() WHERE id = ?")->execute([$ticketId]);
            }

            $pdo->commit();
            setFlashMessage('Not eklendi.', 'success');
        } catch (Throwable $e) {
            $pdo->rollBack();
            error_log('[portal-ticket-note] ' . $e->getMessage());
            setFlashMessage('Not eklenirken hata oluştu.', 'danger');
        }
    }

    redirect('ticket_detail.php?id=' . $ticketId);
}

// Get customer's tickets (open only, but show all statuses for completeness)
$ticketsStmt = $pdo->prepare("
    SELECT t.id, t.ticket_no, t.subject, t.status, t.priority, t.created_at,
           u.full_name AS assignee
    FROM tickets t
    LEFT JOIN users u ON u.id = t.assigned_user_id
    WHERE t.customer_id = ?
    ORDER BY t.created_at DESC
");
$ticketsStmt->execute([$customerId]);
$tickets = $ticketsStmt->fetchAll(PDO::FETCH_ASSOC);

// Get all ticket events (notes and status changes) for each ticket
// We'll load events for the first ticket if available, or show empty state
$ticketEvents = [];
$eventLabels = [
    'create' => 'Oluşturuldu', 'note' => 'Not', 'status' => 'Durum', 'assign' => 'Atama',
    'mail' => 'Mail', 'time' => 'Süre', 'resolve' => 'Çözüm', 'escalation' => 'Eskalasyon',
    'field' => 'Saha', 'relation' => 'İlişki', 'ai' => 'AI', 'sla' => 'SLA',
];
if (!empty($tickets)) {
    $firstTicketId = (int)$tickets[0]['id'];
    $eventsStmt = $pdo->prepare("
        SELECT te.*, u.full_name AS user_name
        FROM ticket_events te
        LEFT JOIN users u ON u.id = te.user_id
        WHERE te.ticket_id = ? AND te.is_internal = 0
        ORDER BY te.created_at ASC, te.id ASC
    ");
    $eventsStmt->execute([$firstTicketId]);
    $ticketEvents = $eventsStmt->fetchAll(PDO::FETCH_ASSOC);
}
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Ticketlar · Proars CRM</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <style>
        body { background: #f4f6fb; }
        .ticket-row:hover { background: #f8f9fa; }
        .status-badge { font-size: 85%; padding: 2px 6px; }
    </style>
</head>
<body>
<?php portalHeader('Ticketlar', 'tickets'); ?>

<div class="container pb-4">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h1 class="h3 mb-1">Ticketlar</h1>
            <div class="text-muted small">Hesabınızdaki ticketlar</div>
        </div>
        <?php if ($canCreateTicket): ?>
        <a href="ticket_new.php" class="btn btn-primary"><i class="bi bi-plus-lg me-1"></i> Yeni Ticket</a>
        <?php endif; ?>
    </div>

    <?php if (empty($tickets)): ?>
        <div class="alert alert-info">
            <i class="bi bi-info-circle me-2"></i>Henüz ticket yok.
            <?php if ($canCreateTicket): ?>
            <a href="ticket_new.php" class="alert-link">Yeni ticket oluştur</a>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead>
                    <tr>
                        <th>Ticket</th>
                        <th>Konu</th>
                        <th>Tarih</th>
                        <th>Durum</th>
                        <th>Atanan</th>
                        <th class="text-end">Eylemler</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($tickets as $t): ?>
                        <tr>
                            <td>
                                <a href="ticket_detail.php?id=<?= (int)$t['id'] ?>" class="text-decoration-none fw-semibold">
                                    <i class="bi bi-headset me-1"></i><?= e($t['ticket_no']) ?>
                                </a>
                            </td>
                            <td>
                                <a href="ticket_detail.php?id=<?= (int)$t['id'] ?>" class="text-decoration-none">
                                    <?= e($t['subject']) ?>
                                </a>
                            </td>
                            <td class="small text-nowrap"><?= formatDate($t['created_at'], 'd.m.Y H:i') ?></td>
                            <td>
                                <span class="badge bg-<?= itsmStatusBadges()[$t['status']] ?? 'secondary' ?>">
                                    <?= itsmStatusLabels()[$t['status']] ?? $t['status'] ?>
                                </span>
                            </td>
                            <td class="small text-end"><?= e($t['assignee'] ?? 'Atanmadı') ?></td>
                            <td class="text-end small text-muted">
                                <a href="ticket_detail.php?id=<?= (int)$t['id'] ?>" class="text-primary">Göster</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <!-- Recent activity -->
        <?php if (!empty($ticketEvents)): ?>
            <hr class="my-4">
            <h5 class="small mb-3">Son Aktivite</h5>
            <div class="table-responsive">
                <table class="table table-sm table-hover mb-0">
                    <thead>
                        <tr>
                            <th>Tarih</th>
                            <th>Kullanıcı</th>
                            <th>İşlem</th>
                            <th>Açıklama</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($ticketEvents as $ev): ?>
                            <tr>
                                <td class="small text-muted"><?= formatDate($ev['created_at'], 'd.m.H:i') ?></td>
                                <td class="small text-muted"><?= e($ev['user_name'] ?? 'Müşteri') ?></td>
                                <td class="small">
                                    <span class="badge bg-<?= $ev['type'] === 'note' ? 'info' : 'secondary' ?>">
                                        <?= $eventLabels[$ev['type']] ?? $ev['type'] ?>
                                    </span>
                                </td>
                                <td class="small" style="white-space:pre-line;">
                                    <?= !empty($ev['message']) ? e($ev['message']) : (!empty($ev['old_value']) ? 'Durum ' . itsmStatusLabels()[$ev['old_value']] . ' → ' . itsmStatusLabels()[$ev['new_value']] : '—') ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>

<?php portalFooter(); ?>