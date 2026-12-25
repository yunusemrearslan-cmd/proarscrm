<?php
// Minimal QA helper: cleanup wrapper only.
// Baseline DB is imported from crm/sql/proars_crm_baseline.sql before each test
// by crm/tests/run_tests.sh (or the CI workflow).

function qaCleanup(PDO $pdo, callable $cleanupFn): void
{
    try {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $cleanupFn($pdo);
    } catch (Throwable $e) {
        fwrite(STDERR, 'Temizlik hatası: ' . $e->getMessage() . "\n");
    } finally {
        try {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        } catch (Throwable $e) {
            fwrite(STDERR, 'FK restore hatası: ' . $e->getMessage() . "\n");
        }
    }
    if (function_exists('qa_http_cleanup')) {
        qa_http_cleanup($pdo);
    }
}
PHP