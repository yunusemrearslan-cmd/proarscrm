<?php
/**
 * Proars CRM - TCMB kuru (AJAX)
 * Teklif formundaki "TCMB" butonunu besler. Kur bulunamazsa hata döner.
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

header('Content-Type: application/json; charset=utf-8');

$from = strtoupper(trim($_GET['from'] ?? 'USD'));
$to   = strtoupper(trim($_GET['to'] ?? 'TRY'));

if (!array_key_exists($from, CURRENCIES) || !array_key_exists($to, CURRENCIES) || $from === $to) {
    echo json_encode(['error' => 'Geçersiz para birimi çifti.']);
    exit;
}

$rate = getExchangeRate($from, $to);
if (!$rate || $rate <= 0) {
    echo json_encode(['error' => 'Kur alınamadı.']);
    exit;
}

echo json_encode([
    'rate'   => $rate,
    'from'   => $from,
    'to'     => $to,
    'date'   => date('Y-m-d'),
    'source' => 'tcmb',
]);
