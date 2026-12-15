<?php
/**
 * Proars CRM - Stock threshold helpers
 *
 * stock_settings.min_stock_alert is the global fallback.
 * products.reorder_point is the per-product threshold when it is greater than zero.
 */

function stockSettingsRow(PDO $pdo): array
{
    static $row = null;
    if ($row !== null) {
        return $row;
    }

    try {
        $stmt = $pdo->query('SELECT * FROM stock_settings ORDER BY id ASC LIMIT 1');
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        error_log('Stock settings could not be read: ' . $e->getMessage());
        $row = [];
    }

    return $row;
}

function stockMinimumAlert(PDO $pdo): float
{
    $row = stockSettingsRow($pdo);
    return max(0.0, (float)($row['min_stock_alert'] ?? 5));
}

/**
 * Effective low-stock threshold for one product.
 * A positive reorder_point wins; zero or null falls back to the global setting.
 */
function stockEffectiveThreshold(array $product, float $minimumAlert): float
{
    $reorderPoint = (float)($product['reorder_point'] ?? 0);
    return $reorderPoint > 0 ? $reorderPoint : max(0.0, $minimumAlert);
}

function stockIsLow(array $product, float $minimumAlert): bool
{
    return (float)($product['stock_quantity'] ?? 0) <= stockEffectiveThreshold($product, $minimumAlert);
}
