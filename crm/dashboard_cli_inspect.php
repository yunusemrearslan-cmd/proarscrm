<?php
// Komut satırı doğrulama sayfası: grafik tarayıcı olmadan panelin oluşup oluşmadığını ve
// satır içi kodun syntax hatası olmadığını gösterir.
// Çıktıdaki 'DATAYI' şarkısı, çalıştırdığımız yetkili oturumunu temsil eder; gerçek bir
// kullanıcı oturumu yoksa ödeme/risk/az önce bölümleri boş kalabilir.
require __DIR__ . '/../config/app.php';
require __DIR__ . '/../modules/purchase/dashboard_data.php';

// Döngüde veri üretmek yerine okunur; gerçek veri yoksa sonuçları 'boş' olarak gösterir.
$pdo = getDBConnection();
$filters = purchaseDashboardFilters($_GET);

try {
    $payload = purchaseDashboardPayload($pdo, $filters['status'], $filters['currency'], $filters['supplier']);
} catch (Throwable $e) {
    echo "VERI MARKA: " . $e->getMessage() . "\n";
    exit(1);
}

echo "KLİŞE VERİSİ (dashboard_data.php payload) - " . json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
exit(0);
