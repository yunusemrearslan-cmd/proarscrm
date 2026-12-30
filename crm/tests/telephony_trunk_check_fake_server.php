<?php
/**
 * Proars CRM - telephony_trunk_check.php regresyon testi için sahte AMI/ARI sunucusu.
 *
 * Kullanım:
 *   php telephony_trunk_check_fake_server.php ami <port> <out_file> <ready_file> <trunk> [ami_secret] [ok|authfail|actionfail|slow]
 *   php telephony_trunk_check_fake_server.php ari <port> <out_file> <ready_file> [trunk] [ok|authfail|badjson|slow]
 *
 * Hata modlari: authfail kimlik dogrulama hatasi (gizli bilgiyi yanitta yansitir), actionfail AMI
 * eylem hatasi, badjson bozuk JSON yaniti, slow yanit geciktirme (zaman asimi testi).
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

$kind = (string)($argv[1] ?? '');
$port = (int)($argv[2] ?? 0);
$outFile = (string)($argv[3] ?? '');
$readyFile = (string)($argv[4] ?? '');
if ($kind === 'ami') {
    $trunk = trim((string)($argv[5] ?? 'qa-trunk'));
    $amiSecret = (string)($argv[6] ?? '');
    $failMode = (string)($argv[7] ?? 'ok');
} else {
    $trunk = trim((string)($argv[5] ?? 'qa-trunk'));
    $amiSecret = '';
    $failMode = (string)($argv[6] ?? 'ok');
}

if (!in_array($kind, ['ami', 'ari'], true) || $port < 0 || $port > 65535 || $outFile === '' || $readyFile === '') {
    fwrite(STDERR, "Usage: telephony_trunk_check_fake_server.php <ami|ari> <port> <out_file> <ready_file> [trunk] [mode]\n");
    exit(1);
}
if ($port === 0) {
    $bindPort = 0;
} else {
    $bindPort = $port;
}
$server = @stream_socket_server("tcp://127.0.0.1:{$bindPort}", $errno, $errstr);
if (!$server) {
    @file_put_contents($readyFile, 'ERROR:' . $errstr);
    fwrite(STDERR, "Fake server could not bind 127.0.0.1:{$bindPort}: {$errstr}\n");
    exit(1);
}
$name = @stream_socket_get_name($server, false);
$boundPort = $port;
if ($name !== false) {
    $colon = strrpos($name, ':');
    if ($colon !== false) { $boundPort = (int)substr($name, $colon + 1); }
}
@file_put_contents($readyFile, (string)$boundPort);

/**
 * @param array<string,string> $fields
 */
function fakeAmiBlock(array $fields): string
{
    $out = '';
    foreach ($fields as $key => $value) {
        $out .= $key . ': ' . str_replace(["\r", "\n"], ' ', (string)$value) . "\r\n";
    }
    return $out . "\r\n";
}

/**
 * @return array<string,string>
 */
function fakeAmiParse(string $block): array
{
    $fields = [];
    foreach (preg_split('/\r?\n/', trim($block)) ?: [] as $line) {
        $pos = strpos($line, ':');
        if ($pos !== false) {
            $fields[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
        }
    }
    return $fields;
}

function fakeAmiReadBlock($conn): ?string
{
    $lines = [];
    while (($line = fgets($conn, 4096)) !== false) {
        $trim = rtrim($line, "\r\n");
        if ($trim === '') {
            if ($lines) {
                return implode("\n", $lines);
            }
            continue;
        }
        $lines[] = $trim;
    }
    return $lines ? implode("\n", $lines) : null;
}

if ($kind === 'ami') {
    while (true) {
        $conn = @stream_socket_accept($server, 10);
        if (!$conn) {
            break;
        }
        stream_set_timeout($conn, 5);
        if ($failMode === 'slow') {
            // Yanit vermeden baglantiyi acik tut; istemci zaman asimina ugramali.
            sleep(8);
            @fclose($conn);
            continue;
        }
        fwrite($conn, "Asterisk Call Manager/1.0\r\n");
        while (($block = fakeAmiReadBlock($conn)) !== null) {
            if (trim($block) === '') {
                continue;
            }
            file_put_contents($outFile, $block . "\n---\n", FILE_APPEND);
            $f = fakeAmiParse($block);
            $action = strtolower(trim((string)($f['action'] ?? '')));
            $actionId = trim((string)($f['actionid'] ?? ''));
            if ($action === 'login') {
                if ($failMode === 'authfail') {
                    fwrite($conn, fakeAmiBlock([
                        'Response' => 'Error',
                        'Message' => 'Authentication failed for ' . ($f['username'] ?? '') . ' secret ' . ($f['secret'] ?? ''),
                    ]));
                    continue;
                }
                fwrite($conn, fakeAmiBlock([
                    'Response' => 'Success',
                    'Message' => 'Authentication accepted',
                ]));
                continue;
            }
            if ($failMode === 'actionfail') {
                fwrite($conn, fakeAmiBlock([
                    'Response' => 'Error',
                    'ActionID' => $actionId,
                    'Message' => 'Action failed: ' . $action,
                ]));
                continue;
            }
            $response = fakeAmiBlock([
                'Response' => 'Success',
                'ActionID' => $actionId,
                'Message' => $action . ' completed',
            ]);
            if ($action === 'pjsipshowendpoints') {
                fwrite($conn, $response
                    . fakeAmiBlock([
                        'Event' => 'EndpointList',
                        'ActionID' => $actionId,
                        'ObjectName' => $trunk,
                        'DeviceState' => 'Not in use',
                        'State' => 'online',
                        'ActiveChannels' => '0',
                        'Aor' => $trunk,
                        'Contacts' => '1',
                        'MaxContacts' => '1',
                        'Transport' => 'transport-wss',
                        'Disallow' => 'all',
                        'Allow' => 'ulaw,alaw',
                        'Context' => 'ctx-' . $amiSecret,
                    ])
                    . fakeAmiBlock([
                        'Event' => 'EndpointListComplete',
                        'ActionID' => $actionId,
                    ]));
                continue;
            }
            if ($action === 'pjsipshowendpoint') {
                fwrite($conn, $response
                    . fakeAmiBlock([
                        'Event' => 'EndpointDetail',
                        'ActionID' => $actionId,
                        'ObjectName' => $trunk,
                        'DeviceState' => 'Not in use',
                        'ActiveChannels' => '0',
                        'Aor' => $trunk,
                        'Contacts' => '1',
                        'Transport' => 'transport-wss',
                        'Context' => 'ctx-' . $amiSecret,
                    ])
                    . fakeAmiBlock([
                        'Event' => 'ContactDetail',
                        'ActionID' => $actionId,
                        'ObjectName' => $trunk . '/sip:trunk@203.0.113.10:5060',
                        'EndpointName' => $trunk,
                        'Uri' => 'sip:trunk@203.0.113.10:5060',
                        'UserAgent' => 'Asterisk PBX',
                        'Status' => 'Avail',
                        'Qualify' => '1',
                        'RoundtripUsec' => '1234',
                        'ViaAddr' => '203.0.113.10',
                        'ViaPort' => '5060',
                    ])
                    . fakeAmiBlock([
                        'Event' => 'EndpointDetailComplete',
                        'ActionID' => $actionId,
                    ]));
                continue;
            }
            if ($action === 'pjsipshowregistrationsoutbound') {
                fwrite($conn, $response
                    . fakeAmiBlock([
                        'Event' => 'OutboundRegistrationDetail',
                        'ActionID' => $actionId,
                        'ObjectName' => $trunk,
                        'Endpoint' => $trunk,
                        'Status' => 'Registered',
                        'ServerUri' => 'sip:sip.example.invalid',
                        'Expiration' => '3600',
                        'NextReg' => '3500',
                        'RetryInterval' => '60',
                        'MaxRetries' => '10',
                        'Transport' => 'transport-wss',
                    ])
                    . fakeAmiBlock([
                        'Event' => 'OutboundRegistrationDetailComplete',
                        'ActionID' => $actionId,
                    ]));
                continue;
            }
            if ($action === 'pjsipshowcontacts') {
                fwrite($conn, $response
                    . fakeAmiBlock([
                        'Event' => 'ContactList',
                        'ActionID' => $actionId,
                        'ObjectName' => $trunk . '/sip:trunk@203.0.113.10:5060',
                        'EndpointName' => $trunk,
                        'Uri' => 'sip:trunk@203.0.113.10:5060',
                        'UserAgent' => 'Asterisk PBX',
                        'Status' => 'Avail',
                        'Qualify' => '1',
                        'RoundtripUsec' => '1234',
                        'ViaAddr' => '203.0.113.10',
                        'ViaPort' => '5060',
                    ])
                    . fakeAmiBlock([
                        'Event' => 'ContactListComplete',
                        'ActionID' => $actionId,
                    ]));
                continue;
            }
            fwrite($conn, $response);
        }
        fclose($conn);
    }
    fclose($server);
    exit(0);
}

// ARI HTTP fake server
while (true) {
    $conn = @stream_socket_accept($server, 10);
    if (!$conn) {
        break;
    }
    stream_set_timeout($conn, 5);
    $request = '';
    while (!feof($conn)) {
        $line = fgets($conn, 4096);
        if ($line === false) {
            break;
        }
        $request .= $line;
        if (str_contains($request, "\r\n\r\n") || str_contains($request, "\n\n")) {
            break;
        }
    }
    if ($request !== '') {
        file_put_contents($outFile, $request . "\n---\n", FILE_APPEND);
    }
    $firstLine = strtok($request, "\r\n");
    $method = '';
    $path = '';
    if (is_string($firstLine) && preg_match('#^([A-Z]+)\s+(\S+)\s+HTTP/#', $firstLine, $m)) {
        $method = $m[1];
        $path = $m[2];
    }
    if ($failMode === 'slow') {
        sleep(8);
    }
    $authInfo = '';
    if (preg_match('/^Authorization:\s*Basic\s+(\S+)/mi', $request, $am)) {
        $decoded = base64_decode($am[1], true);
        if (is_string($decoded)) { $authInfo = $decoded; }
    }
    if ($failMode === 'authfail') {
        $body = json_encode(['message' => 'Authentication failed for ' . $authInfo], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $statusLine = 'HTTP/1.1 401 Unauthorized';
    } elseif ($failMode === 'badjson') {
        $body = '{"technology":"PJSIP", broken';
        $statusLine = 'HTTP/1.1 200 OK';
    } elseif ($method === 'GET' && preg_match('#^/ari/endpoints/PJSIP/([^?\s]+)$#', $path, $m)) {
        $resource = rawurldecode($m[1]);
        $body = json_encode([
            'technology' => 'PJSIP',
            'resource' => $resource,
            'state' => 'online',
            'channel_ids' => [],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $statusLine = 'HTTP/1.1 200 OK';
    } else {
        $body = json_encode(['message' => 'Not found'], JSON_UNESCAPED_UNICODE);
        $statusLine = 'HTTP/1.1 404 Not Found';
    }
    $body = is_string($body) ? $body : '{}';
    $resp = $statusLine . "\r\n"
        . "Content-Type: application/json\r\n"
        . 'Content-Length: ' . strlen($body) . "\r\n"
        . "Connection: close\r\n\r\n"
        . $body;
    fwrite($conn, $resp);
    fclose($conn);
}
fclose($server);
exit(0);
