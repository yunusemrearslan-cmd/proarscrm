<?php
/**
 * Shared helper for starting the fake IMAP server used by QA tests.
 *
 * Provides qaStartFakeImapServer(int $port): ?array which returns
 * [$proc, $port] on success or null on failure.
 */
if (!function_exists('qaStartFakeImapServer')) {
    function qaStartFakeImapServer(int $port): ?array
    {
        $candidates = [];
        $envPython = getenv('CRM_PYTHON_BIN');
        if ($envPython !== false && $envPython !== '') {
            $candidates[] = [$envPython];
        }
        if (PHP_OS_FAMILY === 'Windows') {
            $candidates[] = ['python'];
        } else {
            $candidates[] = ['python3'];
            $candidates[] = ['python'];
        }
        $imapScript = __DIR__ . '/fake_imap_server.py';
        $logFile = sys_get_temp_dir() . '/fake_imap_' . getmypid() . '.log';
        foreach ($candidates as $pyCmd) {
            $cmd = array_merge($pyCmd, [$imapScript, (string)$port]);
            $proc = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $logFile, 'w'], 2 => ['file', $logFile, 'a']], $pipes);
            if (!is_resource($proc)) {
                continue;
            }
            if (isset($pipes[0]) && is_resource($pipes[0])) {
                fclose($pipes[0]);
            }
            $deadline = microtime(true) + 5.0;
            while (microtime(true) < $deadline) {
                $probe = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
                if ($probe) {
                    fclose($probe);
                    return [$proc, $port];
                }
                usleep(100000);
            }
            @proc_terminate($proc);
            @proc_close($proc);
        }
        return null;
    }
}
