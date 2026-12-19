<?php
/**
 * Playwright e-posta bildirim testi için geçici kullanıcı ve mail verisi oluşturur ve temizler.
 *
 * Kullanım:
 *   php mail-notifications-fixtures.php setup
 *   php mail-notifications-fixtures.php newmail <base64-json>
 *   php mail-notifications-fixtures.php cleanup <base64-json>
 */

declare(strict_types=1);

function fixtureDb(): PDO
{
    $local = dirname(__DIR__, 2) . '/crm/config/local.php';
    if (is_file($local)) {
        require_once $local;
    }
    $env = static function (string $key): ?string {
        $value = getenv($key);
        return ($value === false || $value === '') ? null : $value;
    };
    $host = $env('CRM_DB_HOST') ?? (defined('DB_HOST') ? DB_HOST : '127.0.0.1');
    $port = (int)($env('CRM_DB_PORT') ?? (defined('DB_PORT') ? DB_PORT : 3307));
    $name = $env('CRM_DB_NAME') ?? (defined('DB_NAME') ? DB_NAME : 'proars_crm_test');
    $user = $env('CRM_DB_USER') ?? (defined('DB_USER') ? DB_USER : 'root');
    $pass = $env('CRM_DB_PASS') ?? (defined('DB_PASS') ? DB_PASS : '');

    return new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $name),
        $user,
        $pass,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
}

function fixturePayload(string $encoded): array
{
    $payload = json_decode(base64_decode($encoded, true) ?: '', true);
    if (!is_array($payload)) {
        fwrite(STDERR, "Geçersiz fixture verisi.\n");
        exit(1);
    }
    return $payload;
}

$action = (string)($argv[1] ?? '');
try {
    $pdo = fixtureDb();
} catch (Throwable $e) {
    fwrite(STDERR, 'Veritabanı bağlantısı başarısız: ' . $e->getMessage() . "\n");
    exit(1);
}

if ($action === 'setup') {
    try {
        $pdo->beginTransaction();

        $suffix = bin2hex(random_bytes(4));
        $username = "qa_ui_mailnotify_{$suffix}";
        $password = 'Qa!' . bin2hex(random_bytes(6));
        $subject = "QA Bildirim Denemesi {$suffix}";

        $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active)
                       VALUES (?, ?, ?, ?, 'user', 1)")
            ->execute([$username, "{$username}@example.invalid", password_hash($password, PASSWORD_DEFAULT), "QA Mail Notify {$suffix}"]);
        $userId = (int)$pdo->lastInsertId();

        $pdo->prepare("INSERT INTO user_module_permissions (user_id, module_key, access)
                       VALUES (?, 'crm.email', 'view')
                       ON DUPLICATE KEY UPDATE access = 'view'")
            ->execute([$userId]);

        // app_modules tablosunda crm.email modülünü etkinleştir (migrate_113 ile aynı mantık)
        $pdo->prepare("INSERT INTO app_modules (module_key, label, scope, sort_order, is_enabled)
                       VALUES ('crm.email', 'CRM · E-posta', 'crm', 48, 1)
                       ON DUPLICATE KEY UPDATE is_enabled = 1, label = VALUES(label)")
            ->execute();

        $pdo->commit();
        echo json_encode([
            'suffix' => $suffix,
            'userId' => $userId,
            'username' => $username,
            'password' => $password,
            'subject' => $subject,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit(0);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        fwrite(STDERR, 'Mail bildirim fixture oluşturulamadı: ' . $e->getMessage() . "\n");
        exit(1);
    }
}

if ($action === 'newmail') {
    $fixture = fixturePayload((string)($argv[2] ?? ''));
    $userId = (int)($fixture['userId'] ?? 0);
    $subject = (string)($fixture['subject'] ?? 'QA Bildirim Denemesi');
    if ($userId <= 0) {
        fwrite(STDERR, "Geçersiz kullanıcı.\n");
        exit(1);
    }
    $pdo->prepare("INSERT INTO mail_messages
        (account_id, user_id, folder, direction, from_name, from_email, to_emails, subject, body_text, snippet,
         is_read, send_status, received_at, created_at, updated_at)
        VALUES (NULL, ?, 'inbox', 'in', 'QA Bildirim Göndereni', 'qa-bildirim@example.invalid', 'qa@example.invalid',
                ?, 'QA bildirim testi gövdesi.', 'QA bildirim testi gövdesi.', 0, 'none', NOW(), NOW(), NOW())")
        ->execute([$userId, $subject]);
    echo json_encode([
        'ok' => true,
        'message_id' => (int)$pdo->lastInsertId(),
        'subject' => $subject,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit(0);
}

if ($action === 'cleanup') {
    $fixture = fixturePayload((string)($argv[2] ?? ''));
    $userId = (int)($fixture['userId'] ?? 0);
    $username = (string)($fixture['username'] ?? '');
    try {
        $pdo->beginTransaction();
        if ($userId > 0) {
            $pdo->prepare('DELETE FROM mail_messages WHERE user_id = ?')->execute([$userId]);
            $pdo->prepare('DELETE FROM user_module_permissions WHERE user_id = ?')->execute([$userId]);
        }
        if ($username !== '') {
            $pdo->prepare('DELETE FROM login_attempts WHERE username = ?')->execute([$username]);
        }
        if ($userId > 0) {
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$userId]);
        }
        $pdo->commit();
        echo json_encode(['ok' => true]);
        exit(0);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        fwrite(STDERR, 'Mail bildirim fixture temizlenemedi: ' . $e->getMessage() . "\n");
        exit(1);
    }
}

fwrite(STDERR, "Kullanım: mail-notifications-fixtures.php setup|newmail|cleanup [base64-json]\n");
exit(2);
