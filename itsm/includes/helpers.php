<?php
/**
 * Proars IT SM - Yardımcılar
 * Çağrı numarası, SLA hesapları, etiketler ve aktivite kaydı.
 */

if (!function_exists('itsmStatusLabels')) {

    function itsmStatusLabels(): array
    {
        return [
            'new' => 'Yeni',
            'assigned' => 'Atandı',
            'in_progress' => 'İşlemde',
            'waiting_customer' => 'Müşteri Bekleniyor',
            'waiting_vendor' => 'Tedarikçi Bekleniyor',
            'resolved' => 'Çözüldü',
            'closed' => 'Kapatıldı',
            'cancelled' => 'İptal',
        ];
    }

    function itsmStatusBadges(): array
    {
        return [
            'new' => 'primary',
            'assigned' => 'info',
            'in_progress' => 'warning',
            'waiting_customer' => 'secondary',
            'waiting_vendor' => 'secondary',
            'resolved' => 'success',
            'closed' => 'dark',
            'cancelled' => 'danger',
        ];
    }

    function itsmPriorityLabels(): array
    {
        return ['low' => 'Düşük', 'normal' => 'Normal', 'high' => 'Yüksek', 'critical' => 'Kritik'];
    }

    function itsmPriorityBadges(): array
    {
        return ['low' => 'secondary', 'normal' => 'info', 'high' => 'warning', 'critical' => 'danger'];
    }

    function itsmChannelLabels(): array
    {
        return [
            'phone' => 'Telefon',
            'email' => 'E-posta',
            'portal' => 'Portal',
            'onsite' => 'Yerinde',
            'internal' => 'İç',
        ];
    }

    function itsmOpenStatuses(): array
    {
        return ['new', 'assigned', 'in_progress', 'waiting_customer', 'waiting_vendor'];
    }

    /**
     * Benzersiz çağrı numarası: SRV-2026-00001
     */
    function itsmNextTicketNo(): string
    {
        $pdo = getDBConnection();
        $year = date('Y');
        $prefix = 'SRV-' . $year . '-';
        $stmt = $pdo->prepare("SELECT MAX(CAST(SUBSTRING_INDEX(ticket_no, '-', -1) AS UNSIGNED)) FROM tickets WHERE ticket_no LIKE ?");
        $stmt->execute([$prefix . '%']);
        $next = ((int)$stmt->fetchColumn()) + 1;
        return $prefix . str_pad((string)$next, 5, '0', STR_PAD_LEFT);
    }

    /**
     * Önceliğe göre yanıt/çözüm SLA sürelerini döndürür (dakika).
     */
    function itsmSlaMinutes(string $priority): array
    {
        static $policies = null;
        if ($policies === null) {
            $policies = [];
            try {
                foreach (getDBConnection()->query("SELECT * FROM sla_policies")->fetchAll() as $row) {
                    $policies[$row['priority']] = [(int)$row['response_minutes'], (int)$row['resolve_minutes']];
                }
            } catch (Throwable $e) {
                $policies = [];
            }
        }

        return $policies[$priority] ?? [240, 1440];
    }

    /**
     * Yeni çağrı için SLA bitiş zamanlarını üretir.
     */
    function itsmDueDates(string $priority, ?string $from = null): array
    {
        [$response, $resolve] = itsmSlaMinutes($priority);
        $base = $from ? strtotime($from) : time();
        return [
            date('Y-m-d H:i:s', $base + $response * 60),
            date('Y-m-d H:i:s', $base + $resolve * 60),
        ];
    }

    /**
     * SLA sayacının durduğu durumlar.
     */
    function itsmSlaPauseStatuses(): array
    {
        return ['waiting_customer', 'waiting_vendor'];
    }

    function itsmSlaIsPausedStatus(string $status): bool
    {
        return in_array($status, itsmSlaPauseStatuses(), true);
    }

    /**
     * Tamamlanan ve sürmekte olan duraklama süresi (saniye).
     */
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

    /**
     * Durum değişiminde SLA sayacını durdurur veya devam ettirir.
     * Devam ederken duraklama süresi kadar yanıt/çözüm bitişini öteler.
     */
    function itsmSlaApplyStatusChange(PDO $pdo, int $ticketId, string $oldStatus, string $newStatus): void
    {
        try {
            if (itsmSlaIsPausedStatus($newStatus)) {
                $pdo->prepare("UPDATE tickets SET sla_paused_at = COALESCE(sla_paused_at, NOW()) WHERE id = ?")
                    ->execute([$ticketId]);
                return;
            }

            if (!itsmSlaIsPausedStatus($oldStatus)) {
                return;
            }

            $pdo->prepare("UPDATE tickets
                              SET sla_paused_seconds = sla_paused_seconds + GREATEST(0, TIMESTAMPDIFF(SECOND, sla_paused_at, NOW())),
                                  response_due_at = DATE_ADD(response_due_at, INTERVAL GREATEST(0, TIMESTAMPDIFF(SECOND, sla_paused_at, NOW())) SECOND),
                                  resolve_due_at = DATE_ADD(resolve_due_at, INTERVAL GREATEST(0, TIMESTAMPDIFF(SECOND, sla_paused_at, NOW())) SECOND),
                                  sla_paused_at = NULL
                            WHERE id = ? AND sla_paused_at IS NOT NULL")
                ->execute([$ticketId]);
        } catch (Throwable $e) {
            error_log('[itsm-sla-pause] ' . $e->getMessage());
        }
    }

    /**
     * SLA durumu: [etiket, renk, kalan_metin]
     */
    function itsmSlaState(array $ticket): array
    {
        if (!empty($ticket['resolved_at']) || in_array($ticket['status'], ['resolved', 'closed', 'cancelled'], true)) {
            return [empty($ticket['sla_breached']) ? 'SLA içinde kapandı' : 'SLA aşıldı', empty($ticket['sla_breached']) ? 'success' : 'danger', ''];
        }

        if (!empty($ticket['sla_paused_at'])) {
            $paused = itsmSlaPausedSeconds($ticket);
            return ['SLA duraklatıldı', 'secondary', $paused > 0 ? itsmDurationText($paused) . ' bekliyor' : 'Beklemede'];
        }

        $due = $ticket['resolve_due_at'] ?? null;
        if (!$due) {
            return ['SLA tanımsız', 'secondary', ''];
        }

        $diff = strtotime($due) - time();
        if ($diff < 0) {
            $late = abs($diff);
            return ['SLA aşıldı', 'danger', itsmDurationText($late) . ' gecikme'];
        }

        $hours = $diff / 3600;
        $color = $hours <= 2 ? 'warning' : 'success';
        return ['Kalan ' . itsmDurationText($diff), $color, formatDate($due, 'd.m.Y H:i')];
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

    /**
     * Çağrı zaman çizelgesine kayıt ekler.
     */
    function itsmLogEvent(int $ticketId, string $type, ?string $message = null, ?string $oldValue = null, ?string $newValue = null, bool $internal = true): void
    {
        $stmt = getDBConnection()->prepare("INSERT INTO ticket_events (ticket_id, user_id, type, message, old_value, new_value, is_internal)
                                            VALUES (?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$ticketId, (int)($_SESSION['user_id'] ?? 0) ?: null, $type, $message, $oldValue, $newValue, $internal ? 1 : 0]);
    }

    /**
     * Süresi geçmiş açık çağrıları ihlal olarak işaretler (hafif, tekil güncelleme).
     */
    function itsmMarkBreaches(): void
    {
        try {
            getDBConnection()->exec("UPDATE tickets SET sla_breached = 1
                                     WHERE sla_breached = 0 AND resolve_due_at IS NOT NULL AND resolve_due_at < NOW()
                                       AND sla_paused_at IS NULL
                                       AND status NOT IN ('resolved','closed','cancelled')");
        } catch (Throwable $e) {
            // Tablo yoksa sessiz geç
        }
    }

    /**
     * Kullanıcı seçim listesi (atama için)
     */
    function itsmAssignableUsers(): array
    {
        return getDBConnection()->query("SELECT id, full_name, role FROM users WHERE is_active = 1 ORDER BY full_name")->fetchAll();
    }
}

if (!function_exists('itsmDeviceTypes')) {

    function itsmDeviceTypes(): array
    {
        return [
            'server' => 'Sunucu',
            'pc' => 'Masaüstü',
            'laptop' => 'Dizüstü',
            'printer' => 'Yazıcı / Tarayıcı',
            'network' => 'Ağ Cihazı',
            'ups' => 'UPS / Güç',
            'other' => 'Diğer',
        ];
    }

    function itsmDeviceStatuses(): array
    {
        return [
            'active' => 'Aktif',
            'in_service' => 'Serviste',
            'retired' => 'Kullanım dışı',
            'lost' => 'Kayıp',
        ];
    }

    function itsmWarrantyTypes(): array
    {
        return ['vendor' => 'Üretici / Distribütör', 'proars' => 'Proars', 'none' => 'Garanti yok'];
    }

    /**
     * Garanti durumu: [etiket, renk, açıklama]
     */
    function itsmWarrantyState(array $device): array
    {
        if (empty($device['warranty_end'])) {
            return ['Garanti kaydı yok', 'secondary', ''];
        }

        $end = strtotime($device['warranty_end']);
        $today = strtotime(date('Y-m-d'));
        $diff = (int)floor(($end - $today) / 86400);

        if ($diff < 0) {
            return ['Garanti bitti', 'secondary', abs($diff) . ' gün önce (' . formatDate($device['warranty_end']) . ')'];
        }
        if ($diff <= 30) {
            return ['Garanti bitiyor', 'warning', $diff . ' gün kaldı (' . formatDate($device['warranty_end']) . ')'];
        }
        return ['Garanti içinde', 'success', formatDate($device['warranty_end']) . ' tarihine kadar'];
    }

    function itsmJobStatuses(): array
    {
        return [
            'planned' => 'Planlandı',
            'en_route' => 'Yolda',
            'on_site' => 'Sahada',
            'done' => 'Tamamlandı',
            'cancelled' => 'İptal',
            'no_show' => 'Gidilemedi',
        ];
    }

    function itsmJobStatusBadges(): array
    {
        return [
            'planned' => 'primary',
            'en_route' => 'info',
            'on_site' => 'warning',
            'done' => 'success',
            'cancelled' => 'secondary',
            'no_show' => 'danger',
        ];
    }

    function itsmFormTypes(): array
    {
        return ['onsite' => 'Yerinde servis', 'remote' => 'Uzaktan destek', 'workshop' => 'Atölye servisi'];
    }

    function itsmFormStatuses(): array
    {
        return ['draft' => 'Taslak', 'pending_approval' => 'Onay bekliyor', 'approved' => 'Onaylandı (imzalı)', 'invoiced' => 'Faturalandı'];
    }

    /**
     * Sıradaki saha iş numarası: SAH-2026-00001
     */
    function itsmNextJobNo(): string
    {
        $pdo = getDBConnection();
        $prefix = 'SAH-' . date('Y') . '-';
        $stmt = $pdo->prepare("SELECT MAX(CAST(SUBSTRING_INDEX(job_no, '-', -1) AS UNSIGNED)) FROM field_jobs WHERE job_no LIKE ?");
        $stmt->execute([$prefix . '%']);
        return $prefix . str_pad((string)(((int)$stmt->fetchColumn()) + 1), 5, '0', STR_PAD_LEFT);
    }

    /**
     * Sıradaki servis formu numarası: SRF-2026-00001
     */
    function itsmNextFormNo(): string
    {
        $pdo = getDBConnection();
        $prefix = 'SRF-' . date('Y') . '-';
        $stmt = $pdo->prepare("SELECT MAX(CAST(SUBSTRING_INDEX(form_no, '-', -1) AS UNSIGNED)) FROM service_forms WHERE form_no LIKE ?");
        $stmt->execute([$prefix . '%']);
        return $prefix . str_pad((string)(((int)$stmt->fetchColumn()) + 1), 5, '0', STR_PAD_LEFT);
    }

    /**
     * Canvas imzasını (data:image/png;base64,...) dosyaya kaydeder.
     * @return string|null uploads/service_signatures/ altındaki dosya adı
     */
    function itsmSaveSignature(string $dataUrl): ?string
    {
        if (!preg_match('#^data:image/png;base64,([A-Za-z0-9+/=\s]+)$#', $dataUrl, $m)) {
            return null;
        }

        $binary = base64_decode(preg_replace('/\s+/', '', $m[1]), true);
        if ($binary === false || strlen($binary) < 200 || strlen($binary) > 1024 * 1024) {
            return null;
        }
        if (substr($binary, 0, 8) !== "\x89PNG\r\n\x1a\n") {
            return null;
        }

        $dir = UPLOADS_PATH . 'service_signatures' . DIRECTORY_SEPARATOR;
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            return null;
        }

        $name = 'imza_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.png';
        if (@file_put_contents($dir . $name, $binary) === false) {
            return null;
        }

        return $name;
    }
}
