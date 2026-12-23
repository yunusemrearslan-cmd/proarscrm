<?php
/**
 * Proars CRM - HTTP regresyon testleri için ortak yardımcılar.
 */

function qa_http_precleanup(PDO $pdo): void {
    try {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $stmt = $pdo->query("SELECT id, username FROM users WHERE username LIKE 'qa_%' OR username LIKE 'qa-%'");
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows) {
            $ids = array_map('intval', array_column($rows, 'id'));
            $usernames = array_column($rows, 'username');
            $in = qa_http_in_list($ids);
            $userTables = [
                ['activities', 'user_id'],
                ['mail_links', 'created_by'],
                ['mail_messages', 'user_id'],
                ['mail_accounts', 'user_id'],
                ['user_module_permissions', 'user_id'],
                ['time_entries', 'user_id'],
                ['sales_targets', 'user_id'],
                ['ticket_escalations', 'recipient_user_id'],
                ['quotes', 'user_id'],
            ];
            foreach ($userTables as [$table, $column]) {
                qa_http_execute($pdo, "DELETE FROM {$table} WHERE {$column} IN ($in)", $ids);
            }
            qa_http_execute($pdo, "DELETE FROM users WHERE id IN ($in)", $ids);
            if ($usernames) {
                $uin = qa_http_in_list($usernames);
                qa_http_execute($pdo, "DELETE FROM login_attempts WHERE username IN ($uin)", $usernames);
            }
        }
        // Remove orphaned call outcomes with empty/null code.
        $pdo->exec("DELETE FROM call_outcomes WHERE code = '' OR code IS NULL");
        $pdo->exec("DELETE FROM mail_messages WHERE user_id IS NOT NULL AND user_id NOT IN (SELECT id FROM users)");
        $pdo->exec("DELETE FROM mail_accounts WHERE user_id IS NOT NULL AND user_id NOT IN (SELECT id FROM users)");
        $pdo->exec("DELETE FROM mail_links WHERE created_by IS NOT NULL AND created_by NOT IN (SELECT id FROM users)");
        $pdo->exec("DELETE FROM mail_links WHERE message_id IS NOT NULL AND message_id NOT IN (SELECT id FROM mail_messages)");
        $pdo->exec("DELETE FROM activities WHERE user_id IS NOT NULL AND user_id NOT IN (SELECT id FROM users)");
        $pdo->exec("DELETE FROM audit_log WHERE user_id IS NOT NULL AND user_id NOT IN (SELECT id FROM users)");
        $pdo->exec("DELETE FROM login_attempts WHERE ip_address IN ('127.0.0.1','::1','0.0.0.0')");
    } catch (Throwable $e) {
        // Ignore cleanup errors.
    } finally {
        try {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        } catch (Throwable $e) {
            // Ignore cleanup errors.
        }
    }
}

function qa_http_check(string $name, bool $condition, string $detail = ''): void
{
    global $results;
    if ($condition) {
        $results['pass']++;
        echo "[PASS] {$name}\n";
    } else {
        $results['fail']++;
        $results['failures'][] = $name . ($detail !== '' ? ' — ' . $detail : '');
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

function qa_http_probe(string $url): bool
{
    $ch = curl_init($url);
    if ($ch === false) {
        return false;
    }
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return $body !== false && $code !== 0;
}

function qa_http_in_list(array $values): string
{
    return implode(',', array_fill(0, count($values), '?'));
}

function qa_http_execute(PDO $pdo, string $sql, array $params = []): void
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
}

function qa_http_count(PDO $pdo, string $sql, array $params = []): int
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (int)$stmt->fetchColumn();
}

function qa_http_cleanup(PDO $pdo): void
{
    global $createdUserIds, $createdUsernames, $createdActivityIds, $cookieFiles, $cleanedUp, $cleanupErrors;
    $createdUserIds = is_array($createdUserIds ?? null) ? $createdUserIds : [];
    $createdUsernames = is_array($createdUsernames ?? null) ? $createdUsernames : [];
    $createdActivityIds = is_array($createdActivityIds ?? null) ? $createdActivityIds : [];
    $cookieFiles = is_array($cookieFiles ?? null) ? $cookieFiles : [];
    $cleanupErrors = is_array($cleanupErrors ?? null) ? $cleanupErrors : [];
    if (!empty($cleanedUp)) {
        return;
    }
    $cleanedUp = true;

    try {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $activityIds = array_values(array_filter(array_map('intval', $createdActivityIds)));
        if ($activityIds) {
            $in = qa_http_in_list($activityIds);
            qa_http_execute($pdo, "DELETE FROM activities WHERE id IN ($in)", $activityIds);
        }

        $userIds = array_values(array_filter(array_map('intval', $createdUserIds)));
        if ($userIds) {
            $in = qa_http_in_list($userIds);
            qa_http_execute($pdo, "DELETE FROM activities WHERE user_id IN ($in)", $userIds);
            qa_http_execute($pdo, "DELETE FROM user_module_permissions WHERE user_id IN ($in)", $userIds);
            try {
                qa_http_execute($pdo, "DELETE FROM audit_log WHERE user_id IN ($in) OR (table_name = 'users' AND record_id IN ($in))", array_merge($userIds, $userIds));
            } catch (Throwable $e) {
                $cleanupErrors[] = 'audit_log: ' . $e->getMessage();
            }
            qa_http_execute($pdo, "DELETE FROM users WHERE id IN ($in)", $userIds);
        }

        // Clean login_attempts - safely handle missing table
        try {
            $pdo->query('SELECT 1 FROM login_attempts LIMIT 1');
            if ($createdUsernames) {
                $in = qa_http_in_list($createdUsernames);
                qa_http_execute($pdo, "DELETE FROM login_attempts WHERE username IN ($in)", $createdUsernames);
            }
            qa_http_execute($pdo, "DELETE FROM login_attempts WHERE ip_address IN ('127.0.0.1','::1','0.0.0.0')");
        } catch (Throwable $e) {
            // Table may not exist in all databases - ignore gracefully
        }
    } catch (Throwable $e) {
        $cleanupErrors[] = 'temizlik: ' . $e->getMessage();
        fwrite(STDERR, 'TEMİZLİK HATASI: ' . $e->getMessage() . "\n");
    } finally {
        try {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        } catch (Throwable $e) {
            $cleanupErrors[] = 'foreign_key_checks: ' . $e->getMessage();
        }
    }

    foreach ($cookieFiles as $file) {
        if (is_file($file) && !@unlink($file)) {
            $cleanupErrors[] = 'çerez silinemedi: ' . basename($file);
        }
    }
}

final class QaHttpClient
{
    public string $cookieFile;

    public function __construct(private string $base, private bool $followDefault = false, private ?string $cookie = null)
    {
        $file = tempnam(sys_get_temp_dir(), 'qa_http_');
        if ($file === false) {
            throw new RuntimeException('Çerez dosyası oluşturulamadı.');
        }
        $this->cookieFile = $file;
        chmod($this->cookieFile, 0600);
    }

    /**
     * @return array{status:int,headers:string,body:string,location:string,url:string}
     */
    public function request(string $method, string $path, array $post = [], bool $follow = false): array
    {
        $method = strtoupper($method);
        $url = preg_match('#^https?://#i', $path) ? $path : $this->base . ltrim($path, '/');
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('curl başlatılamadı.');
        }
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_FOLLOWLOCATION => $follow || $this->followDefault,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_COOKIEJAR => $this->cookieFile,
            CURLOPT_COOKIEFILE => $this->cookieFile,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_USERAGENT => 'ProarsCRM-QA-HttpRegression/1.0',
        ];
        if ($this->cookie !== null) {
            $opts[CURLOPT_COOKIE] = $this->cookie;
        }
        if ($method === 'GET') {
            $opts[CURLOPT_HTTPGET] = true;
        } else {
            $hasFile = false;
            foreach ($post as $value) {
                if ($value instanceof CURLFile) {
                    $hasFile = true;
                    break;
                }
            }
            if ($method === 'POST') {
                $opts[CURLOPT_POST] = true;
            } else {
                $opts[CURLOPT_CUSTOMREQUEST] = $method;
            }
            $opts[CURLOPT_POSTFIELDS] = $hasFile ? $post : http_build_query($post);
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        if ($raw === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new RuntimeException("HTTP isteği başarısız: {$method} {$url} — {$err}");
        }
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $effectiveUrl = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        curl_close($ch);
        $headers = substr($raw, 0, $headerSize);
        $body = substr($raw, $headerSize);
        $location = '';
        if (preg_match_all('/^Location:\s*(.+)$/mi', $headers, $lm)) {
            $location = trim((string)end($lm[1]));
        }
        return ['status' => $status, 'headers' => $headers, 'body' => $body, 'location' => $location, 'url' => $effectiveUrl];
    }

    public function csrf(string $html): string
    {
        if (preg_match_all('/<input\b[^>]*>/i', $html, $tags)) {
            foreach ($tags[0] as $tag) {
                if (preg_match('/\bname=["\']csrf_token["\']/i', $tag)
                    && preg_match('/\bvalue=["\']([^"\']*)["\']/i', $tag, $m)) {
                    return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }
            }
        }
        if (preg_match('/"csrf":"([0-9a-f]{16,})"/', $html, $m)) {
            return $m[1];
        }
        return '';
    }

    public function csrfFrom(string $html): string
    {
        return $this->csrf($html);
    }

    public function callsCsrf(string $html): string
    {
        // Cagri sayfasi jetonu JS degiskeni olarak basar: var token = "...".
        if (preg_match('/\bvar\s+token\s*=\s*"([0-9a-f]{16,})"/', $html, $m)) {
            return $m[1];
        }
        return preg_match('/"csrf":"([0-9a-f]{16,})"/', $html, $m) ? $m[1] : '';
    }

    public function login(string $username, string $password, ?string $base = null): void
    {
        $target = $base !== null ? rtrim($base, '/') . '/' : '';
        $page = $this->request('GET', $target . 'index.php');
        $csrf = $this->csrf($page['body']);
        $res = $this->request('POST', $target . 'index.php', [
            'csrf_token' => $csrf,
            'username' => $username,
            'password' => $password,
        ], true);
        $loginPath = (string)(parse_url($res['url'], PHP_URL_PATH) ?: '');
        if ($res['status'] !== 200 || str_ends_with($loginPath, '/index.php')) {
            throw new RuntimeException("QA kullanıcısı ile giriş yapılamadı: {$username}");
        }
    }

    /**
     * @return array{status:int,headers:string,body:string,location:string,url:string}
     */
    public function portalLogin(string $email, string $password): array
    {
        $res = $this->request('POST', 'index.php', ['email' => $email, 'password' => $password]);
        $locPath = (string)(parse_url($res['location'], PHP_URL_PATH) ?: $res['location']);
        if ($res['status'] !== 302 || !str_ends_with($locPath, 'dashboard.php')) {
            return $res;
        }
        return $this->request('GET', $res['location'] !== '' ? $res['location'] : 'dashboard.php');
    }
}

function qa_seed_admin(PDO $pdo): int
{
    $userId = (int)$pdo->query("SELECT id FROM users WHERE username = 'qa_admin' LIMIT 1")->fetchColumn();
    if ($userId === 0) {
        $stmt = $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES ('qa_admin', 'qa_admin@example.invalid', ?, 'QA Admin', 'admin', 1, NOW(), NOW())");
        $stmt->execute(['$2y$10$4kwRATZITaTr1CvZmR4DZetQr6udGeP4XihlZ/iA9DLQ58KJ8AW7a']);
        $userId = (int)$pdo->lastInsertId();
    }
    return $userId;
}

function qa_cleanup_qa_rows(PDO $pdo): void
{
    try {
        $pdo->prepare("DELETE FROM quotes WHERE quote_no = 'QA-QUOTE-1'")->execute();
        $pdo->prepare("DELETE FROM customers WHERE email = 'qa1@example.invalid'")->execute();
        $pdo->prepare("DELETE FROM users WHERE username = 'qa_admin'")->execute();
    } catch (Throwable $e) {
        fwrite(STDERR, "Cleanup error: " . $e->getMessage() . "
");
    }
}
