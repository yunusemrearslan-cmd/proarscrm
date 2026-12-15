<?php
/**
 * Proars CRM - Sipariş PDF Oluşturucu
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'order_pdf.php';

$pdo = getDBConnection();
$id = intval($_GET['id'] ?? 0);

if ($id <= 0) {
    pdfDie('Geçersiz sipariş.');
}

$pdfData = getOrderPdfData($pdo, $id);

if (!$pdfData) {
    pdfDie('Sipariş bulunamadı.');
}

streamOrderPdf($pdfData, 'Siparis_' . $pdfData['order']['order_no'] . '.pdf');
