<?php
/**
 * Regression check for purchase dashboard.
 * Tests edge cases: missing rates, mixed filters, empty results.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../modules/purchase/dashboard_data.php';

$pdo = getDBConnection();
$errors = [];
$passed = 0;

function check(string $name, bool $condition): void {
    global $passed, $errors;
    if ($condition) {
        echo "  PASS: $name\n";
        $passed++;
    } else {
        echo "  FAIL: $name\n";
        $errors[] = $name;
    }
}

echo "=== Dashboard Regression Checks ===\n\n";

// 1. Empty filters (baseline)
echo "1. Empty filters (baseline)\n";
$payload = purchaseDashboardPayload($pdo, '', '', '');
check('Payload has 10 keys', count($payload) === 10);
check('KPIs not empty', count($payload['kpis']) > 0);
check('Consolidated has base_currency', !empty($payload['consolidated']['base_currency']));
check('Summary not empty', count($payload['summary']) > 0);
check('Recent rows exist', count($payload['recentRows']) > 0);
echo "\n";

// 2. Missing rates scenario
echo "2. Missing rates scenario\n";
check('Consolidated identifies missing currencies',
    isset($payload['consolidated']['missing']) && is_array($payload['consolidated']['missing']));
check('Consolidated total is null/empty when rates missing',
    empty($payload['consolidated']['total']));
check('Rate source is missing when no TCMB rates',
    $payload['consolidated']['rate_source'] === 'missing');
echo "\n";

// 3. Mixed filters - status filter
echo "3. Mixed filters - status filter\n";
$payloadPending = purchaseDashboardPayload($pdo, 'pending', '', '');
check('Status filter returns data', count($payloadPending['summary']) > 0);
$payloadConfirmed = purchaseDashboardPayload($pdo, 'confirmed', '', '');
check('Different status filter returns different data',
    json_encode($payloadPending['summary']) !== json_encode($payloadConfirmed['summary']));
echo "\n";

// 4. Mixed filters - currency filter
echo "4. Mixed filters - currency filter\n";
$payloadTRY = purchaseDashboardPayload($pdo, '', 'TRY', '');
check('Currency filter returns data', count($payloadTRY['summary']) > 0);
$payloadUSD = purchaseDashboardPayload($pdo, '', 'USD', '');
check('Different currency filter returns different data',
    json_encode($payloadTRY['summary']) !== json_encode($payloadUSD['summary']));
echo "\n";

// 5. Mixed filters - combined
echo "5. Mixed filters - combined\n";
$payloadCombo = purchaseDashboardPayload($pdo, 'received', 'TRY', '');
check('Combined filter returns data', count($payloadCombo['summary']) > 0);
echo "\n";

// 6. Empty result scenario
echo "6. Empty result scenario\n";
$payloadEmpty = purchaseDashboardPayload($pdo, '', '', 'ZZZZZ_NONEXISTENT_SUPPLIER');
check('Empty supplier filter still returns structure',
    is_array($payloadEmpty) && count($payloadEmpty) === 10);
check('Empty supplier filter has empty results',
    count($payloadEmpty['recentRows']) === 0 || count($payloadEmpty['supplierRows']) === 0);
echo "\n";

// 7. Invalid filter values
echo "7. Invalid filter values\n";
$payloadInvalid = purchaseDashboardPayload($pdo, 'invalid_status', 'INVALID_CURRENCY', '');
check('Invalid status filter handled gracefully',
    is_array($payloadInvalid) && count($payloadInvalid) === 10);
check('Invalid currency filter handled gracefully',
    count($payloadInvalid['summary']) >= 0);
echo "\n";

// 8. Monthly rows loading
echo "8. Monthly rows loading\n";
check('Monthly rows loaded', count($payload['monthlyRows']) > 0);
echo "\n";

// Summary
echo "=== Results ===\n";
echo "Passed: $passed\n";
echo "Failed: " . count($errors) . "\n";
if (count($errors) > 0) {
    echo "Failed tests:\n";
    foreach ($errors as $err) {
        echo "  - $err\n";
    }
    exit(1);
} else {
    echo "All tests passed!\n";
    exit(0);
}