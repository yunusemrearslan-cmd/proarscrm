<?php
/**
 * Proars CRM - Mail sağlığı uyarısı
 *
 * Gönderim hataları yalnız error_log'a değil, mail_outbox tablosuna da yazılır
 * (bkz. crm/includes/mailer.php + crm/sql/migrate_023_mail_outbox.sql).
 * Ancak tablo kullanıcıya hiç gösterilmiyordu; yanlış SMTP şifresi olan bir
 * kurulumda hatırlatma/onay e-postaları sessizce kayboluyordu.
 *
 * Bu dosya son N saatteki başarısız ('failed') ve hiç denenmemiş ('skipped')
 * denemeleri özetleyip form ekranlarında uyarı olarak basar.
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
 * Başarısız gönderim varsa uyarı kutusu (HTML) döndürür, yoksa ''.
 */
function renderMailHealthWarning(PDO $pdo, int $hours = 168): string
{
    $summary = mailHealthSummary($pdo, $hours);
    if ($summary['failures'] <= 0) {
        return '';
    }

    $days = max(1, (int)round($hours / 24));
    $lastError = $summary['last_error'] !== ''
        ? mb_substr($summary['last_error'], 0, 200)
        : 'bilinmeyen hata';
    $lastAt = $summary['last_at'] !== '' ? formatDate($summary['last_at'], 'd.m.Y H:i') : '';

    return '<div class="alert alert-warning d-flex gap-2 align-items-start" role="alert">'
        . '<i class="bi bi-envelope-exclamation fs-5"></i>'
        . '<div>'
        . '<strong>E-posta gönderimi başarısız.</strong> Son ' . $days . ' günde '
        . $summary['failures'] . ' gönderim denemesi başarısız kaydedildi'
        . ($lastAt !== '' ? ' (son deneme: ' . e($lastAt) . ')' : '') . '.'
        . '<div class="small mt-1">Son hata: <code>' . e($lastError) . '</code></div>'
        . '<div class="small mt-1">'
        . '<a href="' . e(BASE_URL . 'modules/settings/mail.php') . '">Mail ayarlarını kontrol et</a>'
        . ' · <a href="' . e(BASE_URL . 'modules/settings/mail_log.php') . '">Başarısız e-postaları yeniden gönder</a>'
        . ' · tüm denemeler <code>mail_outbox</code> tablosunda.'
        . '</div>'
        . '</div></div>';
}
