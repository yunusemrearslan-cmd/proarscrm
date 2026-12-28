<?php
/**
 * Proars CRM - Test/e2e veritabanı adı koruması
 *
 * Test, seed ve sıfırlama betikleri yalnızca QA/test veritabanı adlarıyla
 * çalışabilir. Canlı veritabanı (proars_crm) ve diğer adlar reddedilir.
 */

if (!function_exists('crmIsTestDatabaseName')) {
    function crmIsTestDatabaseName(string $name): bool
    {
        $name = trim($name);
        foreach (['proars_crm_qa', 'proars_crm_test', 'proars_crm_restore_test'] as $prefix) {
            if ($name === $prefix || str_starts_with($name, $prefix . '_')) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('crmRequireTestDatabaseName')) {
    function crmRequireTestDatabaseName(?string $name, string $context = ''): string
    {
        $name = trim((string)$name);
        if (!crmIsTestDatabaseName($name)) {
            $shown = $name === '' ? '(boş)' : $name;
            $suffix = $context !== '' ? ' [' . $context . ']' : '';
            fwrite(
                STDERR,
                "Güvenlik: Bu test yalnız QA veritabanında çalışır (CRM_DB_NAME=proars_crm_qa_...). "
                . "Reddedilen veritabanı: {$shown}{$suffix}\n"
            );
            exit(2);
        }
        return $name;
    }
}
