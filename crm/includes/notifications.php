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

        // Dedup/grouping: if a recent mail_outbox row exists for this record, append to it
        // as a change log instead of sending a separate email.
        $relId = (int)($data['id'] ?? 0);
        try {
            if ($dedup && $relId > 0) {
                $isDup = false;
                // Email grouping: if a recent mail_outbox row exists for this record, append to it
                // as a change log instead of sending a separate email.
                $recentMailId = 0;
                $recentMailBody = '';
                $mStmt = $pdo->prepare("SELECT id, body FROM mail_outbox WHERE context = ? AND related_type = ? AND related_id = ? AND created_at > DATE_SUB(NOW(), INTERVAL 5 MINUTE) ORDER BY id DESC LIMIT 1");
                $mStmt->execute([$meta[0], $meta[1], $relId]);
                $mRow = $mStmt->fetch(PDO::FETCH_ASSOC);
                if (is_array($mRow) && !empty($mRow['id'])) {
                    $isDup = true;
                    $recentMailId = (int)$mRow['id'];
                    $recentMailBody = (string)($mRow['body'] ?? '');
                }
                if ($isDup) {
                    // In-app grouping: merge the new event into the existing unread notification.
                    if ($sendInApp && !empty($recipientIds) && $meta[1] !== '') {
                        $inAppTitle = notificationSubject($event, $data);
                        $inAppBody = strip_tags(notificationBody($event, $data, ''));
                        try {
                            foreach ($recipientIds as $staffId) {
                                if (!notificationPreferenceEnabled($pdo, $staffId, $event)) {
                                    continue;
                                }
                                if (!isUserChannelEnabled($pdo, $staffId, 'in_app')) {
                                    continue;
                                }
                                createInAppNotification($pdo, $staffId, $event, $inAppTitle, $inAppBody, $meta[1], $relId);
                            }
                        } catch (Throwable $e) {
                            error_log('[notify] in-app dedup merge failed: ' . $e->getMessage());
                        }
                    }
                    // Append to the recent mail_outbox row as a change log (if still queued).
                    if ($recentMailId > 0) {
                        try {
                            $newEntry = notificationBody($event, $data, '');
                            if ($newEntry !== '' && strpos($recentMailBody, $newEntry) === false) {
                                $merged = trim($recentMailBody);
                                $merged = $merged === '' ? $newEntry : $merged . "\n\n--- " . date('Y-m-d H:i') . " ---\n" . $newEntry;
                                $pdo->prepare('UPDATE mail_outbox SET body = ? WHERE id = ? AND status IN ("queued","sent","skipped","failed")')
                                    ->execute([$merged, $recentMailId]);
                            }
                        } catch (Throwable $e) {
                            error_log('[notify] email group append failed: ' . $e->getMessage());
                        }
                    }
                    return ['sent' => 0, 'failed' => 0, 'deduped' => true];
                }
            }
        } catch (Throwable $e) {
            error_log('[notify] dedup check failed: ' . $e->getMessage());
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
                    if (!isUserChannelEnabled($pdo, $staffId, 'in_app')) {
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
            // Per-recipient channel preference (email).
            if ($recipientUserId > 0 && !isUserChannelEnabled($pdo, $recipientUserId, 'email')) {
                continue;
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
        foreach ($deferredRecipients as $dr) {
            enqueueNotification($event, $data, [$dr['r']], $dr['next'], $relId > 0 ? $relId : null);
        }

        // Failed recipients are re-queued so processNotificationQueue() retries them with backoff.
        // These rows feed the retry pipeline; they are not dead markers.
        if ($dedup && !empty($failedRecipients)) {
            $relId = (int)($data['id'] ?? 0);
            enqueueNotification($event, $data, $failedRecipients, null, $relId > 0 ? $relId : null);
        }
        return ['sent' => $sent, 'failed' => $failed, 'deduped' => false];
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
     * Varsayılan: telephony.* olayları acildir.
     */
    function isUrgentEvent(string $event): bool
    {
        return str_starts_with($event, 'telephony.');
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
        // Grouping by record: collapse multiple alerts for the same record into one
        // unread in-app notification instead of creating separate rows.
        if ($relatedId <= 0 || $relatedType === '') {
            try {
                $stmt = $pdo->prepare('INSERT INTO notifications (user_id, event, title, body, related_type, related_id) VALUES (?, ?, ?, ?, ?, ?)');
                $stmt->execute([$userId, $event, $title, $body, $relatedType ?: null, $relatedId ?: null]);
            } catch (Throwable $e) {
                error_log('[notify] in-app insert failed: ' . $e->getMessage());
            }
            return;
        }

        $lockName = 'inapp_' . $userId . '_' . $relatedType . '_' . $relatedId;
        $ownsTx = false;
        try {
            $pdo->query("SELECT GET_LOCK(" . $pdo->quote($lockName) . ", 5)")->fetch();
            $ownsTx = !$pdo->inTransaction();
            if ($ownsTx) {
                $pdo->beginTransaction();
            }
            $chk = $pdo->prepare('SELECT id, body FROM notifications WHERE user_id = ? AND related_type = ? AND related_id = ? AND is_read = 0 LIMIT 1 FOR UPDATE');
            $chk->execute([$userId, $relatedType, $relatedId]);
            $existing = $chk->fetch(PDO::FETCH_ASSOC);
            if (is_array($existing)) {
                $mergedBody = trim((string)($existing['body'] ?? ''));
                if ($body !== '' && strpos($mergedBody, $body) === false) {
                    $mergedBody = $mergedBody === '' ? $body : $mergedBody . "
" . $body;
                }
                $pdo->prepare('UPDATE notifications SET event = ?, title = ?, body = ?, created_at = NOW() WHERE id = ?')
                    ->execute([$event, $title, $mergedBody, (int)$existing['id']]);
            } else {
                $stmt = $pdo->prepare('INSERT INTO notifications (user_id, event, title, body, related_type, related_id) VALUES (?, ?, ?, ?, ?, ?)');
                $stmt->execute([$userId, $event, $title, $body, $relatedType, $relatedId]);
            }
            if ($ownsTx) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($ownsTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[notify] in-app group failed: ' . $e->getMessage());
        } finally {
            try {
                $pdo->query("SELECT RELEASE_LOCK(" . $pdo->quote($lockName) . ")")->fetch();
            } catch (Throwable $e2) {
            }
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
            $event = (string)$row['event'];
            $data = json_decode((string)$row['data_json'], true) ?: [];
            $data = decodeQueueAttachments($data);
            $recipients = json_decode((string)$row['recipients_json'], true) ?: [];
            // Tekrar deneme sayacını artır.
            $pdo->prepare("UPDATE notification_queue SET status='queued', last_error=NULL, next_attempt_at=CURRENT_TIMESTAMP WHERE id=?")->execute([$queueId]);
            // Bildirimi normalize et ve gönder.
            notify($event, $data, $recipients, false, false);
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

if (!function_exists('setUserChannelEnabled')) {
    function setUserChannelEnabled(PDO $pdo, int $userId, string $channel, bool $enabled): void
    {
        if ($userId <= 0 || $channel === '') {
            return;
        }
        try {
            $event = '__channel__.' . $channel;
            $stmt = $pdo->prepare('INSERT INTO notification_preferences (user_id, event, enabled) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE enabled = VALUES(enabled)');
            $stmt->execute([$userId, $event, $enabled ? 1 : 0]);
        } catch (Throwable $e) {
            error_log('[notify] channel pref save failed: ' . $e->getMessage());
        }
    }
}

if (!function_exists('isUserChannelEnabled')) {
    function isUserChannelEnabled(PDO $pdo, int $userId, string $channel): bool
    {
        if ($userId <= 0) {
            return true;
        }
        try {
            $stmt = $pdo->prepare('SELECT enabled FROM notification_preferences WHERE user_id = ? AND event = ?');
            $stmt->execute([$userId, '__channel__.' . $channel]);
            $v = $stmt->fetchColumn();
            if ($v === false) {
                return true;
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

/**
 * Check if notification_queue has priority column.
 * Used for backward compatibility with older databases.
 * @return bool
 */
function notificationQueueHasPriorityColumn(PDO $pdo): bool
{
    static $cache = [];
    $pid = getmypid();
    if (!isset($cache[$pid])) {
        try {
            $stmt = $pdo->prepare('SHOW COLUMNS FROM notification_queue LIKE ' . chr(39) . 'priority' . chr(39));
            $stmt->execute();
            $cache[$pid] = ($stmt->rowCount() > 0);
        } catch (Throwable $e) {
            $cache[$pid] = false;
        }
    }
    return $cache[$pid];
}

if (!function_exists('enqueueNotification')) {
    function enqueueNotification(string $event, array $data, array $recipients, ?string $nextAttemptAt = null, ?int $relatedId = null, ?string $scheduledAt = null, int $priority = 0): int
    {
        try {
            $pdo = getDBConnection();
            $hasPriority = notificationQueueHasPriorityColumn($pdo);
            if ($hasPriority) {
                $stmt = $pdo->prepare('INSERT INTO notification_queue (event, data_json, recipients_json, related_id, priority, next_attempt_at, scheduled_at) VALUES (?, ?, ?, ?, ?, COALESCE(?, CURRENT_TIMESTAMP), ?)');
            } else {
                $stmt = $pdo->prepare('INSERT INTO notification_queue (event, data_json, recipients_json, related_id, next_attempt_at, scheduled_at) VALUES (?, ?, ?, ?, COALESCE(?, CURRENT_TIMESTAMP), ?)');
            }
            $data = encodeQueueAttachments($data);
            $params = [
                $event,
                json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                json_encode($recipients, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                $relatedId,
            ];
            if ($hasPriority) {
                $params[] = $priority;
            }
            $params[] = $nextAttemptAt;
            $params[] = $scheduledAt;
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
            $stmt = $pdo->prepare("SELECT * FROM notification_queue WHERE status IN ('queued','failed') AND next_attempt_at <= NOW() AND (scheduled_at IS NULL OR scheduled_at <= NOW()) " . (notificationQueueHasPriorityColumn($pdo) ? "ORDER BY priority DESC, id ASC" : "ORDER BY id ASC") . " LIMIT " . (int)$limit);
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
                $max = min($max, emailRetryMaxAttempts());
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
        try {
            $pdo = getDBConnection();
            $val = getSetting('dead_letter_alert_threshold', null);
            if (is_string($val) && ctype_digit(trim($val))) {
                return max(1, (int)trim($val));
            }
        } catch (Throwable $e) {
        }
        return 5;
    }
}

if (!function_exists('deadLetterCount')) {
    function deadLetterCount(?PDO $pdo = null): int
    {
        try {
            $pdo = $pdo ?: getDBConnection();
            return (int)$pdo->query("SELECT COUNT(*) FROM notification_queue WHERE status = 'dead'")->fetchColumn();
        } catch (Throwable $e) {
            return 0;
        }
    }
}
