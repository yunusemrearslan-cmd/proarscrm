<?php
/**
 * Proars IT SM - Dinamik SLA ve Öncelik Motoru
 *
 * - Etki (Impact 1-3) x Aciliyet (Urgency 1-3) matrisi öncelik üretir.
 * - SLA süreleri önceliğe göre `sla_policies` tablosundan okunur ve
 *   çalışma saatleri (business hours) üzerinden hesaplanır.
 * - Çalışma saatleri ayarları: itsm_sla_working_days, itsm_sla_working_hours,
 *   itsm_sla_holidays (mevcut eskalasyon ayarlarıyla aynı anahtarlar).
 * - Duraklatan durumlar: waiting_customer, waiting_vendor (üçüncü taraf).
 * - Tüm olaylar `sla_events` tablosuna yazılır; işlemler idempotenttir.
 */

if (!function_exists('itsmMatrixImpactLabels')) {

    function itsmMatrixImpactLabels(): array
    {
        return [1 => 'Düşük', 2 => 'Orta', 3 => 'Yüksek'];
    }

    function itsmMatrixUrgencyLabels(): array
    {
        return [1 => 'Düşük', 2 => 'Orta', 3 => 'Yüksek'];
    }

    /** 3x3 matrisi DB'den okur; [impact][urgency] => priority */
    function itsmPriorityMatrixRaw(): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $default = [
            '3-3' => 'critical', '3-2' => 'high', '3-1' => 'normal',
            '2-3' => 'high', '2-2' => 'normal', '2-1' => 'low',
            '1-3' => 'normal', '1-2' => 'low', '1-1' => 'low',
        ];
        $cache = $default;
        try {
            $matrix = [];
            foreach (getDBConnection()->query("SELECT impact, urgency, priority FROM itsm_priority_matrix")->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $matrix[((int)$row['impact']) . '-' . ((int)$row['urgency'])] = $row['priority'];
            }
            if (count($matrix) >= 9) {
                $cache = $matrix;
            }
        } catch (Throwable $e) {
            // Tablo yoksa varsayılan matris
        }
        return $cache;
    }

    function itsmMatrixPriority(int $impact, int $urgency): string
    {
        $impact = max(1, min(3, $impact));
        $urgency = max(1, min(3, $urgency));
        $matrix = itsmPriorityMatrixRaw();
        return $matrix[$impact . '-' . $urgency] ?? 'normal';
    }

    /** Çalışma saatleri ayarları */
    function itsmSlaWorkHours(): array
    {
        $days = array_values(array_filter(array_map('intval', explode(',', (string)getSetting('itsm_sla_working_days', '1,2,3,4,5'))), static fn($d) => $d >= 1 && $d <= 7));
        if (!$days) {
            $days = [1, 2, 3, 4, 5];
        }
        $hoursRaw = (string)getSetting('itsm_sla_working_hours', '09:00-17:00');
        $parts = array_map('trim', explode('-', $hoursRaw, 2));
        $start = $parts[0] ?? '';
        $end = $parts[1] ?? '';
        $validTime = '/^(?:[01]\d|2[0-3]):[0-5]\d$/';
        if (!preg_match($validTime, $start) || !preg_match($validTime, $end) || $end <= $start) {
            $start = '09:00';
            $end = '17:00';
        }
        $holidays = array_values(array_filter(array_map('trim', explode(',', (string)getSetting('itsm_sla_holidays', '')))));
        return ['days' => $days, 'start' => $start, 'end' => $end, 'holidays' => $holidays];
    }

    /**
     * Başlangıç zamanına iş dakikaları ekler. Başlangıç iş saati dışındaysa
     * sayaç bir sonraki iş saati başlangıcından itibaren işler.
     */
    function itsmSlaAddBusinessMinutes(int $startTs, int $minutes): int
    {
        if ($minutes <= 0) {
            return $startTs;
        }
        $wh = itsmSlaWorkHours();
        [$sh, $sm] = array_map('intval', explode(':', $wh['start']));
        [$eh, $em] = array_map('intval', explode(':', $wh['end']));
        $dayStartSec = $sh * 3600 + $sm * 60;
        $dayEndSec = $eh * 3600 + $em * 60;

        $remaining = $minutes * 60;
        $day = strtotime(date('Y-m-d', $startTs) . ' 00:00:00');
        $cursor = $startTs;
        $guard = 0;
        while ($remaining > 0 && $guard < 400) {
            $guard++;
            $isWorkDay = in_array((int)date('N', $day), $wh['days'], true) && !in_array(date('Y-m-d', $day), $wh['holidays'], true);
            if (!$isWorkDay) {
                $day += 86400;
                $cursor = $day;
                continue;
            }
            $bStart = $day + $dayStartSec;
            $bEnd = $day + $dayEndSec;
            if ($cursor < $bStart) {
                $cursor = $bStart;
            }
            if ($cursor >= $bEnd) {
                $day += 86400;
                $cursor = $day;
                continue;
            }
            $available = $bEnd - $cursor;
            if ($remaining <= $available) {
                $cursor += $remaining;
                $remaining = 0;
                break;
            }
            $remaining -= $available;
            $day += 86400;
            $cursor = $day;
        }
        return $cursor;
    }

    /** Öncelik için SLA politikası: [response_minutes, resolve_minutes] */
    function itsmSlaPolicy(string $priority): array
    {
        static $cache = null;
        if ($cache === null) {
            $cache = [];
            try {
                foreach (getDBConnection()->query("SELECT priority, response_minutes, resolve_minutes FROM sla_policies")->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $cache[$row['priority']] = [max(1, (int)$row['response_minutes']), max(1, (int)$row['resolve_minutes'])];
                }
            } catch (Throwable $e) {
                $cache = [];
            }
        }
        return $cache[$priority] ?? [240, 1440];
    }

    /** Öncelik ve başlangıç zamanına göre iş saatlerine uygun SLA bitişleri döndürür. */
    function itsmSlaComputeDue(string $priority, int $startTs): array
    {
        [$responseMin, $resolveMin] = itsmSlaPolicy($priority);
        return [
            date('Y-m-d H:i:s', itsmSlaAddBusinessMinutes($startTs, $responseMin)),
            date('Y-m-d H:i:s', itsmSlaAddBusinessMinutes($startTs, $resolveMin)),
        ];
    }

    /** Tamamlanan ve sürmekte olan duraklama süresi (saniye). */
    function itsmSlaPausedSeconds(array $ticket, ?int $now = null): int
    {
        $paused = max(0, (int)($ticket['sla_paused_seconds'] ?? 0));
        $pausedAt = $ticket['sla_paused_at'] ?? null;
        if ($pausedAt) {
            $start = strtotime((string)$pausedAt);
            if ($start !== false) {
                $paused += max(0, ($now ?? time()) - $start);
            }
        }

        return $paused;
    }

    function itsmDurationText(int $seconds): string
    {
        $minutes = (int)round($seconds / 60);
        if ($minutes < 60) {
            return $minutes . ' dk';
        }
        $hours = intdiv($minutes, 60);
        if ($hours < 24) {
            return $hours . ' sa';
        }
        return intdiv($hours, 24) . ' gün ' . ($hours % 24) . ' sa';
    }

    /** SLA süresi yaklaşan (uyarı eşiği aşılan) açık çağrıları tespit eder ve uyarı e-postası gönderir. */
    function itsmMarkSlaWarnings(): void
    {
        $pdo = getDBConnection();
        $warnPct = max(1, min(99, (int)getSetting('itsm_sla_warn_pct', '80')));
        // Uyarı eşiğini aşan ama henüz ihlal olmayan ticket'ları bul
        $warnStmt = $pdo->prepare("SELECT t.id, u.email AS assignee_email, mgr.email AS manager_email
            FROM tickets t
            LEFT JOIN users u ON u.id = t.assigned_user_id
            LEFT JOIN users mgr ON mgr.id = u.manager_id
            WHERE t.sla_warned_at IS NULL
              AND t.sla_breached = 0
              AND t.resolve_due_at IS NOT NULL
              AND t.resolve_due_at > NOW()
              AND t.sla_paused_at IS NULL
              AND t.status NOT IN ('resolved','closed','cancelled')");
        $warnStmt->execute();
        $candidates = $warnStmt->fetchAll(PDO::FETCH_ASSOC);

        $toWarn = [];
        foreach ($candidates as $ticket) {
            // SLA süresinin yüzde kaçının geçtiğini hesapla
            $st = $pdo->prepare("SELECT created_at, resolve_due_at FROM tickets WHERE id = ?");
            $st->execute([$ticket['id']]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) continue;
            $created = !empty($row['created_at']) ? strtotime((string)$row['created_at']) : time();
            $due = strtotime((string)$row['resolve_due_at']);
            $now = time();
            $total = max(1, $due - $created);
            $elapsedPct = (($now - $created) / $total) * 100;
            // Uyarı eşiğini aştıysa veya 2 saat içinde bitiyorsa uyarı gönder
            $diff = $due - $now;
            if ($elapsedPct >= $warnPct || $diff <= 7200) {
                $toWarn[] = $ticket;
            }
        }

        foreach ($toWarn as $ticket) {
            // sla_warned_at işaretle (bir kez uyarı)
            $pdo->prepare("UPDATE tickets SET sla_warned_at = NOW() WHERE id = ? AND sla_warned_at IS NULL")
                ->execute([$ticket['id']]);
            // E-postaları kuyruğa al (zamanlanmış işçici tarafından gönderilecek)
            if (!empty($ticket['assignee_email'])) {
                itsmQueueSLAWarning($pdo, $ticket['id'], 'assignee', $ticket['assignee_email']);
            }
            if (!empty($ticket['manager_email'])) {
                itsmQueueSLAWarning($pdo, $ticket['id'], 'manager', $ticket['manager_email']);
            }
        }
    }

    /** SLA süresi yaklaşan uyarı e-postası gönderir. */
    function itsmSendSLAWarning(PDO $pdo, int $ticketId, string $audience, string $email): void
    {
        if (!function_exists('sendMailWithSettings')) {
            require_once CRM_PATH . 'includes' . DIRECTORY_SEPARATOR . 'mailer.php';
        }
        if (!function_exists('itsmLogEvent')) {
            require_once ITSM_PATH . 'includes' . DIRECTORY_SEPARATOR . 'ticket_notifications.php';
        }
        $ticket = itsmTicketNotificationLoad($pdo, $ticketId);
        if (!$ticket) {
            return;
        }
        $priorityLabels = itsmPriorityLabels();
        $priority = $priorityLabels[$ticket['priority']] ?? (string)$ticket['priority'];
        $statusLabels = itsmStatusLabels();
        $status = $statusLabels[$ticket['status']] ?? (string)$ticket['status'];
        $url = ITSM_URL . 'ticket.php?id=' . (int)$ticket['id'];
        $subject = '[' . $ticket['ticket_no'] . '] SLA Süresi Yaklaşıyor - ' . $ticket['subject'];
        $plain = "SLA süresi yaklaşıyor: " . $ticket['ticket_no'] . " (" . $ticket['subject'] . ")\n\n";
        $plain .= 'Öncelik: ' . $priority . "\n";
        $plain .= 'Durum: ' . $status . "\n";
        $plain .= 'Çözüm SLA tarihi: ' . ($ticket['resolve_due_at'] ? formatDate($ticket['resolve_due_at'], 'd.m.Y H:i') : 'Bilinmiyor') . "\n";
        $plain .= 'Çağrıyı kontrol et: ' . $url . "\n\n";
        $html = '<p><strong>SLA süresi yaklaşıyor</strong></p>'
            . '<p><strong>Çağrı:</strong> ' . $ticket['ticket_no'] . ' - ' . $ticket['subject'] . '</p>'
            . '<p><strong>Öncelik:</strong> ' . $priority . '</p>'
            . '<p><strong>Durum:</strong> ' . $status . '</p>'
            . '<p><strong>Çözüm SLA tarihi:</strong> ' . ($ticket['resolve_due_at'] ? formatDate($ticket['resolve_due_at'], 'd.m.Y H:i') : 'Bilinmiyor') . '</p>'
            . '<p><a href="' . $url . '">Çağrıyı aç</a></p>'
            . '<p style="color:#777;font-size:12px;">Bu e-posta otomatik gönderilmiştir.</p>';
        $sent = sendMailWithSettings($pdo, [
            'to'           => $email,
            'subject'      => $subject,
            'body'         => $html,
            'alt_body'     => $plain,
            'context'      => 'itsm',
            'related_type' => 'ticket',
            'related_id'   => $ticketId,
            'user_id'      => 0,
        ]);
        $label = $audience === 'assignee' ? 'Atanan' : 'Yönetici';
        $log = $label . ' SLA uyarı e-postası ' . ($sent ? 'gönderildi' : 'gönderilemedi') . ' (' . $email . ')';
        if (!$sent && mailLastError() !== '') {
            $log .= ': ' . mailLastError();
        }
        itsmLogEvent($ticketId, 'mail', $log);
    }

    /** SLA yaklaşan uyarı e-postasını mail_outbox'a kuyruğa alır (gönderim zamanlanmış işçici ile yapılır). */
    function itsmQueueSLAWarning(PDO $pdo, int $ticketId, string $audience, string $email): void
    {
        if (!function_exists('itsmTicketNotificationLoad')) {
            require_once ITSM_PATH . 'includes' . DIRECTORY_SEPARATOR . 'ticket_notifications.php';
        }
        $ticket = itsmTicketNotificationLoad($pdo, $ticketId);
        if (!$ticket) {
            return;
        }
        $priorityLabels = itsmPriorityLabels();
        $priority = $priorityLabels[$ticket['priority']] ?? (string)$ticket['priority'];
        $statusLabels = itsmStatusLabels();
        $status = $statusLabels[$ticket['status']] ?? (string)$ticket['status'];
        $url = ITSM_URL . 'ticket.php?id=' . (int)$ticket['id'];
        $subject = '[' . $ticket['ticket_no'] . '] SLA Süresi Yaklaşıyor - ' . $ticket['subject'];
        $plain = "SLA süresi yaklaşıyor: " . $ticket['ticket_no'] . " (" . $ticket['subject'] . ")\n\n";
        $plain .= 'Öncelik: ' . $priority . "\n";
        $plain .= 'Durum: ' . $status . "\n";
        $plain .= 'Çözüm SLA tarihi: ' . ($ticket['resolve_due_at'] ? formatDate($ticket['resolve_due_at'], 'd.m.Y H:i') : 'Bilinmiyor') . "\n";
        $plain .= 'Çağrıyı kontrol et: ' . $url . "\n\n";
        $html = '<p><strong>SLA süresi yaklaşıyor</strong></p>'
            . '<p><strong>Çağrı:</strong> ' . $ticket['ticket_no'] . ' - ' . $ticket['subject'] . '</p>'
            . '<p><strong>Öncelik:</strong> ' . $priority . '</p>'
            . '<p><strong>Durum:</strong> ' . $status . '</p>'
            . '<p><strong>Çözüm SLA tarihi:</strong> ' . ($ticket['resolve_due_at'] ? formatDate($ticket['resolve_due_at'], 'd.m.Y H:i') : 'Bilinmiyor') . '</p>'
            . '<p><a href="' . $url . '">Çağrıyı aç</a></p>'
            . '<p style="color:#777;font-size:12px;">Bu e-posta otomatik gönderilmiştir.</p>';

        try {
            $pdo->prepare("INSERT INTO mail_outbox (to_emails, subject, body, status, context, related_type, related_id, user_id, created_at) VALUES (?, ?, ?, 'queued', 'itsm', 'ticket', ?, 0, NOW())")
                ->execute([$email, $subject, $html, $ticketId]);
        } catch (Throwable $e) {
            error_log('[itsmQueueSLAWarning] Queue insert error: ' . $e->getMessage());
        }

        $label = $audience === 'assignee' ? 'Atanan' : 'Yönetici';
        try {
            itsmLogEvent($ticketId, 'mail', $label . ' SLA uyarı e-postası kuyruğa alındı (' . $email . ')');
        } catch (Throwable $e) {
            // Log error is non-critical
        }
    }

    /** Süresi geçmiş açık çağrıları ihlal olarak işaretler. */
    function itsmMarkBreaches(): void
    {
        $pdo = getDBConnection();
        // Breached ticketteleri önceden bul (UPDATE öncesi) - notification için
        $breachedStmt = $pdo->prepare("SELECT t.id, u.email AS assignee_email, mgr.email AS manager_email
            FROM tickets t
            LEFT JOIN users u ON u.id = t.assigned_user_id
            LEFT JOIN users mgr ON mgr.id = u.manager_id
            WHERE t.sla_breached = 0 AND t.resolve_due_at IS NOT NULL AND t.resolve_due_at < NOW()
              AND t.sla_paused_at IS NULL AND t.status NOT IN ('resolved','closed','cancelled')");
        $breachedStmt->execute();
        $breachedTickets = $breachedStmt->fetchAll(PDO::FETCH_ASSOC);

        // Ticketteleri ihlalı olarak işaretle (e-posta göndermeden önce, bloke olmasın)
        try {
            if ($breachedTickets) {
                $ids = implode(',', array_map('intval', array_column($breachedTickets, 'id')));
                $pdo->exec("UPDATE tickets SET sla_breached = 1, sla_breached_at = NOW() WHERE id IN ($ids)");
            }
        } catch (Throwable $e) {
            // Tablo yoksa sessiz geç
        }

        // E-postaları kuyruğa al (zamanlanmış işçici tarafından gönderilecek)
        foreach ($breachedTickets as $ticket) {
            // Atanan kullanıcıya bildirim kuyruğa al
            if (!empty($ticket['assignee_email'])) {
                itsmQueueSLAAlert($pdo, $ticket['id'], 'assignee', $ticket['assignee_email']);
            }
            // Yöneticisine bildirim kuyruğa al (varsa)
            if (!empty($ticket['manager_email'])) {
                itsmQueueSLAAlert($pdo, $ticket['id'], 'manager', $ticket['manager_email']);
            }
        }
    }

    /** SLA ihlali e-postasını mail_outbox'a kuyruğa alır (gönderim zamanlanmış işçici ile yapılır). */
    function itsmQueueSLAAlert(PDO $pdo, int $ticketId, string $audience, string $email): void
    {
        if (!function_exists('itsmTicketNotificationLoad')) {
            require_once ITSM_PATH . 'includes' . DIRECTORY_SEPARATOR . 'ticket_notifications.php';
        }
        $ticket = itsmTicketNotificationLoad($pdo, $ticketId);
        if (!$ticket) {
            return;
        }
        $priorityLabels = itsmPriorityLabels();
        $priority = $priorityLabels[$ticket['priority']] ?? (string)$ticket['priority'];
        $statusLabels = itsmStatusLabels();
        $status = $statusLabels[$ticket['status']] ?? (string)$ticket['status'];
        $url = ITSM_URL . 'ticket.php?id=' . (int)$ticket['id'];
        $subject = '[' . $ticket['ticket_no'] . '] SLA SURESİ AŞILDI - ' . $ticket['subject'];
        $plain = "SLA süresi aşıldı: " . $ticket['ticket_no'] . " (" . $ticket['subject'] . ")\n\n";
        $plain .= 'Öncelik: ' . $priority . "\n";
        $plain .= 'Durum: ' . $status . "\n";
        $plain .= 'Çözüm SLA tarihi: ' . ($ticket['resolve_due_at'] ? formatDate($ticket['resolve_due_at'], 'd.m.Y H:i') : 'Bilinmiyor') . "\n";
        $plain .= 'Çağrıyı kontrol et: ' . $url . "\n\n";
        $html = '<p><strong>SLA süresi aşıldı</strong></p>'
            . '<p><strong>Çağrı:</strong> ' . $ticket['ticket_no'] . ' - ' . $ticket['subject'] . '</p>'
            . '<p><strong>Öncelik:</strong> ' . $priority . '</p>'
            . '<p><strong>Durum:</strong> ' . $status . '</p>'
            . '<p><strong>Çözüm SLA tarihi:</strong> ' . ($ticket['resolve_due_at'] ? formatDate($ticket['resolve_due_at'], 'd.m.Y H:i') : 'Bilinmiyor') . '</p>'
            . '<p><a href="' . $url . '">Çağrıyı aç</a></p>'
            . '<p style="color:#777;font-size:12px;">Bu e-posta otomatik gönderilmiştir.</p>';

        try {
            $pdo->prepare("INSERT INTO mail_outbox (to_emails, subject, body, status, context, related_type, related_id, user_id, created_at) VALUES (?, ?, ?, 'queued', 'itsm', 'ticket', ?, 0, NOW())")
                ->execute([$email, $subject, $html, $ticketId]);
        } catch (Throwable $e) {
            error_log('[itsmQueueSLAAlert] Queue insert error: ' . $e->getMessage());
        }

        $label = $audience === 'assignee' ? 'Atanan' : 'Yönetici';
        try {
            itsmLogEvent($ticketId, 'mail', $label . ' SLA ihlal e-postası kuyruğa alındı (' . $email . ')');
        } catch (Throwable $e) {
            // Log error is non-critical
        }
    }

    /** SLA ihlali uyarısı e-postası gönderir (atanan ve yönetici için). */
    function itsmSendSLAAlert(PDO $pdo, int $ticketId, string $audience, string $email): void
    {
        if (!function_exists('sendMailWithSettings')) {
            require_once CRM_PATH . 'includes' . DIRECTORY_SEPARATOR . 'mailer.php';
        }
        if (!function_exists('itsmLogEvent')) {
            require_once ITSM_PATH . 'includes' . DIRECTORY_SEPARATOR . 'ticket_notifications.php';
        }
        // Tickettan bilgi yükle
        $ticket = itsmTicketNotificationLoad($pdo, $ticketId);
        if (!$ticket) {
            return;
        }
        $priorityLabels = itsmPriorityLabels();
        $priority = $priorityLabels[$ticket['priority']] ?? (string)$ticket['priority'];
        $statusLabels = itsmStatusLabels();
        $status = $statusLabels[$ticket['status']] ?? (string)$ticket['status'];
        $url = ITSM_URL . 'ticket.php?id=' . (int)$ticket['id'];
        $subject = '[' . $ticket['ticket_no'] . '] SLA SURESİ AŞILDI - ' . $ticket['subject'];
        $plain = "SLA süresi aşıldı: " . $ticket['ticket_no'] . " (" . $ticket['subject'] . ")\n\n";
        $plain .= 'Öncelik: ' . $priority . "\n";
        $plain .= 'Durum: ' . $status . "\n";
        $plain .= 'Çözüm SLA tarihi: ' . ($ticket['resolve_due_at'] ? formatDate($ticket['resolve_due_at'], 'd.m.Y H:i') : 'Bilinmiyor') . "\n";
        $plain .= 'Çağrıyı kontrol et: ' . $url . "\n\n";
        $html = '<p><strong>SLA süresi aşıldı</strong></p>'
            . '<p><strong>Çağrı:</strong> ' . $ticket['ticket_no'] . ' - ' . $ticket['subject'] . '</p>'
            . '<p><strong>Öncelik:</strong> ' . $priority . '</p>'
            . '<p><strong>Durum:</strong> ' . $status . '</p>'
            . '<p><strong>Çözüm SLA tarihi:</strong> ' . ($ticket['resolve_due_at'] ? formatDate($ticket['resolve_due_at'], 'd.m.Y H:i') : 'Bilinmiyor') . '</p>'
            . '<p><a href="' . $url . '">Çağrıyı aç</a></p>'
            . '<p style="color:#777;font-size:12px;">Bu e-posta otomatik gönderilmiştir.</p>';
        $sent = sendMailWithSettings($pdo, [
            'to'           => $email,
            'subject'      => $subject,
            'body'         => $html,
            'alt_body'     => $plain,
            'context'      => 'itsm',
            'related_type' => 'ticket',
            'related_id'   => $ticketId,
            'user_id'      => 0,
        ]);
        $label = $audience === 'assignee' ? 'Atanan' : 'Yönetici';
        $log = $label . ' SLA uyarısı ' . ($sent ? 'gönderildi' : 'gönderilemedi') . ' (' . $email . ')';
        if (!$sent && mailLastError() !== '') {
            $log .= ': ' . mailLastError();
        }
        itsmLogEvent($ticketId, 'mail', $log);
    }

    /** sla_events günlüğü (aynı olayı tekrar yazmaz). */
    function itsmSlaLogEvent(PDO $pdo, int $ticketId, string $eventType, ?string $detail = null): void
    {
        try {
            $st = $pdo->prepare("SELECT id FROM sla_events WHERE ticket_id = ? AND event_type = ? AND COALESCE(detail, '') = ? LIMIT 1");
            $st->execute([$ticketId, $eventType, (string)$detail]);
            if ($st->fetchColumn()) {
                return;
            }
            $pdo->prepare("INSERT INTO sla_events (ticket_id, event_type, detail) VALUES (?, ?, ?)")
                ->execute([$ticketId, $eventType, $detail]);
        } catch (Throwable $e) {
            error_log('[itsm-sla-event] ' . $e->getMessage());
        }
    }

    /**
     * Durum değişiminde SLA sayacını duraklatır/devam ettirir; biten çağrıda açık duraklamayı kapatır.
     */
    function itsmSlaHandleStatusChange(PDO $pdo, int $ticketId, string $oldStatus, string $newStatus): void
    {
        try {
            $st = $pdo->prepare("SELECT id, sla_paused_at, sla_paused_seconds, response_due_at, resolve_due_at FROM tickets WHERE id = ?");
            $st->execute([$ticketId]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return;
            }
            $pauseStatuses = ['waiting_customer', 'waiting_vendor'];
            $wasPaused = !empty($row['sla_paused_at']);

            if (in_array($newStatus, $pauseStatuses, true) && !$wasPaused) {
                $pdo->prepare("UPDATE tickets SET sla_paused_at = NOW() WHERE id = ? AND sla_paused_at IS NULL")->execute([$ticketId]);
                itsmSlaLogEvent($pdo, $ticketId, 'paused', $newStatus);
                return;
            }

            if ($wasPaused && !in_array($newStatus, $pauseStatuses, true)) {
                $pausedSec = max(0, itsmSlaPausedSeconds($row) - (int)($row['sla_paused_seconds'] ?? 0));
                $pdo->prepare("UPDATE tickets
                                  SET sla_paused_seconds = sla_paused_seconds + ?,
                                      response_due_at = DATE_ADD(response_due_at, INTERVAL ? SECOND),
                                      resolve_due_at = DATE_ADD(resolve_due_at, INTERVAL ? SECOND),
                                      sla_paused_at = NULL
                                WHERE id = ? AND sla_paused_at IS NOT NULL")
                    ->execute([$pausedSec, $pausedSec, $pausedSec, $ticketId]);
                itsmSlaLogEvent($pdo, $ticketId, 'resumed', $oldStatus . '→' . $newStatus . ' (+' . $pausedSec . 'sn)');
            }
        } catch (Throwable $e) {
            error_log('[itsm-sla-pause] ' . $e->getMessage());
        }
    }

    /**
     * SLA durumu: [etiket, bootstrap renk, alt metin, durum kodu]
     * durum kodu: on_time | approaching | breached | paused | closed
     */
    function itsmSlaStateV2(array $ticket, ?int $now = null): array
    {
        $now = $now ?? time();
        $status = (string)($ticket['status'] ?? '');
        $isClosed = !empty($ticket['resolved_at']) || in_array($status, ['resolved', 'closed', 'cancelled'], true);
        if ($isClosed) {
            if (!empty($ticket['sla_breached']) || !empty($ticket['sla_response_breached'])) {
                return ['SLA ihlali ile kapandı', 'danger', '', 'breached'];
            }
            return ['SLA içinde kapandı', 'success', '', 'closed'];
        }
        if (!empty($ticket['sla_paused_at'])) {
            $paused = itsmSlaPausedSeconds($ticket, $now);
            return ['SLA duraklatıldı', 'secondary', $paused > 0 ? itsmDurationText($paused) . ' bekliyor' : 'Beklemede', 'paused'];
        }
        $due = $ticket['resolve_due_at'] ?? null;
        if (!$due) {
            return ['SLA tanımsız', 'secondary', '', 'none'];
        }
        $diff = strtotime((string)$due) - $now;
        if ($diff < 0) {
            return ['SLA ihlal edildi', 'danger', itsmDurationText(abs($diff)) . ' gecikme', 'breached'];
        }
        static $warnPct = null;
        if ($warnPct === null) {
            $warnPct = max(1, min(99, (int)getSetting('itsm_sla_warn_pct', '80')));
        }
        $created = !empty($ticket['created_at']) ? strtotime((string)$ticket['created_at']) : $now;
        $total = max(1, strtotime((string)$due) - $created);
        $elapsedPct = (($now - $created) / $total) * 100;
        if (!empty($ticket['sla_warned_at']) || $elapsedPct >= $warnPct || $diff <= 7200) {
            return ['SLA yaklaşıyor', 'warning', 'Kalan ' . itsmDurationText($diff) . ' · ' . formatDate((string)$due, 'd.m.Y H:i'), 'approaching'];
        }
        return ['SLA zamanında', 'success', 'Kalan ' . itsmDurationText($diff) . ' · ' . formatDate((string)$due, 'd.m.Y H:i'), 'on_time'];
    }
}
