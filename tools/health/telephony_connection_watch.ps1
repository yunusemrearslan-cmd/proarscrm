# Proars CRM - santral baglanti hatasi izleyicisi
# telephony_worker_health.json icindeki telephony.ok=false durumunu duzenli izler.
# Hata esikten (varsayilan 60 sn) uzun surerse e-posta kuyruguna ve istege bagli
# masaustu bildirimine uyari ekler. Hata duzelince TOPARLANDI bildirimi gonderir.
# Sonuc: 0 = uyari yok / saglikli, 1 = esik asildi.
# Log: PROARS_LOG_DIR (varsayilan: kullanici profilindeki logs klasoru)

$repoRoot  = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
$crmDir    = Join-Path $repoRoot 'crm'
$profileCandidate = Split-Path -Parent (Split-Path -Parent $repoRoot)
$userHome  = if ($env:PROARS_USER_HOME) { $env:PROARS_USER_HOME } elseif ($profileCandidate -and (Test-Path -LiteralPath (Join-Path $profileCandidate '.proars'))) { $profileCandidate } elseif ($HOME) { $HOME } else { [Environment]::GetFolderPath('UserProfile') }
$logDir    = if ($env:PROARS_LOG_DIR) { $env:PROARS_LOG_DIR } else { Join-Path $userHome 'logs' }
$logFile   = if ($env:PROARS_TELEPHONY_CONNECTION_LOG) { $env:PROARS_TELEPHONY_CONNECTION_LOG } else { Join-Path $logDir 'telephony_connection.log' }
$alertFile = if ($env:PROARS_TELEPHONY_CONNECTION_ALERT) { $env:PROARS_TELEPHONY_CONNECTION_ALERT } else { Join-Path $logDir 'telephony_connection_alert.txt' }
$stateFile = if ($env:PROARS_TELEPHONY_CONNECTION_STATE) { $env:PROARS_TELEPHONY_CONNECTION_STATE } else { Join-Path $logDir 'telephony_connection_state.json' }
$healthFile = if ($env:PROARS_TELEPHONY_WORKER_HEALTH_FILE) { $env:PROARS_TELEPHONY_WORKER_HEALTH_FILE } elseif ($env:PROARS_TELEPHONY_HEALTH_FILE) { $env:PROARS_TELEPHONY_HEALTH_FILE } else { Join-Path $crmDir 'logs\telephony_worker_health.json' }
$threshold = 60
if ($env:PROARS_TELEPHONY_CONNECTION_THRESHOLD_SEC) {
    $parsedThreshold = 0
    if ([int]::TryParse($env:PROARS_TELEPHONY_CONNECTION_THRESHOLD_SEC, [ref]$parsedThreshold) -and $parsedThreshold -gt 0) {
        $threshold = $parsedThreshold
    }
}
$noDesktop = ($env:PROARS_TELEPHONY_HEALTH_NO_MSG -eq '1') -or ($env:PROARS_TELEPHONY_CONNECTION_NO_MSG -eq '1') -or ($env:OS -ne 'Windows_NT')
$phpCommand = Get-Command php -ErrorAction SilentlyContinue
$phpExe    = if ($env:PROARS_PHP_EXE) { $env:PROARS_PHP_EXE } elseif ($phpCommand -and $phpCommand.Source) { $phpCommand.Source } else { 'php' }
$alertMailer = if ($env:PROARS_TELEPHONY_ALERT_MAILER) { $env:PROARS_TELEPHONY_ALERT_MAILER } else { Join-Path $crmDir 'bin\telephony_health_alert_mail.php' }
$msgExe    = if ($env:PROARS_TELEPHONY_CONNECTION_MSG_EXE) { $env:PROARS_TELEPHONY_CONNECTION_MSG_EXE } elseif ($env:PROARS_TELEPHONY_HEALTH_MSG_EXE) { $env:PROARS_TELEPHONY_HEALTH_MSG_EXE } else { 'msg.exe' }

. "$PSScriptRoot\..\common\log.ps1"

foreach ($dir in @((Split-Path -Parent $logFile), (Split-Path -Parent $alertFile), (Split-Path -Parent $stateFile))) {
    if ($dir -and -not (Test-Path -LiteralPath $dir)) { New-Item -ItemType Directory -Path $dir -Force | Out-Null }
}

function Write-WatchLog($status, $message) { Write-LogEntry $logFile $status $message }

function Send-Desktop([string]$text) {
    if ($noDesktop) { return $false }
    if ($env:PROARS_TELEPHONY_CONNECTION_FORCE_DESKTOP_FAIL -eq '1') { return $false }
    $line = ($text -replace '\s+', ' ').Trim()
    if ($line.Length -gt 240) { $line = $line.Substring(0, 240) }
    try {
        & $msgExe * /TIME:300 $line 2>$null | Out-Null
        return ($LASTEXITCODE -eq 0)
    } catch {
        return $false
    }
}

function Send-AlertEmail([string]$kind, [string]$text) {
    if (-not (Test-Path -LiteralPath $alertMailer -PathType Leaf)) { return $false }
    try {
        $encoded = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($text))
        & $phpExe $alertMailer $kind $encoded 2>$null | Out-Null
        return ($LASTEXITCODE -eq 0)
    } catch {
        return $false
    }
}

function Send-WatchAlert([string]$kind, [string]$text) {
    $prefix = if ($kind -eq 'recovery') { 'Toparlanma bildirimi: ' } else { '' }
    $mailed = Send-AlertEmail $kind $text
    if ($noDesktop) {
        if ($mailed) {
            Write-WatchLog 'INFO' "${prefix}Masaustu bildirimi kapali. E-posta kuyruguna eklendi."
        } else {
            Write-WatchLog 'WARN' "${prefix}Masaustu bildirimi kapali. E-posta kuyruguna da eklenemedi."
        }
        return $mailed
    }
    if (Send-Desktop $text) {
        if ($mailed) {
            Write-WatchLog 'INFO' "${prefix}Masaustu uyari penceresi gonderildi. E-posta kuyruguna eklendi."
        } else {
            Write-WatchLog 'WARN' "${prefix}Masaustu uyari penceresi gonderildi. E-posta kuyruguna eklenemedi."
        }
        return $mailed
    }
    if ($mailed) {
        Write-WatchLog 'WARN' "${prefix}Masaustu bildirimi gonderilemedi; e-posta kuyruguna eklendi."
    } else {
        Write-WatchLog 'WARN' "${prefix}Masaustu bildirimi gonderilemedi; e-posta kuyruguna da eklenemedi."
    }
    return $mailed
}

function Read-WatchState {
    $state = @{ failing = $false; failing_since = ''; signature = ''; alerted = $false; last_check = ''; last_alert = '' }
    if (Test-Path -LiteralPath $stateFile) {
        try {
            $parsed = Get-Content -LiteralPath $stateFile -Raw -Encoding UTF8 | ConvertFrom-Json
            if ($parsed) {
                $state.failing = [bool]$parsed.failing
                $state.failing_since = [string]$parsed.failing_since
                $state.signature = [string]$parsed.signature
                $state.alerted = [bool]$parsed.alerted
                $state.last_check = [string]$parsed.last_check
                $state.last_alert = [string]$parsed.last_alert
            }
        } catch { }
    }
    return $state
}

function Save-WatchState($state) {
    try {
        Set-Content -LiteralPath $stateFile -Value ($state | ConvertTo-Json -Depth 4) -Encoding UTF8
    } catch { }
}

function ConvertTo-UnixSeconds([string]$value) {
    $parsed = 0
    if ([int]::TryParse($value, [ref]$parsed) -and $parsed -gt 0) { return $parsed }
    if ($value -ne '') {
        try {
            return ([DateTimeOffset]::Parse($value, [Globalization.CultureInfo]::InvariantCulture, [Globalization.DateTimeStyles]::RoundtripKind)).ToUnixTimeSeconds()
        } catch { }
    }
    return 0
}

function Get-FailureSignature([string[]]$codes) {
    $unique = @($codes | Where-Object { $_ -ne '' } | Sort-Object -Unique)
    if ($unique.Count -eq 0) {
        return ''
    }
    return ($unique -join '|')
}

$state = Read-WatchState
$now = [DateTimeOffset]::UtcNow.ToUnixTimeSeconds()

$isFailing = $false
$errorText = ''
$failureCodes = @()
$recordSince = 0
if (Test-Path -LiteralPath $healthFile -PathType Leaf) {
    try {
        $record = Get-Content -LiteralPath $healthFile -Raw -Encoding UTF8 | ConvertFrom-Json
        $tele = $record.telephony
        if ($tele) {
            $hasOk = $tele.PSObject.Properties.Name -contains 'ok'
            if ($hasOk -and (-not [bool]$tele.ok)) {
                $isFailing = $true
                $errorText = [string]$tele.error
                $failureCodes += 'telephony_unavailable'
                $recordSince = ConvertTo-UnixSeconds ([string]$tele.failing_since)
                if ($recordSince -le 0) { $recordSince = ConvertTo-UnixSeconds ([string]$tele.failing_since_ts) }
            }
        }
        if (-not $isFailing) {
            foreach ($issue in @($record.issues)) {
                if ($issue -and ($issue.PSObject.Properties.Name -contains 'code') -and ([string]$issue.code -eq 'telephony')) {
                    $isFailing = $true
                    $errorText = [string]$issue.message
                    $failureCodes += 'telephony_unavailable'
                    break
                }
            }
        }
    } catch { }
}
$errorText = (($errorText -replace '\s+', ' ').Trim())
if ($errorText -eq '') { $errorText = 'AMI/ARI baglanti hatasi' }

if (-not $isFailing) {
    $wasAlerted = [bool]$state.alerted -or (Test-Path -LiteralPath $alertFile)
    if ($wasAlerted) {
        Write-WatchLog 'OK' 'AMI/ARI baglanti hatasi duzeldi.'
        [void](Send-WatchAlert 'recovery' 'Proars CRM santral baglanti izleyicisi TOPARLANDI: AMI/ARI baglanti hatasi duzeldi.')
    } else {
        Write-WatchLog 'OK' 'AMI/ARI baglanti durumu saglikli.'
    }
    Remove-Item -LiteralPath $alertFile -Force -ErrorAction SilentlyContinue
    $state.failing = $false
    $state.failing_since = ''
    $state.signature = ''
    $state.alerted = $false
    $state.last_alert = ''
    $state.last_check = [DateTimeOffset]::UtcNow.ToString('o')
    Save-WatchState $state
    Trim-LogFile $logFile
    exit 0
}

$stateSince = ConvertTo-UnixSeconds ([string]$state.failing_since)
$failingSince = if ($recordSince -gt 0) { $recordSince } elseif ($stateSince -gt 0) { $stateSince } else { $now }
if ($failingSince -gt $now) { $failingSince = $now }
$elapsed = [Math]::Max(0, $now - $failingSince)
if ($failureCodes.Count -eq 0) { $failureCodes += 'telephony_unavailable' }
$signature = Get-FailureSignature $failureCodes
$changed = $state.failing -and ($state.signature -ne $signature)
if ($changed) { $state.alerted = $false }

$state.failing = $true
$state.failing_since = [DateTimeOffset]::FromUnixTimeSeconds($failingSince).ToString('o')
$state.signature = $signature

if ($elapsed -le $threshold) {
    Write-WatchLog 'INFO' "AMI/ARI baglanti hatasi ${elapsed} sn suruyor (esik ${threshold} sn); henuz uyari yok: $errorText"
    $state.last_check = [DateTimeOffset]::UtcNow.ToString('o')
    Save-WatchState $state
    Trim-LogFile $logFile
    exit 0
}

$cleanDetail = "Santral baglanti hatasi ${elapsed} sn'dir suruyor (esik ${threshold} sn): $errorText"
Set-Content -LiteralPath $alertFile -Value "$(Get-Date -Format 'yyyy-MM-dd HH:mm:ss') $cleanDetail" -Encoding UTF8

if (-not $state.alerted) {
    Write-WatchLog 'FAIL' $cleanDetail
    $state.alerted = $true
    $state.last_alert = [DateTimeOffset]::UtcNow.ToString('o')
    [void](Send-WatchAlert 'failure' "Proars CRM santral baglanti izleyicisi BASARISIZ: $cleanDetail")
} else {
    Write-WatchLog 'INFO' "Ayni baglanti hatasi suruyor; uyari tekrarlanmadi: $cleanDetail"
}
$state.last_check = [DateTimeOffset]::UtcNow.ToString('o')
Save-WatchState $state
Trim-LogFile $logFile
exit 1
