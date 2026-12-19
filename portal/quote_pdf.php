<?php
/**
 * Proars CRM - Portal teklif PDF'i
 *
 * Aynı ortak PDF şablonunu kullanır; ancak teklifin oturumdaki müşteriye
 * ait olduğu doğrulanmadan üretilmez.
 */
require_once __DIR__ . '/includes/bootstrap.php';
require_once INCLUDES_PATH . 'quote_pdf.php';

$user = portalRequireAccess('quotes', 'view');
$pdo = getDBConnection();
$id = intval($_GET['id'] ?? 0);

$stmt = $pdo->prepare('SELECT id, quote_no FROM quotes WHERE id = ? AND customer_id = ? AND deleted_at IS NULL LIMIT 1');
$stmt->execute([$id, (int)$user['customer_id']]);
$quote = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$quote) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Teklif bulunamadı.';
    exit;
}

$pdfData = getQuotePdfData($pdo, (int)$quote['id']);
if (!$pdfData) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Teklif verisi oluşturulamadı.';
    exit;
}

streamQuotePdf($pdfData, 'teklif', 'Teklif_' . $pdfData['quote']['quote_no'] . '.pdf');
