<?php
declare(strict_types=1);
$flag = 'C:\\Users\\yunemar\\AppData\\Local\\Temp\\flaky_retry_flag_33296';
if (!file_exists($flag)) {
    file_put_contents($flag, "1");
    echo "[FAIL] Simulated flaky failure on first run\n";
    exit(1);
}
echo "[PASS] Simulated pass on retry\n";
exit(0);
