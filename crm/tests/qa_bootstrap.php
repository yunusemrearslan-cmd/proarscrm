<?php
/** Shared QA test bootstrap: provides a DB connection. */
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/qa_http_helper.php';
$pdo = getDBConnection();
qa_http_precleanup($pdo);