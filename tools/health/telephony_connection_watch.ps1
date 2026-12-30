# Proars CRM - santral baglanti hatasi izleyicisi
# telephony_worker_health.json icindeki telephony.ok=false durumunu duzenli izler.
# Hata esikten (varsayilan 60 sn) uzun surerse e-posta kuyruguna ve istege bagli
# masaustu bildirimine uyari ekler. Hata duzelince TOPARLANDI bildirimi gonderir.
# Sonuc: 0 = uyari yok / saglikli, 1 = esik asildi.
# Log: PROARS_LOG_DIR (varsayilan: kullanici profilindeki logs klasoru)

$repoRoot  = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
$crmDir    = Join-Path $repoRoot 'crm'
$profileCandidate = Split-Path -Parent (Split-Path -Parent $repoRoot)
$visibleUserProfile = (Test-Path -LiteralPath $profileCandidate -PathType Container) -and (
    (Test-Path -LiteralPath (Join-Path $profileCandidate '.proars')) -or
    ((Split-Path -Leaf (Split-Path -Parent $profileCandidate)) -ieq 'Users')
)
$userHome  = if ($env:PROARS_USER_HOME) { $env:PROARS_USER_HOME } elseif ($visibleUserProfile) { $profileCandidate } elseif ($HOME) { $HOME } else { [Environment]::GetFolderPath('UserProfile') }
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

function Send-WatchAlert([string]$kind, [string]$text) {
    $alert = Send-TelephonyAlert -Kind $kind -Text $text -NoDesktop $noDesktop -MsgExe $msgExe -PhpExe $phpExe -MailerScript $alertMailer
    Write-WatchLog $alert.Level $alert.Message
    return $alert.Mailed
}

function Read-WatchState {
    $state = @{ failing = $false; failing_since = ''; alerted = $false; last_check = ''; last_alert = '' }
    if (Test-Path -LiteralPath $stateFile) {
        try {
            $parsed = Get-Content -LiteralPath $stateFile -Raw -Encoding UTF8 | ConvertFrom-Json
            if ($parsed) {
                $state.failing = [bool]$parsed.failing
                $state.failing_since = [string]$parsed.failing_since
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
        Write-AtomicTextFile -Path $stateFile -Text ($state | ConvertTo-Json -Depth 4)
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

$lock = Enter-FileLock -Path $stateFile -TimeoutMs 10000
if (-not $lock.Acquired) {
    Write-WatchLog 'INFO' 'Baska bir santral baglanti izleyicisi calisiyor; bu calisma atlandi.'
    exit 0
}
try {
$state = Read-WatchState
$now = [DateTimeOffset]::UtcNow.ToUnixTimeSeconds()

$isFailing = $false
$errorText = ''
if (Test-Path -LiteralPath $healthFile -PathType Leaf) {
    try {
        $record = Get-Content -LiteralPath $healthFile -Raw -Encoding UTF8 | ConvertFrom-Json
        $tele = $record.telephony
        if ($tele) {
            $hasOk = $tele.PSObject.Properties.Name -contains 'ok'
            if ($hasOk -and (-not [bool]$tele.ok)) {
                $isFailing = $true
                $errorText = [string]$tele.error
            }
        }
        if (-not $isFailing) {
            foreach ($issue in @($record.issues)) {
                if ($issue -and ($issue.PSObject.Properties.Name -contains 'code') -and ([string]$issue.code -eq 'telephony')) {
                    $isFailing = $true
                    $errorText = [string]$issue.message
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
    $state.alerted = $false
    $state.last_alert = ''
    $state.last_check = [DateTimeOffset]::UtcNow.ToString('o')
    Save-WatchState $state
    Trim-LogFile $logFile
    exit 0
}

$stateSince = ConvertTo-UnixSeconds ([string]$state.failing_since)
$failingSince = if ($stateSince -gt 0) { $stateSince } else { $now }
if ($failingSince -gt $now) { $failingSince = $now }
$elapsed = [Math]::Max(0, $now - $failingSince)
$state.failing = $true
$state.failing_since = [DateTimeOffset]::FromUnixTimeSeconds($failingSince).ToString('o')

if ($elapsed -le $threshold) {
    Write-WatchLog 'INFO' "AMI/ARI baglanti hatasi ${elapsed} sn suruyor (esik ${threshold} sn); henuz uyari yok: $errorText"
    $state.last_check = [DateTimeOffset]::UtcNow.ToString('o')
    Save-WatchState $state
    Trim-LogFile $logFile
    exit 0
}

$cleanDetail = "Santral baglanti hatasi ${elapsed} sn'dir suruyor (esik ${threshold} sn): $errorText"
Write-AtomicTextFile -Path $alertFile -Text "$(Get-Date -Format 'yyyy-MM-dd HH:mm:ss') $cleanDetail"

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
} finally {
    Exit-FileLock $lock
}
