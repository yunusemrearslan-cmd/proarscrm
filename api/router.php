<?php
// API router for PHP built-in server
$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($uri === '/' || $uri === '') {
    $_SERVER['REQUEST_URI'] = '/index.php';
    return false;
}
// Route API v1 requests to index.php
if (preg_match('#^/api/v([0-9]+)/(.*)$#', $uri, $m)) {
    $_SERVER['REQUEST_URI'] = $uri;
    require __DIR__ . '/index.php';
    return true;
}
// Route all other requests to index.php
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';
require __DIR__ . '/index.php';
return true;
