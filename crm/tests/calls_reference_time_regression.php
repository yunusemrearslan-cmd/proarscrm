<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - callsReferenceTime ve answered_at SQL regresyon testi
 *
 * - callsReferenceTime() doğru değer döndürür (answered_at varsa onu, yoksa started_at).
 * - calls.php ve calls_api.php içinde answered_at SQL'i parametre bağlama kullanır
 *   (MySQL date() fonksiyonu değil, PHP date()).
 *
 * Kullanım: php crm/tests/calls_reference_time_regression.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'calls.php';

$pass = 0;
$fail = 0;
$failures = [];
$check = static function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail, &$failures): void {
    if ($ok) { $pass++; echo "[PASS] {$name}\n"; }
    else { $fail++; $failures[] = $name . ($detail !== '' ? ' — ' . $detail : ''); echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
};

// --- callsReferenceTime() tests ---

// 1. answered_at present returns answered_at
$call = ['answered_at' => '2026-01-01 12:00:00', 'started_at' => '2026-01-01 11:00:00'];
$check('callsReferenceTime returns answered_at when present', callsReferenceTime($call) === '2026-01-01 12:00:00');

// 2. answered_at empty returns started_at
$call = ['answered_at' => '', 'started_at' => '2026-01-01 11:00:00'];
$check('callsReferenceTime returns started_at when answered_at empty', callsReferenceTime($call) === '2026-01-01 11:00:00');

// 3. answered_at null returns started_at
$call = ['answered_at' => null, 'started_at' => '2026-01-01 11:00:00'];
$check('callsReferenceTime returns started_at when answered_at null', callsReferenceTime($call) === '2026-01-01 11:00:00');

// 4. both empty returns empty string
$call = ['answered_at' => '', 'started_at' => ''];
$check('callsReferenceTime returns empty when both empty', callsReferenceTime($call) === '');

// 5. missing keys returns empty string
$call = [];
$check('callsReferenceTime returns empty for empty array', callsReferenceTime($call) === '');

// 6. answered_at wins even when started_at is missing
$call = ['answered_at' => '2026-01-01 12:00:00'];
$check('callsReferenceTime returns answered_at without started_at', callsReferenceTime($call) === '2026-01-01 12:00:00');

// 7. missing answered_at falls back to started_at
$call = ['started_at' => '2026-01-01 11:00:00'];
$check('callsReferenceTime returns started_at without answered_at key', callsReferenceTime($call) === '2026-01-01 11:00:00');

// --- answered_at SQL binding checks ---

$callsPath = __DIR__ . '/../includes/calls.php';
$callsApiPath = __DIR__ . '/../includes/calls_api.php';
$callsSource = (string)file_get_contents($callsPath);
$callsApiSource = (string)file_get_contents($callsApiPath);

$inlineDatePattern = "/answered_at\s*=\s*(?:date|now|current_timestamp)\s*\(/i";
$inlineConcatPattern = "/answered_at\s*=\s*['\"]\s*['\"]\s*\.\s*date\s*\(/i";

// 8. calls.php: both answered transitions (originate event and answered event) bind a PHP timestamp.
$callsPlaceholders = preg_match_all('/answered_at\s*=\s*\?/', $callsSource);
$check('calls.php has two answered_at placeholder updates', $callsPlaceholders === 2, 'count=' . $callsPlaceholders);
$countBoundAnsweredUpdates = static function (string $source): int {
    $count = 0;
    foreach (preg_split('/\R/', $source) as $line) {
        if (str_contains($line, 'answered_at = ?') && str_contains($line, "date('Y-m-d H:i:s')") && str_contains($line, '$callId')) {
            $count++;
        }
    }
    return $count;
};
$callsBound = $countBoundAnsweredUpdates($callsSource);
$check('calls.php binds date() for every answered_at update', $callsBound === 2, 'count=' . $callsBound);
$check('calls.php has no SQL date function for answered_at', preg_match($inlineDatePattern, $callsSource) !== 1);
$check('calls.php has no concatenated PHP date in answered_at SQL', preg_match($inlineConcatPattern, $callsSource) !== 1);

// 9. calls_api.php: answer control uses the same placeholder binding.
$apiPlaceholders = preg_match_all('/answered_at\s*=\s*\?/', $callsApiSource);
$check('calls_api.php has one answered_at placeholder update', $apiPlaceholders === 1, 'count=' . $apiPlaceholders);
$apiBound = $countBoundAnsweredUpdates($callsApiSource);
$check('calls_api.php binds date() for answered_at update', $apiBound === 1, 'count=' . $apiBound);
$check('calls_api.php has no SQL date function for answered_at', preg_match($inlineDatePattern, $callsApiSource) !== 1);
$check('calls_api.php has no concatenated PHP date in answered_at SQL', preg_match($inlineConcatPattern, $callsApiSource) !== 1);

// 10. calls.php must have callsReferenceTime function defined
$check('callsReferenceTime function exists', function_exists('callsReferenceTime'));

echo "\nSonuc: {$pass} basarili, {$fail} hatali\n";
if ($failures) echo "Hatalar:\n - " . implode("\n - ", $failures) . "\n";
exit($fail > 0 ? 1 : 0);