<?php
/**
 * Proars CRM - CLI dis zaman asimi yardimcisi
 *
 * Uzun surebilecek ag/servis kontrollerini ayri bir cocuk surecte calistirir
 * ve sure siniri asilinca surec agacini sonlandirir. Boylece ic baglanti
 * zaman asimlari calismasa bile komut sonsuza kadar bloklanmaz.
 */
declare(strict_types=1);

if (!function_exists('cliOuterTimeoutFromArgs')) {
    /**
     * --outer-timeout=SN veya ortam degiskeninden dis zaman asimini okur.
     */
    function cliOuterTimeoutFromArgs(array $argv, string $envName, float $default, float $max = 600.0): float
    {
        $value = $default;
        foreach (array_slice($argv, 1) as $arg) {
            if (preg_match('/^--outer-timeout=(\d+(?:\.\d+)?)$/', (string)$arg, $m)) {
                $value = (float)$m[1];
                break;
            }
        }
        if ($value === $default) {
            $envValue = getenv($envName);
            if ($envValue !== false && is_numeric($envValue)) {
                $value = (float)$envValue;
            }
        }
        return max(1.0, min($max, $value));
    }
}

if (!function_exists('cliRunWithOuterTimeout')) {
    /**
     * Komutu cocuk surecte calistirir; sinir asilirsa cocuk surec agacini oldurur.
     */
    function cliRunWithOuterTimeout(string $label, float $timeoutSeconds, ?string $timeoutCode = null): void
    {
        if (getenv('PROARS_CLI_OUTER_TIMEOUT_CHILD') === '1') {
            return;
        }
        $timeoutSeconds = max(1.0, $timeoutSeconds);
        $script = (string)($_SERVER['SCRIPT_FILENAME'] ?? $argv[0] ?? '');
        $args = array_slice((array)($_SERVER['argv'] ?? []), 1);
        $cmd = array_merge([PHP_BINARY, $script], $args);

        $env = getenv();
        if (!is_array($env)) {
            $env = [];
        }
        $env['PROARS_CLI_OUTER_TIMEOUT_CHILD'] = '1';

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => STDOUT,
            2 => STDERR,
        ];
        $proc = @proc_open($cmd, $descriptors, $pipes, null, $env);
        if (!is_resource($proc)) {
            fwrite(STDERR, $label . ' baslatilamadi.' . PHP_EOL);
            exit(1);
        }
        if (isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
        }

        $deadline = microtime(true) + $timeoutSeconds;
        $timedOut = false;
        $status = ['running' => true, 'exitcode' => -1, 'pid' => 0];
        while (true) {
            $status = proc_get_status($proc);
            if (!$status['running']) {
                break;
            }
            if (microtime(true) >= $deadline) {
                $timedOut = true;
                break;
            }
            usleep(20000);
        }

        if ($timedOut) {
            $pid = (int)($status['pid'] ?? 0);
            if (PHP_OS_FAMILY === 'Windows' && $pid > 0) {
                @exec('taskkill /F /T /PID ' . $pid . ' >NUL 2>NUL');
            } else {
                @proc_terminate($proc, 9);
            }
            $killDeadline = microtime(true) + 2.0;
            while (microtime(true) < $killDeadline) {
                $after = proc_get_status($proc);
                if (!$after['running']) {
                    break;
                }
                usleep(20000);
            }
            $still = proc_get_status($proc);
            if ($still['running']) {
                @proc_terminate($proc, 9);
            }
            @proc_close($proc);
            $seconds = rtrim(rtrim(number_format($timeoutSeconds, 2, '.', ''), '0'), '.');
            fwrite(STDERR, $label . ' dis zaman asimi (' . $seconds . ' sn).' . PHP_EOL);
            if ($timeoutCode !== null && $timeoutCode !== '') {
                fwrite(STDERR, 'Kod: ' . $timeoutCode . PHP_EOL);
            }
            exit(124);
        }

        $exitCode = (int)($status['exitcode'] ?? -1);
        $closeCode = proc_close($proc);
        if ($exitCode < 0) {
            $exitCode = (int)$closeCode;
        }
        exit($exitCode);
    }
}
