<?php
/**
 * Proars CRM - Teklif PDF Oluşturucu (ortak şablonu kullanır)
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'quote_pdf.php';

$pdo = getDBConnection();
$id = intval($_GET['id'] ?? 0);

if ($id <= 0) die('Geçersiz teklif.');

$pdfData = getQuotePdfData($pdo, $id);

if (!$pdfData) die('Teklif bulunamadı.');

streamQuotePdf($pdfData, 'teklif', "Teklif_" . $pdfData['quote']['quote_no'] . ".pdf");
