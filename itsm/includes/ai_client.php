<?php
/**
 * Proars IT SM - AI istemcisi (OpenAI uyumlu, sağlayıcıdan bağımsız)
 *
 * Yapılandırma önceliği: ortam değişkeni > settings tablosu.
 *   ITSM_AI_ENABLED / setting: itsm_ai_enabled      (1/0)
 *   ITSM_AI_BASE_URL / setting: itsm_ai_base_url    (örn. https://api.openai.com/v1)
 *   ITSM_AI_API_KEY  / setting: itsm_ai_api_key     (boş bırakılırsa AI devre dışı)
 *   ITSM_AI_MODEL    / setting: itsm_ai_model       (örn. gpt-4o-mini)
 *   ITSM_AI_TIMEOUT  / setting: itsm_ai_timeout     (saniye, varsayılan 20)
 *
 * Anahtar koda yazılmaz; repo dosyalarına konmaz. Ayarlar ekranından girilir.
 */

if (!function_exists('itsmAiEnv')) {

    function itsmAiEnv(string $name): ?string
    {
        $v = getenv($name);
        return ($v === false || $v === '') ? null : (string)$v;
    }

    /** @return array{enabled:bool,base_url:string,api_key:string,model:string,timeout:int} */
    function itsmAiSettings(): array
    {
        $enabledRaw = itsmAiEnv('ITSM_AI_ENABLED');
        $enabled = $enabledRaw !== null ? $enabledRaw === '1' : ((string)getSetting('itsm_ai_enabled', '0') === '1');

        $baseUrl = rtrim((string)(itsmAiEnv('ITSM_AI_BASE_URL') ?? getSetting('itsm_ai_base_url', 'https://api.openai.com/v1')), '/');
        $apiKey = itsmAiEnv('ITSM_AI_API_KEY');
        if ($apiKey === null) {
            $apiKey = (string)getSetting('itsm_ai_api_key', '');
            if ($apiKey !== '' && function_exists('secretDecrypt')) {
                $apiKey = (string)secretDecrypt($apiKey);
            }
        }
        $model = (string)(itsmAiEnv('ITSM_AI_MODEL') ?? getSetting('itsm_ai_model', 'gpt-4o-mini'));
        $timeout = (int)(itsmAiEnv('ITSM_AI_TIMEOUT') ?? getSetting('itsm_ai_timeout', '20'));
        if ($timeout < 3) {
            $timeout = 3;
        }
        if ($timeout > 120) {
            $timeout = 120;
        }

        return [
            'enabled' => $enabled,
            'base_url' => $baseUrl,
            'api_key' => trim($apiKey),
            'model' => trim($model) ?: 'gpt-4o-mini',
            'timeout' => $timeout,
        ];
    }

    function itsmAiConfigured(): bool
    {
        $c = itsmAiSettings();
        return $c['enabled'] && $c['api_key'] !== '' && $c['base_url'] !== '' && $c['model'] !== '';
    }

    function itsmAiLog(string $feature, ?int $ticketId, string $status, int $latencyMs, string $error, string $model): void
    {
        try {
            getDBConnection()->prepare("INSERT INTO itsm_ai_logs (feature, ticket_id, user_id, model, status, latency_ms, error_message)
                                        VALUES (?, ?, ?, ?, ?, ?, ?)")
                ->execute([$feature, $ticketId, (int)($_SESSION['user_id'] ?? 0) ?: null, $model, $status, $latencyMs, $error !== '' ? mb_substr($error, 0, 250) : null]);
        } catch (Throwable $e) {
            // log yazamazsa akış bozulmaz
        }
    }

    /**
     * OpenAI uyumlu chat completion çağrısı.
     * @param array<int,array{role:string,content:string}> $messages
     * @return array{ok:bool,content?:string,error?:string,code?:int,model?:string}
     */
    function itsmAiChat(array $messages, string $feature = 'assist', ?int $ticketId = null, array $options = []): array
    {
        $cfg = itsmAiSettings();
        $started = microtime(true);
        if (!itsmAiConfigured()) {
            itsmAiLog($feature, $ticketId, 'disabled', 0, 'AI yapılandırılmamış', $cfg['model']);
            return ['ok' => false, 'error' => 'AI entegrasyonu yapılandırılmamış veya devre dışı. Ayarlar > IT SM SLA & AI bölümünden etkinleştirip API anahtarını girin.', 'code' => 0, 'disabled' => true];
        }

        $endpoint = str_ends_with($cfg['base_url'], '/chat/completions') ? $cfg['base_url'] : $cfg['base_url'] . '/chat/completions';
        $payload = [
            'model' => $cfg['model'],
            'messages' => $messages,
            'temperature' => $options['temperature'] ?? 0.2,
        ];
        if (!empty($options['max_tokens'])) {
            $payload['max_tokens'] = (int)$options['max_tokens'];
        }
        if (!empty($options['json'])) {
            $payload['response_format'] = ['type' => 'json_object'];
        }

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $cfg['api_key'],
            ],
            CURLOPT_TIMEOUT => $cfg['timeout'],
            CURLOPT_CONNECTTIMEOUT => min(5, $cfg['timeout']),
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $body = curl_exec($ch);
        $errno = curl_errno($ch);
        $err = curl_error($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $ms = (int)round((microtime(true) - $started) * 1000);

        if ($errno !== 0 || $body === false) {
            $msg = (str_contains($err, 'timed out') || $errno === CURLE_OPERATION_TIMEDOUT)
                ? 'AI servisi zaman aşımına uğradı. Lütfen biraz sonra tekrar deneyin.'
                : 'AI servisine ulaşılamadı. Bağlantı adresini ve ağ erişimini kontrol edin.';
            itsmAiLog($feature, $ticketId, 'error', $ms, 'cURL ' . $errno . ': ' . $err, $cfg['model']);
            return ['ok' => false, 'error' => $msg, 'code' => 0];
        }

        if ($httpCode < 200 || $httpCode >= 300) {
            $decodedErr = json_decode((string)$body, true);
            $apiMsg = $decodedErr['error']['message'] ?? '';
            $msg = $httpCode === 401 || $httpCode === 403
                ? 'AI servisi kimlik doğrulaması reddetti. API anahtarını kontrol edin.'
                : ($httpCode === 429 ? 'AI servisi istek sınırına ulaşıldı. Lütfen biraz sonra tekrar deneyin.' : 'AI servisi hata döndürdü (HTTP ' . $httpCode . ').');
            itsmAiLog($feature, $ticketId, 'error', $ms, 'HTTP ' . $httpCode . ($apiMsg ? ': ' . $apiMsg : ''), $cfg['model']);
            return ['ok' => false, 'error' => $msg, 'code' => $httpCode];
        }

        $data = json_decode((string)$body, true);
        $content = $data['choices'][0]['message']['content'] ?? null;
        if (!is_string($content) || trim($content) === '') {
            itsmAiLog($feature, $ticketId, 'error', $ms, 'Boş veya geçersiz yanıt', $cfg['model']);
            return ['ok' => false, 'error' => 'AI servisi beklenen yanıtı döndürmedi.', 'code' => $httpCode];
        }

        itsmAiLog($feature, $ticketId, 'ok', $ms, '', $cfg['model']);
        return ['ok' => true, 'content' => $content, 'code' => $httpCode, 'model' => $data['model'] ?? $cfg['model']];
    }

    /** Model yanıtındaki JSON bloğunu ayıklar. */
    function itsmAiExtractJson(string $content): ?array
    {
        $content = trim($content);
        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/si', $content, $m)) {
            $content = $m[1];
        }
        $data = json_decode($content, true);
        if (is_array($data)) {
            return $data;
        }
        $start = strpos($content, '{');
        $end = strrpos($content, '}');
        if ($start !== false && $end !== false && $end > $start) {
            $data = json_decode(substr($content, $start, $end - $start + 1), true);
            if (is_array($data)) {
                return $data;
            }
        }
        return null;
    }
}
