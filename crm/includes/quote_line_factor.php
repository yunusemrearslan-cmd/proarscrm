<?php
/**
 * Proars CRM - quoteLineFactor
 *
 * Converts a line item's price from its currency to the quote's base currency.
 *
 * @param string $lineCurrency Line item currency code
 * @param string $currency Quote base currency code
 * @param string|null $second_currency Quote second currency code
 * @param float $exchange_rate Exchange rate (1 base = ? second)
 * @return float Conversion factor
 */
if (!function_exists('quoteLineFactor')) {
    function quoteLineFactor($lineCurrency, $currency, $second_currency, $exchange_rate): float {
        $lineCurrency = strtoupper(trim((string)$lineCurrency));
        $currency = strtoupper(trim((string)$currency));
        $second_currency = $second_currency ? strtoupper(trim((string)$second_currency)) : null;
        $exchange_rate = (float)$exchange_rate;

        if ($lineCurrency === $currency) {
            return 1.0;
        }
        if ($second_currency && $lineCurrency === $second_currency) {
            return $exchange_rate > 0 ? $exchange_rate : 1.0;
        }
        return 1.0;
    }
}
