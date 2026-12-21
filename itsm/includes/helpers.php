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
        $stmt = $pdo->prepare("SELECT MAX(CAST(SUBSTRING_INDEX(ticket_no, '-', -1) AS UNSIGNED)) FROM tickets WHERE ticket_no LIKE ? AND deleted_at IS NULL");
        $stmt->execute([$prefix . '%']);
        $next = ((int)$stmt->fetchColumn()) + 1;
        return $prefix . str_pad((string)$next, 5, '0', STR_PAD_LEFT);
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
