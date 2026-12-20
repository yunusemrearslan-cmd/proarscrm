<?php
/**
 * Proars CRM - Fatura PDF oluşturucu
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'invoice_pdf.php';

$pdo = getDBConnection();
$id = intval($_GET['id'] ?? 0);

if ($id <= 0) {
    http_response_code(400);
    pdfDie('Geçersiz fatura.');
}

$pdfData = getInvoicePdfData($pdo, $id);

if (!$pdfData) {
    http_response_code(404);
    pdfDie('Fatura bulunamadı.');
}

$download = isset($_GET['download']) && $_GET['download'] === '1';
streamInvoicePdf($pdfData, 'Fatura_' . $pdfData['invoice']['invoice_no'] . '.pdf', $download);
