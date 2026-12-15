<?php
/**
 * ajax_dashboard.php'yi tarayıcı yerine CLI'dan çağırır: oturumlu ve oturumsuz.
 *
 * Endpoint oturumsuz istekte http_response_code(401) + exit yapar; bu yüzden
 * sonuçlar register_shutdown_function ile, script 'exit' etse bile basılır.
 */
require __DIR__ . '/../crm/config/app.php';
startSecureSession();

$pdo = getDBConnection();
$uid = (int)$pdo->query("SELECT id FROM users WHERE is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();

$_SERVER['SCRIPT_NAME'] = '/crm/modules/purchase/ajax_dashboard.php';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_HOST'] = '127.0.0.1';

$GLOBALS['RESULTS'] = [];

register_shutdown_function(static function (): void {
    $r = $GLOBALS['RESULTS'];

    echo "--- oturumlu, filtre yok ---\n";
    $j = $r['all']['json'] ?? null;
    if (!is_array($j)) {
        echo '  JSON çözülemedi; gövde: ' . substr((string)($r['all']['body'] ?? ''), 0, 200) . "\n";
    } else {
        foreach (['kpis', 'summary', 'supplierRows', 'productRows', 'monthlyRows', 'riskRows', 'paymentRows', 'openRows', 'recentRows'] as $k) {
            printf("  %-14s %d satır\n", $k, is_array($j[$k] ?? null) ? count($j[$k]) : 0);
        }
        printf("  consolidated   %s %s\n",
            number_format((float)($j['consolidated']['total'] ?? 0), 2, ',', '.'),
            $j['consolidated']['base_currency'] ?? '');
    }

    echo "\n--- oturumlu, status=pending ---\n";
    $p = $r['pending']['json'] ?? null;
    if (is_array($p)) {
        printf("  summary=%d supplierRows=%d productRows=%d\n",
            count($p['summary'] ?? []), count($p['supplierRows'] ?? []), count($p['productRows'] ?? []));
    } else {
        echo '  JSON çözülemedi; gövde: ' . substr((string)($r['pending']['body'] ?? ''), 0, 200) . "\n";
    }

    echo "\n--- oturumsuz (401 beklenir) ---\n";
    echo '  gövde: ' . trim((string)($r['anon']['body'] ?? '(çağrı exit etti, gövde yakalanamadı)')) . "\n";
});

function callEndpoint(string $label, array $get, bool $signedIn, int $uid): void
{
    $_GET = $get;
    if ($signedIn) { $_SESSION['user_id'] = $uid; } else { unset($_SESSION['user_id']); }

    ob_start();
    try {
        require __DIR__ . '/../crm/modules/purchase/ajax_dashboard.php';
    } catch (Throwable $e) {
        ob_end_clean();
        $GLOBALS['RESULTS'][$label] = ['error' => get_class($e) . ': ' . $e->getMessage()];
        return;
    }
    $body = ob_get_clean();
    $GLOBALS['RESULTS'][$label] = ['body' => $body, 'json' => json_decode($body, true)];
}

callEndpoint('all', [], true, $uid);
callEndpoint('pending', ['status' => 'pending'], true, $uid);
callEndpoint('anon', [], false, $uid);   // 401 + exit: script burada bitebilir
