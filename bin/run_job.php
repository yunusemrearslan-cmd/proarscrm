<?php
/**
 * Proars CRM - background job wrapper.
 *
 * Usage:
 *   php bin/run_job.php <job_key>
 *
 * Runs the job's CLI script, captures output/errors and records the last run
 * in crm/storage/job_status/<job_key>.json for the status page.
 *
 * A job script that ends with exit() can report failure by setting
 * $GLOBALS['crm_job_exit_code'] = 1 before exit(); the wrapper records that
 * value as the job exit code.
 *
 * Repository copy (source of truth): bin/run_job.php
 * Deploy copy: <deploy_root>/bin/run_job.php, next to <deploy_root>/crm/
 * See docs/BACKGROUND_JOBS.md for deployment and Task Scheduler setup.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "This script can only run from the command line.\n";
    exit(1);
}

require_once __DIR__ . '/../crm/config/app.php';
require_once __DIR__ . '/../crm/includes/job_status.php';

$jobKey = trim((string)($argv[1] ?? ''));
$definitions = jobStatusDefinitions();
if ($jobKey === '' || !isset($definitions[$jobKey])) {
    fwrite(STDERR, "Usage: php bin/run_job.php <job_key>\nAvailable: " . implode(', ', array_keys($definitions)) . "\n");
    exit(1);
}

$def = $definitions[$jobKey];
$projectRoot = dirname(__DIR__);
$scriptPath = $projectRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $def['script']);
$startedAt = date('Y-m-d H:i:s');
$startTime = microtime(true);

if (!is_file($scriptPath)) {
    $message = 'Görev betiği bulunamadı: ' . $def['script'];
    jobStatusRecord($jobKey, [
        'status' => 'error',
        'started_at' => $startedAt,
        'finished_at' => date('Y-m-d H:i:s'),
        'duration_s' => round(microtime(true) - $startTime, 2),
        'exit_code' => 1,
        'message' => $message,
        'error' => $message,
    ]);
    fwrite(STDERR, $message . "\n");
    exit(1);
}

// Mark as running while the job executes.
jobStatusRecord($jobKey, [
    'status' => 'running',
    'started_at' => $startedAt,
    'finished_at' => null,
    'duration_s' => null,
    'exit_code' => null,
    'message' => 'Çalışıyor...',
]);

$timeoutSeconds = (int)($def['timeout'] ?? 120);
set_time_limit($timeoutSeconds);

// Output capture
$output = '';
$launchError = '';
$scriptExitCode = 0;

// Register shutdown function BEFORE including the script
// This captures status even if exit() is called in the script
$shutdownCalled = false;
register_shutdown_function(function () use ($jobKey, $startedAt, $startTime, &$output, &$launchError, &$scriptExitCode, &$shutdownCalled) {
    if ($shutdownCalled) {
        return;
    }
    $shutdownCalled = true;

    // A job script that calls exit() cannot pass its exit code back through
    // include. Such a script can set $GLOBALS['crm_job_exit_code'] before
    // exit() to report success or failure to this wrapper.
    if (isset($GLOBALS['crm_job_exit_code'])) {
        $scriptExitCode = (int)$GLOBALS['crm_job_exit_code'];
    }

    if (ob_get_level() > 0) {
        $output = trim(ob_get_clean());
    }
    $combined = trim($output . ($launchError !== '' ? "\n" . $launchError : ''));
    $lines = preg_split('/\r?\n/', $combined) ?: [];
    $lines = array_values(array_filter(array_map('trim', $lines), static fn($line) => $line !== ''));

    if ($launchError !== '') {
        $status = 'error';
        $message = $launchError;
        $error = $launchError;
    } elseif ($scriptExitCode !== 0) {
        $status = 'error';
        $message = 'Görev hata kodu ile bitti: ' . $scriptExitCode;
        $error = $combined !== '' ? $combined : $message;
    } elseif ($jobKey === 'duplicate_invoice_check' && strpos($combined, 'WARNING:') !== false) {
        $status = 'warning';
        $message = $lines ? (string)end($lines) : 'Mükerrer fatura uyarısı var.';
        foreach ($lines as $line) {
            if (strpos($line, 'WARNING:') === 0) {
                $message = $line;
                break;
            }
        }
        $error = '';
    } else {
        $status = 'success';
        $message = $lines ? (string)end($lines) : 'Görev başarıyla tamamlandı.';
        $error = '';
    }

    // Extract retry_count from output (e.g. RETRY_COUNT: 3 from email_sync cron)
    $retryCount = 0;
    if (preg_match('/RETRY_COUNT:\s*(\d+)/', $combined, $m)) {
        $retryCount = (int)$m[1];
    }

    $finishedAt = date('Y-m-d H:i:s');
    $duration = round(microtime(true) - $startTime, 2);

    jobStatusRecord($jobKey, [
        'status' => $status,
        'started_at' => $startedAt,
        'finished_at' => $finishedAt,
        'duration_s' => $duration,
        'exit_code' => $scriptExitCode,
        'message' => $message,
        'error' => $error,
        'output' => $combined,
        'retry_count' => $retryCount,
    ]);

    if ($combined !== '') {
        echo $combined . "\n";
    }
});

// Run the job script directly (no proc_open, avoids S4U hang)
// Suppress only 'constant already defined' warnings during script inclusion.
// CRM/ITSMA bootstrap scripts redefine constants, causing warnings.
// Other warnings/notices are NOT suppressed to avoid hiding real errors.
$warningSuppressionHandler = function (int $level, string $message) {
    if ($level === E_WARNING && str_contains($message, 'Constant') && str_contains($message, 'already defined')) {
        return true; // suppress only constant redefinition warnings
    }
    // Call default handler for all other errors/warnings
    return false;
};
set_error_handler($warningSuppressionHandler);

ob_start();
try {
    $argv = array_merge([$scriptPath], array_map('strval', $def['args'] ?? []));
    $argc = count($argv);
    chdir($projectRoot);
    include $scriptPath;
    $scriptExitCode = 0;
} catch (Throwable $e) {
    $launchError = $e->getMessage();
    $scriptExitCode = 1;
    if (ob_get_level() > 0) {
        $output = ob_get_clean();
    }
    if (ob_get_level() > 0) {
        ob_end_clean();
    }
}
// Restore standard error handlingrestore_error_handler();

