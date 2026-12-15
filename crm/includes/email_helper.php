<?php
/**
 * Legacy compatibility include for e-mail helpers.
 *
 * The real delivery path is includes/mailer.php. This file used to contain a
 * second PHPMailer implementation and duplicate helper functions, which caused
 * fatal "Cannot redeclare" errors when both files were loaded.
 *
 * Callers must use sendMailWithSettings(PDO $db, array $opts).
 */
require_once __DIR__ . '/mailer.php';
