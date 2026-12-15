<?php
/**
 * Proars CRM - Teklif liste filtreleri
 *
 * Teklif listesi ve CSV dışa aktarma aynı filtre sonucunu kullanır.
 */

if (!function_exists('buildQuoteListFilters')) {
    function buildQuoteListFilters(array $query): array
    {
        $showDeleted = (string)($query['deleted'] ?? '') === '1';
        $search = trim((string)($query['q'] ?? ''));
        $statusFilter = (string)($query['status'] ?? '');
        $statusApplied = $statusFilter !== '' && array_key_exists($statusFilter, QUOTE_STATUSES);

        $where = $showDeleted ? 'WHERE q.deleted_at IS NOT NULL' : 'WHERE q.deleted_at IS NULL';
        $params = [];

        if ($search !== '') {
            $where .= ' AND (q.quote_no LIKE ? OR c.company_name LIKE ? OR c.first_name LIKE ? OR c.last_name LIKE ?)';
            $like = '%' . $search . '%';
            array_push($params, $like, $like, $like, $like);
        }
        if ($statusApplied) {
            $where .= ' AND q.status = ?';
            $params[] = $statusFilter;
        }

        return [
            'deleted' => $showDeleted,
            'search' => $search,
            'status' => $statusFilter,
            'status_applied' => $statusApplied,
            'where' => $where,
            'params' => $params,
        ];
    }
}
