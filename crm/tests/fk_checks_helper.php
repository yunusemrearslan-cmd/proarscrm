<?php
/**
 * Proars CRM - QA foreign key check helpers.
 */

declare(strict_types=1);

if (!function_exists('qa_fk_checks_off')) {
    function qa_fk_checks_off(PDO $pdo): void
    {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    }
}

if (!function_exists('qa_fk_checks_on')) {
    function qa_fk_checks_on(PDO $pdo): void
    {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }
}
