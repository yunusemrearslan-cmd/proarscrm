<?php
/**
 * Proars CRM - REST API Configuration
 *
 * API Key: Set in crm/config/secrets.php or crm settings table
 * Usage: ?api_key=YOUR_KEY or X-API-Key: YOUR_KEY header
 */

// Database connection (reuse CRM config)
require_once __DIR__ . '/../config/app.php';

// API response helper
function apiJson(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// API key validation
function apiValidateKey(string $apiKey): bool
{
    $pdo = getDBConnection();
    // Check settings table for api_key
    $stmt = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = 'api_key' LIMIT 1");
    $stmt->execute();
    $storedKey = $stmt->fetchColumn();

    if ($storedKey === false || $storedKey === null || $storedKey === '') {
        // No API key configured; deny all
        return false;
    }

    $storedKey = function_exists('secretDecrypt') ? (string)secretDecrypt((string)$storedKey) : (string)$storedKey;
    if ($storedKey === '') {
        return false;
    }

    return hash_equals($storedKey, $apiKey);
}

// Parse request
function apiRequest(): array
{
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $path = $_SERVER['REQUEST_URI'] ?? '/';
    $path = parse_url($path, PHP_URL_PATH);

    // Strip base path
    $basePath = '/api';
    if (strpos($path, $basePath) === 0) {
        $path = substr($path, strlen($basePath));
    }

    $path = trim($path, '/');
    $segments = $path !== '' ? explode('/', $path) : [];

    // API key from header or query
    $apiKey = $_SERVER['HTTP_X_API_KEY'] ?? $_GET['api_key'] ?? '';

    // Pagination params
    $limit = min(100, max(1, (int)($_GET['limit'] ?? 20)));
    $offset = max(0, (int)($_GET['offset'] ?? 0));

    return [
        'method' => $method,
        'segments' => $segments,
        'api_key' => $apiKey,
        'limit' => $limit,
        'offset' => $offset,
        'query' => $_GET,
        'body' => json_decode(file_get_contents('php://input'), true) ?? [],
    ];
}

// Get optional filter params
function apiFilter(array $query, string $key): ?string
{
    return isset($query[$key]) ? trim((string)$query[$key]) : null;
}