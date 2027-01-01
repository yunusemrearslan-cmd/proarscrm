<?php
/** 
 * Shared helper for starting the fake IMAP server used by QA tests.
 *
 * Provides qaStartFakeImapServer(?int $port = null): ?array which returns
 * [$proc, $port] on success or null on failure.
 */ 
if (!function_exists('qaTestTempDir')) {
    function qaTestTempDir(): string
    {
        $dir = getenv('CRM_TEST_TMP_DIR');
        if ($dir !== false && $dir !== '' && is_dir($dir)) {
            return rtrim($dir, '/\\');
        }
        return rtrim(sys_get_temp_dir(), '/\\');
    }
}

if (!function_exists('qaFreeTcpPort')) {
    function qaFreeTcpPort(): int
    {
        $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if (!$sock) {
            return 0;
        }
        $addr = (string)stream_socket_get_name($sock, false);
        fclose($sock);
        return (int)substr((string)strrchr($addr, ':'), 1);
    }
    
    function qaFakeImapStateFile(int $port): string
    {
        return qaTestTempDir() . DIRECTORY_SEPARATOR . 'fake_imap_state_' . $port . '.json';
    }
}

if (!function_exists('qaStartFakeImapServer')) {
    function qaStartFakeImapServer(?int $port = null, array $extraEnv = []): ?array
    {
        // Port belirlenmemiş veya geçersizse, libre bir port tahsis et
        if ($port === null || $port <= 0) {
            $port = qaFreeTcpPort();
            if ($port <= 0) {
                return null;
            }
        }

        // Python yorumlayıcısı candidate'ları: Windows dışı sistemlerde python3'ü öncelikle dene
        $candidates = [];
        if (PHP_OS_FAMILY !== 'Windows') {
            $candidates[] = ['python3'];
        }
        if (PHP_OS_FAMILY === 'Windows' || !in_array('python3', $candidates)) {
            $candidates[] = ['python'];
        }

        $imapScript = __DIR__ . '/fake_imap_server.py';
        $logFile = qaTestTempDir() . DIRECTORY_SEPARATOR . 'fake_imap_' . getmypid() . '.log';
        $env = getenv();
        $env = is_array($env) ? $env : [];
        foreach ($extraEnv as $key => $value) {
            $env[$key] = (string)$value;
        }
        foreach ($candidates as $pyCmd) {
            $cmd = array_merge($pyCmd, [$imapScript, (string)$port, '--exit-on-stdin-eof']);
            $proc = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $logFile, 'w'], 2 => ['file', $logFile, 'a']], $pipes, null, $env);
            if (!is_resource($proc)) {
                continue;
            }
            $deadline = microtime(true) + 5.0;
            while (microtime(true) < $deadline) {
                $status = proc_get_status($proc);
                if (!$status['running']) {
                    break;
                }
                $probe = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
                if ($probe) {
                    fclose($probe);
                    if (isset($pipes[0]) && is_resource($pipes[0])) {
                        $GLOBALS['qaFakeImapStdinPipes'][] = $pipes[0];
                    }
                    return [$proc, $port];
                }
                usleep(100000);
            }
            if (isset($pipes[0]) && is_resource($pipes[0])) {
                @fclose($pipes[0]);
            }
            @proc_terminate($proc);
            @proc_close($proc);
        }
        return null;
    }
}
