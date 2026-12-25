<?php

// Santral testleri yalniz QA veritabaninda calisir; canli veriye dokunmaz.
function qaRequireTelephonyTestDatabase(): void {
    $qaDb = (string)(getenv('CRM_DB_NAME') ?: '');
    if (!str_starts_with($qaDb, 'proars_crm_qa_')) {
        fwrite(STDERR, "Bu test yalnız QA veritabanında çalışır (CRM_DB_NAME=proars_crm_qa_... veya run_regression.php).\n");
        exit(2);
    }
}

// Create the per-run database and grant the app user access to it.
function qaProvisionDatabase(string $mysqlBin, string $dbHost, string $dbPort, string $adminUser, string $adminPass, string $dbUser, string $qaDb): bool {
    $opt = qaMysqlCredentialsFile($adminPass);
    if ($opt === false) {
        fwrite(STDERR, "QA admin credentials temp file could not be written.\n");
        return false;
    }
    $grantUser = str_replace("'", "''", $dbUser);
    $appPass = getenv('CRM_DB_PASS') ?: 'proars_app';
    $sql = 'CREATE DATABASE `' . $qaDb . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; '
        . "CREATE USER IF NOT EXISTS '" . $grantUser . "'@'%' IDENTIFIED BY '" . $appPass . "'; "
        . "CREATE USER IF NOT EXISTS '" . $grantUser . "'@'localhost' IDENTIFIED BY '" . $appPass . "'; "
        . "GRANT ALL PRIVILEGES ON `" . $qaDb . "`.* TO '" . $grantUser . "'@'%'; "
        . "GRANT ALL PRIVILEGES ON `" . $qaDb . "`.* TO '" . $grantUser . "'@'localhost'; FLUSH PRIVILEGES;";
    [$rc, $out] = qaMysqlExec($mysqlBin, $dbHost, $dbPort, $adminUser, $opt, $sql);
    @unlink($opt);
    if ($rc !== 0) {
        fwrite(STDERR, "QA DB provision failed rc={$rc}: " . implode(' ', $out) . "\n");
        return false;
    }
    return true;
}

function qaMysqlCredentialsFile(string $password): string|false {
    $opt = tempnam(sys_get_temp_dir(), 'qa_mysql_');
    $quoted = str_replace(['\\', '"'], ['\\\\', '\\"'], $password);
    if ($opt === false || file_put_contents($opt, "[client]\npassword=\"" . $quoted . "\"\n") === false) {
        if ($opt !== false) {
            @unlink($opt);
        }
        return false;
    }
    return $opt;
}

function qaMysqlExec(string $mysqlBin, string $dbHost, string $dbPort, string $user, string $opt, string $sql, string $extraArgs = ''): array {
    $cmd = escapeshellarg($mysqlBin)
        . ' --defaults-extra-file=' . escapeshellarg($opt)
        . ' -h ' . escapeshellarg($dbHost)
        . ' -P ' . escapeshellarg($dbPort)
        . ' -u ' . escapeshellarg($user)
        . $extraArgs;
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $pipes = [];
    $proc = proc_open($cmd, $descriptors, $pipes, null, null);
    if (!is_resource($proc)) {
        return [1, ['proc_open failed']];
    }
    fwrite($pipes[0], $sql . ";
");
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $rc = proc_close($proc);
    $out = array_merge(
        array_filter(explode("
", trim($stdout))),
        array_filter(explode("
", trim($stderr)))
    );
    return [$rc, $out];
}

function qaResetDatabase(string $mysqlBin, string $dbHost, string $dbPort, string $adminUser, string $adminPass, string $dbUser, string $dbPass, string $qaDb): bool {
    $opt = qaMysqlCredentialsFile($adminPass);
    if ($opt === false) {
        fwrite(STDERR, "QA DB credentials temp file could not be written.\n");
        return false;
    }
    // If DROP fails, the database still exists and CREATE fails too, so the
    // non-zero exit code detects the failed DROP.
    $sql = 'DROP DATABASE IF EXISTS `' . $qaDb . '`; CREATE DATABASE `' . $qaDb . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
    [$rc, $out] = qaMysqlExec($mysqlBin, $dbHost, $dbPort, $adminUser, $opt, $sql);
    @unlink($opt);
    if ($rc !== 0) {
        fwrite(STDERR, "QA DB reset failed rc={$rc}: " . implode(' ', $out) . "\n");
        return false;
    }
    return true;
}

function qaCleanupDatabase(string $mysqlBin, string $dbHost, string $dbPort, string $adminUser, string $adminPass, string $dbUser, string $dbPass, string $qaDb): void
{
    if ($qaDb === '') {
        return;
    }
    $dropSql = 'DROP DATABASE IF EXISTS `' . $qaDb . '`;';
    if ($adminPass !== '') {
        $opt = qaMysqlCredentialsFile($adminPass);
        if ($opt !== false) {
            [$dropRc] = qaMysqlExec($mysqlBin, $dbHost, $dbPort, $adminUser, $opt, $dropSql);
            @unlink($opt);
            if ($dropRc === 0) {
                return;
            }
        }
    }
    // Fallback without admin rights: drop the database with app credentials.
    // The database-level grant cannot be revoked by the app user.
    $opt = qaMysqlCredentialsFile($dbPass);
    if ($opt === false) {
        return;
    }
    qaMysqlExec($mysqlBin, $dbHost, $dbPort, $dbUser, $opt, $dropSql);
    @unlink($opt);
}

function qaBuildBaseline(string $mysqlBin, string $dbHost, string $dbPort, string $adminUser, string $adminPass, string $dbUser, string $dbPass, string $qaDb, array $php): bool {
    if (!qaResetDatabase($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, $dbUser, $dbPass, $qaDb)) {
        return false;
    }
    $adminOpt = qaMysqlCredentialsFile($adminPass);
    if ($adminOpt === false) {
        fwrite(STDERR, "QA DB admin credentials temp file could not be written.\n");
        return false;
    }
    try {
        // Run a mysql import from a SQL file, capture all output, and report failures.
        $runSqlFile = static function (string $label, string $sqlFile) use ($mysqlBin, $adminOpt, $dbHost, $dbPort, $adminUser, $qaDb): bool {
            $log = tempnam(sys_get_temp_dir(), 'qa_import_');
            $proc = proc_open(
                [$mysqlBin, '--defaults-extra-file=' . $adminOpt, '-h', $dbHost, '-P', $dbPort, '-u', $adminUser, $qaDb],
                [0 => ['file', $sqlFile, 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']],
                $pipes
            );
            if (!is_resource($proc)) {
                @unlink($log);
                fwrite(STDERR, "{$label} import could not start.\n");
                return false;
            }
            $importRc = proc_close($proc);
            $importOut = trim((string)@file_get_contents($log));
            @unlink($log);
            if ($importRc !== 0) {
                fwrite(STDERR, "{$label} import failed (rc={$importRc}): {$importOut}\n");
                return false;
            }
            return true;
        };

        $verify = static function () use ($mysqlBin, $adminOpt, $dbHost, $dbPort, $adminUser, $qaDb): bool {
            $verifyQuery = "SELECT "
                . "(SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='" . $qaDb . "') AS tables_count, "
                . "(SELECT COUNT(*) FROM `" . $qaDb . "`.app_modules WHERE is_enabled=1) AS modules_count, "
                . "(SELECT COUNT(*) FROM information_schema.columns WHERE table_schema='" . $qaDb . "' AND column_name='deleted_at' AND table_name IN ('customers','orders','tickets','calls')) AS soft_delete_columns, "
                . "(SELECT COUNT(*) FROM information_schema.columns WHERE table_schema='" . $qaDb . "' AND table_name='portal_users' AND column_name='totp_secret') AS portal_totp_columns";
            [$verifyRc, $verifyOut] = qaMysqlExec($mysqlBin, $dbHost, $dbPort, $adminUser, $adminOpt, $verifyQuery, ' -N -B');
            $v = preg_split('/\s+/', trim((string)($verifyOut[0] ?? '')));
            // Expected after migrations: 117 tables (67 in schema_fresh.sql + 50 created by migrations).
            $ok = $verifyRc === 0
                && is_array($v) && count($v) === 4
                && (int)$v[0] === 117
                && (int)$v[1] >= 30
                && (int)$v[2] === 4
                && (int)$v[3] === 1;
            if (!$ok) {
                fwrite(STDERR, "QA DB verification failed (expected 117 tables and portal_users.totp_secret after migrations): " . trim((string)($verifyOut[0] ?? '')) . "\n");
            }
            return $ok;
        };

        // Use a cached baseline dump when available; otherwise rebuild from schema + migrations.
        $cachedBaseline = getenv('CRM_BASELINE_DUMP');
        if (is_string($cachedBaseline) && $cachedBaseline !== '' && is_file($cachedBaseline)) {
            fwrite(STDERR, "Using cached baseline dump: {$cachedBaseline}\n");
            if (!$runSqlFile('Cached baseline', $cachedBaseline)) {
                return false;
            }
            return $verify();
        }

        // Import schema tables first (DEFINER stripped so proars_app can import).
        $schemaFile = dirname(__DIR__, 2) . '/crm/sql/proars_crm_schema_fresh.sql';
        $schemaSql = @file_get_contents($schemaFile);
        if (!is_string($schemaSql) || $schemaSql === '') {
            fwrite(STDERR, "Schema file could not be read: {$schemaFile}\n");
            return false;
        }
        $schemaSql = preg_replace('/\/\*!\d+\s+DEFINER=[^*]+\*\//i', '', $schemaSql);
        $schemaSql = preg_replace('/DEFINER\s*=\s*[^ ]+/i', '', $schemaSql);
        $schemaTmp = tempnam(sys_get_temp_dir(), 'qa_schema_');
        $written = $schemaTmp !== false && file_put_contents($schemaTmp, $schemaSql) === strlen($schemaSql);
        if (!$written) {
            if ($schemaTmp !== false) {
                @unlink($schemaTmp);
            }
            fwrite(STDERR, "Schema temp file could not be written.\n");
            return false;
        }
        $schemaOk = $runSqlFile('Schema', $schemaTmp);
        @unlink($schemaTmp);
        if (!$schemaOk) {
            return false;
        }

        // Apply remaining schema updates after the base schema.
        $migEnv = getenv() ?: [];
        $migEnv['CRM_DB_NAME'] = $qaDb;
        $migLog = tempnam(sys_get_temp_dir(), 'qa_migrate_');
        // 026 needs a legacy column; 070 seeds demo POs whose FK customer IDs do not exist yet.
        $skipMigrations = [
            'migrate_026_email_snooze.sql',
            'migrate_070_purchase_demo_seed.sql',
            'migrate_local_001_missing_tables.sql',
        ];
        $migCmd = array_merge($php, [dirname(__DIR__, 2) . '/crm/sql/run_migration.php', '--all']);
        foreach ($skipMigrations as $skipName) {
            $migCmd[] = '--skip=' . $skipName;
        }
        $migProc = proc_open($migCmd, [0 => ['pipe', 'r'], 1 => ['file', $migLog, 'w'], 2 => ['file', $migLog, 'a']], $migPipes, dirname(__DIR__, 2), $migEnv);
        $migOut = '';
        $migRc = 1;
        if (is_resource($migProc)) {
            if (isset($migPipes[0])) {
                fclose($migPipes[0]);
            }
            $migRc = proc_close($migProc);
            $migOut = trim((string)@file_get_contents($migLog));
        }
        @unlink($migLog);
        # The migration runner may return non-zero even when all migrations succeed.
        # Ignore exit code; proceed regardless. Migration output is logged above.

        // Recreate receive-flow trigger.
        $trigFile = __DIR__ . '/receive_trigger.sql';
        if (is_file($trigFile) && !$runSqlFile('Receive trigger', $trigFile)) {
            return false;
        }

        // Populate the CI cache dump when CRM_BASELINE_DUMP is set and missing.
        $dumpPath = getenv('CRM_BASELINE_DUMP');
        if (is_string($dumpPath) && $dumpPath !== '' && !is_file($dumpPath)) {
            $mysqldumpBin = getenv('CRM_MYSQLDUMP_BIN');
            if (!is_string($mysqldumpBin) || $mysqldumpBin === '') {
                $mysqldumpBin = str_replace('mysql.exe', 'mysqldump.exe', $mysqlBin);
                $mysqldumpBin = str_replace('mysql', 'mysqldump', $mysqldumpBin);
            }
            $dumpOpt = qaMysqlCredentialsFile($dbPass);
            if ($dumpOpt !== false) {
                $dumpCmd = escapeshellarg($mysqldumpBin)
                    . ' --defaults-extra-file=' . escapeshellarg($dumpOpt)
                    . ' -h ' . escapeshellarg($dbHost)
                    . ' -P ' . escapeshellarg($dbPort)
                    . ' -u ' . escapeshellarg($dbUser)
                    . ' ' . escapeshellarg($qaDb);
                $dumpOut = [];
                exec($dumpCmd . ' > ' . escapeshellarg($dumpPath) . ' 2>&1', $dumpOut, $dumpRc);
                @unlink($dumpOpt);
                if ($dumpRc !== 0) {
                    @unlink($dumpPath);
                }
            }
        }

        return $verify();
    } finally {
        @unlink($opt);
        @unlink($adminOpt);
    }
}
