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

if (!function_exists('cliLoadFactorFromMetrics')) {
    /**
     * CPU yüzdesi ve boş bellek yüzdesinden 1.0-3.0 arası yük çarpanı üretir.
     */
    function cliLoadFactorFromMetrics(?float $cpuPercent, ?float $freeMemoryPercent, float $maxFactor = 3.0): float
    {
        $factor = 1.0;
        if ($cpuPercent !== null && $cpuPercent > 0) {
            $factor += min(1.0, $cpuPercent / 100.0);
        }
        if ($freeMemoryPercent !== null && $freeMemoryPercent >= 0 && $freeMemoryPercent < 15.0) {
            $factor += min(0.5, ((15.0 - $freeMemoryPercent) / 15.0) * 0.5);
        }
        return max(1.0, min($maxFactor, $factor));
    }
}

if (!function_exists('cliRunLoadProbe')) {
    /**
     * Kısa bir sistem bilgisi komutunu sınırlı süreyle çalıştırır.
     */
    function cliRunLoadProbe(array $command, float $timeoutSeconds = 2.5): string
    {
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $pipes = [];
        $proc = @proc_open($command, $descriptors, $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($proc)) {
            return '';
        }
        @fclose($pipes[0]);
        @stream_set_blocking($pipes[1], false);
        @stream_set_blocking($pipes[2], false);
        $out = '';
        $deadline = microtime(true) + max(0.2, $timeoutSeconds);
        $timedOut = false;
        $status = ['running' => true, 'pid' => 0];
        while (true) {
            $out .= (string)@stream_get_contents($pipes[1]);
            @stream_get_contents($pipes[2]);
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
        }
        $out .= (string)@stream_get_contents($pipes[1]);
        @fclose($pipes[1]);
        @fclose($pipes[2]);
        @proc_close($proc);
        return trim($out);
    }
}

if (!function_exists('cliReadSystemLoadMetrics')) {
    /**
     * Sistemin CPU kullanım yüzdesini ve boş bellek yüzdesini döndürür.
     *
     * @return array{0: ?float, 1: ?float}
     */
    function cliReadSystemLoadMetrics(): array
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $script = <<<'PS'
$m = Get-CimInstance Win32_Processor -ErrorAction SilentlyContinue | Measure-Object -Property LoadPercentage -Average
$cpu = if ($m -and $null -ne $m.Average) { [double]$m.Average } else { -1 }
$o = Get-CimInstance Win32_OperatingSystem -ErrorAction SilentlyContinue
$free = if ($o -and [double]$o.TotalVisibleMemorySize -gt 0) { 100.0 * [double]$o.FreePhysicalMemory / [double]$o.TotalVisibleMemorySize } else { -1 }
$inv = [Globalization.CultureInfo]::InvariantCulture
[Console]::WriteLine(('{0}|{1}' -f $cpu.ToString($inv), $free.ToString($inv)))
PS;
            $output = cliRunLoadProbe(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-Command', $script], 2.5);
            $lines = preg_split('/\R/', trim($output)) ?: [];
            $line = trim((string)end($lines));
            if (preg_match('/^(-?\d+(?:\.\d+)?)\|(-?\d+(?:\.\d+)?)$/', $line, $m)) {
                $cpu = (float)$m[1];
                $free = (float)$m[2];
                return [$cpu >= 0 ? min(100.0, $cpu) : null, $free >= 0 ? min(100.0, $free) : null];
            }
            return [null, null];
        }

        $cpuPercent = null;
        $freePercent = null;
        if (function_exists('sys_getloadavg')) {
            $avg = @sys_getloadavg();
            if (is_array($avg) && isset($avg[0])) {
                $cores = (int)(getenv('NUMBER_OF_PROCESSORS') ?: 0);
                if ($cores <= 0 && is_file('/proc/cpuinfo')) {
                    $cores = (int)preg_match_all('/^processor\s*:/m', (string)@file_get_contents('/proc/cpuinfo'));
                }
                if ($cores <= 0) {
                    $cores = 1;
                }
                $cpuPercent = min(100.0, max(0.0, ((float)$avg[0] / $cores) * 100.0));
            }
        }
        if (is_file('/proc/meminfo')) {
            $raw = (string)@file_get_contents('/proc/meminfo');
            if (preg_match('/^MemTotal:\s+(\d+)/m', $raw, $total) && preg_match('/^MemAvailable:\s+(\d+)/m', $raw, $avail)
                && (int)$total[1] > 0) {
                $freePercent = ((int)$avail[1] / (int)$total[1]) * 100.0;
            }
        }
        return [$cpuPercent, $freePercent];
    }
}

if (!function_exists('cliSystemLoadFactor')) {
    /**
     * Ölçülen sistem yüküne göre 1.0-3.0 arası zaman aşımı çarpanı döndürür.
     * envName ile verilen ortam değişkeni ölçüm yerine sabit çarpan verebilir.
     */
    function cliSystemLoadFactor(float $maxFactor = 3.0, string $envName = 'PROARS_CLI_LOAD_FACTOR'): float
    {
        $override = getenv($envName);
        if ($override !== false && is_numeric($override)) {
            return max(1.0, min($maxFactor, (float)$override));
        }
        static $cache = [];
        $key = PHP_OS_FAMILY . ':' . $envName . ':' . $maxFactor;
        $now = microtime(true);
        if (isset($cache[$key]) && ($now - $cache[$key]['at']) < 5.0) {
            return $cache[$key]['factor'];
        }
        [$cpuPercent, $freePercent] = cliReadSystemLoadMetrics();
        $factor = cliLoadFactorFromMetrics($cpuPercent, $freePercent, $maxFactor);
        $cache[$key] = ['at' => $now, 'factor' => $factor];
        return $factor;
    }
}

if (!function_exists('cliLoadAwareTimeout')) {
    /**
     * Temel süreyi yük çarpanıyla uzatır; en fazla base*maxFactor olur.
     */
    function cliLoadAwareTimeout(float $baseSeconds, float $maxFactor = 3.0, string $envName = 'PROARS_CLI_LOAD_FACTOR'): float
    {
        $base = max(0.1, $baseSeconds);
        $factor = cliSystemLoadFactor($maxFactor, $envName);
        return max($base, min($base * $maxFactor, $base * $factor));
    }
}

if (!function_exists('cliOuterTimeoutIsExplicit')) {
    /**
     * Dış zaman aşımı komut satırından veya ortam değişkeninden açıkça verildi mi?
     */
    function cliOuterTimeoutIsExplicit(array $argv, string $envName): bool
    {
        foreach (array_slice($argv, 1) as $arg) {
            if (preg_match('/^--outer-timeout=\d+(?:\.\d+)?$/', (string)$arg)) {
                return true;
            }
        }
        $envValue = getenv($envName);
        return $envValue !== false && is_numeric($envValue) && (float)$envValue > 0;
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
