<?php
/**
 * Proars CRM - Takvim aboneliği yardımcıları
 *
 * Token'lar modules/calendar/manage_tokens.php içinde üretilir; veritabanında
 * ham token yerine SHA-256 hash saklanır. Base64url kodlama/çözme, hash
 * eşleştirme ve abonelik yetki kontrolü tek yerde yapılır; .ics adresleri
 * kullanıcının izin verdiği veri türleri için hazırlanır.
 */

if (!function_exists('calendarBase64UrlEncode')) {
    function calendarBase64UrlEncode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}

if (!function_exists('calendarBase64UrlDecode')) {
    /** Base64url kodlu ham 32 baytlık token'ı çözer; geçersizse false döner. */
    function calendarBase64UrlDecode(mixed $token): string|false
    {
        if (!is_string($token) || $token === '' || preg_match('/[^A-Za-z0-9_-]/', $token)) {
            return false;
        }
        $base = strtr($token, '-_', '+/');
        $base .= str_repeat('=', (4 - strlen($base) % 4) % 4);
        $decoded = base64_decode($base, true);
        return ($decoded !== false && strlen($decoded) === 32) ? $decoded : false;
    }
}

if (!function_exists('calendarTokenHash')) {
    /** 32 baytlık ham token için SHA-256 hex özeti döndürür. */
    function calendarTokenHash(string $rawToken): string
    {
        return hash('sha256', $rawToken);
    }
}

if (!function_exists('calendarUserCan')) {
    /** Token sahibinin güncel modül yetkisini rolüne göre kontrol eder. */
    function calendarUserCan(array $subscription, string $moduleKey, string $required = 'view'): bool
    {
        $userId = (int)($subscription['user_id'] ?? 0);
        $role = (string)($subscription['user_role'] ?? 'user');
        if ($userId <= 0) {
            return false;
        }
        return accessLevelRank(userModuleAccess($userId, $moduleKey, $role)) >= accessLevelRank($required);
    }
}

if (!function_exists('calendarTokenAllowsType')) {
    /** Token'ın izin verdiği veri türü istenen türü kapsıyor mu? */
    function calendarTokenAllowsType(string $allowedType, string $requestedType): bool
    {
        return $allowedType === 'both' || $allowedType === $requestedType;
    }
}

if (!function_exists('calendarSubscriptionFromToken')) {
    /**
     * Token'ı doğrular ve abonelik bilgisini döndürür. Token sahibi pasifse,
     * takvim modülü erişimi kaldırıldıysa veya token iptal edildiyse false döner.
     *
     * @return array{id:int, user_id:int, allowed_type:string, user_role:string}|false
     */
    function calendarSubscriptionFromToken(PDO $pdo, mixed $token): array|false
    {
        $tokenBin = calendarBase64UrlDecode($token);
        if ($tokenBin === false) {
            return false;
        }

        // Yeni kayıtlar hash ile eşleşir; migration öncesi ham kayıtlar için
        // geçiş döneminde ham token da kabul edilir.
        $stmt = $pdo->prepare(
            'SELECT cs.id, cs.user_id, cs.allowed_type, u.is_active, u.role
             FROM calendar_subscriptions cs
             JOIN users u ON u.id = cs.user_id
             WHERE (cs.token = ? OR cs.token = ?) AND cs.revoked_at IS NULL
             LIMIT 1'
        );
        $stmt->execute([calendarTokenHash($tokenBin), $tokenBin]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || !(int)$row['is_active']) {
            return false;
        }

        $subscription = [
            'id' => (int)$row['id'],
            'user_id' => (int)$row['user_id'],
            'allowed_type' => (string)$row['allowed_type'],
            'user_role' => (string)$row['role'],
        ];
        return calendarUserCan($subscription, 'crm.calendar', 'view') ? $subscription : false;
    }
}

if (!function_exists('calendarCreateSubscription')) {
    /**
     * Yeni abonelik üretir. Ham token yalnızca çağırana döner; veritabanına
     * SHA-256 hash yazılır. Önceki aktif abonelik aynı transaction içinde iptal edilir.
     *
     * @return array{id:int,token:string,allowed_type:string}
     */
    function calendarCreateSubscription(PDO $pdo, int $userId, string $allowedType): array
    {
        $allowedType = in_array($allowedType, ['activities', 'pos', 'both'], true) ? $allowedType : 'both';
        $tokenRaw = random_bytes(32);
        $token = calendarBase64UrlEncode($tokenRaw);
        $started = false;

        try {
            if (!$pdo->inTransaction()) {
                $pdo->beginTransaction();
                $started = true;
            }
            $pdo->prepare('UPDATE calendar_subscriptions SET revoked_at = CURRENT_TIMESTAMP WHERE user_id = ? AND revoked_at IS NULL')
                ->execute([$userId]);
            $stmt = $pdo->prepare(
                'INSERT INTO calendar_subscriptions (user_id, token, allowed_type, created_at, last_used_at, revoked_at)
                 VALUES (?, ?, ?, CURRENT_TIMESTAMP, NULL, NULL)'
            );
            $stmt->execute([$userId, calendarTokenHash($tokenRaw), $allowedType]);
            $id = (int)$pdo->lastInsertId();
            if ($started) {
                $pdo->commit();
                $started = false;
            }
            return ['id' => $id, 'token' => $token, 'allowed_type' => $allowedType];
        } catch (Throwable $e) {
            if ($started && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}

if (!function_exists('calendarFeedUrls')) {
    /**
     * @param string $base ics_generator.php adresi
     * @param array{token?: mixed, allowed_type?: mixed} $subscription
     * @return array{activities: ?string, pos: ?string, both: ?string}
     */
    function calendarFeedUrls(string $base, array $subscription): array
    {
        $token = is_string($subscription['token'] ?? null) ? $subscription['token'] : '';
        $allowedType = is_string($subscription['allowed_type'] ?? null) ? $subscription['allowed_type'] : '';
        $types = ['activities', 'pos', 'both'];

        if ($token === '' || !in_array($allowedType, $types, true)) {
            return array_fill_keys($types, null);
        }

        $urls = [];
        foreach ($types as $type) {
            $urls[$type] = ($allowedType === 'both' || $allowedType === $type)
                ? $base . '?type=' . $type . '&token=' . rawurlencode($token)
                : null;
        }
        return $urls;
    }
}
