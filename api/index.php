<?php
/**
 * Proars CRM - JSON REST API Entry Point
 *
 * Read endpoints (API v1):
 *   GET /api/v1/quotes[?status=X][&customer_id=X][&q=X][&limit=N][&offset=M]
 *   GET /api/v1/quotes/{id}
 *   GET /api/v1/orders[?status=X][&customer_id=X][&quote_id=X][&q=X]
 *   GET /api/v1/orders/{id}
 *   GET /api/v1/tickets[?status=X][&priority=X][&customer_id=X][&assigned_user_id=X]
 *   GET /api/v1/tickets/{id}
 *   GET /api/v1/customers[?active=1]
 *   GET /api/v1/customers/{id}
 *
 * Authentication:
 *   X-API-Key: YOUR_KEY
 *   Authorization: Bearer YOUR_KEY
 *   ?api_key=YOUR_KEY
 *
 * Response format:
 *   Collection: { "resource": "orders", "data": [...], "meta": { "total": 10, "limit": 20, "offset": 0 } }
 *   Item:       { "resource": "order", "data": { ... } }
 *   Error:      { "error": "message" }
 */

require_once __DIR__ . '/config.php';

// CORS for browser-based integrations and mobile webviews.
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-API-Key, Authorization');
header('Content-Type: application/json; charset=utf-8');

// OPTIONS preflight
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// Route dispatch
require_once __DIR__ . '/routes.php';
