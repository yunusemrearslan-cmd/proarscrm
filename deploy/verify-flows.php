<?php
/**
 * Proars CRM · IT SM — dağıtım sonrası OTURUMLU akış doğrulaması
 *
 * postdeploy.php ortam/şema/yüzey kontrollerini yapar; bu betik gerçek bir
 * kullanıcı oturumu açıp çift döviz teklif akışını ve IT SM erişilebilirliğini
 * HTTP üzerinden ölçer.
 *
 * Kullanım:
 *   php deploy/verify-flows.php --url="http://127.0.0.1:8085" \
 *        --user=qa_temp --pass='QaTemp!2026' --quote-id=1
 *
 * Çıkış kodu: 0 = tüm kontroller geçti, 1 = en az bir başarısız kontrol.
 */

require_once __DIR__ . '/_lib.php';

$opts    = getopt('', ['url:', 'user:', 'pass:', 'quote-id::']);
$url     = rtrim((string)($opts['url'] ?? 'http://127.0.0.1:8085'), '/');
$user    = (string)($opts['user'] ?? '');
$pass    = (string)($opts['pass'] ?? '');
$quoteId = (int)($opts['quote-id'] ?? 1);

/** Oturum çerez dosyası (tek örnek, betik sonunda silinir). */
function req_jar(): string
{
    static $jar = '';
    if ($jar === '') {
        $jar = (string)tempnam(sys_get_temp_dir(), 'proars_ck');
    }
    return $jar;
}

/** Oturum çerezini taşıyan istek. */
function req(string $url, ?array $post = null): array
{
    return http_get($url, $post, 20, req_jar());
}

// --- 1) CRM oturumu -------------------------------------------------------
[$code] = req($url . '/crm/index.php');
check('CRM giriş sayfası açılıyor', $code === 200, 'HTTP ' . $code);

[$code, , $headers] = req($url . '/crm/index.php', ['username' => $user, 'password' => $pass]);
$location = $headers['location'] ?? '-';
check(
    'CRM oturumu açıldı',
    in_array($code, [301, 302], true) && stripos($location, 'dashboard.php') !== false,
    'HTTP ' . $code . ' → ' . $location
);

[$code] = req($url . '/crm/dashboard.php');
check('oturumlu /crm/dashboard.php', $code === 200, 'HTTP ' . $code);

// --- 2) Çift döviz teklif formu ------------------------------------------
[$code, $body] = req($url . '/crm/modules/quotes/form.php');
check('teklif formu açılıyor', $code === 200, 'HTTP ' . $code);

foreach ([
    'second_currency'     => 'ikinci para birimi alanı',
    'syncRateUi'          => 'kur/uyarı sahibi JS',
    'isValidCurrencyCode' => 'para birimi kod doğrulaması',
    'get_rate.php'        => 'TCMB kur servisi çağrısı',
    'calcAllTotals'       => 'toplam hesaplayıcı',
] as $needle => $label) {
    check('form.php: ' . $label, strpos($body, $needle) !== false);
}

// --- 3) TCMB kur servisi: geçerli, aynı çift, geçersiz kod ----------------
foreach ([
    ['USD', 'TRY', false, 'get_rate USD→TRY'],
    ['USD', 'USD', true, 'get_rate aynı para birimi reddediliyor'],
    ['XYZ', 'TRY', true, 'get_rate geçersiz kod reddediliyor'],
] as [$from, $to, $expectError, $label]) {
    [$code, $body] = req($url . '/crm/modules/quotes/get_rate.php?from=' . $from . '&to=' . $to);
    $rate = json_decode($body, true);
    $ok = $code === 200 && is_array($rate);
    $ok = $ok && ($expectError
        ? isset($rate['error'])
        : isset($rate['rate']) && (float)$rate['rate'] > 0);
    check($label, $ok, trim(substr($body, 0, 120)));
}

// --- 4) Kayıtlı çift dövizli teklifin görünümü ---------------------------
[$code, $body] = req($url . '/crm/modules/quotes/view.php?id=' . $quoteId);
check('teklif görünümü açılıyor (id=' . $quoteId . ')', $code === 200, 'HTTP ' . $code);

// Kur sabit değil: ikinci döviz tutarının biçimlenmiş olarak görünmesi yeterli
$hasSecondAmount = (bool)preg_match('/\d{1,3}(?:\.\d{3})*,\d{2}\s*(?:\$|€|£)/u', $body);
check('görünümde ikinci döviz tutarı biçimli', $hasSecondAmount, 'id=' . $quoteId);

[$code, $body] = req($url . '/crm/modules/quotes/pdf.php?id=' . $quoteId);
check('teklif PDF üretiliyor', $code === 200 && strncmp($body, '%PDF', 4) === 0, 'HTTP ' . $code . ' · ' . strlen($body) . ' bayt');

[$code, $body] = req($url . '/crm/modules/quotes/index.php');
check('teklif listesi açılıyor', $code === 200 && strpos($body, 'teklif') !== false, 'HTTP ' . $code);

// --- 5) IT SM erişilebilirliği -------------------------------------------
/** IT SM sayfasını getirir; oturum istenirse aynı kimlikle bir kez giriş yapar. */
function itsm_page(string $url, string $path, string $user, string $pass): array
{
    [$code, $body] = req($url . $path);
    if (in_array($code, [301, 302], true)) {
        req($url . '/itsm/index.php', ['username' => $user, 'password' => $pass]);
        [$code, $body] = req($url . $path);
    }
    return [$code, $body];
}

[$code] = itsm_page($url, '/itsm/', $user, $pass);
check('IT SM: /itsm/', $code === 200, 'HTTP ' . $code);

[$code, $body] = itsm_page($url, '/itsm/tickets.php', $user, $pass);
check('IT SM: /itsm/tickets.php', $code === 200, 'HTTP ' . $code);

$thCount  = preg_match_all('/<th\b/i', $body);
$scopedTh = preg_match_all('/<th\b[^>]*\bscope=/i', $body);
check('IT SM bilet listesi <th scope>', $thCount > 0 && $thCount === $scopedTh, "$scopedTh/$thCount th scope taşıyor");
check('IT SM "içeriğe geç" bağlantısı', (bool)preg_match('/skip(-|_)?link|içeriğe geç/iu', $body));

[$code, $body] = itsm_page($url, '/itsm/ticket_new.php', $user, $pass);
check('IT SM: /itsm/ticket_new.php', $code === 200, 'HTTP ' . $code);

$labels  = preg_match_all('/<label\b/i', $body);
$forAttr = preg_match_all('/<label\b[^>]*\bfor=/i', $body);
check('IT SM yeni bilet formu <label> etiketli', $labels > 0 && $labels === $forAttr, "$forAttr/$labels label for= taşıyor");

@unlink(req_jar());

report('SONUÇ', 48);
