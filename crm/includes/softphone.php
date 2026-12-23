<?php
/**
 * Proars CRM - WebRTC / SIP Telefon modülü yardımcıları.
 *
 * Tarayıcıdaki telefon (JsSIP + WebRTC) kullanıcının kendi dahili SIP hesabıyla
 * santrale bağlanır. Çağrı kayıtları calls tablosuna provider='webrtc' olarak yazılır.
 */
require_once __DIR__ . '/calls.php';

if (!function_exists('softphoneUserConfig')) {
    /**
     * Kullanıcının WebRTC telefon ayarları. Şifre yalnız oturum sahibine,
     * API yanıtı içinde döner; loglanmaz ve sayfa HTML'ine yazılmaz.
     *
     * @return array{ready:bool,errors:array,ws_url:string,domain:string,sip_uri:string,sip_user:string,password:string,extension:string,display_name:string}
     */
    function softphoneUserConfig(PDO $pdo, int $userId): array
    {
        $settings = telephonySettings(true);
        $row = [];
        try {
            $stmt = $pdo->prepare('SELECT u.full_name, ut.extension, ut.sip_user, ut.sip_secret_enc
                FROM users u LEFT JOIN user_telephony ut ON ut.user_id = u.id
                WHERE u.id = ? AND u.is_active = 1 LIMIT 1');
            $stmt->execute([$userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            $row = [];
        }

        $errors = [];
        $wsUrl = trim((string)($settings['ws_url'] ?? ''));
        if ($wsUrl === '' && trim((string)($settings['trunk_host'] ?? '')) !== '') {
            $wsUrl = 'wss://' . trim((string)$settings['trunk_host']) . ':8089/ws';
        }
        $parts = $wsUrl !== '' ? parse_url($wsUrl) : false;
        $scheme = is_array($parts) ? strtolower((string)($parts['scheme'] ?? '')) : '';
        $domain = is_array($parts) ? trim((string)($parts['host'] ?? '')) : '';
        if (!in_array($scheme, ['ws', 'wss'], true) || $domain === '') {
            $errors[] = 'WebRTC WSS adresi geçersiz. Yönetici Ayarlar ekranından WSS adresini kontrol etmeli.';
        }

        $extension = trim((string)($row['extension'] ?? ''));
        $sipUser = trim((string)($row['sip_user'] ?? ''));
        $secret = '';
        if (!empty($row['sip_secret_enc'])) {
            try {
                $plain = secretDecrypt((string)$row['sip_secret_enc']);
                $secret = is_string($plain) ? $plain : '';
            } catch (Throwable $e) {
                $secret = '';
            }
        }

        if (($settings['enabled'] ?? '1') !== '1') {
            $errors[] = 'Santral bağlantısı yönetici tarafından devre dışı bırakılmış.';
        }
        if ($extension === '') {
            $errors[] = 'Bu kullanıcıya dahili numara tanımlı değil.';
        }
        if ($sipUser === '') {
            $errors[] = 'Bu kullanıcıya SIP kullanıcı adı tanımlı değil.';
        }
        if ($secret === '') {
            $errors[] = 'Bu kullanıcıya SIP şifresi tanımlı değil.';
        }

        $cleanUser = preg_replace('/[^0-9A-Za-z_.@\-]/', '', $sipUser) ?? '';
        $callerId = trim((string)($settings['caller_id'] ?? ''));
        if ($callerId === '') {
            $callerId = $extension;
        }

        return [
            'ready' => empty($errors) && $cleanUser !== '',
            'errors' => $errors,
            'ws_url' => $wsUrl,
            'domain' => $domain,
            'sip_uri' => $cleanUser !== '' && $domain !== '' ? 'sip:' . $cleanUser . '@' . $domain : '',
            'sip_user' => $cleanUser,
            'password' => $secret,
            'extension' => $extension,
            'display_name' => (string)($row['full_name'] ?? ''),
            'caller_id' => $callerId,
        ];
    }
}

if (!function_exists('softphonePublicConfig')) {
    /** İstemciye dönen, şifre hariç yapılandırma. */
    function softphonePublicConfig(array $config): array
    {
        unset($config['password']);
        return $config;
    }
}

if (!function_exists('softphoneSanitizeSipCallId')) {
    function softphoneSanitizeSipCallId(string $value): string
    {
        $value = preg_replace('/[^0-9A-Za-z_.:@\-]/', '', trim($value)) ?? '';
        return substr($value, 0, 120);
    }
}

if (!function_exists('softphoneOwnedCall')) {
    /**
     * Kullanıcının kendi WebRTC çağrısını döndürür; yoksa null.
     */
    function softphoneOwnedCall(PDO $pdo, int $callId, int $userId): ?array
    {
        if ($callId <= 0 || $userId <= 0) {
            return null;
        }
        $call = callsGet($pdo, $callId);
        if (!$call) {
            return null;
        }
        if ((string)($call['provider'] ?? '') !== 'webrtc') {
            return null;
        }
        if ((int)($call['agent_user_id'] ?? 0) !== $userId) {
            return null;
        }
        return $call;
    }
}

if (!function_exists('softphoneHistory')) {
    /** Kullanıcının son WebRTC çağrıları. */
    function softphoneHistory(PDO $pdo, int $userId, int $limit = 25): array
    {
        $limit = max(1, min(100, $limit));
        $stmt = $pdo->prepare("SELECT c.*, co.label AS outcome_label, co.badge AS outcome_badge
            FROM calls c
            LEFT JOIN call_outcomes co ON co.id = c.outcome_id
            WHERE c.provider = 'webrtc' AND c.deleted_at IS NULL AND c.agent_user_id = ?
            ORDER BY c.id DESC LIMIT $limit");
        $stmt->execute([$userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}

if (!function_exists('softphoneApiOut')) {
    function softphoneApiOut(array $data, int $code = 200): void
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        header('Pragma: no-cache');
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
        exit;
    }
}
