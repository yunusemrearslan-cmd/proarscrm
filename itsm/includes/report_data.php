<?php
/** --------------------------------------------------------------
 *  Proars IT SM - Rapor Veri Katmanı
 *  Raporlar arasında paylaşılan sorgular ve yardımcı fonksiyonlar.
 * -------------------------------------------------------------- */

if (!function_exists('buildItsmReportData')) {
    /*** Rapor filtrelerini $_GET'ten çıkar ***/
    function reportFilters($get): array
    {
        $from = $get['from'] ?? date('Y-m-d', strtotime('-30 days'));
        $to = $get['to'] ?? date('Y-m-d');
        $customer = $get['customer'] ?? 0;
        $user = $get['user'] ?? 0;
        return ['from' => $from, 'to' => $to, 'customer' => $customer, 'user' => $user];
    }

    /*** Filtre sorgusunu URL parametresi olarak döndür ***/
    function reportFilterQuery($f): string
    {
        $parts = [];
        if ($f['from']) $parts[] = 'from=' . urlencode($f['from']);
        if ($f['to']) $parts[] = 'to=' . urlencode($f['to']);
        if ($f['customer']) $parts[] = 'customer=' . $f['customer'];
        if ($f['user']) $parts[] = 'user=' . $f['user'];
        return implode('&', $parts);
    }
}