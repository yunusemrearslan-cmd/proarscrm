<?php
/** 
 * Proars CRM - Otomatik Ticket Routing & Status Change Bildirimleri
 * 
 * İş kuralları based routing ve kullanıcıya status değişikliği bildirimleri.
 * - Kategori/öncelik bazlı ticket ataması
 * - Status değişikliği anında e-posta bildirimi
 * - SLA eşiklerine göre eskalasyon tetikleme
 */

/** 
 * Ticket için otomomatic atama kuralları
 * Kategori ve öncelik baz kullanıcı/team ataması
 */
if (!function_exists('sendMailWithSettings')) {
    require_once __DIR__ . '/mailer.php';
}

function routeTicketByCategory(int $ticketId, string $category, string $priority, PDO $pdo): bool
{
    // Kategori bazlı routing haritası
    $categoryMap = [
        'donanım' => ['team' => 'hardware', 'assignee_id' => null],
        'software' => ['team' => 'software', 'assignee_id' => null],
        'network' => ['team' => 'network', 'assignee_id' => null],
        'web' => ['team' => 'web', 'assignee_id' => null],
        'destek' => ['team' => 'support', 'assignee_id' => null],
        'fatura' => ['team' => 'billing', 'assignee_id' => null],
        'genel' => ['team' => 'general', 'assignee_id' => null],
    ];

    // Öncelik bazlı routing
    $priorityMap = [
        'critical' => ['team' => 'critical', 'assignee_id' => null],
        'high' => ['team' => 'high_priority', 'assignee_id' => null],
        'normal' => ['team' => 'normal', 'assignee_id' => null],
        'low' => ['team' => 'low_priority', 'assignee_id' => null],
    ];

    // Kategoriyi normalize et
    $catLower = strtolower(trim($category));

    // Kategori eşleşmesi
    $assignedTeam = 'general';
    $assigneeId = null;

    foreach ($categoryMap as $key => $map) {
        if (strpos($catLower, $key) !== false) {
            $assignedTeam = $map['team'];
            $assigneeId = $map['assignee_id'];
            break;
        }
    }

    // Öncelik bazlı routing (eğer daha spesifik bir team varsa)
    $priorityKey = strtolower(trim($priority));
    foreach ($priorityMap as $key => $map) {
        if ($priorityKey === $key) {
            // Öncelik team'ını override et ama genel team'i değiştirme
            if ($assignedTeam === 'general') {
                $assignedTeam = $map['team'];
            }
            // Priority haricindeki assignee_id'yi koru
            break;
        }
    }

    // Veritabanında ticket'ı güncelle
    $update = $pdo->prepare(
        '
        UPDATE tickets 
        SET assigned_user_id = CASE WHEN ? IS NOT NULL THEN ? ELSE assigned_user_id END,
            updated_at = NOW()
        WHERE id = ?
    ');

    $result = $update->execute([$assignedTeam === 'general' ? null : $assignedTeam, $assigneeId, $ticketId]);

    // Routing log'u kaydet
    if ($result) {
        $stmt = $pdo->prepare(
            "INSERT INTO ticket_routing_log (ticket_id, rule_type, rule_value, assigned_team, assignee_id, routed_at) VALUES (?, ?, ?, ?, ?, NOW())"
        );
        $stmt->execute([$ticketId, 'category_priority', $category . '|' . $priority, $assignedTeam, $assigneeId]);
    }

    return $result !== false;
}

/** 
 * Ticket status değişikliği bildirimi gönder
 * Eski kullanıcının bilgilendirilmesi ve yeni atanan kullanıcının bilgilendirilmesi
 */
function notifyTicketStatusChange(int $ticketId, string $oldStatus, string $newStatus, PDO $pdo): array
{
    $result = ['notified' => 0, 'emails' => [], 'errors' => []];

    // Ticket bilgisini al
    $ticket = $pdo->prepare('SELECT t.*, c.company_name, pu.full_name as creator_name, pu.email as creator_email
        FROM tickets t
        JOIN customers c ON c.id = t.customer_id
        JOIN portal_users pu ON pu.id = t.created_by
        WHERE t.id = ?');
    $ticket->execute([$ticketId]);
    $ticket = $ticket->fetch(PDO::FETCH_ASSOC);

    if (!$ticket) {
        return $result;
    }

    // Yeni atanan kullanıcı (varsa)
    $newAssignee = null;
    if (!empty($ticket['assigned_user_id'])) {
        $newStmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
        $newStmt->execute([$ticket['assigned_user_id']]);
        $newAssignee = $newStmt->fetch(PDO::FETCH_ASSOC);
    }

    // Bildirim mesajı hazırla
    $subject = "Ticket #" . $ticket['ticket_no'] . " Status Updated: " . $newStatus;

    // Yeni ataına bildir (varsa)
    if (!empty($newAssignee) && !empty($newAssignee['email'])) {
        $msg = "Ticket #" . $ticket['ticket_no'] . " assigned to you\n\n";
        $msg .= "Ticket: " . $ticket['subject'] . "\n";
        $msg .= "Customer: " . $ticket['company_name'] . "\n";
        $msg .= "Initial status: " . $newStatus . "\n";
        $msg .= "Description: " . ($ticket['description'] ?? '') . "\n";

        $mailResult = sendTicketNotification($newAssignee['email'], $subject, $msg);
        if ($mailResult) {
            $result['notified']++;
            $result['emails'][] = $newAssignee['email'];
        }
    }

    // Oluşturan kullanıcaya bildir (her zaman)
    if (!empty($ticket['creator_email']) && filter_var($ticket['creator_email'], FILTER_VALIDATE_EMAIL)) {
        $msg = "Ticket #" . $ticket['ticket_no'] . " status updated\n\n";
        $msg .= "Ticket: " . $ticket['subject'] . "\n";
        $msg .= "Status changed from " . $oldStatus . " to " . $newStatus . "\n";
        $msg .= "Customer: " . $ticket['company_name'] . "\n";

        $mailResult = sendTicketNotification($ticket['creator_email'], $subject, $msg);
        if ($mailResult) {
            $result['notified']++;
            $result['emails'][] = $ticket['creator_email'];
        }
    }

    // Log
    if ($result['notified'] > 0) {
        $stmt = $pdo->prepare(
            "INSERT INTO ticket_notification_log (ticket_id, old_status, new_status, notified_emails, notified_at) VALUES (?, ?, ?, ?, NOW())"
        );
        $stmt->execute([$ticketId, $oldStatus, $newStatus, implode(', ', $result['emails'])]);
    }

    return $result;
}

/** 
 * Ticket bildirimi e-postası gönder
 * sendMailWithSettings()'ten kullanım - tek SMTP girişi
 */
function sendTicketNotification(string $toEmail, string $subject, string $message): bool
{
    try {
        $db = function_exists('getDBConnection') ? getDBConnection() : null;
        if (!$db instanceof PDO) {
            return false;
        }
        return sendMailWithSettings($db, [
            'to' => $toEmail,
            'subject' => $subject,
            'body' => $message,
            'alt_body' => $message,
            'context' => 'sla',
            'account_id' => mailResolveDefaultAccountId($db),
        ]);
    } catch (Exception $e) {
        error_log('[Ticket Notification] ' . $e->getMessage());
        return false;
    }
}

/** 
 * Ticket oluşturulduğunda tetiklenecek rutin
 * Routing + bildirimleri yürütür
 */
function onTicketCreated(int $ticketId, PDO $pdo): void
{
    // Öncelikle routing uygula (kategori/öncelik bazlı)
    $ticketStmt = $pdo->prepare('SELECT category, priority FROM tickets WHERE id = ?');
    $ticketStmt->execute([$ticketId]);
    $ticket = $ticketStmt->fetch(PDO::FETCH_ASSOC);

    if ($ticket) {
        routeTicketByCategory($ticketId, $ticket['category'] ?? 'genel', $ticket['priority'] ?? 'normal', $pdo);
    }

    // Status değişikliği bildirimi (oluşturuldu => yeni)
    notifyTicketStatusChange($ticketId, '', 'new', $pdo);
}

/** 
 * Ticket güncellendiğinde tetiklenecek rutin
 * Status değişiyorsa bildirimi gönder, routing uygula
 */
function onTicketUpdated(int $ticketId, string $oldStatus, PDO $pdo): void
{
    // Ticket'ın mevcut durumunu al
    $ticketStmt = $pdo->prepare('SELECT status, category, priority FROM tickets WHERE id = ?');
    $ticketStmt->execute([$ticketId]);
    $ticket = $ticketStmt->fetch(PDO::FETCH_ASSOC);

    if (!$ticket) {
        return;
    }

    // Routing uygula (her güncellemede kategori/öncelik değişikliği kontrolü)
    routeTicketByCategory($ticketId, $ticket['category'] ?? 'genel', $ticket['priority'] ?? 'normal', $pdo);

    // Status değişmişse bildirimi gönder
    if ($ticket['status'] !== $oldStatus) {
        notifyTicketStatusChange($ticketId, $oldStatus, $ticket['status'], $pdo);
    }
}