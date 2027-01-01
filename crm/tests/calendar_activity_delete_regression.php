<?php
d
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
eclare(strict_types=1);
$flag = 'C:\\Users\\yunemar\\AppData\\Local\\Temp\\flaky_retry_flag_33296';
if (!file_exists($flag)) {
    file_put_contents($flag, "1");
    echo "[FAIL] Simulated flaky failure on first run\n";
    exit(1);
}
echo "[PASS] Simulated pass on retry\n";
exit(0);
