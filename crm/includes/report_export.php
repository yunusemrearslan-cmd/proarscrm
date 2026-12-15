<?php
/**
 * Proars CRM + IT SM - Rapor dışa aktarma yardımcıları
 *
 * Ekrandaki filtreyle aynı veriyi PDF (Dompdf) veya Excel'in doğrudan
 * açtığı UTF-8 CSV olarak indirir. Bölümler ortak bir yapıyla verilir:
 *   ['title' => '...', 'headers' => [...], 'rows' => [[...], ...], 'align' => ['l','r']]
 */

require_once __DIR__ . '/pdf.php';

/**
 * Rapor bölümlerinden PDF gövdesi üretir.
 */
function renderReportPdfHtml(array $meta, array $sections): string
{
    $logo = companyLogoDataUri();
    $title = $meta['title'] ?? 'Rapor';
    $subtitle = $meta['subtitle'] ?? '';
    $brand = $meta['brand'] ?? APP_BRAND;
    $primary = themePrimaryColor();

    $html = '<!DOCTYPE html><html lang="tr"><head><meta charset="utf-8"><style>
        @page { margin: 20mm 12mm 14mm 12mm; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 9.5px; color: #1f2933; }
        .head { border-bottom: 2px solid ' . $primary . '; padding-bottom: 8px; margin-bottom: 14px; }
        .head table { width: 100%; border-collapse: collapse; }
        .head td { vertical-align: middle; }
        .brand { font-size: 11px; font-weight: bold; color: ' . $primary . '; letter-spacing: .5px; }
        h1 { font-size: 17px; margin: 2px 0 3px; }
        .sub { color: #52606d; font-size: 9px; }
        h2 { font-size: 11px; margin: 16px 0 5px; padding-bottom: 3px; border-bottom: 1px solid #d9e2ec; color: #0b5563; }
        table.data { width: 100%; border-collapse: collapse; }
        table.data th { background: #eef4f6; text-align: left; padding: 5px 6px; border: 1px solid #d9e2ec; font-size: 8.5px; text-transform: uppercase; color: #486581; white-space: nowrap; }
        table.data td { padding: 4px 6px; border: 1px solid #e4ebf1; }
        table.data tr:nth-child(even) td { background: #fafcfd; }
        .r { text-align: right; }
        .empty { color: #829ab1; padding: 6px 0; }
        .foot { margin-bottom: 7mm; text-align: center; color: #829ab1; font-size: 7.5px; }
        /* Table page break control */
h2 { page-break-after: avoid; }
        table.data tbody tr { page-break-inside: avoid; }
    </style></head><body>
    <div class="head"><table><tr>
        <td><div class="brand">' . e($brand) . '</div><h1>' . e($title) . '</h1><div class="sub">' . e($subtitle) . '</div></td>
        <td style="text-align:right;">' . ($logo !== '' ? '<img src="' . $logo . '" style="max-height:38px; max-width:140px;">' : '') . '</td>
    </tr></table></div>';

    foreach ($sections as $section) {
        $html .= '<h2>' . e($section['title'] ?? '') . '</h2>';
        $rows = $section['rows'] ?? [];
        if (empty($rows)) {
            $html .= '<div class="empty">' . e($section['empty'] ?? 'Kayıt yok') . '</div>';
            continue;
        }
        $align = $section['align'] ?? [];
        $html .= '<table class="data"><thead><tr>';
        foreach (($section['headers'] ?? []) as $i => $header) {
            $cls = ($align[$i] ?? 'l') === 'r' ? ' class="r"' : '';
            $html .= '<th' . $cls . '>' . e($header) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $html .= '<tr>';
            foreach (array_values($row) as $i => $cell) {
                $cls = ($align[$i] ?? 'l') === 'r' ? ' class="r"' : '';
                $html .= '<td' . $cls . '>' . e((string)$cell) . '</td>';
            }
            $html .= '</tr>';
        }
        $html .= '</tbody></table>';
    }

    $html .= '<div class="foot">' . e($brand) . ' · ' . e(date('d.m.Y H:i')) . ' tarihinde oluşturuldu</div>';
    $html .= '</body></html>';

    return $html;
}

/**
 * Raporu PDF olarak tarayıcıya indirir.
 */
function streamReportPdf(array $meta, array $sections): void
{
    $dompdf = buildPdfDocument(renderReportPdfHtml($meta, $sections));
    if (!$dompdf) {
        http_response_code(500);
        exit('PDF kütüphanesi (Dompdf) bulunamadı. "composer install" çalıştırın.');
    }

    streamPdfDocument($dompdf, (string)($meta['filename'] ?? 'rapor.pdf'));
    exit;
}

/**
 * Raporu Excel'in doğrudan açtığı UTF-8 CSV olarak indirir.
 * Bölüm başlıkları ve filtre özeti dosyanın başında yer alır.
 */
function streamReportCsv(array $meta, array $sections): void
{
    $filename = $meta['filename'] ?? 'rapor.csv';

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store, no-cache, must-revalidate');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // Excel'in UTF-8'i tanıması için BOM

    $line = static function (array $cells) use ($out): void {
        fputcsv($out, $cells, ';', '"', '\\');
    };

    $line([$meta['title'] ?? 'Rapor']);
    if (!empty($meta['subtitle'])) {
        $line([$meta['subtitle']]);
    }
    $line([($meta['brand'] ?? APP_BRAND) . ' · ' . date('d.m.Y H:i')]);
    $line([]);

    foreach ($sections as $section) {
        $line([$section['title'] ?? '']);
        $rows = $section['rows'] ?? [];
        if (empty($rows)) {
            $line([$section['empty'] ?? 'Kayıt yok']);
            $line([]);
            continue;
        }
        if (!empty($section['headers'])) {
            $line($section['headers']);
        }
        foreach ($rows as $row) {
            $line(array_map(static fn($v) => (string)$v, array_values($row)));
        }
        $line([]);
    }

    fclose($out);
    exit;
}

/**
 * İstenen biçimi (pdf|csv) üretir.
 */
function streamReportExport(string $format, array $meta, array $sections): void
{
    match ($format) {
        'csv' => streamReportCsv($meta, $sections),
        default => streamReportPdf($meta, $sections),
    };
}
