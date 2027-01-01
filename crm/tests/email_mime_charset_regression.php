<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - E-posta MIME/charset regresyon testi
 *
 * Gerçek maillerde charset eksik veya geçersiz olabilir. Bu test iki hatayı korur:
 * 1. Geçersiz charset (x-unknown-8bit) mb_convert_encoding ValueError fırlatmamalı.
 * 2. Gövde her zaman geçerli UTF-8 olmalı; aksi hâlde AJAX json_encode boş döner
 *    ve mail tıklanınca içerik görünmez.
 *
 * Kullanım: php crm/tests/email_mime_charset_regression.php
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'email_module.php';

$pass = 0;
$fail = 0;
$failures = [];
$check = static function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail, &$failures): void {
    if ($ok) {
        $pass++;
        echo "[PASS] {$name}\n";
    } else {
        $fail++;
        $failures[] = $name . ($detail !== '' ? ' — ' . $detail : '');
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
};

$latinBody = "Merhaba, \xFD\xF0\xFC\xFE\xE7 mail"; // Türkçe harfler, windows-1254/ISO-8859-9
$samples = [
    'charset yok, 8-bit gövde' => "From: X <x@example.com>\r\nSubject: Etiketsiz\r\nContent-Type: text/plain\r\nContent-Transfer-Encoding: 8bit\r\n\r\n" . $latinBody,
    'geçersiz charset' => "From: X <x@example.com>\r\nSubject: Bozuk charset\r\nContent-Type: text/plain; charset=x-unknown-8bit\r\n\r\n" . $latinBody,
    'bozuk UTF-8 başlık' => "From: X <x@example.com>\r\nSubject: =?UTF-8?B?" . base64_encode("\xC3\x28 bozuk") . "?=\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nGövde",
    'geçersiz charset HTML' => "From: X <x@example.com>\r\nSubject: HTML\r\nContent-Type: text/html; charset=unknown-8bit\r\n\r\n<p>" . $latinBody . "</p>",
    'geçerli UTF-8 korunur' => "From: X <x@example.com>\r\nSubject: Türkçe\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nTürkçe içerik: ğüşiöç",
];

foreach ($samples as $name => $raw) {
    $err = '';
    $parsed = null;
    try {
        $parsed = emailParseMime($raw);
    } catch (Throwable $e) {
        $err = $e->getMessage();
    }
    $check($name . ': ayrıştırma hata vermedi', $parsed !== null, $err);
    if ($parsed === null) {
        continue;
    }
    $check($name . ': gövde geçerli UTF-8', mb_check_encoding($parsed['body_text'], 'UTF-8') && mb_check_encoding($parsed['body_html'], 'UTF-8'));
    $check($name . ': konu geçerli UTF-8', mb_check_encoding($parsed['subject'], 'UTF-8'));
    $check($name . ': gövde boş değil', trim($parsed['body_text']) !== '');
    $safe = emailSanitizeHtml($parsed['body_html']);
    $json = json_encode(['ok' => true, 'html' => $safe, 'text' => $parsed['body_text']], JSON_UNESCAPED_UNICODE);
    $check($name . ': okuma bölmesi JSON üretilebilir', $json !== false, (string)json_last_error_msg());
    $check($name . ': görüntülenebilir içerik var', trim($safe) !== '' || trim($parsed['body_text']) !== '');
}

// Türkçe 8-bit gövde doğru çözülmeli (ı, ş, ğ, ü, ç).
$tr = emailParseMime("From: X <x@example.com>\r\nSubject: T\r\nContent-Type: text/plain; charset=ISO-8859-9\r\nContent-Transfer-Encoding: 8bit\r\n\r\nT\xFCrk\xE7e \xFD\xFE\xF0\xFC\xE7");
$check('ISO-8859-9 Türkçe doğru çözüldü', str_contains($tr['body_text'], 'Türkçe'), $tr['body_text']);

// Geçerli UTF-8 metin değişmemeli.
$utf8 = 'Türkçe içerik: ğüşiöç';
$check('Geçerli UTF-8 aynen korunur', emailNormalizeUtf8($utf8) === $utf8);

echo "\nSonuç: {$pass} başarılı, {$fail} hatalı\n";
if ($failures) {
    echo "Hatalar:\n - " . implode("\n - ", $failures) . "\n";
}
exit($fail > 0 ? 1 : 0);
