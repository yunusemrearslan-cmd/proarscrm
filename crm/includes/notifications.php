<?php
/**
 * Proars CRM - Merkezi bildirim yardımcıları
 *
 * Tüm e-posta bildirimleri buradan geçer. Modüller notify() çağırır;
 * kanal (e-posta) ve alıcı çözümleme tek yerde yönetilir.
 */

if (!function_exists('notify')) {
    /**
     * Bildirim gönderir. Kanal olarak e-posta kullanılır.
     *
     * @param string $event   Olay anahtarı (ör. 'ticket.created', 'ticket.updated', 'quote.approved')
     * @param array  $data    Olay verisi (id, title, status, vb.)
     * @param array  $recipients Alıcı listesi: [['email' => ..., 'name' => ...], ...]
     */
    function notify(string $event, array $data, array $recipients): void
    {
        if (empty($recipients)) {
            return;
        }

        if (!defined('INCLUDES_PATH')) {
            return;
        }

        if (is_file(INCLUDES_PATH . 'mailer.php')) {
            require_once INCLUDES_PATH . 'mailer.php';
        }

        if (!function_exists('sendMailWithSettings')) {
            error_log('[notify] mailer unavailable');
            return;
        }

        try {
            $pdo = getDBConnection();
        } catch (Throwable $e) {
            error_log('[notify] db connection failed: ' . $e->getMessage());
            return;
        }
        $subject = notificationSubject($event, $data);

        // Uygulama içi bildirim: CRM personeline de bildir.
        $inAppTitle = $subject;
        $inAppBody = strip_tags(notificationBody($event, $data, ''));
        try {
            foreach (crmStaffUserIds($pdo) as $staffId) {
                createInAppNotification($pdo, $staffId, $event, $inAppTitle, $inAppBody, notificationMeta($event)[1], (int)($data['id'] ?? 0));
            }
        } catch (Throwable $e) {
            error_log('[notify] in-app failed: ' . $e->getMessage());
        }

        foreach ($recipients as $r) {
            $email = trim((string)($r['email'] ?? ''));
            if ($email === '') {
                continue;
            }
            $name = trim((string)($r['name'] ?? ''));
            $body = notificationBody($event, $data, $name);
            try {
                sendMailWithSettings($pdo, [
                    'to' => $email,
                    'subject' => $subject,
                    'body' => $body,
                    'context' => notificationMeta($event)[0],
                    'related_type' => notificationMeta($event)[1],
                    'related_id' => (int)($data['id'] ?? 0),
                ]);
            } catch (Throwable $e) {
                error_log('[notify] ' . $event . ' mail failed: ' . $e->getMessage());
            }
        }
    }
}

if (!function_exists('notificationSubject')) {
    function notificationSubject(string $event, array $data): string
    {
        return match ($event) {
            'ticket.created' => 'Yeni bilet oluşturuldu: #' . ($data['id'] ?? ''),
            'ticket.updated' => 'Biletiniz güncellendi: #' . ($data['id'] ?? ''),
            'quote.approved' => 'Teklifiniz onaylandı: ' . ($data['quote_no'] ?? ''),
            'telephony.health_failed' => 'Telefon sistemi sağlık kontrolü başarısız',
            'telephony.health_reminder' => 'Telefon sistemi sağlık hatırlatması (24 saat)',
            'telephony.health_recovery' => 'Telefon sistemi sağlık kontrolü toparlandı',
            default => 'Bildirim: ' . $event,
        };
    }
}

if (!function_exists('notificationBody')) {
    function notificationBody(string $event, array $data, string $recipientName = ''): string
    {
        $id = (int)($data['id'] ?? 0);
        $name = htmlspecialchars($recipientName);
        $status = htmlspecialchars((string)($data['status'] ?? ''));

        return match ($event) {
            'ticket.created' => "<p>Sayın {$name},</p>"
                . "<p>Yeni bir bilet oluşturuldu: <strong>#{$id}</strong>.</p>"
                . "<p>Detaylar için portalınıza giriş yapabilirsiniz.</p>",
            'ticket.updated' => "<p>Sayın {$name},</p>"
                . "<p><strong>#{$id}</strong> numaralı biletinizin durumu güncellendi: {$status}.</p>"
                . "<p>Detaylar için portalınıza giriş yapabilirsiniz.</p>",
            'quote.approved' => "<p>Sayın {$name},</p>"
                . "<p><strong>" . htmlspecialchars((string)($data['quote_no'] ?? '')) . "</strong> numaralı teklifiniz onaylandı.</p>"
                . "<p>Detaylar için portalınıza giriş yapabilirsiniz.</p>",
            'telephony.health_failed' => "<p>Telefon sistemi sağlık kontrolü başarısız oldu.</p>"
                . "<p>Detay: " . htmlspecialchars((string)($data['detail'] ?? '')) . "</p>",
            'telephony.health_reminder' => "<p>Telefon sistemi sağlık kontrolü 24 saattir başarısız.</p>"
                . "<p>Detay: " . htmlspecialchars((string)($data['detail'] ?? '')) . "</p>",
            'telephony.health_recovery' => "<p>Telefon sistemi sağlık kontrolü toparlandı.</p>",
            default => "<p>Bildirim: " . htmlspecialchars($event) . "</p>",
        };
    }
}

if (!function_exists('notificationMeta')) {
    /**
     * @return array{0:string,1:string} [context, related_type]
     */
    function notificationMeta(string $event): array
    {
    [$context, $related] = match (true) {
        str_starts_with($event, 'ticket.') => ['ticket', 'ticket'],
        str_starts_with($event, 'quote.') => ['quote', 'quote'],
        str_starts_with($event, 'telephony.') => ['telephony_health', ''],
        default => ['notification', ''],
    };
    return [$context, $related];
    }
}

if (!function_exists('portalRecipientsForCustomer')) {
    /**
     * Bir müşterinin aktif portal kullanıcılarını alıcı listesi olarak döner.
     */
    function portalRecipientsForCustomer(PDO $pdo, int $customerId): array
    {
        if ($customerId <= 0) {
            return [];
        }
        $stmt = $pdo->prepare('SELECT email, full_name FROM portal_users WHERE customer_id = ? AND is_active = 1');
        $stmt->execute([$customerId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $r) {
            $out[] = ['email' => $r['email'] ?? '', 'name' => $r['full_name'] ?? ''];
        }
        return $out;
    }
}

if (!function_exists('createInAppNotification')) {
    /**
     * Kullanıcıya uygulama içi bildirim oluşturur.
     */
    function createInAppNotification(PDO $pdo, int $userId, string $event, string $title, string $body = '', string $relatedType = '', int $relatedId = 0): void
    {
        if ($userId <= 0) {
            return;
        }
        try {
            $stmt = $pdo->prepare('INSERT INTO notifications (user_id, event, title, body, related_type, related_id) VALUES (?, ?, ?, ?, ?, ?)');
            $stmt->execute([$userId, $event, $title, $body, $relatedType ?: null, $relatedId ?: null]);
        } catch (Throwable $e) {
            error_log('[notify] in-app insert failed: ' . $e->getMessage());
        }
    }
}

if (!function_exists('unreadNotificationCount')) {
    function unreadNotificationCount(PDO $pdo, int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }
        try {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0');
            $stmt->execute([$userId]);
            return (int)$stmt->fetchColumn();
        } catch (Throwable $e) {
            return 0;
        }
    }
}

if (!function_exists('crmStaffUserIds')) {
    /**
     * Aktif admin/manager kullanıcı id'lerini döner (uygulama içi bildirim alıcıları).
     */
    function crmStaffUserIds(PDO $pdo): array
    {
        try {
            $rows = $pdo->query("SELECT id FROM users WHERE is_active = 1 AND role IN ('admin','manager')")->fetchAll(PDO::FETCH_COLUMN);
            return array_map('intval', $rows ?: []);
        } catch (Throwable $e) {
            return [];
        }
    }
}
