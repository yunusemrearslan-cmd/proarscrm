<?php
/**
 * Proars CRM - TOTP (Time-based One-Time Password) helper
 *
 * Implements RFC 6238 (TOTP) for two-factor authentication.
 * Uses base32 encoding for secrets and SHA1 as the default hash.
 */

require_once __DIR__ . '/functions.php';

/**
 * Generate a random base32 secret (160 bits = 32 chars base32)
 */
function totpGenerateSecret(int $length = 16): string
{
    $chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $secret = '';
    for ($i = 0; $i < $length; $i++) {
        $secret .= $chars[random_int(0, 31)];
    }
    return $secret;
}

/** Şifreli kayıtlı TOTP sırrını düz metne çevirir; bozuk değerde null döner. */
function totpPlainSecret(string $secret): ?string
{
    if ($secret === '') {
        return '';
    }
    if (!secretIsEncrypted($secret)) {
        return $secret;
    }
    try {
        return secretDecryptStrict($secret);
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Convert base32 string to binary
 */
function totpBase32Decode(string $base32): string
{
    $base32 = strtoupper($base32);
    $base32 = str_replace(['=', ' '], '', $base32);
    $chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $binary = '';
    $buffer = 0;
    $bufferBits = 0;

    for ($i = 0; $i < strlen($base32); $i++) {
        $char = strpos($chars, $base32[$i]);
        if ($char === false) {
            continue;
        }
        $buffer = ($buffer << 5) | $char;
        $bufferBits += 5;

        if ($bufferBits >= 8) {
            $bufferBits -= 8;
            $binary .= chr(($buffer >> $bufferBits) & 0xFF);
        }
    }

    return $binary;
}

/**
 * Generate TOTP code for a given secret and time
 */
function totpGenerateCode(string $secret, ?int $time = null, int $window = 0): string
{
    $time = $time ?? time();
    $counter = floor($time / 30) + $window;

    // Pack counter as 8-byte big-endian
    $counterBytes = pack('N*', 0, $counter);
    if (strlen($counterBytes) < 8) {
        $counterBytes = str_pad($counterBytes, 8, "\0", STR_PAD_LEFT);
    }

    // HMAC-SHA1
    $secretBinary = totpBase32Decode($secret);
    $hash = hash_hmac('sha1', $counterBytes, $secretBinary, true);

    // Dynamic truncation
    $offset = ord($hash[19]) & 0x0F;
    $binary = ((ord($hash[$offset]) & 0x7F) << 24) |
              ((ord($hash[$offset + 1]) & 0xFF) << 16) |
              ((ord($hash[$offset + 2]) & 0xFF) << 8) |
              (ord($hash[$offset + 3]) & 0xFF);

    $code = $binary % 1000000;

    return str_pad((string)$code, 6, '0', STR_PAD_LEFT);
}

/**
 * Verify a TOTP code against a secret
 * Checks current window and adjacent windows for clock drift
 */
function totpVerifyCode(string $secret, string $code, int $window = 1): bool
{
    $plainSecret = totpPlainSecret($secret);
    if ($plainSecret === null || $plainSecret === '') {
        return false;
    }
    $secret = $plainSecret;

    $code = str_pad(trim($code), 6, '0', STR_PAD_LEFT);

    if (!preg_match('/^\d{6}$/', $code)) {
        return false;
    }

    for ($i = -$window; $i <= $window; $i++) {
        $expected = totpGenerateCode($secret, null, $i);
        if (hash_equals($expected, $code)) {
            return true;
        }
    }

    return false;
}

/**
 * Generate a QR code URL for Google Authenticator
 */
function totpQrUrl(string $secret, string $issuer, string $accountName): string
{
    $otpauth = "otpauth://totp/" . rawurlencode($issuer . ":" . $accountName) .
               "?secret=" . $secret .
               "&issuer=" . rawurlencode($issuer) .
               "&algorithm=SHA1&digits=6&period=30";

    return "https://api.qrserver.com/v1/create-qr-code/?size=200x200&data=" . urlencode($otpauth);
}

/**
 * Generate recovery/backup codes (8 codes, 8 chars each)
 */
function totpGenerateBackupCodes(int $count = 8): array
{
    $codes = [];
    for ($i = 0; $i < $count; $i++) {
        $code = '';
        for ($j = 0; $j < 8; $j++) {
            $code .= strval(random_int(0, 9));
        }
        $codes[] = $code;
    }
    return $codes;
}

/**
 * Hash a backup code for storage (use password_hash)
 */
function totpHashBackupCode(string $code): string
{
    return password_hash($code, PASSWORD_DEFAULT);
}

/**
 * Verify a backup code against stored hashes
 */
function totpVerifyBackupCode(string $code, array $hashedCodes): bool
{
    foreach ($hashedCodes as $hash) {
        if (password_verify($code, $hash)) {
            return true;
        }
    }
    return false;
}

/**
 * Check if 2FA is enabled for a user
 */
function totpIsEnabled(PDO $pdo, int $userId): bool
{
    $stmt = $pdo->prepare("SELECT totp_secret FROM portal_users WHERE id = ? AND totp_secret IS NOT NULL LIMIT 1");
    $stmt->execute([$userId]);
    return (bool)$stmt->fetchColumn();
}

/**
 * Enable 2FA for a user (store secret + backup codes)
 */
function totpEnable(PDO $pdo, int $userId, string $secret, array $backupCodes): bool
{
    $plainSecret = totpPlainSecret($secret);
    if ($plainSecret === null || $plainSecret === '') {
        return false;
    }
    $hashedCodes = array_map('totpHashBackupCode', $backupCodes);
    $stmt = $pdo->prepare("UPDATE portal_users SET totp_secret = ?, totp_verified_at = NOW(), backup_codes = ? WHERE id = ?");
    return $stmt->execute([secretEncrypt($plainSecret), json_encode($hashedCodes), $userId]);
}

/**
 * Disable 2FA for a user
 */
function totpDisable(PDO $pdo, int $userId): bool
{
    $stmt = $pdo->prepare("UPDATE portal_users SET totp_secret = NULL, totp_verified_at = NULL, backup_codes = NULL WHERE id = ?");
    return $stmt->execute([$userId]);
}

/**
 * Record failed 2FA attempt
 */
function totpRecordFailure(PDO $pdo, int $userId): void
{
    $stmt = $pdo->prepare("UPDATE portal_users SET totp_failed_attempts = totp_failed_attempts + 1, totp_locked_until = CASE WHEN totp_failed_attempts + 1 >= 5 THEN DATE_ADD(NOW(), INTERVAL 15 MINUTE) ELSE totp_locked_until END WHERE id = ?");
    $stmt->execute([$userId]);
}

/**
 * Reset failed 2FA attempts
 */
function totpResetFailures(PDO $pdo, int $userId): void
{
    $stmt = $pdo->prepare("UPDATE portal_users SET totp_failed_attempts = 0, totp_locked_until = NULL WHERE id = ?");
    $stmt->execute([$userId]);
}

/**
 * Check if 2FA is locked for a user
 */
function totpIsLocked(PDO $pdo, int $userId): bool
{
    $stmt = $pdo->prepare("SELECT totp_locked_until FROM portal_users WHERE id = ? LIMIT 1");
    $stmt->execute([$userId]);
    $lockedUntil = $stmt->fetchColumn();
    if (empty($lockedUntil)) {
        return false;
    }
    return strtotime($lockedUntil) > time();
}