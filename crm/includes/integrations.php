<?php
/**
 * Proars CRM - Entegrasyon motoru
 *
 * Aktif entegrasyonlara olay bildirimi gönderir (webhook / Slack / Teams),
 * HMAC imzası ekler ve her denemeyi integration_deliveries'e yazar.
 * Gönderim hatası iş akışını asla bozmaz.
 */

if (!function_exists('integrationEvents')) {

    /**
     * Desteklenen olaylar
     */
    function integrationEvents(): array
    {
        return [
            'quote.created' => 'Teklif oluşturuldu',
            'quote.status_changed' => 'Teklif durumu değişti',
            'ticket.created' => 'Çağrı oluşturuldu',
            'ticket.status_changed' => 'Çağrı durumu değişti',
        ];
    }

    function integrationTypeLabels(): array
    {
        return ['webhook' => 'Webhook (JSON)', 'slack' => 'Slack', 'teams' => 'Microsoft Teams'];
    }

    /**
     * Entegrasyonun abone olduğu olaylar
     *
     * @return string[]
     */
    function integrationSubscribedEvents(array $integration): array
    {
        $events = json_decode((string)($integration['events'] ?? ''), true);

        return is_array($events) ? array_values(array_intersect($events, array_keys(integrationEvents()))) : [];
    }

    /**
     * Olay için kısa metin özeti (Slack/Teams gövdesi)
     */
    function integrationSummary(string $event, array $payload): string
    {
        $label = integrationEvents()[$event] ?? $event;
        $parts = [];
        foreach ($payload as $key => $value) {
            if (is_scalar($value) && $value !== '') {
                $parts[] = $key . ': ' . $value;
            }
        }

        return $label . ($parts ? ' — ' . implode(' · ', array_slice($parts, 0, 6)) : '');
    }

    /**
     * Gönderilecek gövdeyi ve başlıkları üretir
     *
     * @return array{body: string, headers: array<int, string>}
     */
    function integrationBuildRequest(array $integration, string $event, array $payload): array
    {
        $type = (string)($integration['type'] ?? 'webhook');

        if ($type === 'slack') {
            $body = json_encode(['text' => '*Proars CRM* · ' . integrationSummary($event, $payload)], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        } elseif ($type === 'teams') {
            $body = json_encode([
                '@type' => 'MessageCard',
                '@context' => 'https://schema.org/extensions',
                'summary' => integrationEvents()[$event] ?? $event,
                'themeColor' => '2563EB',
                'title' => 'Proars CRM · ' . (integrationEvents()[$event] ?? $event),
                'text' => integrationSummary($event, $payload),
            ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        } else {
            $body = json_encode([
                'event' => $event,
                'delivered_at' => date('c'),
                'data' => $payload,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        }

        $body = $body === false ? '{}' : $body;

        $headers = ['Content-Type: application/json; charset=utf-8', 'User-Agent: ProarsCRM-Integrations/1.0'];
        $secret = (string)($integration['secret'] ?? '');
        if ($secret !== '') {
            $secret = function_exists('secretDecrypt') ? (string)secretDecrypt($secret) : '';
            if ($secret === '') {
                throw new RuntimeException('Entegrasyon imza anahtarı çözülemedi.');
            }
            $headers[] = 'X-Proars-Signature: sha256=' . hash_hmac('sha256', $body, $secret);
        }

        return ['body' => $body, 'headers' => $headers];
    }

    /**
     * Tek bir teslimi gönderir ve kaydeder.
     *
     * @return array{ok: bool, code: int, error: string, delivery_id: int}
     */
    function integrationDeliver(array $integration, string $event, array $payload): array
    {
        $request = integrationBuildRequest($integration, $event, $payload);
        $started = microtime(true);
        $code = 0;
        $responseBody = '';
        $error = '';

        if (!function_exists('curl_init')) {
            $error = 'cURL uzantısı yüklü değil.';
        } else {
            $ch = curl_init((string)$integration['endpoint_url']);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $request['body'],
                CURLOPT_HTTPHEADER => $request['headers'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => 5,
                CURLOPT_FOLLOWLOCATION => false,
            ]);
            $response = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            if ($response === false) {
                $error = curl_error($ch) ?: 'Bağlantı kurulamadı.';
                $responseBody = '';
            } else {
                $responseBody = (string)$response;
            }
            curl_close($ch);
        }

        $duration = (int)round((microtime(true) - $started) * 1000);
        $ok = $error === '' && $code >= 200 && $code < 300;
        if (!$ok && $error === '' && $code > 0) {
            $error = 'HTTP ' . $code;
        }

        $deliveryId = 0;
        try {
            $pdo = getDBConnection();
            $pdo->prepare("INSERT INTO integration_deliveries (integration_id, event, payload, response_code, response_body, status, duration_ms, created_at)
                           VALUES (?, ?, ?, ?, ?, ?, ?, NOW())")
                ->execute([
                    (int)$integration['id'], mb_substr($event, 0, 60),
                    json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
                    $code > 0 ? $code : null, mb_substr(trim($responseBody), 0, 1000) ?: ($error ?: null),
                    $ok ? 'success' : 'failed', $duration,
                ]);
            $deliveryId = (int)$pdo->lastInsertId();

            $pdo->prepare('UPDATE integrations SET last_run_at = NOW(), last_status = ?, updated_at = NOW() WHERE id = ?')
                ->execute([mb_substr($ok ? 'Başarılı (HTTP ' . $code . ')' : 'Hata: ' . $error, 0, 250), (int)$integration['id']]);
        } catch (Throwable $e) {
            // Kayıt yazılamazsa gönderim sonucu yine döner
        }

        return ['ok' => $ok, 'code' => $code, 'error' => $error, 'delivery_id' => $deliveryId];
    }

    /**
     * Olayı abone olan tüm aktif entegrasyonlara gönderir.
     *
     * @return array{sent: int, failed: int}
     */
    function integrationDispatch(string $event, array $payload): array
    {
        $result = ['sent' => 0, 'failed' => 0];

        try {
            $pdo = getDBConnection();
            $stmt = $pdo->prepare('SELECT * FROM integrations WHERE is_active = 1 ORDER BY id');
            $stmt->execute();
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $integration) {
                if (!in_array($event, integrationSubscribedEvents($integration), true)) {
                    continue;
                }

                $delivery = integrationDeliver($integration, $event, $payload);
                $result[$delivery['ok'] ? 'sent' : 'failed']++;
            }
        } catch (Throwable $e) {
            // Entegrasyon hatası işlemi engellemez
        }

        return $result;
    }

    /**
     * Tek bir entegrasyon için örnek olay gönderir (test butonu).
     */
    function integrationSendTest(int $integrationId): ?array
    {
        $pdo = getDBConnection();
        $stmt = $pdo->prepare('SELECT * FROM integrations WHERE id = ? LIMIT 1');
        $stmt->execute([$integrationId]);
        $integration = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$integration) {
            return null;
        }

        $payload = [
            'test' => 'Evet',
            'kaynak' => 'Proars CRM',
            'kullanıcı' => $_SESSION['full_name'] ?? 'Sistem',
            'zaman' => date('d.m.Y H:i'),
        ];

        return integrationDeliver($integration, 'test.ping', $payload);
    }

    /**
     * Başarısız/başarılı bir teslimi aynı gövdeyle yeniden gönderir.
     */
    function integrationRetry(int $deliveryId): ?array
    {
        $pdo = getDBConnection();
        $stmt = $pdo->prepare('SELECT d.*, i.name, i.type, i.endpoint_url, i.secret, i.id AS integration_id
                               FROM integration_deliveries d
                               JOIN integrations i ON i.id = d.integration_id
                               WHERE d.id = ? LIMIT 1');
        $stmt->execute([$deliveryId]);
        $delivery = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$delivery) {
            return null;
        }

        $payload = json_decode((string)$delivery['payload'], true);
        if (!is_array($payload)) {
            $payload = ['raw' => (string)$delivery['payload']];
        }

        return integrationDeliver([
            'id' => (int)$delivery['integration_id'],
            'name' => $delivery['name'],
            'type' => $delivery['type'],
            'endpoint_url' => $delivery['endpoint_url'],
            'secret' => $delivery['secret'],
        ], (string)$delivery['event'], $payload);
    }

    /**
     * URL yalnızca http/https olabilir.
     */
    function integrationValidUrl(string $url): bool
    {
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        return in_array(strtolower((string)parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true);
    }
}
