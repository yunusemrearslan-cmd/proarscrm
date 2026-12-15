<?php
/**
 * Proars CRM · IT SM — deploy doğrulama yardımcıları
 *
 * postdeploy.php ve verify-flows.php'nin ortak kullandığı küçük yardımcı katman:
 * kontrol kaydı, HTTP istemcisi ve rapor çıktısı. Tek yerde tutulur ki iki
 * betiğin çıktı biçimi ve çıkış kodu davranışı ayrışmasın.
 */

/**
 * Kontrol durumunu fonksiyon statiğinde tutar (global değişken yok).
 *
 * @return array{rows: array<int, array{0:string,1:string,2:string}>, fail: int}
 */
function &dc_state(): array
{
    static $state = ['rows' => [], 'fail' => 0];
    return $state;
}

/** PASS/FAIL satırı ekler; FAIL sayacı çıkış kodunu belirler. */
function check(string $name, bool $ok, string $detail = ''): void
{
    $state = &dc_state();
    $state['rows'][] = [$ok ? 'PASS' : 'FAIL', $name, $detail];
    if (!$ok) {
        $state['fail']++;
    }
}

/** Bloklamayan uyarı satırı (ör. kurulu olmayan opsiyonel eklenti). */
function warn(string $name, string $detail = ''): void
{
    $state = &dc_state();
    $state['rows'][] = ['WARN', $name, $detail];
}

/**
 * HTTP isteği; yönlendirme takip edilmez, durum kodu ve başlıklar döner.
 *
 * @return array{0:int, 1:string, 2:array<string,string>}
 */
function http_get(string $url, ?array $post = null, int $timeout = 10, ?string $cookieJar = null): array
{
    $ch = curl_init($url);
    $headers = [];
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$headers): int {
            $p = strpos($line, ':');
            if ($p !== false) {
                $headers[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
            }
            return strlen($line);
        },
    ];
    if ($cookieJar !== null) {
        $options[CURLOPT_COOKIEJAR] = $cookieJar;
        $options[CURLOPT_COOKIEFILE] = $cookieJar;
    }
    if ($post !== null) {
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = http_build_query($post);
    }
    curl_setopt_array($ch, $options);
    $body = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$code, $body, $headers];
}

/** Kontrol tablosunu basar ve uygun çıkış kodunu verir. */
function report(string $title = 'SONUÇ', int $nameWidth = 44): void
{
    $state = &dc_state();
    printf("%-5s %-{$nameWidth}s %s\n", $title, 'KONTROL', 'DETAY');
    echo str_repeat('-', $nameWidth + 52), "\n";
    foreach ($state['rows'] as [$state_, $name, $detail]) {
        printf("%-5s %-{$nameWidth}s %s\n", $state_, $name, $detail);
    }
    echo str_repeat('-', $nameWidth + 52), "\n";
    printf("Sonuç: %d başarısız kontrol\n", $state['fail']);
    exit($state['fail'] === 0 ? 0 : 1);
}
