<?php
/**
 * Guard test: verify run_regression.php contains qaLeakCount and history tracking.
 * Usage: php crm/tests/test_run_regression_guard.php
 */
declare(strict_types=1);

$source = file_get_contents(__DIR__ . '/run_regression.php');
if ($source === false) {
    fwrite(STDERR, "Cannot read run_regression.php\n");
    exit(1);
}

$errors = [];
if (strpos($source, 'function qaLeakCount') === false) {
    $errors[] = 'qaLeakCount() function is missing';
}
if (strpos($source, 'qa_test_history.json') === false) {
    $errors[] = 'qa_test_history.json tracking is missing';
}
if (strpos($source, 'runRegressionPassed') === false) {
    $errors[] = 'shutdown history persistence (runRegressionPassed global) is missing';
}

if ($errors) {
    foreach ($errors as $e) {
        fwrite(STDERR, "GUARD FAIL: {$e}\n");
    }
    exit(1);
}

echo "Guard OK: qaLeakCount and history tracking present.\n";
exit(0);
