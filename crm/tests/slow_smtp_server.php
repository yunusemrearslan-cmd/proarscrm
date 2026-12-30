<?php
// Slow SMTP mock server: accepts connections but delays greeting.
// Usage: php crm/tests/slow_smtp_server.php <ready_file> <delay_seconds>
$readyFile = (string)($argv[1] ?? '');
$delay = (int)($argv[2] ?? 10);
$socket = stream_socket_server("tcp://127.0.0.1:0", $errno, $errstr);
if (!$socket) {
    if ($readyFile !== '') { @file_put_contents($readyFile, 'ERROR:' . $errstr); }
    fwrite(STDERR, "Failed to bind: $errstr\n");
    exit(1);
}
$name = stream_socket_get_name($socket, false);
$port = 0;
if ($name !== false) {
    $colon = strrpos($name, ':');
    if ($colon !== false) { $port = (int)substr($name, $colon + 1); }
}
stream_set_blocking($socket, true);
if ($readyFile !== '') { @file_put_contents($readyFile, (string)$port); }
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