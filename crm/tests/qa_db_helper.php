<?php
// No-op stub: DB is rebuilt per-test by run_tests.sh.
function qaCleanup(PDO $pdo, callable $cleanupFn): void
{
    // Cleanup is handled by the shell runner's per-test DB rebuild.
}
