<?php
/**
 * Proars CRM - Sipariş durum yardımcıları
 *
 * Tek kaynak: orders.status enum('pending','confirmed','shipped','delivered','cancelled').
 * Liste, form ve müşteri portalı bu etiketleri buradan okur.
 */

if (!function_exists('orderStatusLabels')) {

    function orderStatusLabels(): array
    {
        return [
            'pending' => 'Beklemede',
            'confirmed' => 'Onaylandı',
            'shipped' => 'Sevk Edildi',
            'delivered' => 'Teslim Edildi',
            'cancelled' => 'İptal',
        ];
    }

    function orderStatusBadges(): array
    {
        return [
            'pending' => 'warning text-dark',
            'confirmed' => 'info',
            'shipped' => 'success',
            'delivered' => 'primary',
            'cancelled' => 'secondary',
        ];
    }

    function orderStatusLabel(?string $status): string
    {
        return orderStatusLabels()[$status ?? ''] ?? ($status ?: '-');
    }

    function orderStatusBadge(?string $status): string
    {
        return orderStatusBadges()[$status ?? ''] ?? 'secondary';
    }

    /**
     * Parse the order list filters and build the shared WHERE clause.
     * The list and CSV export use the same result so their rows match.
     */
    function buildOrderListFilters(array $query): array
    {
        $statuses = orderStatusLabels();
        $statusFilter = (string)($query['status'] ?? '');
        if ($statusFilter !== '' && !array_key_exists($statusFilter, $statuses)) {
            $statusFilter = '';
        }
        $customerFilter = (int)($query['customer'] ?? 0);
        $quoteFilter = (int)($query['quote_id'] ?? 0);
        $searchRaw = trim((string)($query['q'] ?? ''));
        $search = str_replace(['%', '_'], ['\%', '\_'], $searchRaw);

        $where = ['o.deleted_at IS NULL'];
        $params = [];

        if ($statusFilter !== '') {
            $where[] = 'o.status = ?';
            $params[] = $statusFilter;
        }
        if ($customerFilter > 0) {
            $where[] = 'o.customer_id = ?';
            $params[] = $customerFilter;
        }
        if ($quoteFilter > 0) {
            $where[] = 'o.quote_id = ?';
            $params[] = $quoteFilter;
        }
        if ($search !== '') {
            $where[] = '(o.order_no LIKE ? OR c.company_name LIKE ? OR c.first_name LIKE ? OR c.last_name LIKE ? OR q.quote_no LIKE ?)';
            $like = '%' . $search . '%';
            array_push($params, $like, $like, $like, $like, $like);
        }

        return [
            'status' => $statusFilter,
            'customer' => $customerFilter,
            'quote_id' => $quoteFilter,
            'search' => $search,
            'search_raw' => $searchRaw,
            'where' => $where,
            'params' => $params,
        ];
    }
}
