<?php
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/qa_http_helper.php';

$baseUrl = rtrim((string)(getenv('CRM_TEST_BASE_URL') ?: 'http://localhost:8080/crm/'), '/') . '/';
$pdo = getDBConnection();

$adminUser = ['username' => 'admin', 'password' => 'admin123'];
$client = new QaHttpClient($baseUrl, true);
$client->login($adminUser['username'], $adminUser['password']);

// Check deleted calls page
$deletedPage = $client->request('GET', 'modules/calls/index.php?deleted=1');
$deletedBody = $deletedPage['body'];
echo "Deleted page status: " . $deletedPage['status'] . "\n";
echo "Contains 'Silinenler': " . (strpos($deletedBody, 'Silinenler') !== false ? 'YES' : 'NO') . "\n";
echo "Contains 'restore.php': " . (strpos($deletedBody, 'restore.php') !== false ? 'YES' : 'NO') . "\n";
echo "Contains 'Geri Yükle': " . (strpos($deletedBody, 'Geri Yükle') !== false ? 'YES' : 'NO') . "\n";

// Check ITSM tickets page
$itsmBase = 'http://127.0.0.1:8080/itsm/';
$itsmClient = new QaHttpClient($itsmBase, true);
$itsmClient->login($adminUser['username'], $adminUser['password']);

$ticketPage = $itsmClient->request('GET', 'tickets.php');
echo "\nITSM tickets page status: " . $ticketPage['status'] . "\n";
echo "Contains 'Silinenler': " . (strpos($ticketPage['body'], 'Silinenler') !== false ? 'YES' : 'NO') . "\n";
echo "Contains 'delete.php': " . (strpos($ticketPage['body'], 'delete.php') !== false ? 'YES' : 'NO') . "\n";

$deletedTicketPage = $itsmClient->request('GET', 'tickets.php?deleted=1');
echo "\nITSM deleted tickets page status: " . $deletedTicketPage['status'] . "\n";
echo "Contains 'Silinenler': " . (strpos($deletedTicketPage['body'], 'Silinenler') !== false ? 'YES' : 'NO') . "\n";
echo "Contains 'restore.php': " . (strpos($deletedTicketPage['body'], 'restore.php') !== false ? 'YES' : 'NO') . "\n";
echo "Contains 'Geri Yükle': " . (strpos($deletedTicketPage['body'], 'Geri Yükle') !== false ? 'YES' : 'NO') . "\n";
