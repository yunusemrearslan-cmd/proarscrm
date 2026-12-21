<?php
/**
 * Proars IT SM - Ticket lifecycle e-mail notifications.
 *
 * All messages go through the CRM mailer so SMTP settings and mail_outbox
 * logging stay in one place. Notification failures never stop the ticket
 * action; they are written to the ticket timeline instead.
 */

if (!function_exists('sendMailWithSettings')) {
    require_once INCLUDES_PATH . 'mailer.php';
}

if (!function_exists('itsmLogEvent')) {
    require_once __DIR__ . '/helpers.php';
}

/**
 * Load the ticket fields needed for notifications.
 */
function itsmTicketNotificationLoad(PDO $pdo, int $ticketId): ?array
{
    $stmt = $pdo->prepare(
        "SELECT t.*,
                c.customer_type, c.company_name, c.first_name, c.last_name,
                c.email AS customer_email,
                cc.email AS contact_email,
                u.full_name AS assignee_name,
                u.email AS assignee_email
           FROM tickets t
           JOIN customers c ON c.id = t.customer_id
           LEFT JOIN customer_contacts cc ON cc.id = t.contact_id
           LEFT JOIN users u ON u.id = t.assigned_user_id AND u.is_active = 1
          WHERE t.id = ? AND t.deleted_at IS NULL
          LIMIT 1"
    );
    $stmt->execute([$ticketId]);
    $ticket = $stmt->fetch(PDO::FETCH_ASSOC);

    return $ticket ?: null;
}

/**
 * Customer address. Internal tickets never send customer mail.
 */
function itsmTicketCustomerEmail(array $ticket): string
{
    if (($ticket['channel'] ?? '') === 'internal') {
        return '';
    }

    foreach ([$ticket['contact_email'] ?? '', $ticket['customer_email'] ?? ''] as $candidate) {
        $email = trim((string)$candidate);
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $email;
        }
    }

    return '';
}

/**
 * Active assignee address.
 */
function itsmTicketAssigneeEmail(array $ticket): string
{
    $email = trim((string)($ticket['assignee_email'] ?? ''));

    return ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) ? $email : '';
}

/**
 * Build the subject and body for one audience.
 *
 * @return array{subject: string, html: string, plain: string}
 */
function itsmTicketNotificationMessage(array $ticket, string $audience, string $event, array $options = []): array
{
    $statusLabels = itsmStatusLabels();
    $priorityLabels = itsmPriorityLabels();
    $status = $statusLabels[$ticket['status']] ?? (string)$ticket['status'];
    $priority = $priorityLabels[$ticket['priority']] ?? (string)$ticket['priority'];
    $assignee = trim((string)($ticket['assignee_name'] ?? '')) ?: 'Atanmadı';
    $url = ITSM_URL . 'ticket.php?id=' . (int)$ticket['id'];

    $lines = [
        'Çağrı: ' . $ticket['ticket_no'] . ' — ' . $ticket['subject'],
        'Durum: ' . $status,
        'Öncelik: ' . $priority,
    ];

    if ($audience === 'assignee') {
        $lines[] = 'Müşteri: ' . getCustomerDisplayName($ticket);
        $lines[] = 'Atanan: ' . $assignee;
        if (!empty($ticket['resolve_due_at'])) {
            $lines[] = 'Çözüm SLA: ' . formatDate($ticket['resolve_due_at'], 'd.m.Y H:i');
        }
    }

    if ($event === 'comment') {
        $lines[] = '';
        $lines[] = !empty($options['internal']) ? 'İç not:' : 'Yeni mesaj:';
        $lines[] = trim((string)($options['message'] ?? ''));
    } elseif ($event === 'reply') {
        $lines[] = '';
        $lines[] = 'Yeni yanıt:';
        $lines[] = trim((string)($options['message'] ?? ''));
    } elseif ($event === 'resolved') {
        $resolution = trim((string)($ticket['resolution'] ?? ''));
        if ($resolution === '') {
            $resolution = trim((string)($options['resolution'] ?? ''));
        }
        $lines[] = '';
        $lines[] = 'Çözüm:';
        $lines[] = $resolution !== '' ? $resolution : 'Çağrı çözüldü.';
    } elseif ($event === 'created') {
        $lines[] = '';
        $lines[] = $audience === 'customer'
            ? 'Talebiniz kaydedildi. Destek ekibimiz en kısa sürede ilgilenecek.'
            : 'Bu çağrı size atandı.';
    } elseif ($event === 'assigned') {
        $lines[] = '';
        $lines[] = 'Bu çağrı size atandı.';
    }

    $name = $audience === 'customer'
        ? getCustomerDisplayName($ticket)
        : trim((string)($ticket['assignee_name'] ?? ''));
    $hello = $name !== '' ? 'Merhaba ' . $name . ',' : 'Merhaba,';

    $intro = match ($event) {
        'created' => $audience === 'customer'
            ? $hello . ' Destek talebiniz alındı.'
            : $hello . ' Size yeni bir çağrı atandı.',
        'assigned' => $hello . ' Size yeni bir çağrı atandı.',
        'comment' => $audience === 'customer'
            ? $hello . ' Çağrınıza yeni bir mesaj eklendi.'
            : $hello . ' Çağrıya yeni bir not eklendi.',
        'reply' => $hello . ' Çağrıya yeni bir e-posta yanıtı geldi.',
        'resolved' => $audience === 'customer'
            ? $hello . ' Çağrınız çözüldü.'
            : $hello . ' Çağrı çözüldü.',
        default => $hello . ' Çağrı güncellendi.',
    };

    $subjectPrefix = match ($event) {
        'created' => $audience === 'customer' ? 'Çağrınız oluşturuldu' : 'Çağrı size atandı',
        'assigned' => 'Çağrı size atandı',
        'comment' => 'Çağrıya yeni mesaj',
        'reply' => 'Çağrıya yeni yanıt',
        'resolved' => 'Çağrı çözüldü',
        default => 'Çağrı güncellendi',
    };

    $plain = $intro . "\n\n" . implode("\n", $lines)
        . "\n\nÇağrıyı aç: " . $url
        . "\n\nBu e-posta otomatik gönderilmiştir.";

    $html = '<p>' . e($intro) . '</p>'
        . '<p>' . nl2br(e(implode("\n", $lines))) . '</p>'
        . '<p><a href="' . e($url) . '">Çağrıyı aç</a></p>'
        . '<p style="color:#777;font-size:12px;">Bu e-posta otomatik gönderilmiştir.</p>';

    return [
        'subject' => '[' . $ticket['ticket_no'] . '] ' . $subjectPrefix . ': ' . $ticket['subject'],
        'html' => $html,
        'plain' => $plain,
    ];
}

/**
 * Send one notification and write the result to the ticket timeline.
 */
function itsmTicketSendNotification(PDO $pdo, array $ticket, string $audience, string $event, array $options = []): bool
{
    $email = $audience === 'customer'
        ? itsmTicketCustomerEmail($ticket)
        : itsmTicketAssigneeEmail($ticket);

    if ($email === '') {
        return false;
    }

    $actorId = (int)($options['actor_user_id'] ?? ($_SESSION['user_id'] ?? 0));
    if ($audience === 'assignee' && $actorId > 0 && $actorId === (int)($ticket['assigned_user_id'] ?? 0)) {
        return false;
    }

    $message = itsmTicketNotificationMessage($ticket, $audience, $event, $options);
    $sent = sendMailWithSettings($pdo, [
        'to'           => $email,
        'subject'      => $message['subject'],
        'body'         => $message['html'],
        'alt_body'     => $message['plain'],
        'context'      => 'ticket',
        'related_type' => 'ticket',
        'related_id'   => (int)$ticket['id'],
        'user_id'      => $actorId,
        'account_id'   => mailResolveDefaultAccountId($pdo, $actorId),
    ]);

    $label = $audience === 'customer' ? 'Müşteri' : 'Atanan kişi';
    $log = $label . ' bildirimi ' . ($sent ? 'gönderildi' : 'gönderilemedi') . ' (' . $email . ')';
    if (!$sent && mailLastError() !== '') {
        $log .= ': ' . mailLastError();
    }
    itsmLogEvent((int)$ticket['id'], 'mail', $log);

    return $sent;
}

/**
 * Send the notifications for one lifecycle event.
 *
 * Events: created, assigned, comment, resolved.
 */
function itsmTicketNotify(PDO $pdo, int $ticketId, string $event, array $options = []): void
{
    try {
        $ticket = itsmTicketNotificationLoad($pdo, $ticketId);
        if (!$ticket) {
            return;
        }

        $options['actor_user_id'] = (int)($options['actor_user_id'] ?? ($_SESSION['user_id'] ?? 0));

        if ($event === 'created') {
            itsmTicketSendNotification($pdo, $ticket, 'customer', $event, $options);
            if (!empty($ticket['assigned_user_id'])) {
                itsmTicketSendNotification($pdo, $ticket, 'assignee', $event, $options);
            }
            return;
        }

        if ($event === 'assigned') {
            itsmTicketSendNotification($pdo, $ticket, 'assignee', $event, $options);
            return;
        }

        if ($event === 'comment') {
            if (empty($options['internal'])) {
                itsmTicketSendNotification($pdo, $ticket, 'customer', $event, $options);
            }
            itsmTicketSendNotification($pdo, $ticket, 'assignee', $event, $options);
            return;
        }

        if ($event === 'reply') {
            if (trim((string)($options['message'] ?? '')) !== '') {
                itsmTicketSendNotification($pdo, $ticket, 'assignee', $event, $options);
            }
            return;
        }

        if ($event === 'resolved') {
            itsmTicketSendNotification($pdo, $ticket, 'customer', $event, $options);
            itsmTicketSendNotification($pdo, $ticket, 'assignee', $event, $options);
        }
    } catch (Throwable $e) {
        error_log('[itsm-ticket-notify] ' . $e->getMessage());
    }
}
