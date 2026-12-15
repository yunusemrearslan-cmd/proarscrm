<?php
/** 
 * Proars CRM - Takvim aboneliği besleme adresleri
 * 
 * ics_generator.php'nin kimlik bilgisi URL'deki token'dır: takvim istemcileri
 * (Outlook, Google Takvim) adresi oturum çerezi göndermeden yoklar. Token'lar
 * modules/calendar/manage_tokens.php'de oluşturulur ve iptal edilir; burada
 * yalnızca o token'ı taşıyan adresler üretilir.
 * 
 * Bu dosya iki modu destekler:
 * 1) Session-based: activeCalendarSubscription($pdo, $userId) - oturum açmış kullanıcı için
 * 2) Token-based: getSubscriptionFromToken($pdo, $tokenBin) - token sadece, oturum gerekmez
 */

/** Kullanıcının iptal edilmemiş en son aboneliğini; user_id ile veya token ile. */
// Token-based lookup (no session required)
function getSubscriptionFromToken(PDO $pdo, string $tokenBin): ?array {
    // 32 bayt token ve iptal edilmedi kontrolü
    if ($tokenBin === false || strlen($tokenBin) !== 32) {
        return null;
    }

    $stmt = $pdo->prepare(
        'SELECT cs.id, cs.user_id, cs.allowed_type, u.is_active
         FROM calendar_subscriptions cs
         JOIN users u ON u.id = cs.user_id
         WHERE cs.token = ? AND cs.revoked_at IS NULL
         LIMIT 1'
    );
    $stmt->execute([$tokenBin]);
    $sub = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($sub === false) {
        return null;
    }

    // Kullanıcı pasifse erişim reddedilir
    if (!$sub['is_active']) {
        return null;
    }

    return [
        'id' => $sub['id'],
        'user_id' => $sub['user_id'],
        'allowed_type' => $sub['allowed_type'],
    ];
}

// User-based lookup (original function, requires session)
function activeCalendarSubscription(PDO $pdo, int $userId): ?array {
    $stmt = $pdo->prepare(
        'SELECT token, allowed_type FROM calendar_subscriptions
         WHERE user_id = ? AND revoked_at IS NULL
         ORDER BY created_at DESC LIMIT 1'
    );
    $stmt->execute([$userId]);

    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** 
 * Üç besleme türü için adresler. Abonelik yoksa ya da token istenen türü
 * kapsamıyorsa ilgili değer null olur; sayfalar null olan bağlantıyı çizmez.
 * 
 * @param string $base ics_generator.php BASE_URL
 * @param array|object $subscription {'token': string, 'allowed_type': string} or {user_id: int}
 * @return array{activities: ?string, pos: ?string, both: ?string}
 */
function calendarFeedUrls(string $base, $subscription): array {
    $allowedType = is_array($subscription) ? ($subscription['allowed_type'] ?? '') : '';
    $token = is_array($subscription) ? (is_string($subscription['token']) ? $subscription['token'] : '')
        : ($subscription instanceof stdClass ? ($subscription->token ?? '') : '');

    // Token-based: decode the 64-char base64url token to 32-byte binary
    $tokenBin = '';
    if ($token !== '') {
        $base64 = rtrim(strtr($token, '-_', '+/'), '=');
        $tokenBin = base64_decode($base64 . str_repeat('=', (4 - strlen($base64) % 4) % 4));
    }

    $subscriptionData = null;
    // Try token-based lookup first if we have a valid token
    if ($tokenBin !== '' && strlen($tokenBin) === 32) {
        $subscriptionData = getSubscriptionFromToken(is_object($GLOBALS['pdo'] ?? null) ? $GLOBALS['pdo'] : null, $tokenBin);
    }
    // Fall back to user-based lookup if no valid token or if explicitly user-provided user_id
    if ($subscriptionData === null && is_object($subscription) && property_exists($subscription, 'user_id')) {
        $pdo = is_object($GLOBALS['pdo'] ?? null) ? $GLOBALS['pdo'] : getDBConnection();
        $subscriptionData = activeCalendarSubscription($pdo, (int)($subscription->user_id));
    }

    // Normalize to array with 'token' and 'allowed_type' keys for downstream use
    $subArr = [];
    if ($subscriptionData !== null) {
        $subArr = [
            'token' => $token,
            'allowed_type' => $subscriptionData['allowed_type'] ?? '',
        ];
        // Re-encode the token for the URL if we have it
        if ($tokenBin !== '' && strlen($tokenBin) === 32) {
            $subArr['token'] = rtrim(strtr(base64_encode($tokenBin), '+/', '-_'), '=');
        }
    }

    $urls = [];
    foreach (['activities', 'pos', 'both'] as $type) {
        $typeAllowed = $subArr['allowed_type'] ?? '';
        $hasAccess = ($typeAllowed === 'both' || $typeAllowed === $type);
        $urls[$type] = $subscriptionData !== null && $hasAccess
            ? $base . '?type=' . $type . '&token=' . $subArr['token']
            : null;
    }

    return $urls;
}

/** Besleme adresinin takvim istemcisine abone olmak için webcal:// karşılığı. */
function webcalUrl(string $url): string {
    return (string)preg_replace('#^https?://#', 'webcal://', $url);
}