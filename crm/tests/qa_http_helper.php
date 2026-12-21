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
            $ids = array_column($rows, 'id');
            $usernames = array_column($rows, 'username');
            $in = implode(',', array_map('intval', $ids));
            $pdo->exec("DELETE FROM activities WHERE user_id IN ($in)");
            $pdo->exec("DELETE FROM mail_links WHERE created_by IN ($in)");
            $pdo->exec("DELETE FROM mail_messages WHERE user_id IN ($in)");
            $pdo->exec("DELETE FROM user_module_permissions WHERE user_id IN ($in)");
            $pdo->exec("DELETE FROM time_entries WHERE user_id IN ($in)");
            $pdo->exec("DELETE FROM users WHERE id IN ($in)");
            if ($usernames) {
                $placeholders = implode(',', array_map(fn($u) => $pdo->quote($u), $usernames));
                $pdo->exec("DELETE FROM login_attempts WHERE username IN ($placeholders)");
            }
        }
        $pdo->exec("DELETE FROM mail_messages WHERE user_id IS NOT NULL AND user_id NOT IN (SELECT id FROM users)");
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    } catch (Throwable $e) {
        // Ignore cleanup errors.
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
    if ($cleanedUp) {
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
            try {
                $msgStmt = $pdo->prepare("SELECT id FROM mail_messages WHERE user_id IN ($in)");
                $msgStmt->execute($userIds);
                $msgIds = array_values(array_filter(array_map('intval', $msgStmt->fetchAll(PDO::FETCH_COLUMN))));
                if ($msgIds) {
                    $min = qa_http_in_list($msgIds);
                    qa_http_execute($pdo, "DELETE FROM mail_links WHERE message_id IN ($min)", $msgIds);
                }
                qa_http_execute($pdo, "DELETE FROM mail_links WHERE created_by IN ($in)", $userIds);
                if ($activityIds) {
                    $inA = qa_http_in_list($activityIds);
                    qa_http_execute($pdo, "DELETE FROM mail_links WHERE entity_type = 'activity' AND entity_id IN ($inA)", $activityIds);
                    qa_http_execute($pdo, "DELETE FROM activities WHERE id IN ($inA)", $activityIds);
                }
                qa_http_execute($pdo, "DELETE FROM activities WHERE user_id IN ($in)", $userIds);
                qa_http_execute($pdo, "DELETE FROM mail_messages WHERE user_id IN ($in)", $userIds);
            } catch (Throwable $e) {
                $cleanupErrors[] = 'mail: ' . $e->getMessage();
            }
            qa_http_execute($pdo, "DELETE FROM user_module_permissions WHERE user_id IN ($in)", $userIds);
            try {
                qa_http_execute($pdo, "DELETE FROM audit_log WHERE user_id IN ($in) OR (table_name = 'users' AND record_id IN ($in))", array_merge($userIds, $userIds));
            } catch (Throwable $e) {
                $cleanupErrors[] = 'audit_log: ' . $e->getMessage();
            }
            qa_http_execute($pdo, "DELETE FROM users WHERE id IN ($in)", $userIds);
        }

        if ($createdUsernames) {
            $in = qa_http_in_list($createdUsernames);
            qa_http_execute($pdo, "DELETE FROM login_attempts WHERE username IN ($in)", $createdUsernames);
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    } catch (Throwable $e) {
        $cleanupErrors[] = 'temizlik: ' . $e->getMessage();
        fwrite(STDERR, 'TEMİZLİK HATASI: ' . $e->getMessage() . "
");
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

    public function __construct(private string $base)
    {
        $file = tempnam(sys_get_temp_dir(), 'qa_http_');
        if ($file === false) {
            throw new RuntimeException('Çerez dosyası oluşturulamadı.');
        }
        $this->cookieFile = $file;
        chmod($this->cookieFile, 0600);
    }

    /**
     * @return array{status:int,body:string,location:string,url:string}
     */
    public function request(string $method, string $path, array $post = [], bool $follow = false): array
    {
        $url = $this->base . ltrim($path, '/');
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('curl başlatılamadı.');
        }
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_FOLLOWLOCATION => $follow,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_COOKIEJAR => $this->cookieFile,
            CURLOPT_COOKIEFILE => $this->cookieFile,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_USERAGENT => 'ProarsCRM-QA-HttpRegression/1.0',
        ];
        if ($method === 'POST') {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = http_build_query($post);
        } else {
            $opts[CURLOPT_HTTPGET] = true;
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
        return ['status' => $status, 'body' => $body, 'location' => $location, 'url' => $effectiveUrl];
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
        return '';
    }

    public function login(string $username, string $password): void
    {
        $page = $this->request('GET', 'index.php');
        $csrf = $this->csrf($page['body']);
        $res = $this->request('POST', 'index.php', [
            'csrf_token' => $csrf,
            'username' => $username,
            'password' => $password,
        ], true);
        $loginPath = (string)(parse_url($res['url'], PHP_URL_PATH) ?: '');
        if ($res['status'] !== 200 || str_ends_with($loginPath, '/index.php')) {
            throw new RuntimeException("QA kullanıcısı ile giriş yapılamadı: {$username}");
        }
    }
}
