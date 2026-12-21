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

if (!function_exists('activityClock')) {

    /** "HH:MM:SS" veya "HH:MM" saatini "HH:MM" biçimine indirger. */
    function activityClock(?string $time): string
    {
        $time = (string)$time;
        return $time !== '' ? substr($time, 0, 5) : '';
    }
}

if (!function_exists('activityTimeLabel')) {

    /** Başlangıç/bitiş saatini "09:00 – 10:00" biçiminde gösterir. */
    function activityTimeLabel(?string $start, ?string $end): string
    {
        $startClock = activityClock($start);
        $endClock = activityClock($end);
        if ($startClock === '') {
            return '—';
        }
        return $endClock !== '' ? $startClock . ' – ' . $endClock : $startClock;
    }
}

if (!function_exists('activityArchive')) {

    /**
     * Aktiviteleri Aktivite Modülü kuralına göre iptal eder ve arşivler:
     * status='cancelled', completed_at=NULL, deleted_at=NOW().
     *
     * @param int[] $ids
     * @return int Etkilenen kayıt sayısı
     */
    function activityArchive(PDO $pdo, array $ids): int
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $ids),
            static fn(int $id): bool => $id > 0
        )));
        if (!$ids) {
            return 0;
        }

        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("UPDATE activities
            SET status = 'cancelled', completed_at = NULL, deleted_at = NOW(), updated_at = CURRENT_TIMESTAMP
            WHERE id IN ($in) AND status <> 'cancelled' AND deleted_at IS NULL");
        $stmt->execute($ids);

        return $stmt->rowCount();
    }
}

if (!function_exists('bulkIds')) {

    /**
     * Toplu islem icin ids parametresini parse eder.
     * null, metin, sayi disi deger veya 0/negatif id varsa boş dizi doner.
     */
    function bulkIds($ids): array
    {
        if ($ids === null) {
            return [];
        }
        if (is_int($ids)) {
            return $ids > 0 ? [$ids] : [];
        }
        if (is_string($ids)) {
            $parts = preg_split('/[\s,]+/', trim($ids), -1, PREG_SPLIT_NO_EMPTY);
            if ($parts === false || $parts === []) {
                return [];
            }
            $ids = $parts;
        }
        if (!is_array($ids)) {
            return [];
        }
        $result = [];
        foreach ($ids as $id) {
            if (is_int($id)) {
                if ($id <= 0) {
                    return [];
                }
                $result[] = $id;
            } elseif (is_string($id) && preg_match('/^\d+$/', trim($id)) && (int)$id > 0) {
                $result[] = (int)$id;
            } else {
                return [];
            }
        }
        return array_values(array_unique($result));
    }
}

if (!function_exists('sqlPlaceholders')) {

    /**
     * $ids dizisinin SQL placeholder listesi ('?' adedir) uretir.
     */
    function sqlPlaceholders(array $ids): string
    {
        return implode(',', array_fill(0, count($ids), '?'));
    }
}
