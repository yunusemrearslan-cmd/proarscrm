<?php
declare(strict_types=1);
$root = __DIR__;

$appFile = $root . '/crm/config/app.php';
$app = file_get_contents($appFile);
if (!str_contains($app, 'guardDbName')) {
    $needle = "date_default_timezone_set('Europe/Istanbul');";
    $guard = <<<'PHP'

// Regression tests must never run against a non-QA database.
// This guard applies only when the entry script lives under crm/tests.
$guardScript = (string)($_SERVER['SCRIPT_FILENAME'] ?? '');
$guardTestsDir = realpath(__DIR__ . '/../tests');
$guardScriptReal = $guardScript !== '' ? realpath($guardScript) : false;
if ($guardTestsDir !== false && $guardScriptReal !== false
    && str_starts_with($guardScriptReal, $guardTestsDir . DIRECTORY_SEPARATOR)) {
    $guardDbName = (string)(getenv('CRM_DB_NAME') ?: '');
    if (!str_starts_with($guardDbName, 'proars_crm_qa_')) {
        fwrite(STDERR, "Bu test yalnız QA veritabanında çalışır (CRM_DB_NAME=proars_crm_qa_... veya run_regression.php).\n");
        exit(2);
    }
}
PHP;
    $app = str_replace($needle, $needle . $guard, $app);
    file_put_contents($appFile, $app);
}

$helperFile = $root . '/crm/tests/qa_db_helper.php';
$helper = file_get_contents($helperFile);
$helper = preg_replace('/\/\/ Santral testleri yalniz QA veritabaninda calisir; canli veriye dokunmaz\.\r?\nfunction qaRequireTelephonyTestDatabase\(\): void \{.*?\n\}\r?\n\r?\n/s', '', $helper, 1);
if (str_contains($helper, 'qaRequireTelephonyTestDatabase')) {
    fwrite(STDERR, "helper function removal failed\n");
    exit(1);
}
file_put_contents($helperFile, $helper);

$tests = glob($root . '/crm/tests/telephony_*_regression.php') ?: [];
foreach ($tests as $file) {
    $c = file_get_contents($file);
    $c = preg_replace('/^qaRequireTelephonyTestDatabase\(\);\r?\n/m', '', $c);
    if (str_contains($c, 'qaRequireTelephonyTestDatabase')) {
        fwrite(STDERR, "call removal failed: $file\n");
        exit(1);
    }
    if (basename($file) === 'telephony_worker_health_check_regression.php'
        && !str_contains($c, "config/app.php")) {
        $c = preg_replace(
            "/(require_once __DIR__ \. '\/qa_db_helper\.php';\r?\n)/",
            "$1require_once __DIR__ . '/../config/app.php';\n",
            $c,
            1
        );
    }
    file_put_contents($file, $c);
}
echo "applied\n";
