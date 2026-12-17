<?php
/**
 * Proars CRM - Mail sağlığı uyarısı
 *
 * Gönderim hataları yalnız error_log'a değil, mail_outbox tablosuna da yazılır
 * (bkz. crm/includes/mailer.php + crm/sql/migrate_023_mail_outbox.sql).
 * Bu dosya ayrıca PHP OpenSSL eklentisini ve SMTP bağlantısını kontrol eder;
 * eksikse mail ayarları ve sistem sağlığı ekranlarında uyarı gösterilir.
 */
require_once __DIR__ . '/mailer.php';

/**
 * Son başarısız gönderimlerin özeti.
 *
 * @return array{failures:int, last_error:string, last_at:string}
 */
function mailHealthSummary(PDO $pdo, int $hours = 168): array
{
    $empty = ['failures' => 0, 'last_error' => '', 'last_at' => ''];

    try {
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) AS failures,
                    MAX(created_at) AS last_at,
                    SUBSTRING_INDEX(
                        GROUP_CONCAT(COALESCE(NULLIF(error_message, ''), 'Bilinmeyen hata') ORDER BY id DESC SEPARATOR ' | '),
                        ' | ', 1
                    ) AS last_error
               FROM mail_outbox
              WHERE status IN ('failed', 'skipped')
                AND created_at >= DATE_SUB(NOW(), INTERVAL ? HOUR)"
        );
        $stmt->execute([max(1, $hours)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        // Tablo yoksa uyarı basmak yerine sessiz kal; sayfa çalışmaya devam eder.
        error_log('[mail_health] ozet okunamadi: ' . $e->getMessage());
        return $empty;
    }

    return [
        'failures'   => (int)($row['failures'] ?? 0),
        'last_error' => (string)($row['last_error'] ?? ''),
        'last_at'    => (string)($row['last_at'] ?? ''),
    ];
}

/**
 * PHP OpenSSL ve SMTP TCP bağlantısını verilen ayarlara göre kontrol eder.
 *
 * @return array{openssl_ok:bool, smtp_ok:bool, smtp_message:string, issues:string[]}
 */
function mailHealthEnvironmentFromSettings(array $smtp, float $timeout = 2.0): array
{
    $host = trim((string)($smtp['smtp_host'] ?? ''));
    $port = (int)($smtp['smtp_port'] ?? 0);
    $issues = [];

    $opensslOk = extension_loaded('openssl');
    if (!$opensslOk) {
        $issues[] = 'PHP OpenSSL eklentisi yüklü değil. SSL/TLS ile e-posta gönderimi çalışmaz.';
    }

    $smtpOk = false;
    $smtpMessage = '';
    if ($host === '' || $port <= 0) {
        $smtpMessage = 'SMTP sunucusu tanımlı değil (host veya port eksik).';
        $issues[] = $smtpMessage;
    } else {
        $errno = 0;
        $errstr = '';
        $timeout = max(0.2, min(5.0, $timeout));
        $fp = @fsockopen($host, $port, $errno, $errstr, $timeout);
        if (is_resource($fp)) {
            fclose($fp);
            $smtpOk = true;
            $smtpMessage = 'SMTP bağlantısı kuruldu.';
        } else {
            $detail = trim((string)$errstr);
            if ($detail === '') {
                $detail = 'bağlantı kurulamadı';
            }
            $smtpMessage = 'SMTP sunucusuna bağlanılamadı (' . $host . ':' . $port . '): ' . $detail;
            $issues[] = $smtpMessage;
        }
    }

    return [
        'openssl_ok'   => $opensslOk,
        'smtp_ok'      => $smtpOk,
        'smtp_message' => $smtpMessage,
        'issues'       => $issues,
    ];
}

/**
 * Veritabanındaki SMTP ayarlarıyla ortam kontrolünü yapar.
 *
 * @return array{openssl_ok:bool, smtp_ok:bool, smtp_message:string, issues:string[]}
 */
function mailHealthEnvironment(PDO $pdo, float $timeout = 2.0): array
{
    return mailHealthEnvironmentFromSettings(getSmtpSettings($pdo), $timeout);
}

/**
 * Başarısız gönderim veya ortam sorunu varsa uyarı kutusu (HTML) döndürür, yoksa ''.
 */
function renderMailHealthWarning(PDO $pdo, int $hours = 168): string
{
    $summary = mailHealthSummary($pdo, $hours);
    $env = mailHealthEnvironment($pdo);
    $issues = $env['issues'];
    if ($summary['failures'] <= 0 && empty($issues)) {
        return '';
    }

    $html = '<div class="alert alert-warning d-flex gap-2 align-items-start" role="alert">'
        . '<i class="bi bi-envelope-exclamation fs-5"></i>'
        . '<div>';

    if (!empty($issues)) {
        $html .= '<strong>Mail sağlığı uyarısı.</strong>'
            . '<ul class="small mt-1 mb-0 ps-3">';
        foreach ($issues as $issue) {
            $html .= '<li>' . e($issue) . '</li>';
        }
        $html .= '</ul>';
    }

    if ($summary['failures'] > 0) {
        $days = max(1, (int)round($hours / 24));
        $lastError = $summary['last_error'] !== ''
            ? mb_substr($summary['last_error'], 0, 200)
            : 'bilinmeyen hata';
        $lastAt = $summary['last_at'] !== '' ? formatDate($summary['last_at'], 'd.m.Y H:i') : '';

        $html .= '<strong>E-posta gönderimi başarısız.</strong> Son ' . $days . ' günde '
            . $summary['failures'] . ' gönderim denemesi başarısız kaydedildi'
            . ($lastAt !== '' ? ' (son deneme: ' . e($lastAt) . ')' : '') . '.'
            . '<div class="small mt-1">Son hata: <code>' . e($lastError) . '</code></div>';
    }

    $html .= '<div class="small mt-1">'
        . '<a href="' . e(BASE_URL . 'modules/settings/mail.php') . '">Mail ayarlarını kontrol et</a>'
        . ' · <a href="' . e(BASE_URL . 'modules/settings/mail_health.php') . '">Mail sağlığı ve yeniden gönderim</a>'
        . ' · tüm denemeler <code>mail_outbox</code> tablosunda.'
        . '</div>'
        . '</div></div>';

    return $html;
}
