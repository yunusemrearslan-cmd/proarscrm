# Proars CRM - santral iscisi saglik kontrolu
# telephony_worker.php --health-check calistirir; kilit, veritabani veya AMI/ARI hatasi varsa uyarir.
# Her uyari CRM e-posta kuyruguna eklenir; masaustu bildirimi istege baglidir.
# Ayni hata surerken uyari yalniz ilk seferde gonderilir; sonraki denemeler log ve
# uyari dosyasini gunceller. Sorun degisince yeni uyari gonderilir. Sorun duzelince
# "TOPARLANDI" bildirimi gonderilir ve uyari dosyasi silinir. Yalnizca AMI/ARI
# baglanti hatasi varsa uyari ve toparlanma bildirimi baglanti izleyicisine aittir.
# Sonuc: 0 = saglikli, 1 = sorun var.
# Loglar: PROARS_LOG_DIR (varsayilan: kullanici profilindeki logs klasoru)
# Uyari dosyasi: log klasoru altinda telephony_health_alert.txt (basarisizlikta her zaman yazilir)
# Durum dosyasi: log klasoru altinda telephony_health_state.json

$repoRoot  = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
$crmDir    = Join-Path $repoRoot 'crm'
. "$PSScriptRoot\..\common\log.ps1"
$logDir    = Get-ProarsLogDir -RepoRoot $repoRoot
$logFile   = if ($env:PROARS_TELEPHONY_HEALTH_LOG) { $env:PROARS_TELEPHONY_HEALTH_LOG } else { Join-Path $logDir 'telephony_health.log' }
$alertFile = if ($env:PROARS_TELEPHONY_HEALTH_ALERT) { $env:PROARS_TELEPHONY_HEALTH_ALERT } else { Join-Path $logDir 'telephony_health_alert.txt' }
$stateFile = if ($env:PROARS_TELEPHONY_HEALTH_STATE) { $env:PROARS_TELEPHONY_HEALTH_STATE } else { Join-Path $logDir 'telephony_health_state.json' }
$heartbeatFile = if ($env:PROARS_TELEPHONY_HEALTH_HEARTBEAT) { $env:PROARS_TELEPHONY_HEALTH_HEARTBEAT } else { Join-Path $logDir 'telephony_health_heartbeat.json' }
$noDesktop = ($env:PROARS_TELEPHONY_HEALTH_NO_MSG -eq '1') -or ($env:OS -ne 'Windows_NT')
$phpCommand = Get-Command php -ErrorAction SilentlyContinue
$phpExe    = if ($env:PROARS_PHP_EXE) { $env:PROARS_PHP_EXE } elseif ($phpCommand -and $phpCommand.Source) { $phpCommand.Source } else { 'php' }
$worker    = if ($env:PROARS_TELEPHONY_WORKER) { $env:PROARS_TELEPHONY_WORKER } else { Join-Path $crmDir 'bin\telephony_worker.php' }
$alertMailer = if ($env:PROARS_TELEPHONY_ALERT_MAILER) { $env:PROARS_TELEPHONY_ALERT_MAILER } else { Join-Path $crmDir 'bin\telephony_health_alert_mail.php' }
$msgExe    = if ($env:PROARS_TELEPHONY_HEALTH_MSG_EXE) { $env:PROARS_TELEPHONY_HEALTH_MSG_EXE } else { 'msg.exe' }

function Write-Health($status, $message) { Write-LogEntry $logFile $status $message }

# E-posta her zaman kuyruga eklenir; masaustu bildirimi istege baglidir.
function Send-HealthAlert([string]$kind, [string]$text) {
    $alert = Send-TelephonyAlert -Kind $kind -Text $text -NoDesktop $noDesktop -MsgExe $msgExe -PhpExe $phpExe -MailerScript $alertMailer
    $null = Write-Health $alert.Level $alert.Message
    return [bool]$alert.Mailed
}

function Invoke-WorkerHealthCheck([string]$php, [string]$script, [int]$timeoutSec, [int]$workerOuterSec = 0) {
    $result = @{ Lines = @(); ExitCode = -1; TimedOut = $false; Error = '' }
    try {
        $psi = New-Object System.Diagnostics.ProcessStartInfo
        $psi.FileName = $php
        $psi.Arguments = '"' + $script + '" --health-check'
        if ($workerOuterSec -gt 0) { $psi.Arguments += ' --outer-timeout=' + $workerOuterSec }
        $psi.UseShellExecute = $false
        $psi.RedirectStandardOutput = $true
        $psi.RedirectStandardError = $true
        $psi.CreateNoWindow = $true
        $psi.StandardOutputEncoding = [Text.Encoding]::UTF8
        $psi.StandardErrorEncoding = [Text.Encoding]::UTF8
        $proc = New-Object System.Diagnostics.Process
        $proc.StartInfo = $psi
        [void]$proc.Start()
        $outTask = $proc.StandardOutput.ReadToEndAsync()
        $errTask = $proc.StandardError.ReadToEndAsync()
        $exited = $proc.WaitForExit([Math]::Max(1000, $timeoutSec * 1000))
        if (-not $exited) {
            $result.TimedOut = $true
            try { $proc.Kill() } catch { }
            try { [void]$proc.WaitForExit(2000) } catch { }
        }
        $stdout = ''
        $stderr = ''
        try { if ($outTask.Wait(2000)) { $stdout = [string]$outTask.Result } } catch { }
        try { if ($errTask.Wait(2000)) { $stderr = [string]$errTask.Result } } catch { }
        $all = @()
        if ($stdout -ne '') { $all += ($stdout -split "`r?`n") }
        if ($stderr -ne '') { $all += ($stderr -split "`r?`n") }
        $result.Lines = @($all | Where-Object { $_ -ne '' })
        if (-not $result.TimedOut) { $result.ExitCode = $proc.ExitCode }
    } catch {
        $result.Error = $_.Exception.Message
    }
    return $result
}

function Read-HealthState {
    $state = @{ failing = $false; signature = ''; last_alert = '' }
    if (Test-Path -LiteralPath $stateFile) {
        try {
            $parsed = Get-Content -LiteralPath $stateFile -Raw -Encoding UTF8 | ConvertFrom-Json
            if ($parsed) {
                $state.failing = [bool]$parsed.failing
                $state.signature = [string]$parsed.signature
                $state.last_alert = [string]$parsed.last_alert
            }
        } catch { }
    }
    return $state
}

function Save-HealthState($state) {
    try {
        Write-AtomicTextFile -Path $stateFile -Text ($state | ConvertTo-Json -Compress)
    } catch { }
}

function Save-HealthHeartbeat([string]$status, [int]$exitCode) {
    try {
        $payload = [ordered]@{
            last_run = (Get-Date).ToString('o')
            last_run_ts = [DateTimeOffset]::Now.ToUnixTimeSeconds()
            status = $status
            exit_code = $exitCode
            pid = $PID
        } | ConvertTo-Json -Compress
        Write-AtomicTextFile -Path $heartbeatFile -Text $payload
    } catch { }
}

# Sistem yuku (CPU ve bos bellek) 1.0-3.0 arasi zaman asimi carpani verir.
function Get-HealthLoadFactor {
    $override = [string]$env:PROARS_TELEPHONY_HEALTH_LOAD_FACTOR
    if ($override -ne '') {
        $parsed = 0.0
        if ([double]::TryParse($override, [Globalization.NumberStyles]::Float, [Globalization.CultureInfo]::InvariantCulture, [ref]$parsed) -and $parsed -gt 0) {
            return [Math]::Round([Math]::Max(1.0, [Math]::Min(3.0, $parsed)), 4)
        }
    }
    $cpuPercent = $null
    $freePercent = $null
    try {
        $cpuAverage = Get-CimInstance -ClassName Win32_Processor -ErrorAction Stop | Measure-Object -Property LoadPercentage -Average
        if ($cpuAverage -and $null -ne $cpuAverage.Average) { $cpuPercent = [double]$cpuAverage.Average }
    } catch { }
    try {
        $os = Get-CimInstance -ClassName Win32_OperatingSystem -ErrorAction Stop
        if ($os -and [double]$os.TotalVisibleMemorySize -gt 0) {
            $freePercent = 100.0 * [double]$os.FreePhysicalMemory / [double]$os.TotalVisibleMemorySize
        }
    } catch { }
    $factor = 1.0
    if ($null -ne $cpuPercent -and $cpuPercent -gt 0) {
        $factor += [Math]::Min(1.0, $cpuPercent / 100.0)
    }
    if ($null -ne $freePercent -and $freePercent -ge 0 -and $freePercent -lt 15.0) {
        $factor += [Math]::Min(0.5, ((15.0 - $freePercent) / 15.0) * 0.5)
    }
    return [Math]::Round([Math]::Max(1.0, [Math]::Min(3.0, $factor)), 4)
}

function Get-HealthTimeoutProfile {
    param([int]$BaseSec, [int]$MaxSec = 0)
    if ($BaseSec -lt 1) { $BaseSec = 1 }
    if ($MaxSec -le 0) {
        $MaxSec = [int][Math]::Min(900, [Math]::Max($BaseSec, $BaseSec * 3))
    }
    if ($MaxSec -lt $BaseSec) { $MaxSec = $BaseSec }
    $factor = Get-HealthLoadFactor
    $scaled = [int][Math]::Ceiling($BaseSec * $factor)
    $effective = [int][Math]::Min($MaxSec, [Math]::Max($BaseSec, $scaled))
    return @{ BaseSec = $BaseSec; MaxSec = $MaxSec; Factor = $factor; TimeoutSec = $effective }
}

foreach ($file in @($logFile, $alertFile, $stateFile, $heartbeatFile)) {
    $dir = Split-Path -Parent $file
    if ($dir) { New-Item -ItemType Directory -Path $dir -Force | Out-Null }
}

$lock = Enter-FileLock -Path $stateFile -TimeoutMs 10000
if (-not $lock.Acquired) {
    Write-Health 'INFO' 'Baska bir santral saglik kontrolu calisiyor; bu calisma atlandi.'
    exit 0
}
try {
$state = Read-HealthState
Write-Health 'INFO' 'Santral saglik kontrolu basladi'
try { [Console]::OutputEncoding = [System.Text.Encoding]::UTF8 } catch { }

$problems = @()
$failureCodes = @()
if (-not (Test-Path -LiteralPath $phpExe -PathType Leaf)) {
    $problems += "PHP bulunamadi: $phpExe"
    $failureCodes += 'php_missing'
}
if (-not (Test-Path -LiteralPath $worker -PathType Leaf)) {
    $problems += "Worker betigi bulunamadi: $worker"
    $failureCodes += 'worker_missing'
}

if ($problems.Count -eq 0) {
    $baseTimeout = 30
    $parsedTimeout = 0
    if ([int]::TryParse([string]$env:PROARS_TELEPHONY_HEALTH_TIMEOUT_SEC, [ref]$parsedTimeout) -and $parsedTimeout -gt 0) {
        $baseTimeout = $parsedTimeout
    }
    $maxTimeout = 0
    $parsedMax = 0
    if ([int]::TryParse([string]$env:PROARS_TELEPHONY_HEALTH_TIMEOUT_MAX_SEC, [ref]$parsedMax) -and $parsedMax -gt 0) {
        $maxTimeout = $parsedMax
    }
    $timeoutProfile = Get-HealthTimeoutProfile -BaseSec $baseTimeout -MaxSec $maxTimeout
    $healthTimeout = [int]$timeoutProfile.TimeoutSec
    $workerOuterTimeout = [Math]::Max(1, [int][Math]::Floor($healthTimeout * 5 / 6))
    if ($healthTimeout -gt $baseTimeout) {
        Write-Health 'INFO' ("Yuk nedeniyle saglik kontrolu zaman asimi uzatildi: {0} sn (temel {1} sn, carpan {2})." -f $healthTimeout, $baseTimeout, $timeoutProfile.Factor)
    }
    $check = Invoke-WorkerHealthCheck $phpExe $worker $healthTimeout $workerOuterTimeout
    if ($check.Error -ne '') {
        $problems += "health-check baslatilamadi: $($check.Error)"
        $failureCodes += 'health_start_failed'
    } elseif ($check.TimedOut) {
        $problems += "AMI/ARI health-check zaman asimi (${healthTimeout} sn)"
        $failureCodes += 'health_timeout'
    } else {
        $lines = $check.Lines
        $exitCode = $check.ExitCode
        if ($exitCode -ne 0) {
            foreach ($line in $lines) {
                if ($line -match '^\s*Kod:\s*(\S+)\s*$') {
                    $failureCodes += $Matches[1].ToLowerInvariant()
                }
            }
            $warnings = @(
                $lines |
                    Where-Object { $_ -match '^\s*Uyar' } |
                    ForEach-Object { ($_ -replace '^\s*Uyar[^:]*:\s*', '').Trim() } |
                    Where-Object { $_ -ne '' }
            )
            if ($warnings.Count -gt 0) {
                $problems += $warnings
            } else {
                $text = (($lines | Where-Object { $_.Trim() -ne '' }) -join ' ').Trim()
                if ($text -eq '') { $text = 'cikti yok' }
                $problems += "health-check kod $exitCode : $text"
            }
            if ($failureCodes.Count -eq 0) { $failureCodes += 'health_unclassified' }
        }
    }
}

if ($problems.Count -eq 0) {
    Write-Health 'OK' 'Kilit, veritabani ve AMI/ARI saglikli'
    if ($state.failing) {
        if ($state.signature -eq 'telephony_unavailable') {
            Write-Health 'INFO' 'AMI/ARI baglanti hatasi duzeldi; toparlanma bildirimi baglanti izleyicisi tarafindan gonderilir.'
        } else {
            [void](Send-HealthAlert 'recovery' 'Proars CRM santral saglik kontrolu TOPARLANDI: Kilit, veritabani ve AMI/ARI saglikli.')
        }
    }
    Remove-Item -LiteralPath $alertFile -Force -ErrorAction SilentlyContinue
    $state.failing = $false
    $state.signature = ''
    $state.last_alert = ''
    Save-HealthState $state
    Save-HealthHeartbeat 'healthy' 0
    Trim-LogFile $logFile
    exit 0
}

$detail = 'Santral saglik kontrolu basarisiz: ' + ($problems -join '; ')
$cleanDetail = ($detail -replace '\s+', ' ').Trim()
$failureSignature = (@($failureCodes | Sort-Object -Unique) -join '|')
Write-AtomicTextFile -Path $alertFile -Text "$(Get-Date -Format 'yyyy-MM-dd HH:mm:ss') $cleanDetail"

$sameFailure = $state.failing -and ($state.signature -eq $failureSignature)
$telephonyOnly = ($failureSignature -eq 'telephony_unavailable')
if (-not $sameFailure) {
    Write-Health 'FAIL' $cleanDetail
    $state.failing = $true
    $state.signature = $failureSignature
    if ($telephonyOnly) {
        Write-Health 'INFO' 'AMI/ARI baglanti hatasi; uyari baglanti izleyicisi tarafindan gonderilir.'
    } else {
        $mailed = Send-HealthAlert 'failure' "Proars CRM santral saglik kontrolu BASARISIZ: $cleanDetail"
        if ($mailed) {
            $state.last_alert = (Get-Date).ToString('o')
        } else {
            # Posta gonderilemedi; bir sonraki calismada yeniden denenecek.
            $state.last_alert = ''
            Write-Health 'WARN' 'Masaustu/e-posta uyarisi gonderilemedi; bir sonraki kontrolde yeniden denenecek.'
        }
    }
} elseif ($telephonyOnly) {
    Write-Health 'INFO' "Ayni hata suruyor; uyari baglanti izleyicisi tarafindan gonderilir: $cleanDetail"
} else {
    # Daha once posta gonderilemediyse hata uyarisi hemen yeniden denenir.
    if (-not $state.last_alert) {
        Write-Health 'FAIL' $cleanDetail
        $mailed = Send-HealthAlert 'failure' "Proars CRM santral saglik kontrolu BASARISIZ: $cleanDetail"
        if ($mailed) {
            $state.last_alert = (Get-Date).ToString('o')
        } else {
            Write-Health 'WARN' 'Masaustu/e-posta uyarisi gonderilemedi; bir sonraki kontrolde yeniden denenecek.'
        }
    } else {
        $remind = $true
        try {
            $lastAlertAt = [DateTime]::Parse($state.last_alert, [Globalization.CultureInfo]::InvariantCulture, [Globalization.DateTimeStyles]::RoundtripKind)
            $remind = ((Get-Date) - $lastAlertAt).TotalHours -ge 24
        } catch { $remind = $true }
        if ($remind) {
            Write-Health 'FAIL' "Uzun sureli hata hatirlatmasi (24 saat): $cleanDetail"
            $mailed = Send-HealthAlert 'reminder' "Proars CRM santral saglik kontrolu HATIRLATMA (24 saattir suruyor): $cleanDetail"
            if ($mailed) {
                $state.last_alert = (Get-Date).ToString('o')
            } else {
                # Posta gonderilemedi; 24 saatlik baskilama uygulanmaz, bir sonraki kontrolde yeniden denenir.
                $state.last_alert = ''
                Write-Health 'WARN' 'Masaustu/e-posta uyarisi gonderilemedi; bir sonraki kontrolde yeniden denenecek.'
            }
        } else {
            Write-Health 'INFO' "Ayni hata suruyor; masaustu uyarisi tekrar gonderilmedi: $cleanDetail"
        }
    }
}
Save-HealthState $state
Save-HealthHeartbeat 'failed' 1
Trim-LogFile $logFile
exit 1
} finally {
    Exit-FileLock $lock
}
