<?php
/** Playwright e-posta geniş tablo testi için geçici mail verisi oluşturur ve temizler. */

declare(strict_types=1);

require_once __DIR__ . '/../../crm/config/test_db_guard.php';

function fixtureDb(): PDO
{
    $local = dirname(__DIR__, 2) . '/crm/config/local.php';
    if (is_file($local)) {
        require_once $local;
    }
    $env = static function (string $key): ?string {
        $value = getenv($key);
        return ($value === false || $value === '') ? null : $value;
    };
    $host = $env('CRM_DB_HOST') ?? (defined('DB_HOST') ? DB_HOST : '127.0.0.1');
    $port = (int)($env('CRM_DB_PORT') ?? (defined('DB_PORT') ? DB_PORT : 3307));
    $name = $env('CRM_DB_NAME') ?? (defined('DB_NAME') ? DB_NAME : 'proars_crm_test');
    crmRequireTestDatabaseName($name, 'mail-wide-fixtures.php');
    $user = $env('CRM_DB_USER') ?? (defined('DB_USER') ? DB_USER : 'root');
    $pass = $env('CRM_DB_PASS') ?? (defined('DB_PASS') ? DB_PASS : '');

    return new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $name),
        $user,
        $pass,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
}

function insertWideMail(PDO $pdo, int $userId, string $subject): int
{
    // Geniş tablo odaklı HTML e-posta gövdesi (1200px+ genişlikte)
    $wideHtml = '<table cellpadding="0" cellspacing="0" border="0" style="width:100%;font-family:Arial,sans-serif;">
<tbody>
<tr><td style="padding:20px;font-size:14px;line-height:1.6;color:#333;">
<h2 style="margin:0 0 12px;">Haber Bülteni: Yeni Ürün Luncması</h2>
<p style="margin:0 0 16px;">Merhaba,</p>
<p style="margin:0 0 16px;">Yeni ürünümüz hazır! 1280px genişlikli tablo içeriği aşağıdadır:</p>
<table cellpadding="0" cellspacing="0" border="0" style="width:600px;margin:0 auto;border:1px solid #ddd;">
<tbody>
<tr><td style="padding:10px;background:#f5f5f5;font-size:12px;">Sütun 1</td><td style="padding:10px;background:#f5f5f5;font-size:12px;">Sütun 2</td><td style="padding:10px;background:#f5f5f5;font-size:12px;">Sütun 3</td></tr>
<tr><td style="padding:10px;">Satır 2, Sütun 1</td><td style="padding:10px;">Satır 2, Sütun 2</td><td style="padding:10px;">Satır 2, Sütun 3</td></tr>
<tr><td style="padding:10px;">Satır 3, Sütun 1 <span style="font-family:Courier;white-space:pre;">1234567890ABCDEF1234567890ABCDEF</span></td><td style="padding:10px;">Satır 3, Sütun 2</td><td style="padding:10px;">Satır 3, Sütun 3</td></tr>
</tbody>
</table>
<p style="margin:16px 0 0;">Bu mail wider tablolar ve uzun içeriklerle test edilmiştir. Tablolar reading pane içinde düzgün olarak sığmalı ve yatay kaydırma olmamalıdır.</p>
<p style="margin:16px 0 0;">—<br/>Test gövdesi</p>
</td></tr>
</tbody>
</table>';

    $pdo->prepare('INSERT INTO mail_messages
        (account_id, user_id, folder, direction, from_name, from_email, to_emails, subject, body_text, body_html, snippet,
         is_read, send_status, received_at, created_at, updated_at)
        VALUES (NULL, ?, \'inbox\', \'in\', \'Test Gönderen\', \'test@proars.test\', \'user@proars.test\', ?, ?, ?, 0, \'none\', NOW(), NOW(), NOW())
    ')->execute([$userId, $subject, 'Test mailing list mailing', $wideHtml, substr($wideHtml, 0, 100) . '...']);

    return (int)$pdo->lastInsertId();
}

function cleanupMail(PDO $pdo, int $messageId, int $userId): void
{
    $pdo->prepare('DELETE FROM mail_messages WHERE id = ?')->execute([$messageId]);
}

// Setup action for test user
$action = $argv[1] ?? '';

try {
    $pdo = fixtureDb();
} catch (Throwable $e) {
    fwrite(STDERR, 'Veritabanı bağlantısı başarısız: ' . $e->getMessage() . "\n");
    exit(1);
}

if ($action === 'setup') {
    // Test kullanıcısı oluşturulamaz; zaten var olmalı veya PHP manuel çalıştırılmalı
    echo "Bu script 'insert' veya 'cleanup' için tasarlanmıştır.\n";
    exit(2);
}

if ($action === 'insert') {
    $userId = (int)($argv[2] ?? '0');
    $subject = $argv[3] ?? 'Geniş Tablo Test';
    if ($userId <= 0) {
        fwrite(STDERR, "Geçersiz userId.\n");
        exit(1);
    }
    try {
        $msgId = insertWideMail($pdo, $userId, $subject);
        echo json_encode(['ok' => true, 'message_id' => $msgId, 'subject' => $subject]);
    } catch (Throwable $e) {
        fwrite(STDERR, 'Mail eklenemedi: ' . $e->getMessage() . "\n");
        exit(1);
    }
    exit(0);
}

if ($action === 'cleanup') {
    $messageId = (int)($argv[2] ?? '0');
    $userId = (int)($argv[3] ?? '0');
    if ($messageId > 0 && $userId > 0) {
        try {
            cleanupMail($pdo, $messageId, $userId);
            echo json_encode(['ok' => true]);
        } catch (Throwable $e) {
            fwrite(STDERR, 'Temizleme hatası: ' . $e->getMessage() . "\n");
            exit(1);
        }
    }
    exit(0);
}

fwrite(STDERR, "Kullanım: php mail-wide-fixtures.php insert <userId> <subject>\n       php mail-wide-fixtures.php cleanup <messageId> <userId>\n");
exit(2);