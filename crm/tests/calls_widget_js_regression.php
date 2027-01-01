<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - Çağrı penceresi JS davranış regresyonu (Node ile calls.js çalıştırılır).
 * Kullanım: php crm/tests/calls_widget_js_regression.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

$node = getenv('NODE_BINARY') ?: 'node';
$harness = __DIR__ . '/calls_widget_js_regression.cjs';
$callsJs = dirname(__DIR__) . '/assets/js/calls.js';
$command = [$node, $harness, $callsJs];
$descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
$proc = proc_open($command, $descriptors, $pipes, dirname(__DIR__, 2));
if (!is_resource($proc)) {
    fwrite(STDERR, "Node test süreci başlatılamadı.\n");
    exit(1);
}
fclose($pipes[0]);
$out = stream_get_contents($pipes[1]);
$err = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
$code = proc_close($proc);
echo (string)$out;
if ((string)$err !== '') {
    fwrite(STDERR, (string)$err);
}
exit($code === 0 ? 0 : 1);
