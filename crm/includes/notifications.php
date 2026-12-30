<?php
/**
 * Email digest mode: users with users.digest_mode = hourly|daily receive one
 * grouped e-mail from cron/notification_digest.php instead of immediate mails.
 * Events for the same record are grouped into one section. Urgent events
 * (security, SLA, telephony, backup/job health) always send immediately.
 */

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
     * @return array{sent:int,failed:int,deduped:bool,digested:int}
     */
    function notify(string $event, array $data, array $recipients, bool $sendInApp = true, bool $dedup = true): array
    {
        // Alıcı listesi boş olabilir; uygulama içi bildirim yine de üretilir.
        $emptyResult = ['sent' => 0, 'failed' => 0, 'deduped' => false, 'digested' => 0];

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
        $subject = notificationSubject($event, $data);
        $inAppBody = strip_tags(notificationBody($event, $data, ''));
        $relId = (int)($data['id'] ?? 0);

        // Uygulama içi bildirim: CRM personeline bildir (kayıt bazında gruplanır).
        if ($sendInApp) {
            if (empty($recipientIds)) {
                error_log('[notify] ' . $event . ': no resolvable recipients, skipping in-app');
            } else {
                try {
                    foreach ($recipientIds as $staffId) {
                        if (!notificationPreferenceEnabled($pdo, $staffId, $event)) {
                            continue;
                        }
                        createInAppNotification($pdo, $staffId, $event, $subject, $inAppBody, $meta[1], $relId > 0 ? $relId : (int)($data['id'] ?? 0));
                    }
                } catch (Throwable $e) {
                    error_log('[notify] in-app failed: ' . $e->getMessage());
                }
            }
        }

        // Digest mode: separate hourly/daily users from immediate recipients.
        // Digest items are stored per user and sent later as one grouped e-mail.
        $digestHandled = 0;
        $recipientUserIds = [];
        $immediateRecipients = [];
        foreach ($recipients as $r) {
            $email = trim((string)($r['email'] ?? ''));
            if ($email === '') {
                continue;
            }
            $rid = isset($r['user_id']) ? (int)$r['user_id'] : 0;
            if ($rid <= 0) {
                try {
                    $uStmt = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
                    $uStmt->execute([$email]);
                    $rid = (int)$uStmt->fetchColumn();
                } catch (Throwable $e) {
                    $rid = 0;
                }
            }
            if ($rid > 0) {
                $r['user_id'] = $rid;
            }
            if ($rid > 0 && !isUrgentEvent($event) && userDigestMode($pdo, $rid) !== 'none') {
                $okItem = enqueueDigestItem($pdo, $rid, $email, trim((string)($r['name'] ?? '')), $event, $data, $meta[0], $meta[1], $relId);
                if ($okItem > 0) {
                    $digestHandled++;
                    $recipientUserIds[] = $rid;
                }
                continue;
            }
            $immediateRecipients[] = $r;
        }
        $recipients = $immediateRecipients;

        // E-posta gruplama: aynı kayıt için son 5 dk içinde mail_outbox satırı varsa
        // değişiklik günlüğü olarak ekle, ayrı e-posta gönderme.
        // Bu kontrol in-app satırı oluşmasa da (email-only) çalışır.
        if ($dedup && !empty($recipients)) {
            try {
                $groupMinutes = (int)(getSetting('notification_email_group_minutes', 5) ?: 5);
                if ($groupMinutes < 1) { $groupMinutes = 5; }
                $mStmt = $pdo->prepare("SELECT id, body FROM mail_outbox WHERE context = ? AND related_type = ? AND COALESCE(related_id, 0) = ? AND created_at > DATE_SUB(NOW(), INTERVAL " . $groupMinutes . " MINUTE) ORDER BY id DESC LIMIT 1");
                $mStmt->execute([$meta[0], $meta[1], $relId]);
                $mRow = $mStmt->fetch(PDO::FETCH_ASSOC);
                if (is_array($mRow) && !empty($mRow['id'])) {
                    $recentMailId = (int)$mRow['id'];
                    $recentMailBody = (string)($mRow['body'] ?? '');
                    $newEntry = notificationBody($event, $data, '');
                    if ($newEntry !== '' && strpos($recentMailBody, $newEntry) === false) {
                        $merged = trim($recentMailBody);
                        $merged = $merged === '' ? $newEntry : $merged . "

--- " . date('Y-m-d H:i') . " ---
" . $newEntry;
                        $pdo->prepare('UPDATE mail_outbox SET body = ? WHERE id = ? AND status IN ("queued","sent")')
                            ->execute([$merged, $recentMailId]);
                    }
                    return ['sent' => 0, 'failed' => 0, 'deduped' => true, 'digested' => $digestHandled];
                }
                // Fallback for deferred/queued path (e.g. quiet hours): dedup even
                // when no mail_outbox row exists, so email-only recipients are covered.
                if ($relId > 0) {
                    $qStmt = $pdo->prepare('SELECT COUNT(*) FROM notification_queue WHERE COALESCE(related_id, 0) = ? AND created_at > DATE_SUB(NOW(), INTERVAL ' . $groupMinutes . ' MINUTE)');
                    $qStmt->execute([$relId]);
                    if ((int)$qStmt->fetchColumn() > 0) {
                        return ['sent' => 0, 'failed' => 0, 'deduped' => true, 'digested' => $digestHandled];
                    }
                }
            } catch (Throwable $e) {
                error_log('[notify] grouping failed: ' . $e->getMessage());
            }
        }

        $sent = 0;
        $failed = 0;
        $failedRecipients = [];
        $deferredRecipients = [];
        foreach ($recipients as $r) {
            $email = trim((string)($r['email'] ?? ''));
            if ($email === '') {
                continue;
            }
            // Resolve recipient user id once (used for quiet hours + unsubscribe).
            $recipientUserId = 0;
            if (isset($r['user_id'])) {
                $recipientUserId = (int)$r['user_id'];
            }
            if ($recipientUserId > 0) {
                $recipientUserIds[] = $recipientUserId;
            }
            // Resolve recipient user id from email if not provided via user_id.
            if ($recipientUserId <= 0 && $email !== '') {
                try {
                    $uStmt = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
                    $uStmt->execute([$email]);
                    $recipientUserId = (int)$uStmt->fetchColumn();
                } catch (Throwable $e) {
                }
            }
            // Per-user rate limit: skip if user received more than 30 notifications in the last hour.
            if ($recipientUserId > 0) {
                try {
                    $rlStmt = $pdo->prepare("SELECT COUNT(*) FROM mail_outbox WHERE created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR) AND user_id = ?");
                    $rlStmt->execute([$recipientUserId]);
                    $recentCount = (int)$rlStmt->fetchColumn();
                    if ($recentCount >= 30) {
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
                    $deferredRecipients[] = ['r' => $r, 'next' => nextQuietHoursAttemptAt($pdo, $recipientUserId)];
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
            enqueueNotification($event, $data, [$dr['r']], $dr['next'], $relId > 0 ? $relId : null, null, $priority);
        }

        // Failed recipients are re-queued so processNotificationQueue() retries them with backoff.
        // These rows feed the retry pipeline; they are not dead markers.
        if ($dedup && !empty($failedRecipients)) {
            $relId = (int)($data['id'] ?? 0);
            enqueueNotification($event, $data, $failedRecipients, null, $relId > 0 ? $relId : null, null, notificationPriority($event));
        }

        // Web Push to subscribed recipients (best-effort, non-blocking).
        try {
            if (!empty($recipientUserIds)) {
                $pushTitle = notificationSubject($event, $data);
                $pushBody = strip_tags(notificationBody($event, $data, ''));
                sendPushNotification($pushTitle, $pushBody, $recipientUserIds, $data);
            }
        } catch (Throwable $e) {
        }

        return ['sent' => $sent, 'failed' => $failed, 'deduped' => false, 'digested' => $digestHandled];
    }
}

if (!function_exists('notificationTemplateLoad')) {
    function notificationTemplateLoad(string $event): ?array
    {
        try {
            $pdo = getDBConnection();
            $st = $pdo->prepare('SELECT subject_template, body_template FROM notification_templates WHERE event = ? LIMIT 1');
            $st->execute([$event]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row && ($row['subject_template'] !== null || $row['body_template'] !== null)) {
                return $row;
            }
        } catch (Throwable $e) {
        }
        return null;
    }
}

if (!function_exists('notificationTemplateRender')) {
    function notificationTemplateRender(string $template, array $data): string
    {
        return preg_replace_callback('/\{\{(\w+)\}\}/', static function ($m) use ($data) {
            $key = $m[1];
            return htmlspecialchars((string)($data[$key] ?? ''));
        }, $template);
    }
}

if (!function_exists('notificationSubject')) {
    function notificationSubject(string $event, array $data): string
    {
        $tpl = notificationTemplateLoad($event);
        if ($tpl && $tpl['subject_template'] !== null && $tpl['subject_template'] !== '') {
            return notificationTemplateRender($tpl['subject_template'], $data);
        }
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
        $data['_recipient_name'] = $recipientName;

        $tpl = notificationTemplateLoad($event);
        if ($tpl && $tpl['body_template'] !== null && $tpl['body_template'] !== '') {
            return notificationTemplateRender($tpl['body_template'], $data);
        }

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
            default => ['notification', ''],
        };
    return [$context, $related];
    }
}

if (!function_exists('isUrgentEvent')) {
    /**
     * Acil (sessiz saatleri aşan) olayları işaretler.
     * Urgent events bypass quiet hours and rate limits.
     */
    function isUrgentEvent(string $event): bool
    {
        foreach (['telephony.', 'sla.', 'security.'] as $prefix) {
            if (str_starts_with($event, $prefix)) {
                return true;
            }
        }
        return in_array($event, ['backup.failed', 'job.health_failed']);
    }
}

if (!function_exists('notificationPriority')) {
    /**
     * Queue delivery priority: urgent events wait behind nothing.
     */
    function notificationPriority(string $event): int
    {
        if (isUrgentEvent($event)) {
            return 2;
        }
        foreach (['ticket.', 'invoice.', 'order.', 'contract.', 'customer.'] as $prefix) {
            if (str_starts_with($event, $prefix)) {
                return 1;
            }
        }
        return 0;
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
        function createInAppNotification(PDO $pdo, int $userId, string $event, string $title, string $body = '', string $relatedType = '', int $relatedId = 0): void
    {
        if ($userId <= 0) {
            return;
        }
        // One unread row per (user, record): the unique index merges a new alert
        // into the existing row; NULL keys (no record) never collide, so plain
        // alerts just insert.
        try {
            $stmt = $pdo->prepare("INSERT INTO notifications (user_id, event, title, body, related_type, related_id) VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE event = VALUES(event), title = VALUES(title), body = CASE WHEN VALUES(body) IS NULL OR VALUES(body) = '' THEN body WHEN body IS NULL OR body = '' THEN VALUES(body) WHEN LOCATE(VALUES(body), body) > 0 THEN body ELSE CONCAT(body, CHAR(10), VALUES(body)) END, is_read = 0, resolved_at = NULL, created_at = NOW()");
            $stmt->execute([$userId, $event, $title, $body, $relatedType ?: null, $relatedId ?: null]);
        } catch (Throwable $e) {
            error_log('[notify] in-app failed: ' . $e->getMessage());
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

if (!function_exists('deadLetterRetryCron')) {
    /**
     * Run the dead letter retry logic (shared by cron script and scheduler).
     * @return array{retried:int,skipped:int}
     */
    function deadLetterRetryCron(PDO $pdo, int $maxAgeDays = 1): array
    {
        $retried = 0;
        $skipped = 0;
        $stmt = $pdo->prepare("SELECT id FROM notification_queue WHERE status = 'dead' AND created_at < DATE_SUB(NOW(), INTERVAL ? DAY) ORDER BY id ASC");
        $stmt->execute([$maxAgeDays]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $qid = (int)$row['id'];
            if (retryDeadLetter($pdo, $qid)) {
                $retried++;
            } else {
                $skipped++;
            }
        }
        return ['retried' => $retried, 'skipped' => $skipped];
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
            $stmt = $pdo->prepare("SELECT event, data_json, recipients_json, related_id, last_error, max_attempts, attempts FROM notification_queue WHERE id = ? AND status = 'dead'");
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
            // Sadece kuyruğu tekrar aktif yap; bildirim gönderimi queue_process.php tarafından with backoff yapılır.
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
    return [];
}
}

if (!function_exists('quietHoursTimeZone')) {
    /**
     * Timezone adından DateTimeZone döner; ad boş veya geçersizse null (varsayılan timezone).
     */
    function quietHoursTimeZone(?string $name): ?DateTimeZone
    {
        if ($name === null || $name === '') {
            return null;
        }
        try {
            return new DateTimeZone($name);
        } catch (Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('isHourInQuietRange')) {
    /**
     * Saat (0-23) sessiz saat aralığında mı? Aralık gece yarısını sarabilir (örn. 22..8).
     */
    function isHourInQuietRange(int $hour, int $start, int $end): bool
    {
        if ($start > $end) {
            return $hour >= $start || $hour < $end;
        }
        if ($start === $end) {
            return false;
        }
        return $hour >= $start && $hour < $end;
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
            $stmt = $pdo->prepare("SELECT quiet_hours_start, quiet_hours_end, timezone FROM notification_preferences WHERE user_id = ? AND event = '__quiet_hours__' LIMIT 1");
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
            return [(int)$s, (int)$e, $row['timezone'] ?? null];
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
            return isQuietHours();
        }
        [$start, $end, $tz] = $range;
        $hour = (int)(new DateTime('now', quietHoursTimeZone($tz)))->format('G');
        return isHourInQuietRange($hour, $start, $end);
    }
}

if (!function_exists('nextQuietHoursAttemptAt')) {
    /**
     * Sessiz saatlerin bitis saatini (örn. 08:00) bulur; bugün geçtiyse yarını verir.
     * Kullanıcının timezone biliniyorsa onu kullanır.
     */
    function nextQuietHoursAttemptAt(PDO $pdo, int $userId): string
    {
        $range = userQuietHours($pdo, $userId);
        $endHour = $range[1] ?? quietHoursRange()[1];
        $tz = quietHoursTimeZone($range[2] ?? null);
        $now = new DateTime('now', $tz);
        $next = new DateTime('today ' . sprintf('%02d:00', $endHour), $tz);
        if ($next <= $now) {
            $next->modify('+1 day');
        }
        return $next->format('Y-m-d H:i:s');
    }
}

if (!function_exists('setUserQuietHours')) {
    function setUserQuietHours(PDO $pdo, int $userId, int $start, int $end, ?string $tz = null): void
    {
        if ($userId <= 0) {
            return;
        }
        try {
            $stmt = $pdo->prepare('INSERT INTO notification_preferences (user_id, event, quiet_hours_start, quiet_hours_end, timezone, enabled) VALUES (?, ?, ?, ?, ?, 1) ON DUPLICATE KEY UPDATE quiet_hours_start = VALUES(quiet_hours_start), quiet_hours_end = VALUES(quiet_hours_end), timezone = VALUES(timezone), updated_at = NOW()');
            $stmt->execute([$userId, '__quiet_hours__', $start, $end, $tz]);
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
        $cacheKey = $userId . '|' . $event;
        if (array_key_exists($cacheKey, $GLOBALS['__notificationPrefCache'] ?? [])) {
            return (bool)$GLOBALS['__notificationPrefCache'][$cacheKey];
        }
        try {
            $stmt = $pdo->prepare('SELECT enabled FROM notification_preferences WHERE user_id = ? AND event = ?');
            $stmt->execute([$userId, $event]);
            $v = $stmt->fetchColumn();
            $enabled = $v === false ? true : (bool)$v;
        } catch (Throwable $e) {
            $enabled = true;
        }
        $GLOBALS['__notificationPrefCache'][$cacheKey] = $enabled;
        return $enabled;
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
            unset($GLOBALS['__notificationPrefCache'][$userId . '|' . $event]);
        } catch (Throwable $e) {
            error_log('[notify] pref save failed: ' . $e->getMessage());
        }
    }
}


if (!function_exists('encodeQueueAttachments')) {
    /**
     * Prepare attachment entries for storage in notification_queue.data_json.
     * File references are stored as paths; raw bytes are base64-encoded.
     * Handles the $data array which may contain an 'attachments' key.
     * @return array<string,mixed>
     */
    function encodeQueueAttachments(array $data): array
    {
        if (isset($data['attachments']) && is_array($data['attachments'])) {
            $out = [];
            foreach ($data['attachments'] as $att) {
                if (!is_array($att)) {
                    $out[] = $att;
                    continue;
                }
                if (!empty($att['path']) && is_string($att['path'])) {
                    $att['_path'] = $att['path'];
                    unset($att['path']);
                }
                if (isset($att['data']) && is_string($att['data'])) {
                    $att['_data_b64'] = base64_encode($att['data']);
                    unset($att['data']);
                }
                $out[] = $att;
            }
            $data['attachments'] = $out;
        }
        return $data;
    }
}

if (!function_exists('decodeQueueAttachments')) {
    /**
     * Restore attachment entries from notification_queue.data_json.
     * Handles the $data array which may contain an 'attachments' key.
     * @return array<string,mixed>
     */
    function decodeQueueAttachments(array $data): array
    {
        if (isset($data['attachments']) && is_array($data['attachments'])) {
            $out = [];
            foreach ($data['attachments'] as $att) {
                if (!is_array($att)) {
                    $out[] = $att;
                    continue;
                }
                if (isset($att['_path']) && is_string($att['_path'])) {
                    if (is_file($att['_path'])) {
                        $att['path'] = $att['_path'];
                    } else {
                        error_log('[notify] decodeQueueAttachments: _path file not found: ' . $att['_path']);
                    }
                }
                unset($att['_path']);
                if (isset($att['_data_b64'])) {
                    $decoded = base64_decode((string)$att['_data_b64'], true);
                    if ($decoded !== false) {
                        $att['data'] = $decoded;
                    }
                    unset($att['_data_b64']);
                }
                $out[] = $att;
            }
            $data['attachments'] = $out;
        }
        return $data;
    }
}

if (!function_exists('enqueueNotification')) {
    function enqueueNotification(string $event, array $data, array $recipients, ?string $nextAttemptAt = null, ?int $relatedId = null, ?string $scheduledAt = null, int $priority = 0): int
    {
        try {
            $pdo = getDBConnection();
            $data = encodeQueueAttachments($data);
            $stmt = $pdo->prepare('INSERT INTO notification_queue (event, data_json, recipients_json, related_id, priority, next_attempt_at, scheduled_at, queued_at) VALUES (?, ?, ?, ?, ?, COALESCE(?, CURRENT_TIMESTAMP), ?, CURRENT_TIMESTAMP)');
            $params = [
                $event,
                json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                json_encode($recipients, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                $relatedId,
                $priority,
                $nextAttemptAt,
                $scheduledAt,
            ];
            $stmt->execute($params);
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
        // Load email retry helpers for transient/permanent classification if available.
        if (defined('INCLUDES_PATH') && is_file(INCLUDES_PATH . 'email_phase2.php')) {
            require_once INCLUDES_PATH . 'email_phase2.php';
        }
        $rows = [];
        try {
            $stmt = $pdo->prepare("SELECT * FROM notification_queue WHERE status IN ('queued','failed') AND next_attempt_at <= NOW() AND (scheduled_at IS NULL OR scheduled_at <= NOW()) ORDER BY priority DESC, id ASC LIMIT " . (int)$limit);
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
            $data = decodeQueueAttachments($data);
            $recipients = json_decode((string)$row['recipients_json'], true) ?: [];
            $attempts = (int)$row['attempts'] + 1;
            $max = (int)$row['max_attempts'];
            // Use configurable max attempts from email module if available.
            if (function_exists('emailRetryMaxAttempts')) {
                $max = max($max, emailRetryMaxAttempts());
                if ($max < 1) {
                    $max = 1;
                }
            }
            $baseDelay = 60;
            if (function_exists('emailRetryBaseDelaySeconds')) {
                $baseDelay = emailRetryBaseDelaySeconds();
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
            // Clean up temporary attachment files created during this run
            $tmpFiles = [];
            if (isset($data['attachments']) && is_array($data['attachments'])) {
                foreach ($data['attachments'] as $att) {
                    if (is_array($att) && isset($att['path']) && is_string($att['path'])) {
                        $tmpFiles[] = $att['path'];
                    }
                }
            }
            foreach ($tmpFiles as $file) {
                if (file_exists($file)) {
                    @unlink($file);
                }
            }

                $delivered = is_array($res) && ((int)($res['sent'] ?? 0) > 0 || (int)($res['digested'] ?? 0) > 0);
                $failedCount = is_array($res) ? (int)($res['failed'] ?? 0) : 0;
                if ($delivered && $failedCount === 0) {
                    // All emails delivered successfully.
                    $pdo->prepare("UPDATE notification_queue SET status='sent', processed_at=NOW(), delivered_at=NOW(), last_error=NULL WHERE id=?")->execute([(int)$row['id']]);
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
        // Clean up sent notification_queue rows older than 30 days
        $cutoff = date('Y-m-d H:i:s', strtotime('-30 days'));
        $pdo->prepare("DELETE FROM notification_queue WHERE status = 'sent' AND next_attempt_at < ?")->execute([$cutoff]);

        return $stats;
    }
}





if (!function_exists('quietHoursRange')) {
    /**
     * @return array{0:int, 1:int} [start, end]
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
        // CRM_TEST_MODE ortam değişkeni aktifse sessiz saatleri geç.
        if (getenv('CRM_TEST_MODE')) {
            return false;
        }
        [$start, $end] = quietHoursRange();
        return isHourInQuietRange((int)date('G'), $start, $end);
    }
}

if (!function_exists('deadLetterAlertThreshold')) {
    /**
     * Threshold above which a dead-letter alert is raised.
     * Configurable via env CRM_DEAD_LETTER_ALERT_THRESHOLD or settings key.
     */
    function deadLetterAlertThreshold(): int
    {
        $env = getenv('CRM_DEAD_LETTER_ALERT_THRESHOLD');
        if (is_string($env) && trim($env) !== '' && ctype_digit(trim($env))) {
            return max(1, (int)trim($env));
        }
        return 5;
    }
}

if (!function_exists('deadLetterAlertMaxRecipients')) {
    /**
     * Max number of admin recipients per dead-letter alert run.
     * Configurable via env CRM_DEAD_LETTER_ALERT_MAX or settings key.
     */
    function deadLetterAlertMaxRecipients(): int
    {
        $env = getenv('CRM_DEAD_LETTER_ALERT_MAX');
        if (is_string($env) && trim($env) !== '' && ctype_digit(trim($env))) {
            return max(1, (int)trim($env));
        }
        return 1;
    }
}


if (!function_exists('vapidKeys')) {
    function vapidKeys(): array
    {
        $pub = '';
        $priv = '';
        try {
            $s = getSettings();
            $g = $s['push'] ?? $s['notifications'] ?? [];
            $pub = (string)($g['vapid_public_key'] ?? '');
            $priv = (string)($g['vapid_private_key'] ?? '');
        } catch (Throwable $e) {
        }
        if ($pub === '' || $priv === '') {
            if (!class_exists('Minishlink\WebPush\VAPID')) {
                return ['public' => '', 'private' => ''];
            }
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
        if (!class_exists('Minishlink\WebPush\WebPush')) {
            return;
        }
        $subs = pushSubscriptionsForUsers($userIds);
        if (empty($subs)) {
            return;
        }
        $keys = vapidKeys();
        if ($keys['public'] === '' || $keys['private'] === '') {
            return;
        }
        try {
            $auth = ['VAPID' => ['subject' => 'mailto:admin@proars.local', 'publicKey' => $keys['public'], 'privateKey' => $keys['private']]];
            $webPush = new \Minishlink\WebPush\WebPush($auth);
            foreach ($subs as $s) {
                $subscription = \Minishlink\WebPush\Subscription::create([
                    'endpoint' => (string)$s['endpoint'],
                    'keys' => ['p256dh' => (string)$s['p256dh'], 'auth' => (string)$s['auth']],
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

if (!function_exists('normalizeDigestMode')) {
    /**
     * Normalize a users.digest_mode value to none|hourly|daily.
     */
    function normalizeDigestMode(string $mode): string
    {
        $mode = strtolower(trim($mode));
        return in_array($mode, ['hourly', 'daily'], true) ? $mode : 'none';
    }
}

if (!function_exists('userDigestMode')) {
    function userDigestMode(PDO $pdo, int $userId): string
    {
        if ($userId <= 0) {
            return 'none';
        }
        try {
            $stmt = $pdo->prepare('SELECT digest_mode FROM users WHERE id = ? LIMIT 1');
            $stmt->execute([$userId]);
            $v = $stmt->fetchColumn();
            return $v === false ? 'none' : normalizeDigestMode((string)$v);
        } catch (Throwable $e) {
            return 'none';
        }
    }
}

if (!function_exists('setUserDigestMode')) {
    function setUserDigestMode(PDO $pdo, int $userId, string $mode): void
    {
        if ($userId <= 0) {
            return;
        }
        $mode = normalizeDigestMode($mode);
        try {
            $pdo->prepare('UPDATE users SET digest_mode = ? WHERE id = ?')->execute([$mode, $userId]);
        } catch (Throwable $e) {
            error_log('[notify] setUserDigestMode failed: ' . $e->getMessage());
        }
    }
}

if (!function_exists('enqueueDigestItem')) {
    /**
     * Store one event for the user's next grouped digest e-mail.
     */
    function enqueueDigestItem(PDO $pdo, int $userId, string $email, string $recipientName, string $event, array $data, string $context, string $relatedType, int $relatedId): int
    {
        if ($userId <= 0 || $email === '') {
            return 0;
        }
        try {
            $stmt = $pdo->prepare('INSERT INTO notification_digest_queue (user_id, email, recipient_name, event, data_json, context, related_type, related_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute([
                $userId,
                $email,
                $recipientName !== '' ? $recipientName : null,
                $event,
                json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                $context !== '' ? $context : null,
                $relatedType !== '' ? $relatedType : null,
                $relatedId > 0 ? $relatedId : null,
            ]);
            return (int)$pdo->lastInsertId();
        } catch (Throwable $e) {
            error_log('[notify] digest enqueue failed: ' . $e->getMessage());
            return 0;
        }
    }
}

if (!function_exists('notificationDigestIntervalSeconds')) {
    function notificationDigestIntervalSeconds(string $mode): int
    {
        return $mode === 'daily' ? 86400 : ($mode === 'hourly' ? 3600 : 0);
    }
}

if (!function_exists('notificationDigestCanSend')) {
    /**
     * True when the user's last digest e-mail is older than the mode interval.
     */
    function notificationDigestCanSend(PDO $pdo, int $userId, string $mode): bool
    {
        $interval = notificationDigestIntervalSeconds($mode);
        if ($interval <= 0) {
            return true;
        }
        try {
            $stmt = $pdo->prepare('SELECT MAX(sent_at) FROM notification_digest_queue WHERE user_id = ? AND sent_at IS NOT NULL');
            $stmt->execute([$userId]);
            $last = $stmt->fetchColumn();
            if ($last === null || $last === false || $last === '') {
                return true;
            }
            return (time() - (int)strtotime((string)$last)) >= $interval;
        } catch (Throwable $e) {
            return true;
        }
    }
}

if (!function_exists('notificationDigestTypeLabel')) {
    function notificationDigestTypeLabel(string $relatedType): string
    {
        return match ($relatedType) {
            'ticket' => 'Talep',
            'invoice' => 'Fatura',
            'order' => 'Sipariş',
            'customer' => 'Müşteri',
            'contract' => 'Sözleşme',
            default => 'Diğer',
        };
    }
}

if (!function_exists('notificationDigestBody')) {
    /**
     * Build one grouped e-mail body. Items for the same record share a heading.
     * @param array<int,array<string,mixed>> $items
     */
    function notificationDigestBody(array $items, string $recipientName): string
    {
        $groups = [];
        foreach ($items as $item) {
            $event = (string)($item['event'] ?? '');
            $data = json_decode((string)($item['data_json'] ?? '{}'), true);
            if (!is_array($data)) {
                $data = [];
            }
            $relatedType = (string)($item['related_type'] ?? '');
            $relatedId = (int)($item['related_id'] ?? 0);
            $key = $relatedType !== '' && $relatedId > 0
                ? $relatedType . '#' . $relatedId
                : 'ctx:' . (string)($item['context'] ?? 'other');
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'type' => $relatedType,
                    'id' => $relatedId,
                    'items' => [],
                ];
            }
            $groups[$key]['items'][] = [
                'event' => $event,
                'subject' => notificationSubject($event, $data),
                'url' => notificationUrl($event, $relatedType, $relatedId),
                'created_at' => (string)($item['created_at'] ?? ''),
            ];
        }
        $html = '<p>Sayın ' . htmlspecialchars($recipientName) . ',</p>';
        $html .= '<p>Aşağıda son bildirimlerinizin özeti yer alıyor.</p>';
        foreach ($groups as $group) {
            $id = (int)$group['id'];
            $type = (string)$group['type'];
            $heading = notificationDigestTypeLabel($type);
            if ($id > 0) {
                $heading .= ' #' . $id;
            }
            $html .= '<h3 style="font-size:15px;margin:18px 0 6px;">' . htmlspecialchars($heading) . '</h3>';
            $html .= '<ul style="margin:0;padding-left:18px;">';
            foreach ($group['items'] as $entry) {
                $time = $entry['created_at'] !== '' ? date('d.m.Y H:i', (int)strtotime($entry['created_at'])) : '';
                $line = ($time !== '' ? '<span style="color:#888;">' . htmlspecialchars($time) . '</span> — ' : '')
                    . '<strong>' . htmlspecialchars((string)$entry['subject']) . '</strong>';
                if ($entry['url'] !== '') {
                    $line .= ' <a href="' . htmlspecialchars((string)$entry['url']) . '">Görüntüle</a>';
                }
                $html .= '<li style="margin-bottom:4px;">' . $line . '</li>';
            }
            $html .= '</ul>';
        }
        $base = defined('BASE_URL') ? BASE_URL : '';
        $html .= '<p style="font-size:11px;color:#888;margin-top:18px;">Bildirim sıklığınızı <a href="'
            . htmlspecialchars($base . 'modules/notifications/preferences.php') . '">bildirim tercihleri</a> sayfasından değiştirebilirsiniz.</p>';
        return $html;
    }
}

if (!function_exists('processNotificationDigests')) {
    /**
     * Send one grouped e-mail per user with pending digest items.
     * Hourly users get at most one e-mail per hour, daily users per day.
     * @return array{users:int,sent:int,failed:int,items:int}
     */
    function processNotificationDigests(int $limit = 200, ?callable $sender = null): array
    {
        $stats = ['users' => 0, 'sent' => 0, 'failed' => 0, 'items' => 0];
        try {
            $pdo = getDBConnection();
        } catch (Throwable $e) {
            return $stats;
        }
        if ($sender === null && !function_exists('sendMailWithSettings') && defined('INCLUDES_PATH') && is_file(INCLUDES_PATH . 'mailer.php')) {
            require_once INCLUDES_PATH . 'mailer.php';
        }
        try {
            $stmt = $pdo->prepare('SELECT id, user_id, email, recipient_name, event, data_json, context, related_type, related_id, created_at FROM notification_digest_queue WHERE sent_at IS NULL ORDER BY user_id ASC, created_at ASC, id ASC LIMIT ' . max(1, (int)$limit));
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            error_log('[notify] digest load failed: ' . $e->getMessage());
            return $stats;
        }
        if (!$rows) {
            return $stats;
        }
        $byUser = [];
        foreach ($rows as $row) {
            $byUser[(int)$row['user_id']][] = $row;
        }
        foreach ($byUser as $userId => $items) {
            $stats['users']++;
            $ids = array_map(static fn($r) => (int)$r['id'], $items);
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $markSent = static function () use ($pdo, $ph, $ids): bool {
                try {
                    $pdo->prepare('UPDATE notification_digest_queue SET sent_at = NOW() WHERE id IN (' . $ph . ')')->execute($ids);
                    return true;
                } catch (Throwable $e) {
                    error_log('[notify] digest mark sent failed: ' . $e->getMessage());
                    return false;
                }
            };
            try {
                $uStmt = $pdo->prepare('SELECT email, full_name, is_active, digest_mode FROM users WHERE id = ? LIMIT 1');
                $uStmt->execute([$userId]);
                $user = $uStmt->fetch(PDO::FETCH_ASSOC);
            } catch (Throwable $e) {
                $user = false;
            }
            if (!is_array($user) || (int)($user['is_active'] ?? 0) !== 1) {
                $markSent();
                continue;
            }
            $email = trim((string)($user['email'] ?? ($items[0]['email'] ?? '')));
            if ($email === '') {
                $markSent();
                continue;
            }
            $mode = normalizeDigestMode((string)($user['digest_mode'] ?? 'none'));
            if (!notificationDigestCanSend($pdo, (int)$userId, $mode)) {
                continue;
            }
            $name = (string)($user['full_name'] ?? ($items[0]['recipient_name'] ?? ''));
            $count = count($items);
            $opts = [
                'to' => $email,
                'subject' => 'Proars CRM Bildirim Özeti (' . $count . ' güncelleme)',
                'body' => notificationDigestBody($items, $name),
                'context' => 'digest',
                'related_type' => '',
                'related_id' => 0,
                'user_id' => (int)$userId,
            ];
            try {
                if ($sender !== null) {
                    $ok = (bool)$sender($pdo, $opts);
                } else {
                    $ok = function_exists('sendMailWithSettings') ? (bool)sendMailWithSettings($pdo, $opts) : false;
                }
            } catch (Throwable $e) {
                error_log('[notify] digest send failed: ' . $e->getMessage());
                $ok = false;
            }
            if (!$ok) {
                $stats['failed']++;
                continue;
            }
            $markSent();
            $stats['sent']++;
            $stats['items'] += $count;
        }
        return $stats;
    }
}
