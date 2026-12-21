<?php
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/qa_http_helper.php';

$baseUrl = rtrim((string)(getenv('CRM_TEST_BASE_URL') ?: 'http://localhost:8080/crm/'), '/') . '/';
$pdo = getDBConnection();

// Use existing admin user
$adminUser = ['username' => 'admin', 'password' => 'admin123'];
$client = new QaHttpClient($baseUrl, true);
$client->login($adminUser['username'], $adminUser['password']);

// Check normal calls page
$page = $client->request('GET', 'modules/calls/index.php');
$body = $page['body'];
echo "Normal page status: " . $page['status'] . "\n";
echo "Has 'Silinenler' toggle: " . (strpos($body, 'Silinenler') !== false ? 'YES' : 'NO') . "\n";
echo "Has 'restore.php' form: " . (strpos($body, 'restore.php') !== false ? 'YES' : 'NO') . "\n";
echo "Has 'delete.php' form: " . (strpos($body, 'delete.php') !== false ? 'YES' : 'NO') . "\n";

// Check deleted calls page
$deletedPage = $client->request('GET', 'modules/calls/index.php?deleted=1');
$deletedBody = $deletedPage['body'];
echo "\nDeleted page status: " . $deletedPage['status'] . "\n";
echo "Has 'Silinenler' toggle: " . (strpos($deletedBody, 'Silinenler') !== false ? 'YES' : 'NO') . "\n";
echo "Has 'restore.php' form: " . (strpos($deletedBody, 'restore.php') !== false ? 'YES' : 'NO') . "\n";
echo "Has 'delete.php' form: " . (strpos($deletedBody, 'delete.php') !== false ? 'YES' : 'NO') . "\n";

// Check ITSM tickets page
$itsmBase = str_replace('/crm/', '/itsm/', $baseUrl);
$itsmClient = new QaHttpClient($itsmBase, true);
$itsmClient->login($adminUser['username'], $adminUser['password']);

$ticketPage = $itsmClient->request('GET', 'tickets.php');
echo "\nITSM tickets page status: " . $ticketPage['status'] . "\n";
echo "Has 'Silinenler' toggle: " . (strpos($ticketPage['body'], 'Silinenler') !== false ? 'YES' : 'NO') . "\n";
echo "Has 'restore.php' form: " . (strpos($ticketPage['body'], 'restore.php') !== false ? 'YES' : 'NO') . "\n";
echo "Has 'delete.php' form: " . (strpos($ticketPage['body'], 'delete.php') !== false ? 'YES' : 'NO') . "\n";

$deletedTicketPage = $itsmClient->request('GET', 'tickets.php?deleted=1');
echo "\nITSM deleted tickets page status: " . $deletedTicketPage['status'] . "\n";
echo "Has 'Silinenler' toggle: " . (strpos($deletedTicketPage['body'], 'Silinenler') !== false ? 'YES' : 'NO') . "\n";
echo "Has 'restore.php' form: " . (strpos($deletedTicketPage['body'], 'restore.php') !== false ? 'YES' : 'NO') . "\n";
echo "Has 'delete.php' form: " . (strpos($deletedTicketPage['body'], 'delete.php') !== false ? 'YES' : 'NO') . "\n";
