# Proars CRM - gorev bekcisi
# Yedek, saglik ve santral gorevlerini denetler: gorev yok, durdu/devre disi veya sagliksizsa
# CRM e-posta kuyruguna uyari ekler. Masaustu bildirimi istege baglidir.
# Log: PROARS_LOG_DIR (varsayilan: kullanici profilindeki logs klasoru) / task_watchdog.log   Cikis: 0 = temiz, 1 = sorun

$repoRoot  = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
$crmDir    = Join-Path $repoRoot 'crm'
$profileCandidate = Split-Path -Parent (Split-Path -Parent $repoRoot)
$visibleUserProfile = (Test-Path -LiteralPath $profileCandidate -PathType Container) -and (
    (Test-Path -LiteralPath (Join-Path $profileCandidate '.proars')) -or
    ((Split-Path -Leaf (Split-Path -Parent $profileCandidate)) -ieq 'Users')
)
$userHome  = if ($env:PROARS_USER_HOME) { $env:PROARS_USER_HOME } elseif ($visibleUserProfile) { $profileCandidate } elseif ($HOME) { $HOME } else { [Environment]::GetFolderPath('UserProfile') }
$logDir    = if ($env:PROARS_LOG_DIR) { $env:PROARS_LOG_DIR } else { Join-Path $userHome 'logs' }
$logFile   = if ($env:PROARS_WATCHDOG_LOG) { $env:PROARS_WATCHDOG_LOG } else { Join-Path $logDir 'task_watchdog.log' }
$alertFile = if ($env:PROARS_WATCHDOG_ALERT) { $env:PROARS_WATCHDOG_ALERT } else { Join-Path $logDir 'task_watchdog_alert.txt' }
$noDesktop = ($env:PROARS_WATCHDOG_NO_MSG -eq '1') -or ($env:OS -ne 'Windows_NT')
$tasksFile = $env:PROARS_WATCHDOG_TASKS_FILE
$healthHeartbeatFile = if ($env:PROARS_TELEPHONY_HEALTH_HEARTBEAT) { $env:PROARS_TELEPHONY_HEALTH_HEARTBEAT } else { Join-Path $logDir 'telephony_health_heartbeat.json' }
$healthDeadmanMinutes = 45
$parsedDeadman = 0
if ([int]::TryParse([string]$env:PROARS_TELEPHONY_HEALTH_DEADMAN_MINUTES, [ref]$parsedDeadman) -and $parsedDeadman -gt 0) {
    $healthDeadmanMinutes = $parsedDeadman
}
$alertMailer = if ($env:PROARS_TELEPHONY_ALERT_MAILER) { $env:PROARS_TELEPHONY_ALERT_MAILER } else { Join-Path $crmDir 'bin\telephony_health_alert_mail.php' }
$jobHealthScript = if ($env:PROARS_JOB_HEALTH_SCRIPT) { $env:PROARS_JOB_HEALTH_SCRIPT } else { Join-Path $crmDir 'bin\job_health_alert.php' }
$phpCommand = Get-Command php -ErrorAction SilentlyContinue
$phpExe = if ($env:PROARS_PHP_EXE) { $env:PROARS_PHP_EXE } elseif ($phpCommand -and $phpCommand.Source) { $phpCommand.Source } else { 'php' }

# name: gorev adi, maxHours/maxMinutes: eski son calisma siniri,
# checkStopped/deadman: durum Ready/Running/Queued disinda kalirsa sorun sayilir (deadman ayrica sonraki calisma ve kalp atisini da kontrol eder)
$watch = @(
    @{ name = 'Proars CRM Gunluk Yedek';                    maxHours = 30 },
    @{ name = 'Proars CRM Live Scheduler';                  maxHours = 26 },
    @{ name = 'Proars CRM Live Mail Archive';               maxHours = 26 },
    @{ name = 'Proars CRM Live Reminders';                  maxHours = 26 },
    @{ name = 'Proars CRM Saglik Kontrolu';                 maxHours = 192 },
    @{ name = 'Proars CRM Haftalik Geri Yukleme Testi';     maxHours = 192 },
    @{ name = 'Proars CRM Santral Saglik Kontrolu';         maxMinutes = $healthDeadmanMinutes; deadman = $true; script = 'tools\health\telephony_health_check.ps1' },
    @{ name = 'Proars CRM Santral Baglanti Izleme';         maxMinutes = 5; checkStopped = $true; ignoreResult = $true; script = 'tools\health\telephony_connection_watch.ps1' },
    @{ name = 'Proars CRM Telephony Worker';                maxHours = 0; requireRunning = $true; ignoreResult = $true; script = 'crm\bin\telephony_worker.php' }
)

. "$PSScriptRoot\..\common\log.ps1"

$script:watchTasksOverride = $null
if ($tasksFile -and (Test-Path -LiteralPath $tasksFile -PathType Leaf)) {
    try {
        $parsedTasks = Get-Content -LiteralPath $tasksFile -Raw -Encoding UTF8 | ConvertFrom-Json
        $script:watchTasksOverride = @($parsedTasks)
    } catch {
        $script:watchTasksOverride = $null
    }
}

function ConvertTo-WatchTask($Task, [string]$Name) {
    if ($null -eq $Task) { return $null }
    $last = $Task.LastRunTime
    if ($last -is [string]) {
        if ($last -eq '') {
            $last = $null
        } else {
            try { $last = [DateTime]::Parse($last, [Globalization.CultureInfo]::InvariantCulture) } catch { $last = $null }
        }
    }
    $next = $Task.NextRunTime
    if ($next -is [string]) {
        if ($next -eq '') {
            $next = $null
        } else {
            try { $next = [DateTime]::Parse($next, [Globalization.CultureInfo]::InvariantCulture) } catch { $next = $null }
        }
    }
    $actions = @()
    foreach ($action in @($Task.Actions)) {
        if ($null -eq $action) { continue }
        $actions += [pscustomobject]@{
            Execute = [string]$action.Execute
            Arguments = [string]$action.Arguments
            WorkingDirectory = [string]$action.WorkingDirectory
        }
    }
    return [pscustomobject]@{
        name = $Name
        State = [string]$Task.State
        LastRunTime = $last
        NextRunTime = $next
        LastTaskResult = $Task.LastTaskResult
        Actions = $actions
    }
}

function Get-WatchTask([string]$name) {
    if ($null -ne $script:watchTasksOverride) {
        foreach ($t in $script:watchTasksOverride) {
            if ([string]$t.name -eq $name) { return ConvertTo-WatchTask $t $name }
        }
        return $null
    }
    $task = Get-ScheduledTask -TaskName $name -ErrorAction SilentlyContinue
    if (-not $task) { return $null }
    $info = Get-ScheduledTaskInfo -TaskName $name -ErrorAction SilentlyContinue
    $last = $null
    $next = $null
    $code = 0
    if ($info) {
        $last = $info.LastRunTime
        $next = $info.NextRunTime
        $code = $info.LastTaskResult
    }
    return ConvertTo-WatchTask ([pscustomobject]@{
        State = [string]$task.State
        LastRunTime = $last
        NextRunTime = $next
        LastTaskResult = $code
        Actions = @($task.Actions)
    }) $name
}

function Test-WatchTaskScript {
    param($Task, [string]$ScriptRelative, [string]$Root)
    $expected = [IO.Path]::GetFullPath((Join-Path $Root $ScriptRelative)).Replace('/', '\')
    foreach ($action in @($Task.Actions)) {
        if ($null -eq $action) { continue }
        $text = ([string]$action.Execute + ' ' + [string]$action.Arguments + ' ' + [string]$action.WorkingDirectory).Replace('/', '\')
        if ($text.IndexOf($expected, [StringComparison]::OrdinalIgnoreCase) -ge 0) {
            return $true
        }
    }
    return $false
}

# CRM e-posta kuyruguna uyari ekler (masaustundan bagimsiz).
function Send-AlertEmail {
    param([string]$Kind, [string]$Text)
    if (-not (Test-Path -LiteralPath $alertMailer -PathType Leaf)) { return $false }
    try {
        $encoded = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($Text))
        & $phpExe $alertMailer $Kind $encoded 2>$null | Out-Null
        return ($LASTEXITCODE -eq 0)
    } catch {
        return $false
    }
}

foreach ($file in @($logFile, $alertFile)) {
    $dir = Split-Path -Parent $file
    if ($dir) { New-Item -ItemType Directory -Path $dir -Force | Out-Null }
}

# E-posta kuyrugu basarisiz olursa proje mail ayarlariyla dogrudan SMTP dener.
# Oncelik: proje ayar adlarindaki ortam degiskenleri (smtp_host, smtp_port,
# smtp_username, smtp_password, smtp_encryption, mail_from_email,
# mail_from_name, mail_admin_email). Eksikse CRM ayarlari PHP betiginden okunur.
function Send-MailAlert {
    param([string]$Text)
    $smtpHost = [string]$env:smtp_host
    $smtpPortRaw = [string]$env:smtp_port
    $smtpUser = [string]$env:smtp_username
    $smtpPassword = [string]$env:smtp_password
    if ([string]::IsNullOrWhiteSpace($smtpPassword)) { $smtpPassword = [string]$env:SMTP_PASSWORD }
    $encryption = [string]$env:smtp_encryption
    $fromEmail = [string]$env:mail_from_email
    $fromName = [string]$env:mail_from_name
    $mailAdminEmail = [string]$env:mail_admin_email
    $recipients = @()
    if (-not [string]::IsNullOrWhiteSpace($mailAdminEmail)) { $recipients += $mailAdminEmail }

    $needSettings = [string]::IsNullOrWhiteSpace($smtpHost) -or [string]::IsNullOrWhiteSpace($fromEmail) -or [string]::IsNullOrWhiteSpace($encryption) -or [string]::IsNullOrWhiteSpace($smtpPortRaw) -or $recipients.Count -eq 0
    if ($needSettings) {
        $mailSettingsScript = Join-Path $crmDir 'bin\task_watchdog_mail_settings.php'
        if (Test-Path -LiteralPath $mailSettingsScript -PathType Leaf) {
            try {
                $settingsJson = & $phpExe $mailSettingsScript 2>$null
                if ($LASTEXITCODE -eq 0 -and -not [string]::IsNullOrWhiteSpace([string]$settingsJson)) {
                    $settings = $settingsJson | ConvertFrom-Json
                    if ($null -ne $settings) {
                        if ([string]::IsNullOrWhiteSpace($smtpHost)) { $smtpHost = [string]$settings.smtp_host }
                        if ([string]::IsNullOrWhiteSpace($smtpPortRaw) -and $null -ne $settings.smtp_port) { $smtpPortRaw = [string]$settings.smtp_port }
                        if ([string]::IsNullOrWhiteSpace($smtpUser)) { $smtpUser = [string]$settings.smtp_username }
                        if ([string]::IsNullOrWhiteSpace($smtpPassword)) { $smtpPassword = [string]$settings.smtp_password }
                        if ([string]::IsNullOrWhiteSpace($encryption)) { $encryption = [string]$settings.smtp_encryption }
                        if ([string]::IsNullOrWhiteSpace($fromEmail)) { $fromEmail = [string]$settings.mail_from_email }
                        if ([string]::IsNullOrWhiteSpace($fromName)) { $fromName = [string]$settings.mail_from_name }
                        if ($recipients.Count -eq 0) { $recipients = @($settings.recipients) }
                    }
                }
            } catch {
            }
        }
    }

    if ([string]::IsNullOrWhiteSpace($fromEmail)) { $fromEmail = $smtpUser }
    if ([string]::IsNullOrWhiteSpace($smtpHost) -or [string]::IsNullOrWhiteSpace($fromEmail)) { return $false }
    $recipients = @($recipients | Where-Object { -not [string]::IsNullOrWhiteSpace([string]$_) } | Select-Object -Unique)
    if ($recipients.Count -eq 0) { return $false }
    $port = 587
    if (-not [string]::IsNullOrWhiteSpace($smtpPortRaw)) {
        try { $port = [int]$smtpPortRaw } catch { $port = 587 }
    }
    $encryption = $encryption.ToLowerInvariant()
    $smtp = New-Object System.Net.Mail.SmtpClient
    $smtp.Host = $smtpHost
    $smtp.Port = $port
    $smtp.EnableSsl = ($encryption -eq 'tls' -or $encryption -eq 'ssl')
    $smtp.Timeout = 15000
    if (-not [string]::IsNullOrWhiteSpace($smtpUser)) {
        $smtp.Credentials = New-Object System.Net.NetworkCredential($smtpUser, $smtpPassword)
    }
    try {
        $mail = New-Object System.Net.Mail.MailMessage
        if ([string]::IsNullOrWhiteSpace($fromName)) {
            $mail.From = New-Object System.Net.Mail.MailAddress($fromEmail)
        } else {
            $mail.From = New-Object System.Net.Mail.MailAddress($fromEmail, $fromName)
        }
        foreach ($to in $recipients) { $mail.To.Add([string]$to) }
        $mail.Subject = 'Proars CRM gorev uyarisi'
        $mail.Body = $Text
        $smtp.Send($mail)
        $mail.Dispose()
        return $true
    } catch {
        return $false
    } finally {
        $smtp.Dispose()
    }
}

$problems = @()
foreach ($w in $watch) {
    $task = Get-WatchTask $w.name
    if (-not $task) { $problems += "gorev yok: $($w.name)"; continue }

    if ($w.script -and -not (Test-WatchTaskScript -Task $task -ScriptRelative $w.script -Root $repoRoot)) {
        $expectedScript = [IO.Path]::GetFullPath((Join-Path $repoRoot $w.script))
        $problems += "$($w.name): beklenen betik degil ($expectedScript)"
    }

    $state = $task.State
    $code = $task.LastTaskResult
    $last = $task.LastRunTime

    if ($state -eq 'Disabled') {
        $problems += "$($w.name): gorev devre disi (durum Disabled)"
        continue
    }
    if (($w.deadman -or $w.checkStopped) -and $state -notin @('Ready', 'Running', 'Queued')) {
        $problems += "$($w.name): gorev durdu (durum $state, sonuc $code)"
        continue
    }
    if ($w.requireRunning -and $state -ne 'Running') {
        $problems += "$($w.name): calismiyor (durum $state, sonuc $code)"
        continue
    }
    if ($null -eq $last -or $last.Year -lt 2000) {
        $problems += "$($w.name): hic calismadi"
        continue
    }
    if (-not $w.ignoreResult -and $code -ne 0) {
        $problems += "$($w.name): sonuc $code ($last)"
    }
    if ($w.maxHours -gt 0) {
        $ageH = [math]::Round(((Get-Date) - $last).TotalHours, 1)
        if ($ageH -gt $w.maxHours) {
            $problems += "$($w.name): son calisma ${ageH} saat once (sinir $($w.maxHours))"
        }
    }
    if ($w.maxMinutes -gt 0) {
        $ageM = [math]::Round(((Get-Date) - $last).TotalMinutes, 1)
        if ($ageM -gt $w.maxMinutes) {
            $problems += "$($w.name): son calisma ${ageM} dk once (sinir $($w.maxMinutes) dk)"
        }
    }
    if ($w.deadman -and $null -ne $task.NextRunTime -and $task.NextRunTime.Year -ge 2000) {
        $overdueM = ((Get-Date) - $task.NextRunTime).TotalMinutes
        if ($overdueM -gt 15) {
            $problems += "$($w.name): zamanlanmis calisma kacirildi (sonraki calisma $([math]::Round($overdueM, 1)) dk gecti)"
        }
    }
    if ($w.deadman -and (Test-Path -LiteralPath $healthHeartbeatFile -PathType Leaf)) {
        try {
            $hb = Get-Content -LiteralPath $healthHeartbeatFile -Raw -Encoding UTF8 | ConvertFrom-Json
            $hbLast = $null
            if ($null -ne $hb.last_run_ts -and [long]$hb.last_run_ts -gt 0) {
                $hbLast = [DateTimeOffset]::FromUnixTimeSeconds([long]$hb.last_run_ts).LocalDateTime
            } elseif ($hb.last_run) {
                $hbLast = [DateTimeOffset]::Parse([string]$hb.last_run, [Globalization.CultureInfo]::InvariantCulture, [Globalization.DateTimeStyles]::RoundtripKind).LocalDateTime
            }
            if ($null -eq $hbLast) {
                $problems += "$($w.name): saglik kalp atisi zaman bilgisi yok"
            } else {
                $hbAgeM = [math]::Round(((Get-Date) - $hbLast).TotalMinutes, 1)
                if ($hbAgeM -gt $healthDeadmanMinutes) {
                    $problems += "$($w.name): saglik kalp atisi gecikmis ($([math]::Round($hbAgeM, 0)) dk once; sinir $healthDeadmanMinutes dk)"
                }
            }
        } catch {
            $problems += "$($w.name): saglik kalp atisi okunamadi"
        }
    }
}

# Off-PC path check: reuse the standalone check so the rule lives in one place.
$offsiteCheck = Join-Path $PSScriptRoot 'check_offsite_path.ps1'
$offsiteOutput = & powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File $offsiteCheck 2>&1
if ($LASTEXITCODE -ne 0) {
    $problems += 'off-PC konum kontrolu basarisiz'
}

# Is sağlığı ve yedek dosyası gecikme denetimi (PHP): gecikmiş canlı görevler ve
# eski/eksik yedek dosyaları için uyarıyı kendi gönderir; burada yalnız hata çıkışı sorun sayılır.
if ($env:PROARS_WATCHDOG_SKIP_JOB_HEALTH -ne '1') {
    if (-not (Test-Path -LiteralPath $jobHealthScript -PathType Leaf)) {
        $problems += "is sagligi izleyicisi yok: $jobHealthScript"
    } else {
        try {
            $jobHealthOutput = & $phpExe $jobHealthScript 2>&1
            $jobHealthExit = $LASTEXITCODE
            if ($jobHealthExit -ne 0) {
                $jobHealthText = (($jobHealthOutput | ForEach-Object { [string]$_ }) -join ' ').Trim()
                if ([string]::IsNullOrWhiteSpace($jobHealthText)) { $jobHealthText = "cikis $jobHealthExit" }
                $problems += "is sagligi izleyicisi: $jobHealthText"
            }
        } catch {
            $problems += "is sagligi izleyicisi hata verdi: $($_.Exception.Message)"
        }
    }
}

Write-LogEntry $logFile 'INFO' ('denetlendi: ' + (($watch | ForEach-Object { $_.name }) -join ', '))

if ($problems.Count -eq 0) {
    Write-LogEntry $logFile 'OK' 'tum gorevler saglikli: sonuc 0 ve zamaninda'
    Remove-Item -LiteralPath $alertFile -Force -ErrorAction SilentlyContinue
    Trim-LogFile $logFile
    exit 0
}

$text = ($problems -join '; ')
Write-LogEntry $logFile 'FAIL' $text
if (Send-AlertEmail 'failure' "Proars CRM gorev uyarisi: $text") {
    Write-LogEntry $logFile 'INFO' 'e-posta kuyruguna eklendi'
} elseif (Send-MailAlert -Text "Proars CRM gorev uyarisi: $text") {
    Write-LogEntry $logFile 'INFO' 'e-posta SMTP yedegi ile gonderildi'
} else {
    Write-LogEntry $logFile 'WARN' 'e-posta uyarisi gonderilemedi'
}
if (-not $noDesktop) {
    # msg.exe "&" karakterini yutar; pencerede gorunmesi icin "ve" yazilir.
    $msgText = $text -replace '&', 've'
    & msg.exe * /TIME:300 "Proars CRM gorev uyarisi: $msgText" 2>$null | Out-Null
    if ($LASTEXITCODE -ne 0) {
        Write-AtomicTextFile -Path $alertFile -Text "$(Get-Date -Format 'yyyy-MM-dd HH:mm:ss') $text"
    }
}
Trim-LogFile $logFile
exit 1
