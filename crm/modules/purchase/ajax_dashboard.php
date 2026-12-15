<?php
/**
 * Proars CRM - Satın Alma Panosu JSON endpoint'i (AJAX)
 *
 * GET parametreleri (dashboard.php ile aynı filtreler):
 *   status   : poStatuses() anahtarı
 *   currency : CURRENCIES anahtarı
 *   supplier : tedarikçi adı parçası
 *
 * Yanıt: {kpis, summary, supplierRows, productRows, riskRows, openRows,
 *         recentRows, paymentRows, monthlyRows}
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
requireModuleAccess('crm.purchase', 'manage');
require_once __DIR__ . '/dashboard_data.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Yetkisiz erişim']);
    exit;
}

// Filtreler (whitelist kuralları dashboard_data.php'de tek yerde)
$filters = purchaseDashboardFilters($_GET);
$statusFilter   = $filters['status'];
$currencyFilter = $filters['currency'];
$supplierFilter = $filters['supplier'];

try {
    $payload = purchaseDashboardPayload(getDBConnection(), $statusFilter, $currencyFilter, $supplierFilter);
    echo json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('[purchase/ajax_dashboard] Veri alinamadi: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Veri alınamadı']);
}
