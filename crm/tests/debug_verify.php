<?php
echo "Starting...\n";
require_once __DIR__ . '/../config/app.php';
echo "Config loaded, DB_NAME=" . DB_NAME . "\n";
$pdo = getDBConnection();
echo "DB connected\n";
$baseUrl = rtrim((string)(getenv('CRM_TEST_BASE_URL') ?: 'http://localhost:8080/crm/'), '/') . '/';
echo "Base URL: " . $baseUrl . "\n";
require_once __DIR__ . '/qa_http_helper.php';
echo "Helper loaded\n";
$client = new QaHttpClient($baseUrl, true);
echo "Client created\n";
$client->login('admin', 'admin123');
echo "Logged in\n";
