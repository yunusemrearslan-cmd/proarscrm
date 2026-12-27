<?php
/**
 * run_regression.php guard regresyon testi.
 *
 * Runner'dan kacak sayaci (qaLeakCount) ve kosu gecmisi (qa_test_history.json)
 * kaydinin sessizce silinmesini engeller. Kayit, shutdown fonksiyonunun
 * icinde kalmali; boylece erken cikislarda da yazilir.
 *
 * Calistirma: php crm/tests/runner_history_guard_regression.php
 */
declare(strict_types=1);

$results = ['pass' => 0, 'fail' => 0, 'failures' => []];

function t(string $name, bool $cond, string $detail = ''): void
{
    global $results;
    if ($cond) {
        $results['pass']++;
        echo "[PASS] {$name}\n";
    } else {
        $results['fail']++;
        $results['failures'][] = $name . ($detail !== '' ? ' - ' . $detail : '');
        echo "[FAIL] {$name}" . ($detail !== '' ? " - {$detail}" : '') . "\n";
    }
}

$runner = __DIR__ . '/run_regression.php';
$src = is_file($runner) ? (string)file_get_contents($runner) : '';

t('run_regression.php exists', $src !== '');

t('qaLeakCount() is defined', str_contains($src, 'function qaLeakCount'));
t('qaLeakCount() is called', substr_count($src, 'qaLeakCount(') >= 2);

t('history file name is used', str_contains($src, 'qa_test_history.json'));

// The history write must sit inside the shutdown function.
$shutdownAt = strpos($src, 'register_shutdown_function');
$shutdownBody = '';
if ($shutdownAt !== false) {
    $rest = substr($src, $shutdownAt);
    $end = strpos($rest, "\n});");
    $shutdownBody = $end === false ? $rest : substr($rest, 0, $end);
}

t('shutdown function exists', $shutdownBody !== '');
t('history write is inside the shutdown function', str_contains($shutdownBody, 'qa_test_history.json') && str_contains($shutdownBody, 'file_put_contents'));
t('shutdown function runs qaLeakCount()', str_contains($shutdownBody, 'qaLeakCount('));

echo "\nSonuc: {$results['pass']} gecti, {$results['fail']} basarisiz.\n";
if ($results['fail'] > 0) {
    foreach ($results['failures'] as $failure) {
        echo " - {$failure}\n";
    }
    exit(1);
}
