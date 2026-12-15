<?php
/**
 * Proars CRM - Ortak PDF yardımcıları
 *
 * Teklif PDF'leri (quote_pdf.php) ve rapor dışa aktarımları
 * (report_export.php) aynı Dompdf ayarlarını ve indirme başlıklarını
 * buradan alır. Kütüphane yoksa null döner; çağıran taraf mesajı belirler.
 */

use Dompdf\Dompdf;
use Dompdf\Options;

/**
 * Ensure Dompdf is loaded.
 * Tries to load the class if not already available.
 * Returns true if Dompdf is available, false otherwise.
 */
if (!function_exists('ensureDompdf')) {
    function ensureDompdf(): bool
    {
        return class_exists(\Dompdf\Dompdf::class);
    }
}

/**
 * Shared PDF response helper.
 * Wraps die() for consistent error responses in PDF endpoints.
 * Usage: pdfDie('message'); replaces bare die('message;').
 */
function pdfDie(string $message): never {
    die($message);
}


/**
 * HTML'i A4 PDF belgesine dönüştürür.
 */
function buildPdfDocument(string $html, bool $remoteEnabled = false): ?Dompdf
{
    if (!ensureDompdf()) {
        return null;
    }

    $options = new Options();
    $options->set('isHtml5ParserEnabled', true);
    $options->set('isRemoteEnabled', $remoteEnabled);
    $options->set('defaultFont', 'DejaVu Sans');

    $dompdf = new Dompdf($options);
    $dompdf->loadHtml($html, 'UTF-8');
    $dompdf->setPaper('A4', 'portrait');
    $dompdf->render();

    return $dompdf;
}

/**
 * PDF'i tarayıcıya gönderir: $download true ise indirir, false ise görüntüler.
 */
function streamPdfDocument(Dompdf $dompdf, string $filename, bool $download = true): void
{
    $safeName = preg_replace('/[^A-Za-z0-9._-]+/u', '_', $filename) ?? '';
    if ($safeName === '' || !str_ends_with(strtolower($safeName), '.pdf')) {
        $safeName = 'belge.pdf';
    }

    header('Content-Type: application/pdf');
    header('Content-Disposition: ' . ($download ? 'attachment' : 'inline') . '; filename="' . $safeName . '"');
    header('Cache-Control: private, max-age=0, must-revalidate');

    echo $dompdf->output();
}
