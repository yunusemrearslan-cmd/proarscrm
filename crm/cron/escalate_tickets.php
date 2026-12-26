<?php
require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'notifications.php';

$pdo = getDBConnection();
$thresholdHours = (int)($_ENV['ESCALATION_HOURS'] ?? 4);

// Find stale tickets: not resolved/closed, no update in N hours, has assignee with manager
$stmt = $pdo->prepare("
    SELECT t.id, t.ticket_no, t.subject, u.id AS assignee_id, u.manager_id, m.email AS manager_email, m.full_name AS manager_name
    FROM tickets t
    JOIN users u ON u.id = t.assigned_user_id
    LEFT JOIN users m ON m.id = u.manager_id
    WHERE t.deleted_at IS NULL
      AND t.status NOT IN ('resolved','closed','cancelled')
      AND t.updated_at < DATE_SUB(NOW(), INTERVAL ? HOUR)
      AND m.email IS NOT NULL
");
$stmt->execute([$thresholdHours]);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

foreach ($rows as $r) {
    $recipients = [['email' => $r['manager_email'], 'name' => $r['manager_name']]];
    notify('ticket.escalated', [
        'id' => (int)$r['id'],
        'ticket_no' => $r['ticket_no'],
        'subject' => $r['subject'],
    ], $recipients);
}
echo "escalated " . count($rows) . " tickets\n";
