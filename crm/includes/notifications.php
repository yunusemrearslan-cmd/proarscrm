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
        if (isQuietHours() && $event !== 'telephony.health_failed') {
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

        // Web Push to subscribed staff (best-effort, non-blocking).
        // Only for direct calls (dedup=true); queue processing (dedup=false) skips this
        // to avoid duplicate pushes for deferred notifications.
        if ($dedup) {
            // High-frequency events: skip push to avoid spam.
            $highFreq = ['ticket.updated', 'security.login_failed', 'telephony.health_reminder'];
            if (!in_array($event, $highFreq, true) && !empty($recipientIds)) {
                try {
                    static $subscriberCache = [];
                    $cacheKey = implode(',', $recipientIds);
                    if (!array_key_exists($cacheKey, $subscriberCache)) {
                        $subscriberCache[$cacheKey] = !empty(pushSubscriptionsForUsers($recipientIds));
                    }
                    if ($subscriberCache[$cacheKey]) {
                        sendPushNotification($subject, strip_tags(notificationBody($event, $data, '')), $recipientIds, $data);
                    }
                } catch (Throwable $e) {
                    error_log('[push] ' . $e->getMessage());
                }
            }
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
                if ($ok) {
                    $sent++;
                } else {
                    $failed++;
                }
            } catch (Throwable $e) {
                error_log('[notify] ' . $event . ' mail failed: ' . $e->getMessage());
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
            'telephony.health_failed' => 'Telefon sistemi sağlık kontrolü başarısız',
            'telephony.health_reminder' => 'Telefon sistemi sağlık hatırlatması (24 saat)',
            'telephony.health_recovery' => 'Telefon sistemi sağlık kontrolü toparlandı',
            'invoice.paid' => 'Fatura ödendi: ' . ($data['invoice_no'] ?? ''),
            'customer.created' => 'Yeni müşteri: ' . ($data['name'] ?? ''),
            'order.updated' => 'Sipariş güncellendi: ' . ($data['order_no'] ?? ''),
            'contract.created' => 'Yeni sözleşme: ' . ($data['contract_no'] ?? ''),
            'contract.updated' => 'Sözleşme güncellendi: ' . ($data['contract_no'] ?? ''),
            'ticket.reply' => 'Talebe yanıt: #' . ($data['id'] ?? ''),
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
                        $body = str_replace(['{name}', '{id}', '{status}', '{detail}'], [
                htmlspecialchars($recipientName),
                (int)($data['id'] ?? 0),
                htmlspecialchars((string)($data['status'] ?? '')),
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
            'ticket.reply' => "<p>Talebinize yanıt geldi.</p>",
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
     * Olay için uygulama içi / push alıcı kullanıcı id'lerini döner.
     * Varsayılan: tüm aktif admin/manager. Olaya özel yönlendirme burada tanımlanır.
     */
    function notificationRecipientIds(string $event, array $data, PDO $pdo): array
    {
        $ids = [];
        $ticketEvents = ['ticket.created', 'ticket.updated', 'ticket.reply'];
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


if (!function_exists('vapidKeys')) {
    function vapidKeys(): array
    {
        $pub = '';
        $privEncrypted = '';
        try {
            if (function_exists('getSettings')) {
                $s = getSettings();
                $g = $s['push'] ?? $s['notifications'] ?? [];
                $pub = (string)($g['vapid_public_key'] ?? '');
                $privEncrypted = (string)($g['vapid_private_key'] ?? '');
            }
        } catch (Throwable $e) {
        }
        $priv = $privEncrypted !== '' ? secretDecrypt($privEncrypted) : '';
        if ($pub === '' || $priv === '') {
            try {
                // Generate using openssl CLI (PHP openssl_pkey_new fails on this env).
                $tmpFile = sys_get_temp_dir() . '/vapid_' . uniqid() . '.pem';
                $cmd = 'openssl ecparam -name prime256v1 -genkey -noout -out ' . escapeshellarg($tmpFile) . ' 2>&1';
                exec($cmd, $out, $rc);
                $pem = '';
                if ($rc === 0 && is_file($tmpFile)) {
                    $pem = (string)file_get_contents($tmpFile);
                    @unlink($tmpFile);
                }
                if ($pem !== '') {
                    $key = openssl_pkey_get_private($pem);
                    if ($key !== false) {
                        $details = openssl_pkey_get_details($key);
                        $x = $details['ec']['x'];
                        $y = $details['ec']['y'];
                        $d = $details['ec']['d'];
                        $pub = rtrim(strtr(base64_encode("\x04" . $x . $y), '+/', '-_'), '=');
                        $priv = rtrim(strtr(base64_encode($d), '+/', '-_'), '=');
                        if (function_exists('updateSetting')) {
                            updateSetting('vapid_public_key', $pub, 'push');
                            updateSetting('vapid_private_key', secretEncrypt($priv), 'push');
                        }
                    }
                }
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

