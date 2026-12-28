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
$profileCandidate = Split-Path -Parent (Split-Path -Parent $repoRoot)
$userHome  = if ($env:PROARS_USER_HOME) { $env:PROARS_USER_HOME } elseif ($profileCandidate -and (Test-Path -LiteralPath (Join-Path $profileCandidate '.proars'))) { $profileCandidate } elseif ($HOME) { $HOME } else { [Environment]::GetFolderPath('UserProfile') }
$logDir    = if ($env:PROARS_LOG_DIR) { $env:PROARS_LOG_DIR } else { Join-Path $userHome 'logs' }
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

. "$PSScriptRoot\..\common\log.ps1"

function Write-Health($status, $message) { Write-LogEntry $logFile $status $message }

# E-posta her zaman kuyruga eklenir; masaustu bildirimi istege baglidir.
function Send-HealthAlert([string]$kind, [string]$text) {
    $alert = Send-TelephonyAlert -Kind $kind -Text $text -NoDesktop $noDesktop -MsgExe $msgExe -PhpExe $phpExe -MailerScript $alertMailer
    Write-Health $alert.Level $alert.Message
    return $alert.Mailed
}

function Invoke-WorkerHealthCheck([string]$php, [string]$script, [int]$timeoutSec) {
    $result = @{ Lines = @(); ExitCode = -1; TimedOut = $false; Error = '' }
    try {
        $psi = New-Object System.Diagnostics.ProcessStartInfo
        $psi.FileName = $php
        $psi.Arguments = '"' + $script + '" --health-check'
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
    $state = @{ failing = $false; signature = ''; last_check = ''; last_alert = '' }
    if (Test-Path -LiteralPath $stateFile) {
        try {
            $parsed = Get-Content -LiteralPath $stateFile -Raw -Encoding UTF8 | ConvertFrom-Json
            if ($parsed) {
                $state.failing = [bool]$parsed.failing
                $state.signature = [string]$parsed.signature
                $state.last_check = [string]$parsed.last_check
                $state.last_alert = [string]$parsed.last_alert
            }
        } catch { }
    }
    return $state
}

function Save-HealthState($state) {
    try {
        $state | ConvertTo-Json -Compress | Set-Content -LiteralPath $stateFile -Encoding UTF8
    } catch { }
}

function Save-HealthHeartbeat([string]$status, [int]$exitCode) {
    try {
        [ordered]@{
            last_run = (Get-Date).ToString('o')
            last_run_ts = [DateTimeOffset]::Now.ToUnixTimeSeconds()
            status = $status
            exit_code = $exitCode
            pid = $PID
        } | ConvertTo-Json -Compress | Set-Content -LiteralPath $heartbeatFile -Encoding UTF8
    } catch { }
}

function Get-FailureSignature([string[]]$codes) {
    $unique = @($codes | Where-Object { $_ -ne '' } | Sort-Object -Unique)
    if ($unique.Count -eq 0) {
        return ''
    }
    return ($unique -join '|')
}

foreach ($file in @($logFile, $alertFile, $stateFile, $heartbeatFile)) {
    $dir = Split-Path -Parent $file
    if ($dir) { New-Item -ItemType Directory -Path $dir -Force | Out-Null }
}

$state = Read-HealthState
Save-HealthHeartbeat 'running' -1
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
    $healthTimeout = 30
    $parsedTimeout = 0
    if ([int]::TryParse([string]$env:PROARS_TELEPHONY_HEALTH_TIMEOUT_SEC, [ref]$parsedTimeout) -and $parsedTimeout -gt 0) {
        $healthTimeout = $parsedTimeout
    }
    $check = Invoke-WorkerHealthCheck $phpExe $worker $healthTimeout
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
            $codes = @()
            foreach ($line in $lines) {
                if ($line -match '^\s*Kod:\s*(.+?)\s*$') {
                    foreach ($part in ($Matches[1] -split '[,\s]+')) {
                        $code = $part.Trim().ToLowerInvariant()
                        if ($code -ne '') { $codes += $code }
                    }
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
                if ($codes.Count -gt 0) { $failureCodes += $codes } else { $failureCodes += 'health_unclassified' }
            } else {
                $text = (($lines | Where-Object { $_.Trim() -ne '' }) -join ' ').Trim()
                if ($text -eq '') { $text = 'cikti yok' }
                $problems += "health-check kod $exitCode : $text"
                if ($codes.Count -gt 0) { $failureCodes += $codes } else { $failureCodes += 'health_unexpected' }
            }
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
    $state.last_check = (Get-Date).ToString('o')
    Save-HealthState $state
    Save-HealthHeartbeat 'healthy' 0
    Trim-LogFile $logFile
    exit 0
}

$detail = 'Santral saglik kontrolu basarisiz: ' + ($problems -join '; ')
$cleanDetail = ($detail -replace '\s+', ' ').Trim()
$signatureDetail = Get-FailureSignature $failureCodes
Set-Content -LiteralPath $alertFile -Value "$(Get-Date -Format 'yyyy-MM-dd HH:mm:ss') $cleanDetail" -Encoding UTF8

$sameFailure = $state.failing -and ($state.signature -eq $signatureDetail)
if ($signatureDetail -eq 'telephony_unavailable') {
    if ($sameFailure) {
        Write-Health 'INFO' "Ayni hata suruyor; uyari baglanti izleyicisi tarafindan gonderilir: $cleanDetail"
    } else {
        Write-Health 'FAIL' $cleanDetail
        $state.failing = $true
        $state.signature = $signatureDetail
        $state.last_alert = ''
        Write-Health 'INFO' 'AMI/ARI baglanti hatasi; uyari baglanti izleyicisi tarafindan gonderilir.'
    }
} elseif ($sameFailure) {
    $remind = $true
    if ($state.last_alert) {
        try {
            $lastAlertAt = [DateTime]::Parse($state.last_alert, [Globalization.CultureInfo]::InvariantCulture, [Globalization.DateTimeStyles]::RoundtripKind)
            $remind = ((Get-Date) - $lastAlertAt).TotalHours -ge 24
        } catch { }
    }
    if ($remind) {
        Write-Health 'FAIL' "Uzun sureli hata hatirlatmasi (24 saat): $cleanDetail"
        $state.last_alert = (Get-Date).ToString('o')
        [void](Send-HealthAlert 'reminder' "Proars CRM santral saglik kontrolu HATIRLATMA (24 saattir suruyor): $cleanDetail")
    } else {
        Write-Health 'INFO' "Ayni hata suruyor; masaustu uyarisi tekrar gonderilmedi: $cleanDetail"
    }
} else {
    Write-Health 'FAIL' $cleanDetail
    $state.failing = $true
    $state.signature = $signatureDetail
    $state.last_alert = (Get-Date).ToString('o')
    [void](Send-HealthAlert 'failure' "Proars CRM santral saglik kontrolu BASARISIZ: $cleanDetail")
}
$state.last_check = (Get-Date).ToString('o')
Save-HealthState $state
Save-HealthHeartbeat 'failed' 1
Trim-LogFile $logFile
exit 1
