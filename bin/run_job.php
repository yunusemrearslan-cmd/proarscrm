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

$outFile = tempnam(sys_get_temp_dir(), 'proars_job_out_');
$errFile = tempnam(sys_get_temp_dir(), 'proars_job_err_');
$exitCode = 1;
$output = '';
$stderr = '';
$launchError = '';

try {
    $command = array_merge([PHP_BINARY, $scriptPath], array_map('strval', $def['args'] ?? []));
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['file', $outFile, 'w'],
        2 => ['file', $errFile, 'w'],
    ];
    $proc = proc_open($command, $descriptors, $pipes, $projectRoot);
    if (!is_resource($proc)) {
        $launchError = 'Görev başlatılamadı.';
    } else {
        if (isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
        }
        $exitCode = proc_close($proc);
    }
} catch (Throwable $e) {
    $launchError = $e->getMessage();
}

$output = (string)@file_get_contents($outFile);
$stderr = (string)@file_get_contents($errFile);
@unlink($outFile);
@unlink($errFile);

$combined = trim($output . ($stderr !== '' ? "\n" . $stderr : ''));
$lines = preg_split('/\r?\n/', $combined) ?: [];
$lines = array_values(array_filter(array_map('trim', $lines), static fn($line) => $line !== ''));

if ($launchError !== '') {
    $exitCode = 1;
    $status = 'error';
    $message = $launchError;
    $error = $launchError;
} elseif ($exitCode !== 0) {
    $status = 'error';
    $message = 'Görev hata kodu ile bitti: ' . $exitCode;
    $error = $combined !== '' ? $combined : $message;
} elseif ($jobKey === 'duplicate_invoice_check' && strpos($combined, 'WARNING:') !== false) {
    $status = 'warning';
    $message = $lines ? end($lines) : 'Mükerrer fatura uyarısı var.';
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

$finishedAt = date('Y-m-d H:i:s');
$duration = round(microtime(true) - $startTime, 2);

jobStatusRecord($jobKey, [
    'status' => $status,
    'started_at' => $startedAt,
    'finished_at' => $finishedAt,
    'duration_s' => $duration,
    'exit_code' => $exitCode,
    'message' => $message,
    'error' => $error,
    'output' => $combined,
]);

if ($combined !== '') {
    echo $combined . "\n";
}
exit($exitCode);
