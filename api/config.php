<?php
/**
 * Proars CRM - JSON REST API Configuration
 *
 * Authentication:
 *   X-API-Key: YOUR_KEY
 *   Authorization: Bearer YOUR_KEY
 *   ?api_key=YOUR_KEY (legacy/query fallback)
 *
 * The key is read from CRM_API_KEY / API_KEY environment variables,
 * crm/config/secrets.php ('api_key'), or the settings table ('api_key').
 */

// Locate the CRM application config in both the workspace and Apache layouts.
$crmConfigCandidates = [
    __DIR__ . '/../crm/config/app.php',
    __DIR__ . '/../crm/crm/config/app.php',
    __DIR__ . '/../config/app.php',
];
$crmConfigPath = null;
foreach ($crmConfigCandidates as $candidate) {
    if (is_file($candidate)) {
        $crmConfigPath = $candidate;
        break;
    }
}

if ($crmConfigPath === null) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'API configuration not found']);
    exit;
}
require_once $crmConfigPath;

// API response helper
function apiJson(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// Return every accepted API key from environment, secrets, or settings.
function apiConfiguredKeys(): array
{
    $keys = [];

    foreach (['CRM_API_KEY', 'API_KEY'] as $envName) {
        $envValue = getenv($envName);
        if (is_string($envValue) && trim($envValue) !== '') {
            $keys[] = trim($envValue);
        }
    }

    try {
        $secrets = appSecrets();
        if (is_array($secrets) && isset($secrets['api_key'])) {
            $secretKey = trim((string)$secrets['api_key']);
            if ($secretKey !== '') {
                $keys[] = $secretKey;
            }
        }
    } catch (Throwable $e) {
        // Continue with other key sources.
    }

    try {
        $stmt = getDBConnection()->prepare("SELECT setting_value FROM settings WHERE setting_key = 'api_key' LIMIT 1");
        $stmt->execute();
        $settingKey = $stmt->fetchColumn();
        if ($settingKey !== false && trim((string)$settingKey) !== '') {
            $keys[] = trim((string)$settingKey);
        }
    } catch (Throwable $e) {
        // Continue with other key sources.
    }

    $resolved = [];
    foreach ($keys as $key) {
        if (function_exists('secretIsEncrypted') && secretIsEncrypted($key)) {
            if (!function_exists('secretDecrypt')) {
                continue;
            }
            try {
                $decrypted = secretDecrypt($key);
            } catch (Throwable $e) {
                continue;
            }
            if (!is_string($decrypted) || trim($decrypted) === '') {
                continue;
            }
            $key = trim($decrypted);
        }
        if ($key !== '') {
            $resolved[] = $key;
        }
    }

    return array_values(array_unique($resolved));
}

// API key validation
function apiValidateKey(string $apiKey): bool
{
    $apiKey = trim($apiKey);
    if ($apiKey === '') {
        return false;
    }

    foreach (apiConfiguredKeys() as $configuredKey) {
        if (hash_equals($configuredKey, $apiKey)) {
            return true;
        }
    }

    return false;
}

// Parse request
function apiRequest(): array
{
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $path = rawurldecode($path);

    // Accept both /api/v1/... and /crm/api/v1/...
    if (preg_match('#(?:^|/)api(?:/index\.php)?(?:/(.*))?$#', $path, $matches)) {
        $path = $matches[1] ?? '';
    }

    $path = trim($path, '/');
    $segments = $path !== '' ? array_values(array_filter(explode('/', $path), static fn($segment) => $segment !== '')) : [];

    // API key from header, bearer token, or query parameter.
    $headers = [];
    if (function_exists('getallheaders')) {
        $detectedHeaders = getallheaders();
        if (is_array($detectedHeaders)) {
            $headers = $detectedHeaders;
        }
    }
    if (!$headers && function_exists('apache_request_headers')) {
        $detectedHeaders = apache_request_headers();
        if (is_array($detectedHeaders)) {
            $headers = $detectedHeaders;
        }
    }
    $headerValue = static function (array $source, string $name): string {
        foreach ($source as $key => $value) {
            if (strcasecmp((string)$key, $name) === 0) {
                return trim((string)$value);
            }
        }
        return '';
    };

    $apiKey = trim((string)($_SERVER['HTTP_X_API_KEY'] ?? ''));
    if ($apiKey === '') {
        $apiKey = $headerValue($headers, 'X-API-Key');
    }
    if ($apiKey === '') {
        $authorization = trim((string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''));
        if ($authorization === '') {
            $authorization = $headerValue($headers, 'Authorization');
        }
        if (preg_match('/^\s*Bearer\s+(.+?)\s*$/i', $authorization, $bearerMatch)) {
            $apiKey = $bearerMatch[1];
        }
    }
    if ($apiKey === '') {
        $apiKey = trim((string)($_GET['api_key'] ?? ''));
    }

    // Pagination params
    $limit = min(100, max(1, (int)($_GET['limit'] ?? 20)));
    $offset = max(0, (int)($_GET['offset'] ?? 0));

    $rawBody = file_get_contents('php://input');
    $decodedBody = is_string($rawBody) && $rawBody !== '' ? json_decode($rawBody, true) : [];

    return [
        'method' => $method,
        'segments' => $segments,
        'api_key' => $apiKey,
        'limit' => $limit,
        'offset' => $offset,
        'query' => $_GET,
        'body' => is_array($decodedBody) ? $decodedBody : [],
    ];
}

// Get optional filter params
function apiFilter(array $query, string $key): ?string
{
    return isset($query[$key]) ? trim((string)$query[$key]) : null;
}
