<?php
/**
 * Proars CRM - Proforma Fatura PDF Oluşturucu (ortak şablonu kullanır)
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'quote_pdf.php';

$pdo = getDBConnection();
$id = intval($_GET['id'] ?? 0);

if ($id <= 0) pdfDie('Geçersiz teklif.');

$pdfData = getQuotePdfData($pdo, $id);

if (!$pdfData) pdfDie('Teklif bulunamadı.');

streamQuotePdf($pdfData, 'proforma', "Proforma_" . $pdfData['quote']['quote_no'] . ".pdf");
