<?php
/**
 * Proars CRM - Satın Alma Siparişi PDF görüntüleme / indirme
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'po_pdf.php';

requireModuleAccess('crm.purchase', 'manage');

$pdo = getDBConnection();
$poId = (int)($_GET['id'] ?? 0);

if ($poId <= 0) {
    http_response_code(400);
    pdfDie('Geçersiz satın alma siparişi.');
}

$pdfData = getPurchaseOrderPdfData($pdo, $poId);

if (!$pdfData) {
    http_response_code(404);
    pdfDie('Satın alma siparişi bulunamadı.');
}

$download = isset($_GET['download']) && $_GET['download'] === '1';
streamPurchaseOrderPdf($pdfData, 'PO_' . $pdfData['po']['po_no'] . '.pdf', $download);
