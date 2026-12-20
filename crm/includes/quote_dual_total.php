<?php
/**
 * Proars CRM - quoteDualTotal
 * 
 * Returns grand_total_second when second_currency is set, show_dual is 1,
 * and exchange_rate is valid. Otherwise returns null.
 * 
 * @param array $quote Quote row
 * @return float|null
 */