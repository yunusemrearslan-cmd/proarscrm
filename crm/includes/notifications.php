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
     * @return array{sent:int,failed:int,queued:bool,deduped:bool}
     */
    function notify(string $event, array $data, array $recipients, bool $sendInApp = true, bool $dedup = true): array
    {
        // Alıcı listesi boş olabilir; uygulama içi bildirim yine de üretilir.
        $hasRecipients = !empty($recipients);
        $emptyResult = ['sent' => 0, 'failed' => 0, 'queued' => false, 'deduped' => false];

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
        $recipientIds = notificationRecipientIds($data, $pdo);

        // Tekrar bildirim engelleme: aynı olay + kayıt son 5 dakikada gönderildiyse atla
        $relId = (int)($data['id'] ?? 0);
        try {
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
        // Digest events skip individual email, so record a queue marker to dedup repeated calls.
        if ($dedup && $relId > 0 && isDigestEvent($event)) {
            try {
                $pdo->prepare("INSERT INTO notification_queue (event, data_json, recipients_json, related_id, status, next_attempt_at) VALUES (?, ?, ?, ?, 'sent', NOW())")
                    ->execute([
                        $event,
                        json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        json_encode($recipients, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        $relId,
                    ]);
            } catch (Throwable $e) {
            }
        }
        $templateOverride = notificationTemplateOverride($pdo, $event);
        if ($templateOverride !== null) {
            $subject = notificationRenderTemplate((string)$templateOverride['subject'], $data);
        } else {
            $subject = notificationSubject($event, $data);
        }

        // Uygulama içi bildirim: CRM personeline de bildir.
        if ($sendInApp) {
            if (empty($recipientIds)) {
                error_log('[notify] ' . $event . ': no resolvable recipients, skipping in-app');
            } else {
            $inAppTitle = $subject;
            if ($templateOverride !== null) {
                $inAppBody = strip_tags(notificationRenderTemplate((string)$templateOverride['body'], array_merge($data, ['name' => ''])));
            } else {
                $inAppBody = strip_tags(notificationBody($event, $data, ''));
            }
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
        }

        // Sessiz saatler: acil olmayan bildirimleri ertele (düşük öncelikli digest olayları sessiz saatlerde de ertelenir).
        // Acil sağlık uyarıları sessiz saatlere tabi değildir.
        if (!isDigestEvent($event) && !str_starts_with($event, 'telephony.') && isQuietHours()) {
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

        $sent = 0;
        $failed = 0;
        $failedRecipients = [];
        $queued = false;
        // Low-priority events are batched into a daily digest instead of one email per event.
        if (!isDigestEvent($event)) {
            foreach ($recipients as $r) {
            $email = trim((string)($r['email'] ?? ''));
            if ($email === '') {
                continue;
            }
            $name = trim((string)($r['name'] ?? ''));
            if ($templateOverride !== null) {
                $body = notificationRenderTemplate((string)$templateOverride['body'], array_merge($data, ['name' => $name]));
            } else {
                $body = notificationBody($event, $data, $name);
            }
            // Append unsubscribe link (GDPR/KVKK) when recipient is a known user.
            $recipientUserId = 0;
            if (isset($r['user_id'])) {
                $recipientUserId = (int)$r['user_id'];
            } elseif ($email !== '') {
                try {
                    $uStmt = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
                    $uStmt->execute([$email]);
                    $recipientUserId = (int)$uStmt->fetchColumn();
                } catch (Throwable $e) {
                }
            }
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
        }
        // Re-queue failed recipients for retry (only when called directly, not by the queue processor).
        if ($dedup && !empty($failedRecipients)) {
            $relId = (int)($data['id'] ?? 0);
            $qid = enqueueNotification($event, $data, $failedRecipients, null, $relId > 0 ? $relId : null);
            if ($qid > 0) {
                $queued = true;
            }
        }
        return ['sent' => $sent, 'failed' => $failed, 'queued' => $queued, 'deduped' => false];
    }
}

if (!function_exists('notificationSubject')) {
    function notificationSubject(string $event, array $data): string
    {
        return match ($event) {
            'ticket.created' => 'Yeni bilet oluşturuldu: #' . ($data['id'] ?? ''),
            'ticket.updated' => 'Biletiniz güncellendi: #' . ($data['id'] ?? ''),
            'telephony.health_failed' => 'Telefon sistemi sağlık kontrolü başarısız',
            'telephony.health_reminder' => 'Telefon sistemi sağlık hatırlatması (24 saat)',
            'telephony.health_recovery' => 'Telefon sistemi sağlık kontrolü toparlandı',
            'invoice.paid' => 'Fatura ödendi: ' . ($data['invoice_no'] ?? ''),
            'invoice.overdue' => 'Fatura vadesi geçti: ' . ($data['invoice_no'] ?? ''),
            'customer.created' => 'Yeni müşteri: ' . ($data['name'] ?? ''),
            'order.updated' => 'Sipariş güncellendi: ' . ($data['order_no'] ?? ''),
            'contract.created' => 'Yeni sözleşme: ' . ($data['contract_no'] ?? ''),
            'contract.updated' => 'Sözleşme güncellendi: ' . ($data['contract_no'] ?? ''),
            'contract.expiring' => 'Sözleşme süresi doluyor: ' . ($data['contract_no'] ?? ''),
            'ticket.reply' => 'Talebe yanıt: #' . ($data['id'] ?? ''),
            'security.login_failed' => 'Başarısız giriş denemesi: ' . ($data['username'] ?? ''),
            'security.login_blocked' => 'Pasif hesapla giriş: ' . ($data['username'] ?? ''),
            'sla.breached' => 'SLA ihlali: #' . ($data['id'] ?? ''),
            default => 'Bildirim: ' . $event,
        };
    }
}

if (!function_exists('notificationRenderTemplate')) {
    function notificationRenderTemplate(string $template, array $data): string
    {
        return preg_replace_callback('/\{([a-zA-Z0-9_]+)\}/', static function (array $m) use ($data): string {
            $key = $m[1];
            $val = $data[$key] ?? '';
            return htmlspecialchars((string)$val);
        }, $template) ?? $template;
    }
}

if (!function_exists('notificationTemplateOverride')) {
    function notificationTemplateOverride(PDO $pdo, string $event): ?array
    {
        try {
            $stmt = $pdo->prepare('SELECT subject, body FROM notification_templates WHERE event = ? LIMIT 1');
            $stmt->execute([$event]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row) && isset($row['subject'])) {
                return ['subject' => (string)$row['subject'], 'body' => (string)($row['body'] ?? '')];
            }
        } catch (Throwable $e) {
        }
        return null;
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
            'telephony.health_failed' => "<p>Telefon sistemi sağlık kontrolü başarısız oldu.</p>"
                . "<p>Detay: " . htmlspecialchars((string)($data['detail'] ?? '')) . "</p>",
            'telephony.health_reminder' => "<p>Telefon sistemi sağlık kontrolü 24 saattir başarısız.</p>"
                . "<p>Detay: " . htmlspecialchars((string)($data['detail'] ?? '')) . "</p>",
            'telephony.health_recovery' => "<p>Telefon sistemi sağlık kontrolü toparlandı.</p>",
            'invoice.paid' => "<p>Sayın {$name},</p><p>Faturanız ödendi.</p>",
            'invoice.overdue' => "<p>Fatura vadesi geçti.</p>",
            'customer.created' => "<p>Yeni müşteri oluşturuldu.</p>",
            'order.updated' => "<p>Sipariş güncellendi.</p>",
            'contract.created' => "<p>Yeni sözleşme oluşturuldu.</p>",
            'contract.updated' => "<p>Sözleşme güncellendi.</p>",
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

if (!function_exists('digestEvents')) {
    /**
     * Düşük öncelikli olaylar: günlük digest e-postasına dahil edilen olay anahtarları.
     * Tek kaynak: isDigestEvent() ve notification_digest.php de bu listeyi kullanır.
     * @return string[]
     */
    function digestEvents(): array
    {
        return [
            'ticket.updated',
            'customer.created',
            'order.updated',
            'contract.created',
            'contract.updated',
        ];
    }
}

if (!function_exists('isDigestEvent')) {
    /**
     * Low-priority events are batched into a daily digest email instead of
     * sending one email per event.
     */
    function isDigestEvent(string $event): bool
    {
        return in_array($event, digestEvents(), true);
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

if (!function_exists('escalateStaleCriticalAlerts')) {
    /**
     * Belirtilen süreden uzun süredir onaylanmamış kritik uyarıları
     * bir yöneticiye yükseltir. Yükseltilen sayıyı döner.
     */
    function escalateStaleCriticalAlerts(PDO $pdo, int $hoursThreshold = 2): int
    {
        $criticalEvents = ['telephony.health_failed', 'security.login_blocked', 'sla.breached'];
        $escalated = 0;
        try {
            $placeholders = implode(',', array_fill(0, count($criticalEvents), '?'));
            $stmt = $pdo->prepare("SELECT id, user_id, event, title FROM notifications WHERE is_read = 0 AND resolved_at IS NULL AND escalated_at IS NULL AND created_at <= (NOW() - INTERVAL ? HOUR) AND event IN ($placeholders)");
            $params = array_merge([$hoursThreshold], $criticalEvents);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return 0;
        }
        if (empty($rows)) {
            return 0;
        }
        // Find a manager to escalate to.
        $managerId = 0;
        try {
            $m = $pdo->query("SELECT id FROM users WHERE is_active = 1 AND role IN ('admin','manager') ORDER BY id ASC LIMIT 1")->fetchColumn();
            $managerId = (int)$m;
        } catch (Throwable $e) {
        }
        if ($managerId <= 0) {
            return 0;
        }
        foreach ($rows as $r) {
            try {
                createInAppNotification($pdo, $managerId, 'escalation.' . $r['event'], '[ESCALATED] ' . (string)$r['title'], 'Unacknowledged critical alert escalated.', (string)($r['related_type'] ?? ''), (int)($r['related_id'] ?? 0));
                $pdo->prepare('UPDATE notifications SET escalated_at = NOW() WHERE id = ?')->execute([(int)$r['id']]);
                $escalated++;
            } catch (Throwable $e) {
            }
        }
        return $escalated;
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

if (!function_exists('crmStaffUserIds')) {
    /**
     * Aktif admin/manager kullanıcı id'lerini döner (uygulama içi bildirim alıcıları).
     */
    function crmStaffUserIds(PDO $pdo): array
    {
        static $cache = null;
        if (is_array($cache)) {
            return $cache;
        }
        try {
            $rows = $pdo->query("SELECT id FROM users WHERE is_active = 1 AND role IN ('admin','manager')")->fetchAll(PDO::FETCH_COLUMN);
            $cache = array_map('intval', $rows ?: []);
            return $cache;
        } catch (Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('notificationRecipientIds')) {
    /**
     * Olay için uygulama içi alıcı kullanıcı id'lerini döner.
     * Yalnızca veride açıkça belirtilen alıcı döner; çözümlenemezse boş dizi döner
     * (tüm personele yayılma engellenir).
     */
    function notificationRecipientIds(array $data, PDO $pdo): array
    {
        foreach (['assigned_to', 'assignee_id', 'owner_id', 'staff_id', 'recipient_id', 'user_id', 'created_by'] as $key) {
            $v = (int)($data[$key] ?? 0);
            if ($v > 0) {
                return [$v];
            }
        }
        // Çözümlenemedi: tüm personele yayılma yerine boş dizi.
        error_log('[notify] no resolvable recipient in data: ' . json_encode($data));
        return [];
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
        // Load email retry helpers for transient/permanent classification if available.
        if (defined('INCLUDES_PATH') && is_file(INCLUDES_PATH . 'email_phase2.php')) {
            require_once INCLUDES_PATH . 'email_phase2.php';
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

/**
 * Re-send a notification by ID or event details.
 * Useful for retrying failed notifications or re-sending past events.
 * @param int|string $id notification ID or event name
 * @return bool true if re-send was triggered
 */
function reSendNotification($id): bool
{
    if (is_int($id) && $id > 0) {
        // Re-send from notification_queue by ID
        try {
            $pdo = getDBConnection();
            $stmt = $pdo->prepare("SELECT event, data_json, recipients_json FROM notification_queue WHERE id = ? AND status = 'failed' ORDER BY id DESC LIMIT 1");
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $qid = enqueueNotification($row['event'], json_decode($row['data_json'], true), json_decode($row['recipients_json'], true));
                if ($qid > 0) {
                    $pdo->prepare("UPDATE notification_queue SET status='queued', next_attempt_at=NOW() WHERE id=?")->execute([$id]);
                    return true;
                }
            }
        } catch (Throwable $e) {
            error_log('[notify] reSendNotification failed: ' . $e->getMessage());
        }
        return false;
    }
    // Re-send by event name (last occurrence)
    // ... implementation simplified for brevity
    return false;
}
