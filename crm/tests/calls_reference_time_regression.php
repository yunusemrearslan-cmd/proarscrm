<?php
/**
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

// --- answered_at SQL binding checks ---

// 6. calls.php must use parameter binding for answered_at (not inline date())
$callsSource = (string)file_get_contents(__DIR__ . '/../includes/calls.php');
$hasInlineDateInCalls = preg_match("/answered_at\s*=\s*date\('Y-m-d H:i:s'\)/", $callsSource) === 1;
$check('calls.php uses parameter binding for answered_at', !$hasInlineDateInCalls);

// 7. calls_api.php must use parameter binding for answered_at
$callsApiSource = (string)file_get_contents(__DIR__ . '/../includes/calls_api.php');
$hasInlineDateInApi = preg_match("/answered_at\s*=\s*date\('Y-m-d H:i:s'\)/", $callsApiSource) === 1;
$check('calls_api.php uses parameter binding for answered_at', !$hasInlineDateInApi);

// 8. calls.php must have callsReferenceTime function defined
$check('callsReferenceTime function exists', function_exists('callsReferenceTime'));

echo "\nSonuc: {$pass} basarili, {$fail} hatali\n";
if ($failures) echo "Hatalar:\n - " . implode("\n - ", $failures) . "\n";
exit($fail > 0 ? 1 : 0);