<?php
/**
 * Proars CRM - Aktivite durum ve tip yardımcıları
 *
 * Tek kaynak: activities.status enum('pending','completed','cancelled')
 * ve activity_type enum('call','meeting','email','note','follow_up','reminder').
 * Liste, form ve kaydetme sayfaları bu etiketleri buradan okur.
 */

if (!function_exists('activityStatusLabels')) {

    function activityStatusLabels(): array
    {
        return [
            'pending'   => 'Beklemede',
            'completed' => 'Tamamlandı',
            'cancelled' => 'İptal',
        ];
    }

    function activityStatusBadges(): array
    {
        return [
            'pending'   => 'warning text-dark',
            'completed' => 'success',
            'cancelled' => 'secondary',
        ];
    }

    function activityStatusLabel(?string $status): string
    {
        return activityStatusLabels()[$status ?? ''] ?? ($status ?: '-');
    }

    function activityStatusBadge(?string $status): string
    {
        return activityStatusBadges()[$status ?? ''] ?? 'secondary';
    }

    function activityTypeLabels(): array
    {
        return [
            'call'      => 'Arama',
            'meeting'   => 'Toplantı',
            'email'     => 'E-posta',
            'note'      => 'Not',
            'follow_up' => 'Takip',
            'reminder'  => 'Hatırlatma',
        ];
    }

    function activityTypeLabel(?string $type): string
    {
        return activityTypeLabels()[$type ?? ''] ?? ($type ?: '-');
    }
}

if (!function_exists('activityTypes')) {

    function activityTypes(): array
    {
        return [
            'call',
            'meeting',
            'email',
            'note',
            'follow_up',
            'reminder',
        ];
    }
}

if (!function_exists('activityLinkedTypes')) {

    function activityLinkedTypes(): array
    {
        return [
            'quote',
            'order',
            'customer',
            'product',
            'purchase_order',
            'manual',
        ];
    }

    function activityLinkedTypeLabels(): array
    {
        return [
            'quote'          => 'Teklif',
            'order'          => 'Sipariş',
            'customer'       => 'Müşteri',
            'product'        => 'Ürün',
            'purchase_order' => 'Satın Alma Siparişi',
            'manual'         => 'Manuel',
        ];
    }

    function activityLinkedTypeLabel(?string $type): string
    {
        return activityLinkedTypeLabels()[$type ?? ''] ?? ($type ?: '-');
    }
}

if (!function_exists('activityNormalizeTime')) {

    /**
     * "HH:MM" (veya "HH:MM:SS") saatini "HH:MM:SS" biçimine çevirir.
     * Boş değer null, geçersiz değer false döner.
     */
    function activityNormalizeTime(?string $value): string|false|null
    {
        $value = trim((string)$value);
        if ($value === '') {
            return null;
        }
        if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/', $value, $m)) {
            return false;
        }
        return $m[1] . ':' . $m[2] . ':00';
    }
}

if (!function_exists('activityNextNumber')) {

    /** Bir sonraki aktivite numarasını üretir (ACT-YYYY-000001). */
    function activityNextNumber(PDO $pdo): string
    {
        $nextId = (int)$pdo->query('SELECT COALESCE(MAX(id), 0) + 1 FROM activities')->fetchColumn();
        return 'ACT-' . date('Y') . '-' . str_pad((string)$nextId, 6, '0', STR_PAD_LEFT);
    }
}

if (!function_exists('formatActivityDuration')) {

    /** İki tarih/saat arasındaki süreyi okunur biçimde döndürür. */
    function formatActivityDuration(?string $start, ?string $end): string
    {
        if (!$start || !$end) {
            return '—';
        }

        $seconds = strtotime($end) - strtotime($start);
        if ($seconds < 0) {
            return '—';
        }

        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        if ($days > 0) {
            return $days . ' gün ' . $hours . ' saat';
        }
        if ($hours > 0) {
            return $hours . ' saat ' . $minutes . ' dk';
        }
        return max(1, $minutes) . ' dk';
    }
}