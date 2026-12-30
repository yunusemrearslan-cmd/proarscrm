<?php
/**
 * Proars CRM - Login attempt throttling
 *
 * Counts failed logins per IP and per login name in a short window.
 * The log table is optional; if it is missing, valid users can still log in.
 */

if (!defined('LOGIN_WINDOW_MINUTES')) define('LOGIN_WINDOW_MINUTES', 15);

/** Whether throttling is disabled (test/CI mode). */
function loginThrottleDisabled(): bool
{
    if (defined('LOGIN_THROTTLE_DISABLED') && LOGIN_THROTTLE_DISABLED) {
        return true;
    }
    $env = getenv('CRM_TEST_MODE');
    if ($env !== false && $env !== '' && $env !== '0' && strtolower((string)$env) !== 'false') {
        return true;
    }
    $appEnv = getenv('APP_ENV');
    if ($appEnv !== false && in_array(strtolower((string)$appEnv), ['test', 'testing', 'ci'], true)) {
        return true;
    }
    return false;
}
if (!defined('LOGIN_MAX_FAILURES'))   define('LOGIN_MAX_FAILURES', 5);
if (!defined('LOGIN_LOCKOUT_MINUTES')) define('LOGIN_LOCKOUT_MINUTES', 15);

/** Request IP. Proxy headers are not trusted. */
function loginIpAddress(): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    // Fallback: use a sentinel so empty-IP requests still count toward the IP throttle
    return $ip !== '' ? substr($ip, 0, 45) : '0.0.0.0';
}

/** Normalize a login name so username and e-mail variants share one counter. */
function loginUsernameKey(string $username): string
{
    $username = trim($username);
    $username = function_exists('mb_strtolower')
        ? mb_strtolower($username, 'UTF-8')
        : strtolower($username);
    return substr($username, 0, 255);
}

/**
 * Throttle name for a login attempt.
 * Non-existent users share one counter so an attacker cannot bypass the
 * per-account throttle by trying many different usernames.
 */
function loginThrottleName(?array $user, string $rawUsername): string
{
    if ($user && !empty($user['username'])) {
        return (string)$user['username'];
    }
    return '__unknown__';
}

/** Delete old rows once per request. */
function loginAttemptCleanup(PDO $pdo): void
{
    if (!empty($GLOBALS['__login_attempt_cleanup_done'])) {
        return;
    }

    try {
        $pdo->exec('DELETE FROM login_attempts WHERE created_at < (NOW() - INTERVAL 1 DAY)');
    } catch (Throwable $e) {
        error_log('Login attempt cleanup failed: ' . $e->getMessage());
    }

    $GLOBALS['__login_attempt_cleanup_done'] = true;
}

/**
 * Failure count and lockout state for one column.
 *
 * @return array{failures:int,locked:bool,retry_minutes:int}
 */
function loginThrottleWindow(PDO $pdo, string $column, string $value): array
{
    $result = ['failures' => 0, 'locked' => false, 'retry_minutes' => 0];
    if ($value === '') {
        return $result;
    }

    if (!in_array($column, ['ip_address', 'username'], true)) {
        return $result;
    }

    try {
        $sql = 'SELECT COUNT(*) AS failures,
                       TIMESTAMPDIFF(SECOND, NOW(),
                           DATE_ADD(MAX(created_at), INTERVAL ' . (int)LOGIN_LOCKOUT_MINUTES . ' MINUTE)) AS seconds_left
                  FROM login_attempts
                 WHERE ' . $column . ' = ?
                   AND success = 0
                   AND created_at > (NOW() - INTERVAL ' . (int)LOGIN_WINDOW_MINUTES . ' MINUTE)';
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$value]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $failures = (int)($row['failures'] ?? 0);
        $secondsLeft = (int)($row['seconds_left'] ?? 0);
        $result['failures'] = $failures;

        if ($failures >= LOGIN_MAX_FAILURES && $secondsLeft > 0) {
            $result['locked'] = true;
            $result['retry_minutes'] = max(1, (int)ceil($secondsLeft / 60));
        }
    } catch (Throwable $e) {
        // A missing log table must not stop a valid user from logging in.
        error_log('Login throttling read failed: ' . $e->getMessage());
    }

    return $result;
}

/**
 * Current state for an IP and an optional login name.
 * A login is locked when either counter reaches the limit.
 *
 * @return array{failures:int,locked:bool,retry_minutes:int}
 */
function loginThrottleStatus(PDO $pdo, string $ip, string $username = ''): array
{
    if (loginThrottleDisabled()) {
        return ['failures' => 0, 'locked' => false, 'retry_minutes' => 0];
    }
    loginAttemptCleanup($pdo);

    $byIp = loginThrottleWindow($pdo, 'ip_address', $ip);
    $byUser = loginThrottleWindow($pdo, 'username', loginUsernameKey($username));

    return [
        'failures' => max($byIp['failures'], $byUser['failures']),
        'locked' => $byIp['locked'] || $byUser['locked'],
        'retry_minutes' => max(
            $byIp['locked'] ? $byIp['retry_minutes'] : 0,
            $byUser['locked'] ? $byUser['retry_minutes'] : 0
        ),
    ];
}

/** Record one failed attempt. */
function logLoginFailure(PDO $pdo, string $ip, string $username): void
{
    if (loginThrottleDisabled()) {
        return;
    }
    try {
        $stmt = $pdo->prepare('INSERT INTO login_attempts (ip_address, username, success) VALUES (?, ?, 0)');
        $stmt->execute([
            $ip !== '' ? $ip : null,
            loginUsernameKey($username),
        ]);
    } catch (Throwable $e) {
        error_log('Login failure could not be recorded: ' . $e->getMessage());
    }
}

/** A successful login clears earlier failures for the IP and the login name. */
function clearLoginFailures(PDO $pdo, string $ip, string $username = ''): void
{
    try {
        if ($ip !== '') {
            $stmt = $pdo->prepare('DELETE FROM login_attempts WHERE ip_address = ? AND success = 0');
            $stmt->execute([$ip]);
        }
        $key = loginUsernameKey($username);
        if ($key !== '') {
            $stmt = $pdo->prepare('DELETE FROM login_attempts WHERE username = ? AND success = 0');
            $stmt->execute([$key]);
        }
    } catch (Throwable $e) {
        error_log('Login failures could not be cleared: ' . $e->getMessage());
    }
}

/** User-facing temporary lockout message. */
function loginLockoutMessage(int $minutes): string
{
    return 'Çok fazla başarısız giriş denemesi. Lütfen ' . max(1, $minutes) . ' dakika sonra tekrar deneyin.';
}
