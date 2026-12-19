<?php
/**
 * Proars CRM - Teklif liste filtreleri
 *
 * Teklif listesi ve CSV dışa aktarma aynı filtre sonucunu kullanır.
 */

if (!function_exists('getQuoteProfitJoinSql')) {
    /**
     * Teklif başına toplam kârı hesaplayan LEFT JOIN parçası.
     * Dönüş: "LEFT JOIN (...) profit ON profit.quote_id = q.id"
     * Formül, buildMarginReportData() ile aynıdır: net satış (indirim sonrası,
     * ana para birimi) eksi maliyet (quote_items.cost_price, yoksa products.cost_price).
     */
    function getQuoteProfitJoinSql(): string
    {
        $factor = 'COALESCE(NULLIF(qi.exchange_rate, 0), 1)';
        $unitBase = "COALESCE(NULLIF(qi.unit_price_base, 0), qi.unit_price * {$factor})";
        $netRevenue = "({$unitBase} * qi.quantity - COALESCE(qi.discount_amount, 0) * {$factor})";
        $cost = 'COALESCE(qi.cost_price, p.cost_price, 0) * qi.quantity';

        return "LEFT JOIN (
                    SELECT qi.quote_id, SUM({$netRevenue} - ({$cost})) AS total_profit
                    FROM quote_items qi
                    LEFT JOIN products p ON p.id = qi.product_id
                    GROUP BY qi.quote_id
                ) profit ON profit.quote_id = q.id";
    }
}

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
