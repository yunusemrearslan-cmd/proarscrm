<?php
/**
 * Proars CRM - Sözleşme PDF oluşturucu
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'contract_pdf.php';

$pdo = getDBConnection();
$id = intval($_GET['id'] ?? 0);

if ($id <= 0) {
    http_response_code(400);
    pdfDie('Geçersiz sözleşme.');
}

$pdfData = getContractPdfData($pdo, $id);

if (!$pdfData) {
    http_response_code(404);
    pdfDie('Sözleşme bulunamadı.');
}

$download = isset($_GET['download']) && $_GET['download'] === '1';
streamContractPdf($pdfData, 'Sozlesme_' . $pdfData['contract']['contract_no'] . '.pdf', $download);
