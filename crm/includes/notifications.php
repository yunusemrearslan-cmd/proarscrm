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
    /**
     * @return array{sent:int,failed:int,queued:bool,deduped:bool}
     */
    function notify(string $event, array $data, array $recipients, bool $sendInApp = true, bool $dedup = true): array
    {
        // Alıcı listesi boş olabilir; uygulama içi bildirim yine de üretilir.
        $hasRecipients = !empty($recipients);

        if (!defined('INCLUDES_PATH')) {
            return ['sent' => 0, 'failed' => 0, 'queued' => false, 'deduped' => false];
        }

        if (is_file(INCLUDES_PATH . 'mailer.php')) {
            require_once INCLUDES_PATH . 'mailer.php';
        }

        if (!function_exists('sendMailWithSettings')) {
            error_log('[notify] mailer unavailable');
            return ['sent' => 0, 'failed' => 0, 'queued' => false, 'deduped' => false];
        }

        try {
            $pdo = getDBConnection();
        } catch (Throwable $e) {
            error_log('[notify] db connection failed: ' . $e->getMessage());
            return ['sent' => 0, 'failed' => 0, 'queued' => false, 'deduped' => false];
        }
        $meta = notificationMeta($event);
        $recipientIds = notificationRecipientIds($event, $data, $pdo);

        // Tekrar bildirim engelleme: aynı olay + kayıt son 5 dakikada gönderildiyse atla
        try {
            $relId = (int)($data['id'] ?? 0);
            if ($dedup && $relId > 0) {
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM mail_outbox WHERE context = ? AND related_type = ? AND related_id = ? AND created_at > DATE_SUB(NOW(), INTERVAL 5 MINUTE)");
                $stmt->execute([$meta[0], $meta[1], $relId]);
                if ((int)$stmt->fetchColumn() > 0) {
                    return ['sent' => 0, 'failed' => 0, 'queued' => false, 'deduped' => true];
                }
                // Also dedup against recently queued rows (async / deferred path).
                try {
                    $qstmt = $pdo->prepare('SELECT COUNT(*) FROM notification_queue WHERE event = ? AND related_id = ? AND created_at >= (NOW() - INTERVAL 5 MINUTE)');
                    $qstmt->execute([$event, $relId]);
                    if ((int)$qstmt->fetchColumn() > 0) {
                        return ['sent' => 0, 'failed' => 0, 'queued' => false, 'deduped' => true];
                    }
                } catch (Throwable $e) {
                }
            }
        } catch (Throwable $e) {
        }
        $subject = notificationSubject($event, $data);

        // Uygulama içi bildirim: CRM personeline de bildir.
        if ($sendInApp) {
            $inAppTitle = $subject;
            $inAppBody = strip_tags(notificationBody($event, $data, ''));
            try {
                foreach ($recipientIds as $staffId) {
                    if (!notificationPreferenceEnabled($pdo, $staffId, $event)) {
                        continue;
                    }
                    createInAppNotification($pdo, $staffId, $event, $inAppTitle, $inAppBody, $meta[1], (int)($data['id'] ?? 0));
                }
            } catch (Throwable $e) {
                error_log('[notify] in-app failed: ' . $e->getMessage());
            }
        }

        // Sessiz saatler: acil olmayan bildirimleri ertele
        if (isQuietHours() && !isUrgentEvent($event)) {
            [, $endHour] = quietHoursRange();
            $nextMorning = new DateTime('today ' . sprintf('%02d:00', $endHour));
            if ($nextMorning <= new DateTime()) {
                $nextMorning->modify('+1 day');
            }
            if ($hasRecipients) {
                $qid = enqueueNotification($event, $data, $recipients, $nextMorning->format('Y-m-d H:i:s'), $relId);
            } else {
                $qid = 0;
            }
            if ($qid > 0) {
                return ['sent' => 0, 'failed' => 0, 'queued' => true, 'deduped' => false];
            }
        }

        if (getenv('NOTIFICATION_ASYNC') === '1' && $hasRecipients) {
            enqueueNotification($event, $data, $recipients, null, $relId);
            return ['sent' => 0, 'failed' => 0, 'queued' => true, 'deduped' => false];
        }

        sendToExternalChannels($event, $data);

        // Web Push to subscribed recipients (best-effort, non-blocking).
        try {
            if (!empty($recipientIds)) {
                $tpl = notificationTemplate($event);
                $pushTitle = $tpl ? (string)$tpl['subject'] : $event;
                $pushBody = $tpl ? strip_tags((string)$tpl['body']) : '';
                sendPushNotification($pushTitle, $pushBody, $recipientIds, $data);
            }
        } catch (Throwable $e) {
        }

        $sent = 0;
        $failed = 0;
        foreach ($recipients as $r) {
            $email = trim((string)($r['email'] ?? ''));
            if ($email === '') {
                continue;
            }
            $name = trim((string)($r['name'] ?? ''));
            $body = notificationBody($event, $data, $name);
            try {
                $opts = [
                    'to' => $email,
                    'subject' => $subject,
                    'body' => $body,
                    'context' => $meta[0],
                    'related_type' => $meta[1],
                    'related_id' => (int)($data['id'] ?? 0),
                ];
                if (!empty($data['attachments']) && is_array($data['attachments'])) {
                    $opts['attachments'] = $data['attachments'];
                }
                                                $ok = sendMailWithSettings($pdo, $opts);
                incrementNotificationAnalytics($event, (bool)$ok);
                if ($ok) {
                    $sent++;
                } else {
                    $failed++;
                }
            } catch (Throwable $e) {
                error_log('[notify] ' . $event . ' mail failed: ' . $e->getMessage());
                incrementNotificationAnalytics($event, false);
                $failed++;
                            }
        }
        return ['sent' => $sent, 'failed' => $failed, 'queued' => false, 'deduped' => false];
    }
}

if (!function_exists('notificationSubject')) {
    function notificationTemplate(string $event): ?array
    {
        static $cache = [];
        if (array_key_exists($event, $cache)) {
            return $cache[$event];
        }
        try {
            $pdo = getDBConnection();
            $stmt = $pdo->prepare('SELECT subject, body FROM notification_templates WHERE event = ?');
            $stmt->execute([$event]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $cache[$event] = ['subject' => (string)$row['subject'], 'body' => (string)($row['body'] ?? '')];
                return $cache[$event];
            }
        } catch (Throwable $e) {
        }
        $cache[$event] = null;
        return null;
    }

    function notificationSubject(string $event, array $data): string
    {
        $tpl = notificationTemplate($event);
        if ($tpl && $tpl['subject'] !== '') {
            return $tpl['subject'];
        }
        return match ($event) {
            'ticket.created' => 'Yeni bilet oluşturuldu: #' . ($data['id'] ?? ''),
            'ticket.updated' => 'Biletiniz güncellendi: #' . ($data['id'] ?? ''),
            'quote.approved' => 'Teklifiniz onaylandı: ' . ($data['quote_no'] ?? ''),
            'telephony.health_failed' => 'Telefon sistemi sağlık kontrolü başarısız',
            'telephony.health_reminder' => 'Telefon sistemi sağlık hatırlatması (24 saat)',
            'telephony.health_recovery' => 'Telefon sistemi sağlık kontrolü toparlandı',
            'invoice.paid' => 'Fatura ödendi: ' . ($data['invoice_no'] ?? ''),
            'contract.expiring' => 'Sözleşme süresi doluyor: ' . ($data['contract_no'] ?? ''),
            'ticket.assigned' => 'Talep atandı: #' . ($data['id'] ?? ''),
            'customer.created' => 'Yeni müşteri: ' . ($data['name'] ?? ''),
            'quote.rejected' => 'Teklif reddedildi: ' . ($data['quote_no'] ?? ''),
            'order.created' => 'Yeni sipariş: ' . ($data['order_no'] ?? ''),
            'order.updated' => 'Sipariş güncellendi: ' . ($data['order_no'] ?? ''),
            'ticket.reply' => 'Talebe yanıt: #' . ($data['id'] ?? ''),
            'ticket.escalated' => 'Talep eskale edildi: #' . ($data['id'] ?? ''),
            'sla.breached' => 'SLA ihlali: #' . ($data['id'] ?? ''),
            'security.login_failed' => 'Başarısız giriş denemesi: ' . ($data['username'] ?? ''),
            'security.login_blocked' => 'Pasif hesapla giriş: ' . ($data['username'] ?? ''),
            default => 'Bildirim: ' . $event,
        };
    }
}

if (!function_exists('notificationBody')) {
    function notificationBody(string $event, array $data, string $recipientName = ''): string
    {
        $tpl = notificationTemplate($event);
        if ($tpl && $tpl['body'] !== '') {
            $body = $tpl['body'];
            $body = str_replace(['{name}', '{id}', '{status}', '{quote_no}', '{detail}'], [
                htmlspecialchars($recipientName),
                (int)($data['id'] ?? 0),
                htmlspecialchars((string)($data['status'] ?? '')),
                htmlspecialchars((string)($data['quote_no'] ?? '')),
                htmlspecialchars((string)($data['detail'] ?? '')),
            ], $body);
            return $body;
        }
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
            'invoice.paid' => "<p>Sayın {$name},</p><p>Faturanız ödendi.</p>",
            'contract.expiring' => "<p>Sözleşme süresi doluyor.</p>",
            'ticket.assigned' => "<p>Talep size atandı: #" . (int)($data['id'] ?? 0) . "</p>",
            'customer.created' => "<p>Yeni müşteri oluşturuldu.</p>",
            'quote.rejected' => "<p>Teklifiniz reddedildi.</p>",
            'order.created' => "<p>Yeni sipariş oluşturuldu.</p>",
            'order.updated' => "<p>Sipariş güncellendi.</p>",
            'ticket.reply' => "<p>Talebinize yanıt geldi.</p>",
            'ticket.escalated' => "<p>Talep eskale edildi.</p>",
            'sla.breached' => "<p>SLA ihlali oluştu.</p>",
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
        str_starts_with($event, 'invoice.') => ['invoice', 'invoice'],
        str_starts_with($event, 'order.') => ['order', 'order'],
        str_starts_with($event, 'telephony.') => ['telephony_health', ''],
        str_starts_with($event, 'security.') => ['security', ''],
        default => ['notification', ''],
    };
    return [$context, $related];
    }
}

if (!function_exists('notificationUrl')) {
    /**
     * Bildirimin ilgili kaydına giden URL'yi döner (yoksa boş string).
     */
    function notificationUrl(string $event, string $relatedType = '', int $relatedId = 0): string
    {
        if ($relatedId <= 0) {
            return '';
        }
        $type = $relatedType !== '' ? $relatedType : notificationMeta($event)[1];
        $base = defined('BASE_URL') ? BASE_URL : '';
        $itsm = defined('ITSM_URL') ? ITSM_URL : $base;
        return match ($type) {
            'ticket' => $itsm . 'ticket.php?id=' . $relatedId,
            'quote' => $base . 'modules/quotes/view.php?id=' . $relatedId,
            'invoice' => $base . 'modules/invoices/view.php?id=' . $relatedId,
            'contract' => $base . 'modules/contracts/form.php?id=' . $relatedId,
            'customer' => $base . 'modules/customers/view.php?id=' . $relatedId,
            'order' => $base . 'modules/orders/form.php?id=' . $relatedId,
            default => '',
        };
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

if (!function_exists('notificationRecipientIds')) {
    /**
     * Olay için uygulama içi / push alıcı kullanıcı id'lerini döner.
     * Varsayılan: tüm aktif admin/manager. Olaya özel yönlendirme burada tanımlanır.
     */
    function notificationRecipientIds(string $event, array $data, PDO $pdo): array
    {
        $ids = [];
        $ticketEvents = ['ticket.created', 'ticket.updated', 'ticket.assigned', 'ticket.reply', 'ticket.escalated', 'sla.breached'];
        if (in_array($event, $ticketEvents, true)) {
            $aid = (int)($data['assigned_to'] ?? $data['assignee_id'] ?? 0);
            if ($aid <= 0 && !empty($data['id'])) {
                try {
                    $st = $pdo->prepare('SELECT assigned_user_id FROM tickets WHERE id = ? LIMIT 1');
                    $st->execute([(int)$data['id']]);
                    $aid = (int)$st->fetchColumn();
                } catch (Throwable $e) {
                    $aid = 0;
                }
            }
            if ($aid > 0) {
                $ids = [$aid];
            }
        } else {
            // Per-event recipient resolution from payload keys.
            foreach (['assigned_to', 'assignee_id', 'owner_id', 'staff_id', 'recipient_id', 'user_id', 'created_by'] as $key) {
                $v = (int)($data[$key] ?? 0);
                if ($v > 0) {
                    $ids = [$v];
                    break;
                }
            }
        }
        if (empty($ids)) {
            $ids = crmStaffUserIds($pdo);
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        return array_values(array_filter($ids, static fn($v) => $v > 0));
    }
}

if (!function_exists('notificationPreferenceEnabled')) {
    function notificationPreferenceEnabled(PDO $pdo, int $userId, string $event): bool
    {
        if ($userId <= 0) {
            return true;
        }
        try {
            $stmt = $pdo->prepare('SELECT enabled FROM notification_preferences WHERE user_id = ? AND event = ?');
            $stmt->execute([$userId, $event]);
            $v = $stmt->fetchColumn();
            if ($v === false) {
                return true; // default enabled
            }
            return (bool)$v;
        } catch (Throwable $e) {
            return true;
        }
    }
}

if (!function_exists('setNotificationPreference')) {
    function setNotificationPreference(PDO $pdo, int $userId, string $event, bool $enabled): void
    {
        if ($userId <= 0) {
            return;
        }
        try {
            $stmt = $pdo->prepare('INSERT INTO notification_preferences (user_id, event, enabled) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE enabled = VALUES(enabled)');
            $stmt->execute([$userId, $event, $enabled ? 1 : 0]);
        } catch (Throwable $e) {
            error_log('[notify] pref save failed: ' . $e->getMessage());
        }
    }
}

if (!function_exists('enqueueNotification')) {
    function enqueueNotification(string $event, array $data, array $recipients, ?string $nextAttemptAt = null, ?int $relatedId = null): int
    {
        try {
            $pdo = getDBConnection();
            $stmt = $pdo->prepare('INSERT INTO notification_queue (event, data_json, recipients_json, related_id, next_attempt_at) VALUES (?, ?, ?, ?, COALESCE(?, CURRENT_TIMESTAMP))');
            $stmt->execute([
                $event,
                json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                json_encode($recipients, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                $relatedId,
                $nextAttemptAt,
            ]);
            return (int)$pdo->lastInsertId();
        } catch (Throwable $e) {
            error_log('[notify] enqueue failed: ' . $e->getMessage());
            return 0;
        }
    }
}

if (!function_exists('processNotificationQueue')) {
    /**
     * Kuyruktaki bildirimleri işler (yeniden deneme + üstel bekleme).
     * @return array{processed:int,sent:int,failed:int}
     */
    function processNotificationQueue(int $limit = 50): array
    {
        $stats = ['processed' => 0, 'sent' => 0, 'failed' => 0];
        try {
            $pdo = getDBConnection();
        } catch (Throwable $e) {
            return $stats;
        }
        $rows = [];
        try {
            $stmt = $pdo->prepare("SELECT * FROM notification_queue WHERE status IN ('queued','failed') AND next_attempt_at <= NOW() ORDER BY id ASC LIMIT " . (int)$limit);
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return $stats;
        }
        foreach ($rows as $row) {
            $stats['processed']++;
            // mark processing
            try {
                $pdo->prepare("UPDATE notification_queue SET status='processing', attempts=attempts+1 WHERE id=?")->execute([(int)$row['id']]);
            } catch (Throwable $e) {
            }
            $event = (string)$row['event'];
            $data = json_decode((string)$row['data_json'], true) ?: [];
            $recipients = json_decode((string)$row['recipients_json'], true) ?: [];
            $attempts = (int)$row['attempts'] + 1;
            $max = (int)$row['max_attempts'];
            // Force sync mode for this call so notify sends inline.
            $prev = getenv('NOTIFICATION_ASYNC');
            putenv('NOTIFICATION_ASYNC=0');
            $markFailed = static function (string $err) use ($pdo, $row, $attempts, $max): void {
                if ($attempts >= $max) {
                    $pdo->prepare("UPDATE notification_queue SET status='dead', processed_at=NOW(), last_error=? WHERE id=?")->execute([$err, (int)$row['id']]);
                } else {
                    $delay = min(3600, (int)pow(2, $attempts) * 60);
                    $pdo->prepare("UPDATE notification_queue SET status='failed', next_attempt_at=DATE_ADD(NOW(), INTERVAL ? SECOND), last_error=? WHERE id=?")->execute([$delay, $err, (int)$row['id']]);
                }
            };
            try {
                $res = notify($event, $data, $recipients, false, false);
                $delivered = is_array($res) && (int)($res['sent'] ?? 0) > 0;
                $requeued = is_array($res) && !empty($res['queued']);
                if ($requeued || $delivered) {
                    $pdo->prepare("UPDATE notification_queue SET status='sent', processed_at=NOW(), last_error=NULL WHERE id=?")->execute([(int)$row['id']]);
                    $stats['sent']++;
                } else {
                    $markFailed('no recipients delivered');
                    $stats['failed']++;
                }
            } catch (Throwable $e) {
                $markFailed($e->getMessage());
                $stats['failed']++;
            } finally {
                if ($prev === false) {
                    putenv('NOTIFICATION_ASYNC');
                } else {
                    putenv('NOTIFICATION_ASYNC=' . $prev);
                }
            }
        }
        return $stats;
    }
}


if (!function_exists('quietHoursRange')) {
    /**
     * @return array{0:int,1:int} [start, end]
     */
    function quietHoursRange(): array
    {
        $start = 22;
        $end = 8;
        try {
            if (function_exists('getSettings')) {
                $s = getSettings();
                $g = $s['notifications'] ?? $s['general'] ?? [];
                if (isset($g['quiet_hours_start'])) {
                    $start = (int)$g['quiet_hours_start'];
                }
                if (isset($g['quiet_hours_end'])) {
                    $end = (int)$g['quiet_hours_end'];
                }
            }
        } catch (Throwable $e) {
        }
        return [$start, $end];
    }
}

if (!function_exists('isQuietHours')) {
    function isQuietHours(): bool
    {
        [$start, $end] = quietHoursRange();
        $hour = (int)date('G');
        if ($start > $end) {
            // wraps midnight, e.g. 22..8
            return $hour >= $start || $hour < $end;
        }
        if ($start === $end) {
            return false;
        }
        return $hour >= $start && $hour < $end;
    }
}

if (!function_exists('isUrgentEvent')) {
    function isUrgentEvent(string $event): bool
    {
        return in_array($event, ['telephony.health_failed', 'sla.breached', 'ticket.escalated'], true);
    }
}

if (!function_exists('sendToExternalChannels')) {
    function sendToExternalChannels(string $event, array $data): void
    {
        $settings = [];
        try {
            if (function_exists('getSettings')) {
                $settings = getSettings();
            }
        } catch (Throwable $e) {
        }
        $urls = [];
        foreach (['slack_webhook_url', 'teams_webhook_url', 'webhook_url'] as $k) {
            if (!empty($settings[$k])) {
                $urls[$k] = (string)$settings[$k];
            }
        }
        // Also env vars
        foreach (['SLACK_WEBHOOK_URL', 'TEAMS_WEBHOOK_URL', 'NOTIFICATION_WEBHOOK_URL'] as $k) {
            $v = getenv($k);
            if ($v) {
                $urls[strtolower($k)] = $v;
            }
        }
        if (empty($urls)) {
            return;
        }
        $payload = json_encode(['event' => $event, 'data' => $data], JSON_UNESCAPED_UNICODE);
        foreach ($urls as $url) {
            try {
                $ch = curl_init($url);
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
                curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_TIMEOUT, 5);
                $response = curl_exec($ch);
                $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $err = curl_error($ch);
                curl_close($ch);
                if ($httpCode < 200 || $httpCode >= 300) {
                    error_log('[notify external] ' . $url . ' returned HTTP ' . $httpCode . ' ' . $err . ' ' . substr((string)$response, 0, 200));
                }
            } catch (Throwable $e) {
            }
        }
    }
}


if (!function_exists('incrementNotificationAnalytics')) {
    function incrementNotificationAnalytics(string $event, bool $success): void
    {
        try {
            $pdo = getDBConnection();
            $col = $success ? 'sent_count' : 'failed_count';
            $stmt = $pdo->prepare("INSERT INTO notification_analytics (event, sent_count, failed_count, stat_date) VALUES (?, ?, ?, CURDATE()) ON DUPLICATE KEY UPDATE {$col} = {$col} + 1");
            $stmt->execute([$event, $success ? 1 : 0, $success ? 0 : 1]);
        } catch (Throwable $e) {
        }
    }
}

if (!function_exists('vapidKeys')) {
    function vapidKeys(): array
    {
        $pub = '';
        $priv = '';
        try {
            if (function_exists('getSettings')) {
                $s = getSettings();
                $g = $s['push'] ?? $s['notifications'] ?? [];
                $pub = (string)($g['vapid_public_key'] ?? '');
                $priv = (string)($g['vapid_private_key'] ?? '');
            }
        } catch (Throwable $e) {
        }
        if ($pub === '' || $priv === '') {
            try {
                $keys = \Minishlink\WebPush\VAPID::createVapidKeys();
                $pub = (string)$keys['publicKey'];
                $priv = (string)$keys['privateKey'];
                updateSetting('vapid_public_key', $pub, 'push');
                updateSetting('vapid_private_key', $priv, 'push');
            } catch (Throwable $e) {
                error_log('[push] vapid key generation failed: ' . $e->getMessage());
            }
        }
        return ['public' => $pub, 'private' => $priv];
    }
}

if (!function_exists('pushSubscriptionsForUsers')) {
    function pushSubscriptionsForUsers(array $userIds): array
    {
        $ids = array_values(array_filter(array_map('intval', $userIds)));
        if (empty($ids)) {
            return [];
        }
        $out = [];
        try {
            $pdo = getDBConnection();
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $pdo->prepare("SELECT user_id, endpoint, p256dh, auth, content_encoding FROM push_subscriptions WHERE user_id IN ({$ph})");
            $stmt->execute($ids);
            $out = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
        }
        return $out;
    }
}

if (!function_exists('sendPushNotification')) {
    function sendPushNotification(string $title, string $body, array $userIds, array $data = []): void
    {
        $subs = pushSubscriptionsForUsers($userIds);
        if (empty($subs)) {
            return;
        }
        $keys = vapidKeys();
        if ($keys['public'] === '' || $keys['private'] === '') {
            return;
        }
        try {
            $auth = [ 'VAPID' => [ 'subject' => 'mailto:admin@proars.local', 'publicKey' => $keys['public'], 'privateKey' => $keys['private'] ] ];
            $webPush = new \Minishlink\WebPush\WebPush($auth);
            foreach ($subs as $s) {
                $subscription = \Minishlink\WebPush\Subscription::create([
                    'endpoint' => (string)$s['endpoint'],
                    'keys' => [ 'p256dh' => (string)$s['p256dh'], 'auth' => (string)$s['auth'] ],
                    'contentEncoding' => (string)($s['content_encoding'] ?? 'aes128gcm'),
                ]);
                $webPush->queueNotification($subscription, json_encode(['title' => $title, 'body' => $body, 'data' => $data], JSON_UNESCAPED_UNICODE));
            }
            foreach ($webPush->flush() as $report) {
                if (!$report->isSuccess()) {
                    error_log('[push] failed: ' . $report->getReason());
                }
            }
        } catch (Throwable $e) {
            error_log('[push] send error: ' . $e->getMessage());
        }
    }
}
