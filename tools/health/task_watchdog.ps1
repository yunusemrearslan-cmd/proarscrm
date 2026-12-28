# Proars CRM - gorev bekcisi
# Yedek, saglik ve santral gorevlerini denetler: gorev yok, durdu/devre disi veya sagliksizsa
# CRM e-posta kuyruguna uyari ekler. Masaustu bildirimi istege baglidir.
# Log: PROARS_LOG_DIR (varsayilan: kullanici profilindeki logs klasoru) / task_watchdog.log   Cikis: 0 = temiz, 1 = sorun

$repoRoot  = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
$crmDir    = Join-Path $repoRoot 'crm'
$userHome  = if ($HOME) { $HOME } else { [Environment]::GetFolderPath('UserProfile') }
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
$phpCommand = Get-Command php -ErrorAction SilentlyContinue
$phpExe = if ($env:PROARS_PHP_EXE) { $env:PROARS_PHP_EXE } elseif ($phpCommand -and $phpCommand.Source) { $phpCommand.Source } else { 'php' }

# name: gorev adi, maxHours: bu sureden eski son calisma sorun sayilir
$watch = @(
    @{ name = 'Proars CRM Gunluk Yedek';                    maxHours = 30 },
    @{ name = 'Proars CRM Saglik Kontrolu';                 maxHours = 192 },
    @{ name = 'Proars CRM Haftalik Geri Yukleme Testi';     maxHours = 192 },
    @{ name = 'Proars CRM Santral Saglik Kontrolu';         maxMinutes = $healthDeadmanMinutes; deadman = $true; script = 'tools\health\telephony_health_check.ps1' },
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

# E-posta uyarisi icin SMTP mailerini kullan; SMTP password yoksa atlar.
function Send-MailAlert {
    param([string]$Text)
    if ([string]::IsNullOrEmpty($env:SMTP_PASSWORD)) { return }
    if ([string]::IsNullOrEmpty($env:SMTP_HOST) -or [string]::IsNullOrEmpty($env:ALERT_TO) -or [string]::IsNullOrEmpty($env:MAIL_FROM)) { return }
    $smtp = New-Object System.Net.Mail.SmtpClient
    $smtp.Host = $env:SMTP_HOST
    $port = 587
    if (-not [string]::IsNullOrEmpty($env:SMTP_PORT)) { $port = [int]$env:SMTP_PORT }
    $smtp.Port = $port
    $smtp.Credentials = New-Object System.Net.NetworkCredential($env:SMTP_USER, $env:SMTP_PASSWORD)
    $mail = New-Object System.Net.Mail.MailMessage
    $mail.From = New-Object System.Net.Mail.MailAddress($env:MAIL_FROM)
    $mail.To.Add($env:ALERT_TO)
    $mail.Subject = 'Proars CRM gorev uyarisi'
    $mail.Body = $Text
    $smtp.Send($mail)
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
    if ($w.deadman -and $state -notin @('Ready', 'Running', 'Queued')) {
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

# Offsite durumunu WARN olarak logla; $problems'a eklenmez.
$offsiteTask = Get-ScheduledTask -TaskName 'Proars CRM Ikinci Yedek Konum Kontrolu' -ErrorAction SilentlyContinue
if (-not $offsiteTask) {
    Write-LogEntry $logFile 'WARN' 'offsite gorevi yok'
} else {
    $offInfo = Get-ScheduledTaskInfo -TaskName 'Proars CRM Ikinci Yedek Konum Kontrolu'
    $offCode = $offInfo.LastTaskResult
    $offLast = $offInfo.LastRunTime
    if ($null -eq $offLast -or $offLast.Year -lt 2000) {
        Write-LogEntry $logFile 'WARN' 'offsite gorevi hic calismadi'
    } elseif ($offCode -ne 0) {
        Write-LogEntry $logFile 'WARN' "offsite gorevi sonucu $offCode"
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
} else {
    Write-LogEntry $logFile 'WARN' 'e-posta uyarisi gonderilemedi'
}
if (-not $noDesktop) {
    # msg.exe "&" karakterini yutar; pencerede gorunmesi icin "ve" yazilir.
    $msgText = $text -replace '&', 've'
    & msg.exe * /TIME:300 "Proars CRM gorev uyarisi: $msgText" 2>$null | Out-Null
    if ($LASTEXITCODE -ne 0) {
        Set-Content -LiteralPath $alertFile -Value "$(Get-Date -Format 'yyyy-MM-dd HH:mm:ss') $text" -Encoding UTF8
    }
}
Send-MailAlert -Text $text
Trim-LogFile $logFile
exit 1
