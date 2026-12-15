<?php
/**
 * Yerel SMTP test alıcısı (yalnızca geliştirme).
 * Gelen postaları ekranda ve .localphp/mail-out/ klasöründe .eml olarak saklar.
 *
 * Kullanım: php .localphp/smtp-sink.php [port]
 */
$port = (int)($argv[1] ?? 2525);
$outDir = __DIR__ . '/mail-out';
if (!is_dir($outDir)) {
    mkdir($outDir, 0777, true);
}

$server = stream_socket_server("tcp://127.0.0.1:{$port}", $errno, $errstr);
if (!$server) {
    fwrite(STDERR, "Sunucu açılamadı: {$errstr}\n");
    exit(1);
}
echo "SMTP sink hazır: 127.0.0.1:{$port}\n";

$counter = 0;
while (true) {
    $client = @stream_socket_accept($server, -1);
    if (!$client) {
        continue;
    }

    fwrite($client, "220 localhost Proars CRM test SMTP\r\n");

    $from = '';
    $rcpt = [];
    $inData = false;
    $data = '';

    while (!feof($client)) {
        $line = fgets($client, 8192);
        if ($line === false) {
            break;
        }

        if ($inData) {
            if (rtrim($line, "\r\n") === '.') {
                $inData = false;
                $counter++;
                $file = $outDir . '/mail-' . date('Ymd-His') . '-' . $counter . '.eml';
                file_put_contents($file, $data);
                echo "[+] Mail alındı: {$file} (" . strlen($data) . " bayt) From={$from} To=" . implode(',', $rcpt) . "\n";
                fwrite($client, "250 2.0.0 OK: queued\r\n");
                continue;
            }
            $data .= $line;
            continue;
        }

        $cmd = strtoupper(trim($line));
        echo "< $cmd\n";

        if (str_starts_with($cmd, 'EHLO')) {
            fwrite($client, "250-localhost\r\n250-AUTH LOGIN PLAIN\r\n250-8BITMIME\r\n250 SIZE 26214400\r\n");
        } elseif (str_starts_with($cmd, 'HELO')) {
            fwrite($client, "250 localhost\r\n");
        } elseif (str_starts_with($cmd, 'AUTH LOGIN')) {
            fwrite($client, "334 VXNlcm5hbWU6\r\n"); // Username:
            $user = base64_decode(trim(fgets($client, 8192)));
            fwrite($client, "334 UGFzc3dvcmQ6\r\n"); // Password:
            fgets($client, 8192);
            echo "  auth: {$user}\n";
            fwrite($client, "235 2.7.0 Authentication successful\r\n");
        } elseif (str_starts_with($cmd, 'AUTH PLAIN')) {
            if (strlen($cmd) < 12) {
                fgets($client, 8192);
            }
            fwrite($client, "235 2.7.0 Authentication successful\r\n");
        } elseif (str_starts_with($cmd, 'MAIL FROM')) {
            $from = trim(substr($line, 10));
            fwrite($client, "250 2.1.0 OK\r\n");
        } elseif (str_starts_with($cmd, 'RCPT TO')) {
            $rcpt[] = trim(substr($line, 8));
            fwrite($client, "250 2.1.5 OK\r\n");
        } elseif (str_starts_with($cmd, 'DATA')) {
            fwrite($client, "354 End data with <CR><LF>.<CR><LF>\r\n");
            $inData = true;
            $data = '';
        } elseif (str_starts_with($cmd, 'RSET')) {
            $from = '';
            $rcpt = [];
            fwrite($client, "250 2.0.0 OK\r\n");
        } elseif (str_starts_with($cmd, 'QUIT')) {
            fwrite($client, "221 2.0.0 Bye\r\n");
            break;
        } elseif (str_starts_with($cmd, 'NOOP')) {
            fwrite($client, "250 2.0.0 OK\r\n");
        } else {
            fwrite($client, "502 5.5.2 Command not implemented\r\n");
        }
    }

    fclose($client);
}
