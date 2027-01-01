<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * CI shard coverage check regression test.
 *
 * Uses a fake runner to prove the CI check fails when a test is duplicated,
 * missing, or a shard is empty.
 *
 * Calistirma: php crm/tests/ci_shard_check_regression.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

require_once __DIR__ . '/qa_shard.php';

$pass = 0;
$fail = 0;
$failures = [];

function csc_check(string $name, bool $condition, string $detail = ''): void
{
    global $pass, $fail, $failures;
    if ($condition) {
        $pass++;
        echo "[PASS] {$name}\n";
    } else {
        $fail++;
        $failures[] = $name . ($detail !== '' ? ' - ' . $detail : '');
        echo "[FAIL] {$name}" . ($detail !== '' ? " - {$detail}" : '') . "\n";
    }
}

$suffix = bin2hex(random_bytes(4));
$tmpDir = getenv('CRM_TEST_TMP_DIR') ?: sys_get_temp_dir();
$fakeRunner = $tmpDir . DIRECTORY_SEPARATOR . 'proars_fake_shard_runner_' . $suffix . '.php';
$fakeSource = <<<'PHP'
<?php
$all = ['a', 'b', 'c', 'd', 'e'];
$case = getenv('FAKE_SHARD_CASE') ?: 'valid';
$maps = [
    'valid' => [['a', 'b'], ['c'], ['d'], ['e']],
    'duplicate' => [['a', 'b'], ['c'], ['c'], ['d', 'e']],
    'missing' => [['a', 'b'], ['c'], ['d'], []],
    'empty' => [['a', 'b'], ['c', 'd'], ['e'], []],
];
$total = getenv('CRM_SHARD_TOTAL');
if ($total === false || $total === '') {
    foreach ($all as $name) {
        echo "{$name}: label\n";
    }
    exit(0);
}
$index = (int)getenv('CRM_SHARD_INDEX');
foreach ($maps[$case][$index] ?? [] as $name) {
    echo "{$name}: label\n";
}
PHP;
file_put_contents($fakeRunner, $fakeSource);

$errorsFor = static function (string $case) use ($fakeRunner): array {
    $env = getenv() ?: [];
    $env['FAKE_SHARD_CASE'] = $case;
    return qaShardCheckErrors($fakeRunner, $env, 4);
};

try {
    $validErrors = $errorsFor('valid');
    csc_check('valid shard coverage passes', $validErrors === [], implode('; ', $validErrors));

    $duplicateErrors = $errorsFor('duplicate');
    csc_check(
        'duplicate test fails the CI check',
        $duplicateErrors !== [] && str_contains(implode('; ', $duplicateErrors), 'duplicate c'),
        implode('; ', $duplicateErrors)
    );

    $missingErrors = $errorsFor('missing');
    csc_check(
        'missing test fails the CI check',
        $missingErrors !== [] && str_contains(implode('; ', $missingErrors), 'missing e'),
        implode('; ', $missingErrors)
    );

    $emptyErrors = $errorsFor('empty');
    csc_check(
        'empty shard fails the CI check',
        in_array('shard 3 empty', $emptyErrors, true),
        implode('; ', $emptyErrors)
    );
} catch (Throwable $e) {
    csc_check('test exception', false, $e->getMessage());
} finally {
    if (is_file($fakeRunner)) {
        @unlink($fakeRunner);
    }
}

echo "\nSonuc: {$pass} gecti, {$fail} basarisiz.\n";
if ($fail > 0) {
    foreach ($failures as $failure) {
        echo " - {$failure}\n";
    }
    exit(1);
}
exit(0);
