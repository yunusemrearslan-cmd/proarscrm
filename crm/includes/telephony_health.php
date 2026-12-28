<?php
/**
 * Proars CRM - Santral zinciri sağlık yardımcıları
 *
 * Admin sağlık sayfasında worker kalp atışı ve zamanlanmış görev durumunu
 * göstermek için kullanılır. Salt okunurdur.
 */
declare(strict_types=1);

if (!function_exists('telephonyHealthTaskNames')) {
    /**
     * @return array{health:string,worker:string}
     */
    function telephonyHealthTaskNames(): array
    {
        return [
            'health' => 'Proars CRM Santral Saglik Kontrolu',
            'worker' => 'Proars CRM Telephony Worker',
        ];
    }
}

if (!function_exists('telephonyHealthSeverity')) {
    function telephonyHealthSeverity(string $status): int
    {
        return match ($status) {
            'ok' => 0,
            'warn' => 1,
            default => 2,
        };
    }
}

if (!function_exists('telephonyHealthWorstStatus')) {
    function telephonyHealthWorstStatus(string ...$statuses): string
    {
        $worst = 'ok';
        foreach ($statuses as $status) {
            if (telephonyHealthSeverity($status) > telephonyHealthSeverity($worst)) {
                $worst = $status;
            }
        }
        return $worst;
    }
}

if (!function_exists('telephonyHealthFormatAge')) {
    function telephonyHealthFormatAge(?int $seconds): string
    {
        if ($seconds === null) {
            return '—';
        }
        $seconds = max(0, $seconds);
        if ($seconds < 60) {
            return $seconds . ' sn';
        }
        if ($seconds < 3600) {
            return intdiv($seconds, 60) . ' dk ' . ($seconds % 60) . ' sn';
        }
        if ($seconds < 86400) {
            return intdiv($seconds, 3600) . ' sa ' . intdiv($seconds % 3600, 60) . ' dk';
        }
        return intdiv($seconds, 86400) . ' gün ' . intdiv($seconds % 86400, 3600) . ' sa';
    }
}

if (!function_exists('telephonyHealthFormatTime')) {
    function telephonyHealthFormatTime(?string $value): string
    {
        $value = trim((string)$value);
        if ($value === '') {
            return '—';
        }
        $ts = strtotime($value);
        if ($ts === false) {
            return $value;
        }
        return date('Y-m-d H:i:s', $ts);
    }
}

if (!function_exists('telephonyHealthWorkerHeartbeat')) {
    /**
     * Worker kalp atışı dosyasını okur ve yaşını hesaplar.
     *
     * @return array{exists:bool,status:string,record:?array,age_seconds:?int,max_age_seconds:int,updated_at:string,message:string,issues:array<int,string>}
     */
    function telephonyHealthWorkerHeartbeat(?string $healthFile = null, ?int $now = null): array
    {
        $path = $healthFile;
        if ($path === null || $path === '') {
            $envPath = getenv('PROARS_HEALTH_WORKER_HEALTH_FILE');
            $path = ($envPath !== false && trim($envPath) !== '')
                ? trim($envPath)
                : BASE_PATH . 'logs' . DIRECTORY_SEPARATOR . 'telephony_worker_health.json';
        }
        $nowTs = $now ?? time();
        $result = [
            'exists' => false,
            'status' => 'fail',
            'record' => null,
            'age_seconds' => null,
            'max_age_seconds' => 30,
            'updated_at' => '',
            'message' => 'Worker sağlık kaydı yok.',
            'issues' => [],
        ];

        if (!is_file($path)) {
            return $result;
        }
        $result['exists'] = true;
        $raw = @file_get_contents($path);
        if ($raw === false || trim($raw) === '') {
            $result['message'] = 'Worker sağlık kaydı okunamadı.';
            return $result;
        }
        $record = json_decode($raw, true);
        if (!is_array($record)) {
            $result['message'] = 'Worker sağlık kaydı geçersiz JSON.';
            return $result;
        }
        $result['record'] = $record;

        $updatedTs = (int)($record['updated_ts'] ?? 0);
        if ($updatedTs <= 0) {
            $updatedTs = (int)strtotime((string)($record['updated_at'] ?? ''));
        }
        $interval = max(1, (int)($record['interval_seconds'] ?? 3));
        $maxAge = max(30, $interval * 4);
        $result['max_age_seconds'] = $maxAge;
        $result['updated_at'] = (string)($record['updated_at'] ?? '');

        $issues = [];
        foreach ((array)($record['issues'] ?? []) as $issue) {
            $msg = is_array($issue) ? trim((string)($issue['message'] ?? '')) : trim((string)$issue);
            if ($msg !== '') {
                $issues[] = $msg;
            }
        }
        $result['issues'] = $issues;

        if ($updatedTs <= 0) {
            $result['status'] = 'fail';
            $result['message'] = 'Worker sağlık kaydında zaman yok.';
            return $result;
        }
        if ($updatedTs > $nowTs + 60) {
            $result['status'] = 'fail';
            $result['age_seconds'] = max(0, $nowTs - $updatedTs);
            $result['message'] = 'Worker sağlık kaydı ileri tarihli (' . ($updatedTs - $nowTs) . ' sn); makine saatini kontrol edin.';
            return $result;
        }

        $age = max(0, $nowTs - $updatedTs);
        $result['age_seconds'] = $age;
        if ($age > $maxAge) {
            $result['status'] = 'fail';
            $result['message'] = 'Worker kalp atışı güncel değil (' . $age . ' sn; sınır ' . $maxAge . ' sn).';
            return $result;
        }

        $recordStatus = strtolower(trim((string)($record['status'] ?? '')));
        $telephonyOk = !array_key_exists('ok', (array)($record['telephony'] ?? []))
            || !empty($record['telephony']['ok']);
        $databaseOk = !array_key_exists('ok', (array)($record['database'] ?? []))
            || !empty($record['database']['ok']);
        if ($recordStatus === 'healthy' && $issues === [] && $telephonyOk && $databaseOk) {
            $result['status'] = 'ok';
            $result['message'] = 'Worker kalp atışı güncel ve sağlıklı.';
        } else {
            $result['status'] = 'warn';
            $result['message'] = 'Worker kalp atışı güncel, ancak sorun bildiriyor.';
        }
        return $result;
    }
}

if (!function_exists('telephonyHealthQueryTasks')) {
    /**
     * Windows zamanlanmış görev durumlarını tek seferde PowerShell ile okur.
     *
     * @return array{ok:bool,error:string,raw:string}
     */
    function telephonyHealthQueryTasks(): array
    {
        $override = getenv('PROARS_HEALTH_TASK_STATE_JSON');
        if ($override !== false && trim($override) !== '') {
            return ['ok' => true, 'error' => '', 'raw' => $override];
        }
        if (PHP_OS_FAMILY !== 'Windows') {
            return ['ok' => false, 'error' => 'Görev durumu yalnız Windows üzerinde okunur.', 'raw' => ''];
        }
        if (!function_exists('exec')) {
            return ['ok' => false, 'error' => 'exec() PHP ayarlarında kapalı.', 'raw' => ''];
        }

        $names = telephonyHealthTaskNames();
        $ps = "& {\$ErrorActionPreference='SilentlyContinue';"
            . "\$names=@('" . $names['health'] . "','" . $names['worker'] . "');"
            . "\$out=@();"
            . "foreach(\$n in \$names){"
            . "\$t=Get-ScheduledTask -TaskName \$n -ErrorAction SilentlyContinue | Select-Object -First 1;"
            . "if(\$t){\$i=Get-ScheduledTaskInfo -TaskName \$n -ErrorAction SilentlyContinue;"
            . "\$lr=if(\$i -and \$i.LastRunTime){\$i.LastRunTime.ToString('o')}else{''};"
            . "\$res=if(\$i){\$i.LastTaskResult}else{\$null};"
            . "\$out+=[pscustomobject]@{Name=\$n;Exists=\$true;State=[string]\$t.State;LastRunTime=\$lr;LastTaskResult=\$res}"
            . "}else{\$out+=[pscustomobject]@{Name=\$n;Exists=\$false;State='Missing';LastRunTime='';LastTaskResult=\$null}}"
            . "};"
            . "\$out | ConvertTo-Json -Compress"
            . "}";
        $cmd = 'powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -Command "' . $ps . '"';
        $output = [];
        $code = 1;
        @exec($cmd, $output, $code);
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', trim(implode("\n", $output)));
        if ($raw === '' || $raw === null) {
            return ['ok' => false, 'error' => 'Görev durumu okunamadı (çıkış kodu ' . $code . ').', 'raw' => ''];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return ['ok' => false, 'error' => 'Görev durumu çıktısı geçersiz: ' . mb_substr((string)$raw, 0, 200), 'raw' => (string)$raw];
        }
        return ['ok' => true, 'error' => '', 'raw' => (string)$raw];
    }
}

if (!function_exists('telephonyHealthTaskView')) {
    /**
     * Ham görev kaydını sayfa için normalize eder.
     *
     * @param array<string,mixed>|null $task
     * @return array{exists:bool,state:string,raw_state:string,status:string,label:string,badge:string,last_run_time:string,last_task_result:?int}
     */
    function telephonyHealthTaskView(?array $task, string $role): array
    {
        $exists = $task !== null && !empty($task['Exists']);
        $rawState = $exists ? strtolower(trim((string)($task['State'] ?? ''))) : 'missing';
        if ($rawState === '') {
            $rawState = 'unknown';
        }
        $lastRun = $exists ? (string)($task['LastRunTime'] ?? '') : '';
        $rawResult = $exists ? ($task['LastTaskResult'] ?? null) : null;
        $lastResult = ($rawResult === null || $rawResult === '') ? null : (int)$rawResult;

        $label = 'Bilinmiyor';
        $badge = 'warning text-dark';
        $status = 'warn';
        if (!$exists || $rawState === 'missing') {
            $rawState = 'missing';
            $label = 'Görev yok';
            $badge = 'danger';
            $status = 'fail';
        } elseif ($rawState === 'disabled') {
            $label = 'Devre dışı';
            $badge = 'danger';
            $status = 'fail';
        } elseif ($rawState === 'running') {
            $label = 'Çalışıyor';
            $badge = 'success';
            $status = 'ok';
        } elseif ($rawState === 'ready') {
            if ($role === 'worker') {
                $label = 'Durmuş (Hazır)';
                $badge = 'danger';
                $status = 'fail';
            } else {
                $label = 'Hazır';
                $badge = 'success';
                $status = 'ok';
            }
        } elseif ($rawState === 'queued') {
            $label = 'Kuyrukta';
            $badge = 'warning text-dark';
            $status = 'warn';
        }

        if ($role === 'health' && $status === 'ok' && $lastResult !== null && !in_array($lastResult, [0, 267009, 267011], true)) {
            $label .= ' (sonuç hatalı)';
            $badge = 'danger';
            $status = 'fail';
        }

        if ($role === 'health' && in_array($status, ['ok', 'warn'], true)) {
            $lastTs = $lastRun !== '' ? strtotime($lastRun) : false;
            if ($lastTs === false) {
                $label = 'Hiç çalışmadı';
                $badge = 'danger';
                $status = 'fail';
            } else {
                $ageMinutes = max(0, (int)floor((time() - $lastTs) / 60));
                if ($ageMinutes > 45) {
                    $label = 'Gecikmiş (' . $ageMinutes . ' dk)';
                    $badge = 'warning text-dark';
                    $status = 'warn';
                }
            }
        }

        return [
            'exists' => $exists,
            'state' => $rawState,
            'raw_state' => $exists ? (string)($task['State'] ?? '') : 'Missing',
            'status' => $status,
            'label' => $label,
            'badge' => $badge,
            'last_run_time' => $lastRun,
            'last_task_result' => $lastResult,
        ];
    }
}

if (!function_exists('telephonyHealthScheduledTasks')) {
    /**
     * @return array{ok:bool,error:string,tasks:array{health:array,worker:array},status:string}
     */
    function telephonyHealthScheduledTasks(): array
    {
        $names = telephonyHealthTaskNames();
        $query = telephonyHealthQueryTasks();
        $byName = [];
        if ($query['ok']) {
            $decoded = json_decode($query['raw'], true);
            if (is_array($decoded)) {
                if (isset($decoded['Name'])) {
                    $decoded = [$decoded];
                }
                foreach ($decoded as $row) {
                    if (is_array($row) && isset($row['Name'])) {
                        $byName[(string)$row['Name']] = $row;
                    }
                }
            }
        }
        $healthTask = telephonyHealthTaskView($byName[$names['health']] ?? null, 'health');
        $workerTask = telephonyHealthTaskView($byName[$names['worker']] ?? null, 'worker');
        if (!$query['ok'] && $query['error'] !== '') {
            $unknown = [
                'status' => 'warn',
                'state' => 'unknown',
                'raw_state' => 'Unknown',
                'label' => 'Bilinmiyor',
                'badge' => 'warning text-dark',
            ];
            $healthTask = array_merge($healthTask, $unknown);
            $workerTask = array_merge($workerTask, $unknown);
        }
        $status = telephonyHealthWorstStatus($healthTask['status'], $workerTask['status']);
        return [
            'ok' => $query['ok'],
            'error' => $query['error'],
            'tasks' => ['health' => $healthTask, 'worker' => $workerTask],
            'status' => $status,
        ];
    }
}
