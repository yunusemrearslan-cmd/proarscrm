<?php
/**
 * Proars CRM / IT SM - Santral taşıma katmanı (AMI TCP, ARI HTTP, ARI WebSocket)
 *
 * Arayüzler testlerde ağ olmadan sahte taşıma ile değiştirilebilir.
 * Şifreler yalnız bağlantı kurulurken kullanılır; loglanmaz.
 */

if (!class_exists('TelephonyTransportException')) {
    class TelephonyTransportException extends RuntimeException {}
}

if (!interface_exists('AmiConnectionInterface')) {
    interface AmiConnectionInterface
    {
        public function write(string $data): bool;
        /** Tam AMI bloğu döndürür; süre dolarsa null. Bağlantı koparsa istisna atar. */
        public function readBlock(float $timeoutSeconds): ?string;
        public function close(): void;
    }
}

if (!interface_exists('AmiConnectorInterface')) {
    interface AmiConnectorInterface
    {
        public function connect(string $host, int $port, float $timeoutSeconds): ?AmiConnectionInterface;
    }
}

if (!interface_exists('AriHttpClientInterface')) {
    interface AriHttpClientInterface
    {
        /** @return array{ok:bool,code:int,data:mixed,error:?string} */
        public function request(string $method, string $url, string $user, string $secret, ?array $body = null): array;
    }
}

if (!interface_exists('AriEventClientInterface')) {
    interface AriEventClientInterface
    {
        /** Sıradaki ARI olayını döndürür; süre dolarsa null. Bağlantı koparsa istisna atar. */
        public function nextEvent(float $timeoutSeconds): ?array;
        public function close(): void;
    }
}

if (!interface_exists('AriEventConnectorInterface')) {
    interface AriEventConnectorInterface
    {
        public function connect(string $wsUrl, string $user, string $secret, float $timeoutSeconds): ?AriEventClientInterface;
    }
}

if (!class_exists('SocketAmiConnection')) {
    final class SocketAmiConnection implements AmiConnectionInterface
    {
        /** @var resource */
        private $fp;
        private string $buffer = '';
        /** @var array<int,string> */
        private array $blockLines = [];

        /** @param resource $fp */
        public function __construct($fp)
        {
            $this->fp = $fp;
            stream_set_blocking($this->fp, false);
        }

        public function write(string $data): bool
        {
            $len = strlen($data);
            $sent = 0;
            $deadline = microtime(true) + 5.0;
            while ($sent < $len && microtime(true) < $deadline) {
                $n = @fwrite($this->fp, substr($data, $sent));
                if ($n === false) {
                    return false;
                }
                if ($n > 0) {
                    $sent += $n;
                    continue;
                }
                $r = [$this->fp];
                $w = null;
                $e = null;
                @stream_select($r, $w, $e, 0, 100000);
            }
            return $sent === $len;
        }

        private function readLine(float $timeoutSeconds): ?string
        {
            $deadline = microtime(true) + max(0.0, $timeoutSeconds);
            while (true) {
                $pos = strpos($this->buffer, "\n");
                if ($pos !== false) {
                    $line = substr($this->buffer, 0, $pos + 1);
                    $this->buffer = substr($this->buffer, $pos + 1);
                    return $line;
                }
                $remaining = $deadline - microtime(true);
                if ($remaining <= 0) {
                    return null;
                }
                $r = [$this->fp];
                $w = null;
                $e = null;
                $sec = (int)floor($remaining);
                $usec = (int)(($remaining - $sec) * 1000000);
                $ready = @stream_select($r, $w, $e, $sec, max(0, $usec));
                if ($ready === false) {
                    throw new TelephonyTransportException('AMI bağlantısı okunamadı.');
                }
                if ($ready === 0) {
                    return null;
                }
                $chunk = @fread($this->fp, 8192);
                if ($chunk === '' || $chunk === false) {
                    if (feof($this->fp)) {
                        throw new TelephonyTransportException('AMI bağlantısı kapandı.');
                    }
                    usleep(10000);
                    continue;
                }
                $this->buffer .= $chunk;
            }
        }

        public function readBlock(float $timeoutSeconds): ?string
        {
            $deadline = microtime(true) + max(0.0, $timeoutSeconds);
            while (true) {
                $remaining = max(0.0, $deadline - microtime(true));
                $line = $this->readLine($remaining);
                if ($line === null) {
                    return null;
                }
                $trim = rtrim($line, "\r\n");
                if ($trim === '') {
                    if ($this->blockLines) {
                        $block = implode("\n", $this->blockLines);
                        $this->blockLines = [];
                        return $block;
                    }
                    continue;
                }
                $this->blockLines[] = $trim;
            }
        }

        public function close(): void
        {
            if (is_resource($this->fp)) {
                @fclose($this->fp);
            }
        }
    }
}

if (!class_exists('SocketAmiConnector')) {
    final class SocketAmiConnector implements AmiConnectorInterface
    {
        public function connect(string $host, int $port, float $timeoutSeconds): ?AmiConnectionInterface
        {
            $fp = @stream_socket_client('tcp://' . $host . ':' . $port, $errno, $errstr, max(0.5, $timeoutSeconds));
            if (!$fp) {
                return null;
            }
            return new SocketAmiConnection($fp);
        }
    }
}

if (!class_exists('CurlAriHttpClient')) {
    final class CurlAriHttpClient implements AriHttpClientInterface
    {
        public function request(string $method, string $url, string $user, string $secret, ?array $body = null): array
        {
            if ($url === '' || !function_exists('curl_init')) {
                return ['ok' => false, 'code' => 0, 'data' => null, 'error' => 'ARI adresi tanımlı değil veya curl yok.'];
            }
            $ch = curl_init($url);
            $opts = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_TIMEOUT => 5,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
                CURLOPT_USERPWD => $user . ':' . $secret,
                CURLOPT_HTTPHEADER => ['Accept: application/json'],
            ];
            if ($body !== null) {
                $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE);
                $opts[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
            }
            curl_setopt_array($ch, $opts);
            $raw = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            if ($raw === false) {
                return ['ok' => false, 'code' => 0, 'data' => null, 'error' => 'ARI bağlantı hatası: ' . $err];
            }
            $data = $raw !== '' ? json_decode($raw, true) : null;
            $ok = $code >= 200 && $code < 300;
            return [
                'ok' => $ok,
                'code' => $code,
                'data' => $data,
                'error' => $ok ? null : ('ARI yanıtı: HTTP ' . $code . (is_array($data) && isset($data['message']) ? ' - ' . $data['message'] : '')),
            ];
        }
    }
}

if (!class_exists('WebSocketAriEventClient')) {
    final class WebSocketAriEventClient implements AriEventClientInterface
    {
        /** @var resource */
        private $fp;
        private string $buffer = '';
        private bool $closed = false;

        /** @param resource $fp */
        public function __construct($fp)
        {
            $this->fp = $fp;
            stream_set_blocking($this->fp, false);
        }

        private function sendFrame(int $opcode, string $payload): bool
        {
            $len = strlen($payload);
            $head = chr(0x80 | ($opcode & 0x0F));
            if ($len < 126) {
                $head .= chr(0x80 | $len);
            } elseif ($len <= 65535) {
                $head .= chr(0x80 | 126) . pack('n', $len);
            } else {
                $head .= chr(0x80 | 127) . pack('J', $len);
            }
            $mask = random_bytes(4);
            $masked = '';
            for ($i = 0; $i < $len; $i++) {
                $masked .= $payload[$i] ^ $mask[$i % 4];
            }
            $data = $head . $mask . $masked;
            $total = strlen($data);
            $sent = 0;
            $deadline = microtime(true) + 2.0;
            while ($sent < $total && microtime(true) < $deadline) {
                $n = @fwrite($this->fp, substr($data, $sent));
                if ($n === false) {
                    return false;
                }
                if ($n > 0) {
                    $sent += $n;
                } else {
                    usleep(5000);
                }
            }
            return $sent === $total;
        }

        /** @return array{opcode:int,payload:string}|null */
        private function parseFrame(): ?array
        {
            $bufLen = strlen($this->buffer);
            if ($bufLen < 2) {
                return null;
            }
            $b1 = ord($this->buffer[0]);
            $b2 = ord($this->buffer[1]);
            $opcode = $b1 & 0x0F;
            $masked = ($b2 & 0x80) !== 0;
            $len = $b2 & 0x7F;
            $offset = 2;
            if ($len === 126) {
                if ($bufLen < 4) {
                    return null;
                }
                $len = unpack('n', substr($this->buffer, 2, 2))[1];
                $offset = 4;
            } elseif ($len === 127) {
                if ($bufLen < 10) {
                    return null;
                }
                $len = unpack('J', substr($this->buffer, 2, 8))[1];
                $offset = 10;
            }
            $mask = '';
            if ($masked) {
                if ($bufLen < $offset + 4) {
                    return null;
                }
                $mask = substr($this->buffer, $offset, 4);
                $offset += 4;
            }
            if ($bufLen < $offset + $len) {
                return null;
            }
            $payload = substr($this->buffer, $offset, $len);
            $this->buffer = substr($this->buffer, $offset + $len);
            if ($masked) {
                $plain = '';
                for ($i = 0; $i < $len; $i++) {
                    $plain .= $payload[$i] ^ $mask[$i % 4];
                }
                $payload = $plain;
            }
            return ['opcode' => $opcode, 'payload' => $payload];
        }

        public function nextEvent(float $timeoutSeconds): ?array
        {
            if ($this->closed) {
                throw new TelephonyTransportException('ARI olay bağlantısı kapalı.');
            }
            $deadline = microtime(true) + max(0.0, $timeoutSeconds);
            while (true) {
                while (($frame = $this->parseFrame()) !== null) {
                    $opcode = $frame['opcode'];
                    if ($opcode === 0x8) {
                        throw new TelephonyTransportException('ARI olay bağlantısı sunucu tarafından kapatıldı.');
                    }
                    if ($opcode === 0x9) {
                        $this->sendFrame(0xA, $frame['payload']);
                        continue;
                    }
                    if ($opcode === 0xA) {
                        continue;
                    }
                    if ($opcode === 0x1 || $opcode === 0x2) {
                        $decoded = json_decode($frame['payload'], true);
                        if (is_array($decoded)) {
                            return $decoded;
                        }
                    }
                }
                $remaining = $deadline - microtime(true);
                if ($remaining <= 0) {
                    return null;
                }
                $r = [$this->fp];
                $w = null;
                $e = null;
                $sec = (int)floor($remaining);
                $usec = (int)(($remaining - $sec) * 1000000);
                $ready = @stream_select($r, $w, $e, $sec, max(0, $usec));
                if ($ready === false) {
                    throw new TelephonyTransportException('ARI olay bağlantısı okunamadı.');
                }
                if ($ready === 0) {
                    return null;
                }
                $chunk = @fread($this->fp, 65536);
                if ($chunk === '' || $chunk === false) {
                    if (feof($this->fp)) {
                        throw new TelephonyTransportException('ARI olay bağlantısı kapandı.');
                    }
                    usleep(5000);
                    continue;
                }
                $this->buffer .= $chunk;
            }
        }

        public function close(): void
        {
            if (!$this->closed) {
                $this->closed = true;
                if (is_resource($this->fp)) {
                    @fwrite($this->fp, chr(0x88) . chr(0x80) . "\0\0\0\0");
                    @fclose($this->fp);
                }
            }
        }
    }
}

if (!class_exists('WebSocketAriEventConnector')) {
    final class WebSocketAriEventConnector implements AriEventConnectorInterface
    {
        public function connect(string $wsUrl, string $user, string $secret, float $timeoutSeconds): ?AriEventClientInterface
        {
            $wsUrl = trim($wsUrl);
            if ($wsUrl === '') {
                return null;
            }
            $parts = parse_url($wsUrl);
            if (!is_array($parts) || empty($parts['host'])) {
                return null;
            }
            $scheme = strtolower((string)($parts['scheme'] ?? 'ws'));
            $port = (int)($parts['port'] ?? ($scheme === 'wss' ? 443 : 80));
            $path = (string)($parts['path'] ?? '/');
            if ($path === '') {
                $path = '/';
            }
            $query = (string)($parts['query'] ?? '');
            if (!preg_match('/(^|&)app=/', $query)) {
                $query .= ($query !== '' ? '&' : '') . 'app=proars-calls';
            }
            $host = (string)$parts['host'];
            $secure = $scheme === 'wss';
            $transport = $secure ? 'tls' : 'tcp';
            $context = stream_context_create($secure ? ['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]] : []);
            $fp = @stream_socket_client($transport . '://' . $host . ':' . $port, $errno, $errstr, max(0.5, $timeoutSeconds), STREAM_CLIENT_CONNECT, $context);
            if (!$fp) {
                return null;
            }
            stream_set_timeout($fp, 5);
            stream_set_blocking($fp, true);
            $key = base64_encode(random_bytes(16));
            $hostHeader = $host . ((($secure && $port !== 443) || (!$secure && $port !== 80)) ? ':' . $port : '');
            $request = 'GET ' . $path . '?' . $query . " HTTP/1.1\r\n"
                . 'Host: ' . $hostHeader . "\r\n"
                . "Upgrade: websocket\r\n"
                . "Connection: Upgrade\r\n"
                . 'Sec-WebSocket-Key: ' . $key . "\r\n"
                . "Sec-WebSocket-Version: 13\r\n"
                . 'Authorization: Basic ' . base64_encode($user . ':' . $secret) . "\r\n\r\n";
            if (@fwrite($fp, $request) === false) {
                @fclose($fp);
                return null;
            }
            $headers = '';
            $deadline = microtime(true) + max(1.0, $timeoutSeconds);
            while (strpos($headers, "\r\n\r\n") === false && microtime(true) < $deadline && !feof($fp)) {
                $chunk = @fread($fp, 2048);
                if ($chunk === false || $chunk === '') {
                    usleep(5000);
                    continue;
                }
                $headers .= $chunk;
            }
            $split = strpos($headers, "\r\n\r\n");
            if ($split === false || !preg_match('#^HTTP/1\.[01]\s+101#', $headers)) {
                @fclose($fp);
                return null;
            }
            $leftover = substr($headers, $split + 4);
            $client = new WebSocketAriEventClient($fp);
            if ($leftover !== '') {
                $ref = new ReflectionProperty($client, 'buffer');
                $ref->setAccessible(true);
                $ref->setValue($client, $leftover);
            }
            return $client;
        }
    }
}
