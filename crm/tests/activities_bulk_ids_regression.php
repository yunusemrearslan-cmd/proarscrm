<?php
/**
 * Proars CRM - Aktivite toplu işlem kimlik listesi regresyon testi
 *
 * bulkIds() yalnızca pozitif sayısal metinlerden oluşan diziyi kabul eder.
 * Kullanım: php crm/tests/activities_bulk_ids_regression.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}
require_once __DIR__ . '/../includes/activities.php';

$pass = 0;
$fail = 0;
function bi_check(string $name, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "[PASS] {$name}\n";
    } else {
        $fail++;
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

$accepted = bulkIds(['1', '2', '3']);
bi_check('Sayısal metin dizisi kabul edilir', $accepted === [1, 2, 3], json_encode($accepted));

$deduped = bulkIds(['7', '7', '8', '7']);
bi_check('Tekrarlanan kimlikler tekilleştirilir', $deduped === [7, 8], json_encode($deduped));

$empty = bulkIds([]);
bi_check('Boş dizi reddedilir', $empty === [], json_encode($empty));

$scalarString = bulkIds('42');
$scalarInt = bulkIds(42);
bi_check('Skaler değerler reddedilir', $scalarString === [] && $scalarInt === [],
    json_encode([$scalarString, $scalarInt]));

$nonNumeric = bulkIds(['1', 'abc']);
$decimal = bulkIds(['1', '2.5']);
bi_check('Sayısal olmayan değerler reddedilir', $nonNumeric === [] && $decimal === [],
    json_encode([$nonNumeric, $decimal]));

$zero = bulkIds(['0']);
$negative = bulkIds(['-1']);
bi_check('Sıfır ve negatif değerler reddedilir', $zero === [] && $negative === [],
    json_encode([$zero, $negative]));

echo "\nSonuç: {$pass} geçti, {$fail} başarısız.\n";
exit($fail > 0 ? 1 : 0);
