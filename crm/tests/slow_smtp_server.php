<?php
// Slow SMTP mock server: accepts connections but delays greeting.
// Usage: php crm/tests/slow_smtp_server.php <port> <delay_seconds>
$port = (int)($argv[1] ?? 19999);
$delay = (int)($argv[2] ?? 10);
$socket = stream_socket_server("tcp://127.0.0.1:{$port}", $errno, $errstr);
if (!$socket) {
    fwrite(STDERR, "Failed to bind: $errstr\n");
    exit(1);
}
stream_set_blocking($socket, true);
while (true) {
    $conn = @stream_socket_accept($socket, 30);
    if (!$conn) continue;
    // Accept connection but delay the greeting
    sleep($delay);
    fwrite($conn, "220 slow-smtp ESMTP\r\n");
    // Read until client disconnects
    while (!feof($conn)) {
        $data = fread($conn, 1024);
        if ($data === false || $data === '') break;
    }
    fclose($conn);
}
fclose($socket);
