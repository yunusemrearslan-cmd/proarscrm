<?php
/**
 * Proars CRM - Müşteri Portalı: Yeni Ticket
 *
 * Logged-in müşteriler yeni ticket oluşturabilir.
 */

require_once __DIR__ . '/includes/bootstrap.php';

$user = portalRequireAccess('tickets', 'create');
$pdo = getDBConnection();
$customerId = (int)$user['customer_id'];

$errors = [];
$form = [
    'subject' => trim($_POST['subject'] ?? ''),
    'description' => trim($_POST['description'] ?? ''),
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        $errors[] = 'Güvenlik doğrulaması başarısız. Lütfen tekrar deneyin.';
    }
    if ($form['subject'] === '') {
        $errors[] = 'Konu zorunludur.';
    }
    if ($form['description'] === '') {
        $errors[] = 'Açıklama zorunludur.';
    }

    if (empty($errors)) {
        do {
            $ticketNo = 'SRV-' . date('Ymd') . '-' . str_pad((string)random_int(0, 9999), 4, '0', STR_PAD_LEFT);
            $checkNo = $pdo->prepare('SELECT 1 FROM tickets WHERE ticket_no = ? LIMIT 1');
            $checkNo->execute([$ticketNo]);
        } while ($checkNo->fetchColumn());
        $stmt = $pdo->prepare('INSERT INTO tickets (ticket_no, customer_id, subject, description, channel, priority, status, assigned_user_id, created_by) VALUES (?, ?, ?, ?, "portal", "normal", "new", null, ?)');
        $stmt->execute([$ticketNo, $customerId, $form['subject'], $form['description'], (int)$user['id']]);

        $ticketId = (int)$pdo->lastInsertId();

        // Routing and notifications (routing failure must not block ticket creation)
        try {
            $routingFile = INCLUDES_PATH . 'ticket_routing.php';
            if (is_file($routingFile)) {
                require_once $routingFile;
                if (function_exists('onTicketCreated')) {
                    onTicketCreated($ticketId, $pdo);
                }
            }
        } catch (Throwable $e) {
            error_log('[portal-ticket-create] ' . $e->getMessage());
        }

        // Log event
        $eventStmt = $pdo->prepare('INSERT INTO ticket_events (ticket_id, user_id, type, message, is_internal) VALUES (?, NULL, "create", ?, 0)');
        $eventStmt->execute([$ticketId, 'Portal üzerinden oluşturuldu: ' . $form['subject']]);

        setFlashMessage('Yeni ticket oluşturuldu: ' . $ticketNo, 'success');
        redirect('ticket_detail.php?id=' . $ticketId);
    }
}
?>

<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Yeni Ticket · Proars CRM</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <style>
        body { background: #f4f6fb; }
    </style>
</head>
<body>
<?php portalHeader('Yeni Ticket', 'ticket_new'); ?>

<div class="container pb-4">
    <div class="row justify-content-center">
        <div class="col-lg-8">
            <div class="card">
                <div class="card-header"><i class="bi bi-plus-circle me-2"></i>Yeni Ticket Oluştur</div>
                <div class="card-body">
                    <?php if (!empty($errors)): ?>
                        <div class="alert alert-danger">
                            <ul class="mb-0">
                                <?php foreach ($errors as $err): ?>
                                    <li><?= e($err) ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    <?php endif; ?>

                    <form method="POST" action="ticket_new.php">
                        <?= csrfField() ?>
                        <div class="mb-3">
                            <label class="form-label" for="subject">Konu <span class="text-danger">*</span></label>
                            <input type="text" name="subject" class="form-control" id="subject" value="<?= e($form['subject']) ?>" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="description">Açıklama <span class="text-danger">*</span></label>
                            <textarea name="description" class="form-control" id="description" rows="6" required><?= e($form['description']) ?></textarea>
                        </div>
                        <div class="d-grid gap-2">
                            <button type="submit" class="btn btn-primary"><i class="bi bi-send me-1"></i>Ticket Oluştur</button>
                            <a href="tickets.php" class="btn btn-outline-secondary">İptal</a>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

<?php portalFooter(); ?>