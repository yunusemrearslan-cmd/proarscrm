<?php
/** Proars CRM - Vendor Helper Functions
 * Used by purchase module pages.
 * Provides vendor name lookup and number formatting.
 */

if (!function_exists('getVendorName')) {
    /** Get vendor display name from vendor name or purchase order ID
     *
     * @param mixed $vendorNameOrId Vendor name string or purchase order ID
     * @param PDO $pdo Database connection
     * @return string Formatted vendor name
     */
    function getVendorName($vendorNameOrId, PDO $pdo)
    {
        // If it's already a string, return it (possibly cleaned)
        if (is_string($vendorNameOrId)) {
            return trim($vendorNameOrId);
        }

        // If it's numeric, look up from purchase_orders (supplier_name is the source of truth)
        if (is_numeric($vendorNameOrId)) {
            $stmt = $pdo->prepare("SELECT supplier_name FROM purchase_orders WHERE id = ? LIMIT 1");
            $stmt->execute([(int)$vendorNameOrId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $row ? trim($row['supplier_name']) : 'Bilinmiyor';
        }

        return 'Bilinmiyor';
    }
}

if (!function_exists('formatNumber')) {
    /** Format a number with Turkish locale (period for thousands, comma for decimals)
     *
     * @param float|int $number Number to format
     * @param int $decimals Number of decimal places
     * @return string Formatted number string
     */
    function formatNumber($number, $decimals = 2)
    {
        $value = (float)$number;
        // Use locale formatting: thousands separator = period, decimal = comma
        return number_format($value, $decimals, ',', '.');
    }
}