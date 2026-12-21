<?php
/** Shared QA test bootstrap: cleans leftover state from crashed runs. */
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/qa_http_helper.php';

$pdo = getDBConnection();

// Clean leftover QA state from earlier/crashed runs.
qa_http_precleanup($pdo);