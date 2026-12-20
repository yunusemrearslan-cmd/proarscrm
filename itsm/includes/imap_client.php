<?php
/**
 * Proars IT SM - Minimal IMAP istemcisi
 *
 * Bu PHP kurulumunda imap eklentisi yok; bu yüzden IMAP protokolünün
 * yalnızca gerekli komutları (LOGIN, SELECT, UID SEARCH, UID FETCH,
 * UID STORE, LOGOUT) saf soket üzerinden uygulanır.
 *
 * Şifreleme: ssl (993, TLS baştan), tls (143 + STARTTLS), none (düz).
 */

final class ImapMailboxException extends RuntimeException
{
}

final class ImapMailbox
{
    private $stream = null;
    private int $tag = 0;

    public function __construct(
        private string $host,
        private int $port,
        private string $encryption,
        private string $username,
        private string $password,
        private string $folder = 'INBOX',
        private int $timeout = 10,
        private string $authType = 'password',
        private string $accessToken = ''
    ) {
    }

    public static function fromAccount(array $account, int $timeout = 10, ?PDO $pdo = null): self
    {
        $authType = (string)($account['auth_type'] ?? 'password');
        $password = '';
        $accessToken = '';
        if ($authType === 'oauth') {
            // Erişim belirtecini al (gerekirse yenile)
            if (function_exists('emailOAuthAccessToken') && $pdo instanceof PDO) {
                $acc = $account;
                $token = emailOAuthAccessToken($pdo, $acc);
                if ($token !== null) {
                    $accessToken = $token;
                }
            } elseif (!empty($account['oauth_access_token']) && function_exists('secretDecrypt')) {
                $accessToken = secretDecrypt((string)$account['oauth_access_token']);
            }
        } else {
            $password = (string)($account['password'] ?? '');
            if ($password !== '' && function_exists('secretDecrypt')) {
                $password = secretDecrypt($password);
            }
        }
        return new self(
            (string)$account['host'],
            (int)$account['port'],
            (string)$account['encryption'],
            (string)$account['username'],
            $password,
            (string)($account['folder'] ?? 'INBOX') ?: 'INBOX',
            $timeout,
            $authType,
            $accessToken
        );
    }

    /**
     * Bağlanır, TLS el sıkışmasını yapar ve giriş yapar.
     */
    public function connect(): void
    {
        $transport = $this->encryption === 'ssl' ? 'ssl' : 'tcp';
        $context = stream_context_create([
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true],
        ]);

        $stream = @stream_socket_client(
            "{$transport}://{$this->host}:{$this->port}",
            $errno,
            $errstr,
            $this->timeout,
            STREAM_CLIENT_CONNECT,
            $context
        );

        if (!$stream) {
            throw new ImapMailboxException("Sunucuya bağlanılamadı ({$this->host}:{$this->port}): " . ($errstr ?: 'bilinmeyen hata'));
        }

        $this->stream = $stream;
        stream_set_timeout($this->stream, $this->timeout);

        $greeting = $this->readLine();
        if (!str_starts_with($greeting, '* OK')) {
            throw new ImapMailboxException('IMAP karşılama yanıtı beklenmiyor: ' . trim($greeting));
        }

        if ($this->encryption === 'tls') {
            $this->command('STARTTLS');
            $ok = @stream_socket_enable_crypto($this->stream, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            if ($ok !== true) {
                throw new ImapMailboxException('STARTTLS ile şifreleme kurulamadı.');
            }
        }

        if ($this->authType === 'oauth' && $this->accessToken !== '') {
            $xoauth2 = emailOAuthXoauth2String($this->username, $this->accessToken);
            $tag = 'a' . (++$this->tag);
            $this->write($tag . ' AUTHENTICATE XOAUTH2 ' . $xoauth2 . "\r\n");
            // Sunucu devam isteyebilir (+ yanıtı); boş satır gönder.
            $deadline = time() + $this->timeout;
            while (true) {
                if (time() > $deadline) {
                    throw new ImapMailboxException('IMAP yanıtı zaman aşımına uğradı.');
                }
                $line = $this->readLine();
                if (str_starts_with($line, '+')) {
                    $this->write("\r\n");
                    continue;
                }
                if (str_starts_with($line, $tag . ' ')) {
                    if (!preg_match('/^' . $tag . ' OK/i', $line)) {
                        throw new ImapMailboxException('IMAP OAuth kimlik doğrulama başarısız: ' . trim($line));
                    }
                    break;
                }
            }
        } else {
            $this->command('LOGIN ' . $this->quote($this->username) . ' ' . $this->quote($this->password));
        }
    }

    /**
     * Klasörü seçer ve UIDVALIDITY değerini döndürür.
     */
    public function selectFolder(): int
    {
        $response = $this->command('SELECT ' . $this->quote($this->folder));

        if (preg_match('/\[UIDVALIDITY (\d+)\]/', $response['text'], $m)) {
            return (int)$m[1];
        }

        return 0;
    }

    /**
     * Verilen UID'den sonraki iletilerin UID listesi.
     *
     * @return int[]
     */
    public function searchSince(int $lastUid): array
    {
        $range = $lastUid > 0 ? ($lastUid + 1) . ':*' : '1:*';
        $response = $this->command('UID SEARCH UID ' . $range);

        if (!preg_match('/^\* SEARCH(.*)$/m', $response['text'], $m)) {
            return [];
        }

        $uids = array_map('intval', preg_split('/\s+/', trim($m[1])) ?: []);

        // "5:*" aralığı, son UID'den büyük ileti yoksa son iletiyi de döndürür.
        return array_values(array_filter($uids, static fn(int $uid): bool => $uid > $lastUid));
    }

    /**
     * UID listesi için ham ileti içeriklerini getirir (okundu işaretlemeden).
     *
     * @param  int[] $uids
     * @return array<int, string> uid => ham ileti
     */
    public function fetchRaw(array $uids): array
    {
        $uids = array_values(array_filter(array_map('intval', $uids), static fn(int $u): bool => $u > 0));
        if (!$uids) {
            return [];
        }

        $response = $this->command('UID FETCH ' . implode(',', $uids) . ' (UID BODY.PEEK[])', true);

        $messages = [];
        $currentUid = 0;
        foreach ($response['lines'] as $index => $line) {
            if (preg_match('/UID (\d+)/', $line, $m)) {
                $currentUid = (int)$m[1];
            }
            if (str_ends_with(rtrim($line), '}')) {
                // Literal sırası, satır sırasıyla aynıdır.
                if ($currentUid > 0 && isset($response['literals'][$index])) {
                    $messages[$currentUid] = $response['literals'][$index];
                }
            }
        }

        return $messages;
    }

    /**
     * Başka bir klasör seçer ve UIDVALIDITY değerini döndürür.
     */
    public function selectMailbox(string $folder): int
    {
        $this->folder = $folder;
        return $this->selectFolder();
    }

    /**
     * UID listesi için okundu / yıldızlı bayraklarını getirir.
     *
     * @param  int[] $uids
     * @return array<int, array{seen: bool, flagged: bool}> uid => bayraklar
     */
    public function fetchFlags(array $uids): array
    {
        $uids = array_values(array_filter(array_map('intval', $uids), static fn(int $u): bool => $u > 0));
        if (!$uids) {
            return [];
        }

        $response = $this->command('UID FETCH ' . implode(',', $uids) . ' (UID FLAGS)');
        $flags = [];
        foreach ($response['lines'] as $line) {
            if (!str_contains($line, 'FETCH') || !preg_match('/FLAGS \(([^)]*)\)/i', $line, $fm)) {
                continue;
            }
            if (preg_match('/UID (\d+)/i', $line, $um)) {
                $uid = (int)$um[1];
            } elseif (preg_match('/^\* (\d+) FETCH/i', $line, $sm)) {
                continue; // sequence number UID değildir
            } else {
                continue;
            }
            $list = strtoupper($fm[1]);
            $flags[$uid] = [
                'seen' => str_contains($list, '\\SEEN'),
                'flagged' => str_contains($list, '\\FLAGGED'),
            ];
        }

        return $flags;
    }

    /**
     * Bayrak ekler (+) veya kaldırır (-).
     *
     * @param string[] $flags Örn. ['\\Seen']
     */
    public function storeFlags(int $uid, array $flags, bool $add = true): void
    {
        $clean = [];
        $bs = chr(92);
        foreach ($flags as $flag) {
            $name = ltrim(trim((string)$flag), $bs);
            if ($name !== '' && preg_match('/^[A-Za-z][A-Za-z0-9 _-]*$/', $name)) {
                $clean[] = $bs . $name;
            }
        }
        if (!$clean) {
            return;
        }
        $this->command('UID STORE ' . $uid . ' ' . ($add ? '+' : '-') . 'FLAGS (' . implode(' ', $clean) . ')');
    }

    /**
     * İletiyi okundu olarak işaretler.
     */
    public function markSeen(int $uid): void
    {
        $this->storeFlags($uid, ['\\Seen'], true);
    }

    public function logout(): void
    {
        if (!$this->stream) {
            return;
        }

        try {
            $this->command('LOGOUT');
        } catch (Throwable $e) {
            // Bağlantı zaten kapanmış olabilir
        }

        @fclose($this->stream);
        $this->stream = null;
    }

    /**
     * Komut gönderir, etiketli yanıtı bekler.
     *
     * @return array{text: string, lines: array<int, string>, literals: array<int, string>}
     */
    private function command(string $command, bool $withLiterals = false): array
    {
        if (!$this->stream) {
            throw new ImapMailboxException('IMAP bağlantısı yok.');
        }

        $tag = 'a' . (++$this->tag);
        $this->write($tag . ' ' . $command . "\r\n");

        $lines = [];
        $literals = [];
        $deadline = time() + $this->timeout;

        while (true) {
            if (time() > $deadline) {
                throw new ImapMailboxException('IMAP yanıtı zaman aşımına uğradı.');
            }

            $line = $this->readLine();
            $lines[] = $line;

            if (str_starts_with($line, $tag . ' ')) {
                if (!preg_match('/^' . $tag . ' OK/i', $line)) {
                    throw new ImapMailboxException('IMAP komutu başarısız: ' . trim($line));
                }
                break;
            }

            if ($withLiterals && preg_match('/\{(\d+)\}$/', rtrim($line), $m)) {
                $literals[count($lines) - 1] = $this->readBytes((int)$m[1]);
            }
        }

        return ['text' => implode("\n", $lines), 'lines' => $lines, 'literals' => $literals];
    }

    private function write(string $data): void
    {
        if (@fwrite($this->stream, $data) === false) {
            throw new ImapMailboxException('IMAP bağlantısına yazılamadı.');
        }
    }

    private function readLine(): string
    {
        $line = @fgets($this->stream);
        if ($line === false) {
            throw new ImapMailboxException('IMAP yanıtı okunamadı (bağlantı kapandı).');
        }

        return $line;
    }

    private function readBytes(int $length): string
    {
        $data = '';
        while (strlen($data) < $length) {
            $chunk = @fread($this->stream, min(8192, $length - strlen($data)));
            if ($chunk === false || $chunk === '') {
                throw new ImapMailboxException('IMAP ileti gövdesi eksik okundu.');
            }
            $data .= $chunk;
        }

        // Literal sonrası CRLF
        $this->readLine();

        return $data;
    }

    private function quote(string $value): string
    {
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
    }
}
