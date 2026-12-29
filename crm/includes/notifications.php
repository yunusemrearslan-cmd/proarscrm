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
     * @param string $event   Olay anahtarı (ör. 'ticket.created', 'ticket.updated')
     * @param array  $data    Olay verisi (id, title, status, vb.)
     * @param array  $recipients Alıcı listesi: [['email' => ..., 'name' => ...], ...]
     */
    /**
     * @return array{sent:int,failed:int,deduped:bool}
     */
    function notify(string $event, array $data, array $recipients, bool $sendInApp = true, bool $dedup = true): array
    {
        // Alıcı listesi boş olabilir; uygulama içi bildirim yine de üretilir.
        $emptyResult = ['sent' => 0, 'failed' => 0, 'deduped' => false];

        if (!defined('INCLUDES_PATH')) {
            return $emptyResult;
        }

        if (is_file(INCLUDES_PATH . 'mailer.php')) {
            require_once INCLUDES_PATH . 'mailer.php';
        }

        if (!function_exists('sendMailWithSettings')) {
            error_log('[notify] mailer unavailable');
            return $emptyResult;
        }

        try {
            $pdo = getDBConnection();
        } catch (Throwable $e) {
            error_log('[notify] db connection failed: ' . $e->getMessage());
            return $emptyResult;
        }
        $meta = notificationMeta($event);
        $recipientIds = notificationRecipientIds($data);

        // Unified dedup: single table keyed by dedup_key (event + related record).
        $relId = (int)($data['id'] ?? 0);
        $dedupKey = $relId > 0 ? ($event . ':' . $meta[1] . ':' . $relId) : '';
        try {
            if ($dedup && $dedupKey !== '') {
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM notification_dedup WHERE dedup_key = ? AND created_at > DATE_SUB(NOW(), INTERVAL 5 MINUTE)");
                $stmt->execute([$dedupKey]);
                if ((int)$stmt->fetchColumn() > 0) {
                    return ['sent' => 0, 'failed' => 0, 'deduped' => true];
                }
                try {
                    $pdo->prepare('INSERT INTO notification_dedup (dedup_key) VALUES (?) ON DUPLICATE KEY UPDATE created_at = created_at')
                        ->execute([$dedupKey]);
                } catch (Throwable $e) {
                }
            }
        } catch (Throwable $e) {
        }
        $subject = notificationSubject($event, $data);

        // Uygulama içi bildirim: CRM personeline de bildir.
        if ($sendInApp && empty($recipientIds)) {
            error_log('[notify] ' . $event . ': no resolvable recipients, skipping in-app');
        } elseif ($sendInApp) {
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

        $sent = 0;
        $failed = 0;
        $failedRecipients = [];
        $deferredRecipients = [];
        // Batch: if recipients exceed threshold, defer excess to queue with delay.
        $batchThreshold = notificationBatchThreshold();
        $processed = 0;
        foreach ($recipients as $r) {
            if ($processed >= $batchThreshold) {
                // Defer remaining recipients to queue with 5-minute delay.
                $deferredRecipients[] = ['r' => $r, 'next' => date('Y-m-d H:i:s', strtotime('+5 minutes'))];
                continue;
            }
            $processed++;
            $email = trim((string)($r['email'] ?? ''));
            if ($email === '') {
                continue;
            }

            // Resolve recipient user id once (used for rate limit, quiet hours, unsubscribe).
            $recipientUserId = 0;
            if (isset($r['user_id'])) {
                $recipientUserId = (int)$r['user_id'];
            }
            if ($recipientUserId <= 0 && $email !== '') {
                try {
                    $uStmt = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
                    $uStmt->execute([$email]);
                    $recipientUserId = (int)$uStmt->fetchColumn();
                } catch (Throwable $e) {
                }
            }

            // Per-user rate limit: skip if user received more than the configured limit in the last hour.
            // Urgent events (telephony, SLA, security) bypass the rate limit.
            // Limit is configurable via CRM_NOTIFICATION_RATE_LIMIT env var or settings.notifications.rate_limit_per_hour (default 30).
            if ($recipientUserId > 0 && !isUrgentEvent($event)) {
                try {
                    $rlStmt = $pdo->prepare("SELECT COUNT(*) FROM mail_outbox WHERE created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR) AND user_id = ?");
                    $rlStmt->execute([$recipientUserId]);
                    $recentCount = (int)$rlStmt->fetchColumn();
                    if ($recentCount >= notificationRateLimit()) {
                        $deferredRecipients[] = ['r' => $r, 'next' => date('Y-m-d H:i:s', strtotime('+1 hour'))];
                        continue;
                    }
                } catch (Throwable $e) {
                }
            }
            // Per-recipient quiet hours (falls back to global). Urgent events bypass.
            if (!isUrgentEvent($event)) {
                $inQuiet = ($recipientUserId > 0)
                    ? isUserQuietHours($pdo, $recipientUserId)
                    : isQuietHours();
                if ($inQuiet) {
                    $endHour = ($recipientUserId > 0)
                        ? userQuietHoursEndHour($pdo, $recipientUserId)
                        : quietHoursRange()[1];
                    $nextMorning = new DateTime('today ' . sprintf('%02d:00', $endHour));
                    if ($nextMorning <= new DateTime()) {
                        $nextMorning->modify('+1 day');
                    }
                    $deferredRecipients[] = ['r' => $r, 'next' => $nextMorning->format('Y-m-d H:i:s')];
                    continue;
                }
            }

            $name = trim((string)($r['name'] ?? ''));
            $body = notificationBody($event, $data, $name);
            // Append unsubscribe link (GDPR/KVKK) when recipient is a known user.
            if ($recipientUserId > 0) {
                $unsubUrl = notificationUnsubscribeUrl($recipientUserId, $event);
                if ($unsubUrl !== '') {
                    $body .= "<p style=\"font-size:11px;color:#888;margin-top:16px;\"><a href=\"" . htmlspecialchars($unsubUrl) . "\">Bildirim aboneliğini iptal et</a></p>";
                }
            }
            try {
                $opts = [
                    'to' => $email,
                    'subject' => $subject,
                    'body' => $body,
                    'context' => $meta[0],
                    'related_type' => $meta[1],
                    'related_id' => (int)($data['id'] ?? 0),
                    'user_id' => $recipientUserId,
                ];
                if (!empty($data['attachments']) && is_array($data['attachments'])) {
                    $opts['attachments'] = $data['attachments'];
                }
                $ok = sendMailWithSettings($pdo, $opts);
                if ($ok) {
                    $sent++;
                } else {
                    $failed++;
                    $failedRecipients[] = $r;
                }
            } catch (Throwable $e) {
                error_log('[notify] ' . $event . ' mail failed: ' . $e->getMessage());
                $failed++;
                $failedRecipients[] = $r;
                }
            }
        // Deferred recipients (quiet hours / rate limit) are enqueued so processNotificationQueue()
        // (cron/notification_queue_process.php) sends them later. These rows are not dead markers.
        $priority = notificationPriority($event);
        foreach ($deferredRecipients as $dr) {
            enqueueNotification($event, $data, [$dr['r']], $dr['next'], $relId > 0 ? $relId : null, $priority);
        }

        // Failed recipients are re-queued so processNotificationQueue() retries them with backoff.
        // These rows feed the retry pipeline; they are not dead markers.
        if ($dedup && !empty($failedRecipients)) {
            $relId = (int)($data['id'] ?? 0);
            enqueueNotification($event, $data, $failedRecipients, null, $relId > 0 ? $relId : null, $priority);
        }
        return ['sent' => $sent, 'failed' => $failed, 'deduped' => false];
    }
}

if (!function_exists('notificationSubject')) {
    function notificationSubject(string $event, array $data): string
    {
        return match ($event) {
            'ticket.created' => 'Yeni bilet oluşturuldu: #' . ($data['id'] ?? ''),
            'customer.created' => 'Yeni müşteri: ' . ($data['name'] ?? ''),
            'order.updated' => 'Sipariş güncellendi: ' . ($data['order_no'] ?? ''),
            'contract.created' => 'Yeni sözleşme: ' . ($data['contract_no'] ?? ''),
            'contract.updated' => 'Sözleşme güncellendi: ' . ($data['contract_no'] ?? ''),
            'telephony.health_failed' => 'Telefon sistemi sağlık kontrolü başarısız',
            'telephony.health_reminder' => 'Telefon sistemi sağlık hatırlatması (24 saat)',
            'telephony.health_recovery' => 'Telefon sistemi sağlık kontrolü toparlandı',
            'invoice.paid' => 'Fatura ödendi: ' . ($data['invoice_no'] ?? ''),
            'invoice.overdue' => 'Fatura vadesi geçti: ' . ($data['invoice_no'] ?? ''),
            'contract.expiring' => 'Sözleşme süresi doluyor: ' . ($data['contract_no'] ?? ''),
            'security.login_failed' => 'Başarısız giriş denemesi: ' . ($data['username'] ?? ''),
            'security.login_blocked' => 'Pasif hesapla giriş: ' . ($data['username'] ?? ''),
            'sla.breached' => 'SLA ihlali: #' . ($data['id'] ?? ''),
            default => 'Bildirim: ' . $event,
        };
    }
}

if (!function_exists('notificationBody')) {
    function notificationBody(string $event, array $data, string $recipientName = ''): string
    {
        $id = (int)($data['id'] ?? 0);
        $name = htmlspecialchars($recipientName);

        return match ($event) {
            'ticket.created' => "<p>Sayın {$name},</p>"
                . "<p>Yeni bir bilet oluşturuldu: <strong>#{$id}</strong>.</p>"
                . "<p>Detaylar için portalınıza giriş yapabilirsiniz.</p>",
            'telephony.health_failed' => "<p>Telefon sistemi sağlık kontrolü başarısız oldu.</p>"
                . "<p>Detay: " . htmlspecialchars((string)($data['detail'] ?? '')) . "</p>",
            'telephony.health_reminder' => "<p>Telefon sistemi sağlık kontrolü 24 saattir başarısız.</p>"
                . "<p>Detay: " . htmlspecialchars((string)($data['detail'] ?? '')) . "</p>",
            'telephony.health_recovery' => "<p>Telefon sistemi sağlık kontrolü toparlandı.</p>",
            'invoice.paid' => "<p>Sayın {$name},</p><p>Faturanız ödendi.</p>",
            'customer.created' => "<p>Yeni müşteri oluşturuldu.</p>",
            'order.updated' => "<p>Sipariş güncellendi.</p>",
            'contract.created' => "<p>Yeni sözleşme oluşturuldu.</p>",
            'contract.updated' => "<p>Sözleşme güncellendi.</p>",
            'invoice.overdue' => "<p>Fatura vadesi geçti.</p>",
            'contract.expiring' => "<p>Sözleşme süresi 30 gün içinde doluyor.</p>",
            'security.login_failed' => "<p>Başarısız giriş denemesi: " . htmlspecialchars((string)($data['username'] ?? '')) . "</p>",
            'security.login_blocked' => "<p>Pasif hesapla giriş denemesi: " . htmlspecialchars((string)($data['username'] ?? '')) . "</p>",
            'backup.failed' => "<p>Yedekleme başarısız oldu.</p>" . (isset($data['detail']) ? "<p>Detay: " . htmlspecialchars((string)$data['detail']) . "</p>" : ''),
            'job.health_failed' => "<p>Zamanlanmış iş sağlık kontrolü başarısız oldu.</p>" . (isset($data['detail']) ? "<p>Detay: " . htmlspecialchars((string)$data['detail']) . "</p>" : ''),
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
            str_starts_with($event, 'invoice.') => ['invoice', 'invoice'],
            str_starts_with($event, 'order.') => ['order', 'order'],
            str_starts_with($event, 'customer.') => ['customer', 'customer'],
            str_starts_with($event, 'contract.') => ['contract', 'contract'],
            str_starts_with($event, 'telephony.') => ['telephony_health', ''],
            str_starts_with($event, 'security.') => ['security', ''],
            str_starts_with($event, 'sla.') => ['ticket', 'ticket'],
            str_starts_with($event, 'backup.') => ['backup', ''],
            str_starts_with($event, 'job.') => ['job', ''],
            default => ['notification', ''],
        };
    return [$context, $related];
    }
}

if (!function_exists('isUrgentEvent')) {
    /**
     * Acil (sessiz saatleri aşan) olayları işaretler.
     * Varsayılan: telephony.* olayları acildir.
     */
    function isUrgentEvent(string $event): bool
    {
        return notificationPriority($event) >= 2;
    }
}

if (!function_exists('notificationPriority')) {
    /**
     * Bildirim önceliği: 0=normal, 1=high, 2=urgent.
     * Kritik olaylar (telephony, security, sla) urgent; ticket/invoice/order high.
     */
    function notificationPriority(string $event): int
    {
        if (str_starts_with($event, 'telephony.') || str_starts_with($event, 'security.') || str_starts_with($event, 'sla.') || str_starts_with($event, 'backup.') || str_starts_with($event, 'job.')) {
            return 2;
        }
        if (str_starts_with($event, 'ticket.') || str_starts_with($event, 'invoice.') || str_starts_with($event, 'order.')) {
            return 1;
        }
        return 0;
    }
}

if (!function_exists('notificationRetryPolicy')) {
    /**
     * Per-event retry policy: max_attempts and base_delay_seconds.
     * Critical events get more retries with shorter delays.
     * @return array{max_attempts:int, base_delay:int}
     */
    function notificationRetryPolicy(string $event): array
    {
        $priority = notificationPriority($event);
        if ($priority >= 2) {
            return ['max_attempts' => 8, 'base_delay' => 30];
        }
        if ($priority >= 1) {
            return ['max_attempts' => 5, 'base_delay' => 60];
        }
        return ['max_attempts' => 3, 'base_delay' => 120];
    }
}

if (!function_exists('notificationBatchThreshold')) {
    /**
     * Maximum recipients processed in a single notify() call before deferring.
     * Prevents SMTP overload during high-volume events.
     */
    function notificationBatchThreshold(): int
    {
        $val = (int)(getenv('CRM_NOTIFICATION_BATCH_THRESHOLD') ?: 0);
        if ($val < 1) {
            $val = 20;
        }
        return $val;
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
            'invoice' => $base . 'modules/invoices/view.php?id=' . $relatedId,
            'order' => $base . 'modules/orders/form.php?id=' . $relatedId,
            'customer' => $base . 'modules/customers/view.php?id=' . $relatedId,
            'contract' => $base . 'modules/contracts/form.php?id=' . $relatedId,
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

if (!function_exists('notificationUnsubscribeSecret')) {
    function notificationUnsubscribeSecret(): string
    {
        $s = getenv('CRM_UNSUBSCRIBE_SECRET');
        if ($s !== false && $s !== '') {
            return $s;
        }
        if (defined('UNSUBSCRIBE_SECRET')) {
            return (string)UNSUBSCRIBE_SECRET;
        }
        return '';
    }
}

if (!function_exists('notificationUnsubscribeUrl')) {
    function notificationUnsubscribeUrl(int $userId, string $event): string
    {
        if ($userId <= 0 || $event === '') {
            return '';
        }
        $secret = notificationUnsubscribeSecret();
        if ($secret === '') {
            return '';
        }
        $sig = hash_hmac('sha256', $userId . ':' . $event, $secret);
        $token = rtrim(strtr(base64_encode($userId . ':' . $event . ':' . $sig), '+/', '-_'), '=');
        $base = defined('BASE_URL') ? BASE_URL : '';
        return $base . 'modules/notifications/unsubscribe.php?token=' . urlencode($token);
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
        // Idempotency: avoid duplicate in-app rows within 5 minutes (unified dedup).
        $dedupKey = $relatedId > 0 ? ($event . ':' . $relatedType . ':' . $relatedId . ':u' . $userId) : '';
        try {
            if ($dedupKey !== '') {
                $chk = $pdo->prepare("SELECT COUNT(*) FROM notification_dedup WHERE dedup_key = ? AND created_at > DATE_SUB(NOW(), INTERVAL 5 MINUTE)");
                $chk->execute([$dedupKey]);
                if ((int)$chk->fetchColumn() > 0) {
                    return;
                }
                try {
                    $pdo->prepare('INSERT INTO notification_dedup (dedup_key) VALUES (?) ON DUPLICATE KEY UPDATE created_at = created_at')
                        ->execute([$dedupKey]);
                } catch (Throwable $e) {
                }
            }
        } catch (Throwable $e) {
        }
        try {
            $stmt = $pdo->prepare('INSERT INTO notifications (user_id, event, title, body, related_type, related_id) VALUES (?, ?, ?, ?, ?, ?)');
            $stmt->execute([$userId, $event, $title, $body, $relatedType ?: null, $relatedId ?: null]);
        } catch (Throwable $e) {
            error_log('[notify] in-app insert failed: ' . $e->getMessage());
        }
    }
}

if (!function_exists('resolveNotifications')) {
    /**
     * İlgili kaydın kapanması/ödenmesi/yenilenmesi durumunda ilgili
     * uygulama içi bildirimleri çözülmüş (okunmuş) işaretler.
     */
    function resolveNotifications(PDO $pdo, string $relatedType, int $relatedId): void
    {
        if ($relatedType === '' || $relatedId <= 0) {
            return;
        }
        try {
            $pdo->prepare('UPDATE notifications SET is_read = 1, resolved_at = NOW() WHERE related_type = ? AND related_id = ? AND resolved_at IS NULL')
                ->execute([$relatedType, $relatedId]);
        } catch (Throwable $e) {
            error_log('[notify] resolve failed: ' . $e->getMessage());
        }
    }
}

if (!function_exists('acknowledgeNotification')) {
    /**
     * Mark a notification as handled (acknowledged), distinct from seen (is_read).
     */
    function acknowledgeNotification(PDO $pdo, int $id, int $userId = 0): void
    {
        if ($id <= 0) {
            return;
        }
        try {
            if ($userId > 0) {
                $pdo->prepare('UPDATE notifications SET acknowledged_at = NOW() WHERE id = ? AND user_id = ? AND acknowledged_at IS NULL')
                    ->execute([$id, $userId]);
            } else {
                $pdo->prepare('UPDATE notifications SET acknowledged_at = NOW() WHERE id = ? AND acknowledged_at IS NULL')
                    ->execute([$id]);
            }
        } catch (Throwable $e) {
            error_log('[notify] acknowledge failed: ' . $e->getMessage());
        }
    }
}

if (!function_exists('retryDeadLetter')) {
    /**
     * Dead-letter kuyruğundaki bildirimi tekrar dene.
     * @return bool true if retried, false if cannot retry
     */
    function retryDeadLetter(PDO $pdo, int $queueId): bool
    {
        try {
            $stmt = $pdo->prepare("SELECT last_error, max_attempts, attempts FROM notification_queue WHERE id = ? AND status = 'dead'");
            $stmt->execute([$queueId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return false;
            }
            // Sadece transient (geçici) hatalar tekrar deneyebiliriz.
            if ($row['last_error'] && function_exists('emailIsTransientSmtpError') && !emailIsTransientSmtpError($row['last_error'])) {
                return false;
            }
            // Max attempt kontrolü - mevcut max_attempts ile sınırla.
            $max = (int)$row['max_attempts'];
            $attempts = (int)$row['attempts'];
            if ($attempts >= $max) {
                return false;
            }
            // Just re-queue the dead letter item. processNotificationQueue() will
            // pick it up and handle delivery + retry scheduling.
            $pdo->prepare("UPDATE notification_queue SET status='queued', last_error=NULL, next_attempt_at=CURRENT_TIMESTAMP WHERE id=?")->execute([$queueId]);
            return true;
        } catch (Throwable $e) {
            error_log('[notify] retryDeadLetter failed: ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('unresolveNotifications')) {
    /**
     * Bir kayıt yeniden açıldığında ilgili uygulama içi bildirimleri
     * tekrar okunmamış hale getirir.
     */
    function unresolveNotifications(PDO $pdo, string $relatedType, int $relatedId): void
    {
        if ($relatedType === '' || $relatedId <= 0) {
            return;
        }
        try {
            $pdo->prepare('UPDATE notifications SET is_read = 0, resolved_at = NULL WHERE related_type = ? AND related_id = ? AND resolved_at IS NOT NULL')
                ->execute([$relatedType, $relatedId]);
        } catch (Throwable $e) {
            error_log('[notify] unresolve failed: ' . $e->getMessage());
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

if (!function_exists('notificationStats')) {
    /**
     * Bildirim kuyruğu ve uygulama içi bildirim sayaçlarını döner (gözlemlenebilirlik).
     */
    function notificationStats(PDO $pdo): array
    {
        $stats = [
            'queue_total' => 0,
            'queue_queued' => 0,
            'queue_failed' => 0,
            'queue_dead' => 0,
            'queue_processing' => 0,
            'notifications_total' => 0,
            'notifications_unread' => 0,
        ];
        try {
            $row = $pdo->query("SELECT COUNT(*) AS c, SUM(status='queued') AS q, SUM(status='failed') AS f, SUM(status='dead') AS d, SUM(status='processing') AS p FROM notification_queue")->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $stats['queue_total'] = (int)($row['c'] ?? 0);
                $stats['queue_queued'] = (int)($row['q'] ?? 0);
                $stats['queue_failed'] = (int)($row['f'] ?? 0);
                $stats['queue_dead'] = (int)($row['d'] ?? 0);
                $stats['queue_processing'] = (int)($row['p'] ?? 0);
            }
        } catch (Throwable $e) {
        }
        try {
            $stats['notifications_total'] = (int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn();
            $stats['notifications_unread'] = (int)$pdo->query('SELECT COUNT(*) FROM notifications WHERE is_read = 0')->fetchColumn();
        } catch (Throwable $e) {
        }
        return $stats;
    }
}

if (!function_exists('crmStaffRecipients')) {
    /**
     * Aktif admin/manager kullanıcıların e-posta alıcı listesini döner.
     * @return array<int,array{email:string,name:string}>
     */
    function crmStaffRecipients(PDO $pdo): array
    {
        try {
            $rows = $pdo->query("SELECT email, username FROM users WHERE is_active = 1 AND role IN ('admin','manager') AND email IS NOT NULL AND email <> ''")->fetchAll(PDO::FETCH_ASSOC);
            $out = [];
            foreach ($rows as $u) {
                $out[] = ['email' => $u['email'], 'name' => $u['username']];
            }
            return $out;
        } catch (Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('notificationRecipientIds')) {
    /**
     * Olay için uygulama içi alıcı kullanıcı id'lerini döner.
     *
     * KURAL: Hiçbir olay için personele otomatik yayın (staff broadcast) yapılmaz.
     * Yalnızca veride açıkça belirtilen alıcı döner; çözümlenemezse boş dizi döner
     * ve in-app bildirim atlanır. Kritik olaylar da dahil olmak üzere tüm personel
     * alıcıları çağıran tarafından açıkça (recipient_ids) verilmelidir.
     */
    function notificationRecipientIds(array $data): array
    {
        $ids = [];
    // Explicit recipient IDs passed by callers (admin/manager/recipient lists).
    if (isset($data['recipient_ids']) && is_array($data['recipient_ids'])) {
        foreach ($data['recipient_ids'] as $v) {
            $v = (int)$v;
            if ($v > 0) {
                $ids[] = $v;
            }
        }
    }
    // Single convenience key (assignee / related user / creator) — first match wins.
    foreach (['assigned_to', 'assignee_id', 'user_id', 'created_by'] as $key) {
        $v = (int)($data[$key] ?? 0);
        if ($v > 0) {
            $ids[] = $v;
            break;
        }
    }
    $ids = array_values(array_unique($ids));
    if ($ids !== []) {
        return $ids;
    }
    // Çözümlenemedi: in-app bildirim atlanır (tüm personele yayılma yok).
    error_log('[notify] no resolvable recipient in data: ' . json_encode($data));
    return [];
}
}

if (!function_exists('userQuietHours')) {
    /**
     * Kullanıcının sessiz saat aralığını döner: [start, end] veya null (genel ayar kullanılır).
     */
    function userQuietHours(PDO $pdo, int $userId): ?array
    {
        if ($userId <= 0) {
            return null;
        }
        try {
            $stmt = $pdo->prepare("SELECT quiet_hours_start, quiet_hours_end, timezone FROM notification_user_settings WHERE user_id = ? LIMIT 1");
            $stmt->execute([$userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return null;
            }
            $s = $row['quiet_hours_start'];
            $e = $row['quiet_hours_end'];
            if ($s === null || $e === null) {
                return null;
            }
            $tz = $row['timezone'] ?? null;
            return [(int)$s, (int)$e, $tz];
        } catch (Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('isUserQuietHours')) {
    function isUserQuietHours(PDO $pdo, int $userId): bool
    {
        $range = userQuietHours($pdo, $userId);
        if ($range === null) {
            // Fall back to global.
            return isQuietHours();
        }
        [$start, $end, $tz] = $range;
        $hour = (int)(new DateTime('now', new DateTimeZone($tz ?: date_default_timezone_get())))->format('G');
        if ($start > $end) {
            return $hour >= $start || $hour < $end;
        }
        if ($start === $end) {
            return false;
        }
        return $hour >= $start && $hour < $end;
    }
}

if (!function_exists('userQuietHoursEndHour')) {
    function userQuietHoursEndHour(PDO $pdo, int $userId): int
    {
        $range = userQuietHours($pdo, $userId);
        if ($range === null) {
            [, $end] = quietHoursRange();
            return $end;
        }
        return $range[1];
    }
}

if (!function_exists('setUserQuietHours')) {
    function setUserQuietHours(PDO $pdo, int $userId, int $start, int $end): void
    {
        if ($userId <= 0) {
            return;
        }
        try {
            $stmt = $pdo->prepare("INSERT INTO notification_user_settings (user_id, quiet_hours_start, quiet_hours_end)
                VALUES (?, ?, ?)
                ON DUPLICATE KEY UPDATE quiet_hours_start = VALUES(quiet_hours_start), quiet_hours_end = VALUES(quiet_hours_end)");
            $stmt->execute([$userId, $start, $end]);
        } catch (Throwable $e) {
            error_log('[notify] setUserQuietHours failed: ' . $e->getMessage());
        }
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
    function enqueueNotification(string $event, array $data, array $recipients, ?string $nextAttemptAt = null, ?int $relatedId = null, int $priority = 0): int
    {
        try {
            $pdo = getDBConnection();
            $stmt = $pdo->prepare('INSERT INTO notification_queue (event, data_json, recipients_json, related_id, priority, next_attempt_at) VALUES (?, ?, ?, ?, ?, COALESCE(?, CURRENT_TIMESTAMP))');
            // Preserve binary attachment data through JSON round-trip by base64-encoding.
            $encData = $data;
            if (!empty($encData['attachments']) && is_array($encData['attachments'])) {
                $encAtts = [];
                foreach ($encData['attachments'] as $att) {
                    if (is_array($att) && isset($att['data']) && is_string($att['data'])) {
                        $att['_data_b64'] = base64_encode($att['data']);
                        unset($att['data']);
                    }
                    $encAtts[] = $att;
                }
                $encData['attachments'] = $encAtts;
            }
            $stmt->execute([
                $event,
                json_encode($encData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                json_encode($recipients, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                $relatedId,
                $priority,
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
        // Circuit breaker: stop processing if too many consecutive failures.
        $cbFile = defined('BASE_PATH') ? (BASE_PATH . 'logs' . DIRECTORY_SEPARATOR . 'notification_queue_circuit.json') : null;
        $cbState = ['state' => 'closed', 'failures' => 0, 'opened_at' => 0];
        if ($cbFile !== null && is_file($cbFile)) {
            $raw = @file_get_contents($cbFile);
            if (is_string($raw)) {
                $dec = json_decode($raw, true);
                if (is_array($dec)) {
                    $cbState = array_merge($cbState, $dec);
                }
            }
        }
        $cbThreshold = 5;
        $cbCooldown = 300; // seconds
        $now = time();
        if ($cbState['state'] === 'open') {
            if (($now - (int)$cbState['opened_at']) >= $cbCooldown) {
                $cbState['state'] = 'half-open';
            } else {
                // Circuit is open; skip processing.
                return $stats;
            }
        }
        try {
            $pdo = getDBConnection();
        } catch (Throwable $e) {
            return $stats;
        }
        // Load email retry helpers for transient/permanent classification if available.
        if (defined('INCLUDES_PATH') && is_file(INCLUDES_PATH . 'email_phase2.php')) {
            require_once INCLUDES_PATH . 'email_phase2.php';
        }
        $rows = [];
        try {
            $stmt = $pdo->prepare("SELECT * FROM notification_queue WHERE status IN ('queued','failed') AND next_attempt_at <= NOW() ORDER BY priority DESC, id ASC LIMIT " . (int)$limit);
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
            // Restore binary attachment data from base64.
            if (!empty($data['attachments']) && is_array($data['attachments'])) {
                $decAtts = [];
                foreach ($data['attachments'] as $att) {
                    if (is_array($att) && isset($att['_data_b64'])) {
                        $att['data'] = base64_decode($att['_data_b64'], true);
                        unset($att['_data_b64']);
                    }
                    $decAtts[] = $att;
                }
                $data['attachments'] = $decAtts;
            }
            $attempts = (int)$row['attempts'] + 1;
            $max = (int)$row['max_attempts'];
            // Use configurable max attempts from email module if available.
            if (function_exists('emailRetryMaxAttempts')) {
                $max = min($max, emailRetryMaxAttempts());
                if ($max < 1) {
                    $max = 1;
                }
            }
            $baseDelay = 60;
            if (function_exists('emailRetryBaseDelaySeconds')) {
                $baseDelay = emailRetryBaseDelaySeconds();
            }
            // Per-event retry policy overrides base delay and max attempts.
            if (function_exists('notificationRetryPolicy')) {
                $policy = notificationRetryPolicy($event);
                $baseDelay = (int)$policy['base_delay'];
                if ((int)$policy['max_attempts'] > 0) {
                    $max = min($max, (int)$policy['max_attempts']);
                    if ($max < 1) {
                        $max = 1;
                    }
                }
            }
            $markFailed = static function (string $err) use ($pdo, $row, $attempts, $max, $baseDelay): void {
                // Permanent SMTP errors are not retried.
                if (function_exists('emailIsTransientSmtpError') && !emailIsTransientSmtpError($err)) {
                    $pdo->prepare("UPDATE notification_queue SET status='dead', processed_at=NOW(), last_error=? WHERE id=?")->execute([$err, (int)$row['id']]);
                    return;
                }
                if ($attempts >= $max) {
                    $pdo->prepare("UPDATE notification_queue SET status='dead', processed_at=NOW(), last_error=? WHERE id=?")->execute([$err, (int)$row['id']]);
                } else {
                    $delay = min(3600, (int)pow(2, $attempts - 1) * $baseDelay);
                    // Add small jitter to avoid thundering herd on retry.
                    $delay = max(1, $delay + random_int(0, (int)ceil($delay * 0.1)));
                    $pdo->prepare("UPDATE notification_queue SET status='failed', next_attempt_at=DATE_ADD(NOW(), INTERVAL ? SECOND), last_error=? WHERE id=?")->execute([$delay, $err, (int)$row['id']]);
                }
            };
            try {
                $res = notify($event, $data, $recipients, false, false);
                $delivered = is_array($res) && (int)($res['sent'] ?? 0) > 0;
                $failedCount = is_array($res) ? (int)($res['failed'] ?? 0) : 0;
                if ($delivered && $failedCount === 0) {
                    // All emails delivered successfully.
                    $pdo->prepare("UPDATE notification_queue SET status='sent', processed_at=NOW(), last_error=NULL WHERE id=?")->execute([(int)$row['id']]);
                    $stats['sent']++;
                } else {
                    // Some or all emails failed - schedule retry with exponential backoff.
                    $err = 'partial delivery: ' . $failedCount . ' of ' . count($recipients) . ' failed';
                    if ($failedCount === 0 && !$delivered) {
                        $err = 'no recipients delivered';
                    }
                    $lastErr = $GLOBALS['__mailer_last_error'] ?? '';
                    if ($lastErr !== '') {
                        $err = $lastErr;
                    }
                    $markFailed($err);
                    $stats['failed']++;
                }
            } catch (Throwable $e) {
                $markFailed($e->getMessage());
                $stats['failed']++;
            }
        }
        // Update circuit breaker state based on results.
        if ($cbFile !== null) {
            if ($stats['failed'] > 0 && $stats['sent'] === 0) {
                $cbState['failures'] = (int)$cbState['failures'] + $stats['failed'];
                if ($cbState['failures'] >= $cbThreshold) {
                    $cbState['state'] = 'open';
                    $cbState['opened_at'] = $now;
                }
            } elseif ($stats['sent'] > 0) {
                $cbState['state'] = 'closed';
                $cbState['failures'] = 0;
                $cbState['opened_at'] = 0;
            }
            @file_put_contents($cbFile, json_encode($cbState));
        }
        return $stats;
    }
}

if (!function_exists('notificationRateLimit')) {
    /**
     * Per-user notification rate limit per hour.
     * Configurable via CRM_NOTIFICATION_RATE_LIMIT env var,
     * or settings.notifications.rate_limit_per_hour, default 30.
     */
    function notificationRateLimit(): int
    {
        $env = getenv('CRM_NOTIFICATION_RATE_LIMIT');
        if ($env !== false && $env !== '' && is_numeric($env)) {
            $v = (int)$env;
            if ($v > 0) {
                return $v;
            }
        }
        try {
            if (function_exists('getSettings')) {
                $s = getSettings();
                $v = (int)($s['notifications']['rate_limit_per_hour'] ?? 0);
                if ($v > 0) {
                    return $v;
                }
            }
        } catch (Throwable $e) {
        }
        return 30;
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
