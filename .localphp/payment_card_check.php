<?php
/**
 * Geçici doğrulama betiği (salt okunur; DB'ye yazmaz).
 *
 * "Ödeme Durumu" kartının satırlarını gerçek dashboard_data.php çıktısından
 * döker ve her satırın tutarının kendi para birimiyle geldiğini doğrular.
 * Filtre kombinasyonları argv ile verilir: durum PB tedarikçi
 *
 * Kullanım:
 *   /c/xampp/php/php .localphp/payment_card_check.php
 *   /c/xampp/php/php .localphp/payment_card_check.php "" USD ""
 */

require __DIR__ . '/../crm/config/app.php';
require __DIR__ . '/../crm/modules/purchase/dashboard_data.php';

$filters = purchaseDashboardFilters([
    'status'   => $argv[1] ?? '',
    'currency' => $argv[2] ?? '',
    'supplier' => $argv[3] ?? '',
]);

$data = purchaseDashboardPayload(
    getDBConnection(),
    $filters['status'], $filters['currency'], $filters['supplier']
);
$rows = $data['paymentRows'];

// fmtMoney() taklidi: 1.234,56 TRY
$fmt = static function ($n, $cur) {
    $neg = $n < 0;
    $s = number_format(abs((float)$n), 2, ',', '.');
    return ($neg ? '-' : '') . $s . ($cur ? ' ' . $cur : '');
};

$byCurrency = [];
$mix = 0;
$out = [];
$out[] = sprintf("Filtre: durum='%s' PB='%s' tedarikçi='%s'  →  %d satır",
    $filters['status'], $filters['currency'], $filters['supplier'], count($rows));
$out[] = sprintf("%-18s %-4s %8s %18s", 'DURUM', 'PB', 'FATURA', 'TUTAR');
foreach ($rows as $r) {
    $cur = $r['currency'];
    if ($cur === null || $cur === '') { $mix++; }
    $byCurrency[$cur] = ($byCurrency[$cur] ?? 0) + (float)$r['total_amount'];
    $out[] = sprintf("%-18s %-4s %8d %18s",
        $r['payment_reminder_flag'], $cur ?: '-', (int)$r['invoice_count'],
        $fmt($r['total_amount'], $cur));
}
foreach ($byCurrency as $cur => $sum) {
    $out[] = sprintf("  PB toplamı %-4s = %s", $cur ?: '-', $fmt($sum, $cur));
}
$out[] = $mix === 0
    ? "  KONTROL: her satır tek para birimi taşıyor (karışık toplam yok)."
    : "  KONTROL: {$mix} satırda para birimi boş!";
$out[] = '';

fwrite(STDERR, implode("\n", $out) . "\n");
