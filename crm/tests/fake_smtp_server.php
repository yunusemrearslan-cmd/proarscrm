<?php
// Minimal fake SMTP server for tests. Handles one connection then exits.
$readyFile = (string)($argv[1] ?? '');
$sock = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
socket_set_option($sock, SOL_SOCKET, SO_REUSEADDR, 1);
socket_bind($sock, '127.0.0.1', 0);
socket_listen($sock);
$boundName = '';
// determine bound port
$addr = '';
$port = 0;
if (socket_getsockname($sock, $addr, $port) === false) {
    // fallback: parse from socket name not available
}
if ($readyFile !== '') { @file_put_contents($readyFile, (string)$port); }
socket_set_option($sock, SOL_SOCKET, SO_RCVTIMEO, ['sec' => 10, 'usec' => 0]);
$c = @socket_accept($sock);
if ($c !== false) {
    socket_write($c, "220 fake ESMTP\r\n");
    $authState = 0;
    while (($line = @socket_read($c, 1024)) !== false && $line !== '') {
        $line = rtrim($line, "\r\n");
        if ($authState === 1) {
            $authState = 2;
            socket_write($c, "334 UGFzc3dvcmQ6\r\n");
            continue;
        }
        if ($authState === 2) {
            $authState = 0;
            socket_write($c, "235 2.7.0 Authentication successful\r\n");
            continue;
        }
        if (stripos($line, 'EHLO') === 0 || stripos($line, 'HELO') === 0) {
            socket_write($c, "250-fake\r\n250-AUTH LOGIN PLAIN\r\n250 OK\r\n");
        } elseif (stripos($line, 'AUTH LOGIN') === 0) {
            $authState = 1;
            socket_write($c, "334 VXNlcm5hbWU6\r\n");
        } elseif (stripos($line, 'AUTH PLAIN') === 0) {
            socket_write($c, "235 2.7.0 Authentication successful\r\n");
        } elseif (stripos($line, 'DATA') === 0) {
            socket_write($c, "354 End data with <CR><LF>.<CR><LF>\r\n");
            while (($l = @socket_read($c, 1024)) !== false && $l !== '') {
                if (trim($l) === '.' || trim($l) === ".\r\n") { break; }
            }
            socket_write($c, "250 2.0.0 OK\r\n");
        } elseif (stripos($line, 'QUIT') === 0) {
            socket_write($c, "221 Bye\r\n");
            break;
        } else {
            socket_write($c, "250 OK\r\n");
        }
    }
    @socket_close($c);
}
@socket_close($sock);
