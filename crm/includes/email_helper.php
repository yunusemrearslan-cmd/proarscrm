<?php
/**
 * Legacy compatibility include for e-mail helpers.
 *
 * The real delivery path is includes/mailer.php. This file used to contain a
 * second PHPMailer implementation and duplicate helper functions, which caused
 * fatal "Cannot redeclare" errors when both files were loaded.
 *
 * New callers must use sendMailWithSettings(PDO $db, array $opts).
 * The legacy sendMail() wrapper remains available in mailer.php for old callers.
 */
require_once __DIR__ . '/mailer.php';
