<?php
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/qa_http_helper.php';

$baseUrl = rtrim((string)(getenv('CRM_TEST_BASE_URL') ?: 'http://localhost:8080/crm/'), '/') . '/';
$pdo = getDBConnection();

$adminUser = ['username' => 'admin', 'password' => 'admin123'];
$client = new QaHttpClient($baseUrl, true);
$client->login($adminUser['username'], $adminUser['password']);

$page = $client->request('GET', 'modules/calls/index.php');
$body = $page['body'];
echo "Status: " . $page['status'] . "\n";
echo "URL: " . $page['url'] . "\n";
echo "Contains 'Giriş': " . (strpos($body, 'Giriş') !== false ? 'YES (login page)' : 'NO') . "\n";
echo "Contains 'Çağrı Merkezi': " . (strpos($body, 'Çağrı Merkezi') !== false ? 'YES' : 'NO') . "\n";
echo "Contains 'Silinenler': " . (strpos($body, 'Silinenler') !== false ? 'YES' : 'NO') . "\n";
echo "Contains 'delete.php': " . (strpos($body, 'delete.php') !== false ? 'YES' : 'NO') . "\n";
echo "Body length: " . strlen($body) . "\n";
