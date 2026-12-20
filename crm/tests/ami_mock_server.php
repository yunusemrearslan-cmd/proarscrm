<?php
// Mock AMI sunucusu - ayrı süreç olarak çalışır
// Kullanım: php crm/tests/ami_mock_server.php <port> <output_file>
$port = (int)($argv[1] ?? 0);
$outputFile = $argv[2] ?? '';

if ($port <= 0 || $outputFile === '') {
    fwrite(STDERR, "Usage: php ami_mock_server.php <port> <output_file>\n");
    exit(1);
}

$server = stream_socket_server("tcp://127.0.0.1:$port", $errno, $errstr);
if (!$server) {
    fwrite(STDERR, "Server error: $errstr\n");
    exit(1);
}
stream_set_timeout($server, 15);

$conn = @stream_socket_accept($server, 15);
if (!$conn) {
    fwrite(STDERR, "Accept timeout\n");
    exit(1);
}
stream_set_timeout($conn, 5);

// AMI greeting
fwrite($conn, "Asterisk Call Manager/1.0\r\n");

// Read login action
$loginBuf = '';
while (!feof($conn)) {
    $line = fgets($conn, 4096);
    if ($line === false) break;
    $loginBuf .= $line;
    if (trim($line) === '') break;
}

// Send login success
fwrite($conn, "Response: Success\r\nMessage: Authentication accepted\r\n\r\n");

// Read Originate action
$origBuf = '';
while (!feof($conn)) {
    $line = fgets($conn, 4096);
    if ($line === false) break;
    $origBuf .= $line;
    if (trim($line) === '') break;
}

// Write received message to output file
file_put_contents($outputFile, $origBuf);

// Send success response
fwrite($conn, "Response: Success\r\nMessage: Originate successfully queued\r\n\r\n");

fclose($conn);
fclose($server);
exit(0);
