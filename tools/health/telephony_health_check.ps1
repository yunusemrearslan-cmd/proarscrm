# Proars CRM - santral iscisi saglik kontrolu
# telephony_worker.php --health-check calistirir; kilit, veritabani veya AMI/ARI hatasi varsa uyarir.
# Ayni hata surerken masaustu uyarisi yalniz ilk seferde gonderilir; sonraki denemeler log ve
# uyari dosyasini gunceller. Sorun degisince yeni uyari gonderilir. Sorun duzelince
# "TOPARLANDI" bildirimi gonderilir ve uyari dosyasi silinir.
# Sonuc: 0 = saglikli, 1 = sorun var. Log: C:\Users\yunemar\logs\telephony_health.log
# Uyari dosyasi (basarisizlikta her zaman yazilir): C:\Users\yunemar\logs\telephony_health_alert.txt
# Durum dosyasi: C:\Users\yunemar\logs\telephony_health_state.json

$logFile   = if ($env:PROARS_TELEPHONY_HEALTH_LOG) { $env:PROARS_TELEPHONY_HEALTH_LOG } else { 'C:\Users\yunemar\logs\telephony_health.log' }
$alertFile = if ($env:PROARS_TELEPHONY_HEALTH_ALERT) { $env:PROARS_TELEPHONY_HEALTH_ALERT } else { 'C:\Users\yunemar\logs\telephony_health_alert.txt' }
$stateFile = if ($env:PROARS_TELEPHONY_HEALTH_STATE) { $env:PROARS_TELEPHONY_HEALTH_STATE } else { 'C:\Users\yunemar\logs\telephony_health_state.json' }
$noDesktop = ($env:PROARS_TELEPHONY_HEALTH_NO_MSG -eq '1')
$phpExe    = if ($env:PROARS_PHP_EXE) { $env:PROARS_PHP_EXE } else { 'C:\xampp\php\php.exe' }
$worker    = if ($env:PROARS_TELEPHONY_WORKER) { $env:PROARS_TELEPHONY_WORKER } else { 'C:\xampp\htdocs\crm\crm\bin\telephony_worker.php' }
$alertMailer = if ($env:PROARS_TELEPHONY_ALERT_MAILER) { $env:PROARS_TELEPHONY_ALERT_MAILER } else { Join-Path (Split-Path -Parent $worker) 'telephony_health_alert_mail.php' }
$msgExe    = if ($env:PROARS_TELEPHONY_HEALTH_MSG_EXE) { $env:PROARS_TELEPHONY_HEALTH_MSG_EXE } else { 'msg.exe' }

. "$PSScriptRoot\..\common\load-log.ps1"

function Write-Health($status, $message) { Write-LogEntry $logFile $status $message }

function Send-Desktop([string]$text) {
    if ($noDesktop) { return $false }
    if ($env:PROARS_TELEPHONY_HEALTH_FORCE_DESKTOP_FAIL -eq '1') { return $false }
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

function Get-FailureSignature([string]$text) {
    return ($text -replace '(?i)\b\d+(?:[.,]\d+)?\s*(?:milliseconds?|ms|seconds?|secs?|saniye|sn)\b', '<sure>')
}

foreach ($file in @($logFile, $alertFile, $stateFile)) {
    $dir = Split-Path -Parent $file
    if ($dir) { New-Item -ItemType Directory -Path $dir -Force | Out-Null }
}

$state = Read-HealthState
Write-Health 'INFO' 'Santral saglik kontrolu basladi'
try { [Console]::OutputEncoding = [System.Text.Encoding]::UTF8 } catch { }

$problems = @()
if (-not (Test-Path -LiteralPath $phpExe -PathType Leaf)) {
    $problems += "PHP bulunamadi: $phpExe"
}
if (-not (Test-Path -LiteralPath $worker -PathType Leaf)) {
    $problems += "Worker betigi bulunamadi: $worker"
}

if ($problems.Count -eq 0) {
    $lines = @(& $phpExe $worker --health-check 2>&1 | ForEach-Object { $_.ToString() })
    $exitCode = $LASTEXITCODE
    if ($exitCode -ne 0) {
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
    }
}

if ($problems.Count -eq 0) {
    Write-Health 'OK' 'Kilit, veritabani ve AMI/ARI saglikli'
    if ($state.failing) {
        $recovered = Send-Desktop 'Proars CRM santral saglik kontrolu TOPARLANDI: Kilit, veritabani ve AMI/ARI saglikli.'
        if ($noDesktop) {
            Write-Health 'INFO' 'Toparlanma bildirimi (masaustu kapali): sorun duzeldi.'
        } elseif ($recovered) {
            Write-Health 'INFO' 'Toparlanma masaustu bildirimi gonderildi.'
        } else {
            $mailed = Send-AlertEmail 'recovery' 'Proars CRM santral saglik kontrolu TOPARLANDI: Kilit, veritabani ve AMI/ARI saglikli.'
            if ($mailed) {
                Write-Health 'WARN' 'Toparlanma masaustu bildirimi gonderilemedi; e-posta kuyruguna eklendi.'
            } else {
                Write-Health 'WARN' 'Toparlanma masaustu bildirimi gonderilemedi; e-posta kuyruguna da eklenemedi.'
            }
        }
    }
    Remove-Item -LiteralPath $alertFile -Force -ErrorAction SilentlyContinue
    $state.failing = $false
    $state.signature = ''
    $state.last_alert = ''
    $state.last_check = (Get-Date).ToString('o')
    Save-HealthState $state
    Trim-LogFile $logFile
    exit 0
}

$detail = 'Santral saglik kontrolu basarisiz: ' + ($problems -join '; ')
$cleanDetail = ($detail -replace '\s+', ' ').Trim()
$signatureDetail = Get-FailureSignature $cleanDetail
Set-Content -LiteralPath $alertFile -Value "$(Get-Date -Format 'yyyy-MM-dd HH:mm:ss') $cleanDetail" -Encoding UTF8

$sameFailure = $state.failing -and ($state.signature -eq $signatureDetail)
if ($sameFailure) {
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
        $sent = Send-Desktop "Proars CRM santral saglik kontrolu HATIRLATMA (24 saattir suruyor): $cleanDetail"
        if ($noDesktop) {
            Write-Health 'INFO' "Masaustu hatirlatma bildirimi kapali; uyari dosyasi: $alertFile"
        } elseif ($sent) {
            Write-Health 'INFO' "Masaustu hatirlatma penceresi gonderildi; uyari dosyasi: $alertFile"
        } else {
            $mailed = Send-AlertEmail 'reminder' "Proars CRM santral saglik kontrolu HATIRLATMA (24 saattir suruyor): $cleanDetail"
            if ($mailed) {
                Write-Health 'WARN' "Masaustu hatirlatma bildirimi gonderilemedi; e-posta kuyruguna eklendi; uyari dosyasi: $alertFile"
            } else {
                Write-Health 'WARN' "Masaustu hatirlatma bildirimi gonderilemedi; e-posta kuyruguna da eklenemedi; uyari dosyasi: $alertFile"
            }
        }
    } else {
        Write-Health 'INFO' "Ayni hata suruyor; masaustu uyarisi tekrar gonderilmedi: $cleanDetail"
    }
} else {
    Write-Health 'FAIL' $cleanDetail
    $state.failing = $true
    $state.signature = $signatureDetail
    $state.last_alert = (Get-Date).ToString('o')
    $sent = Send-Desktop "Proars CRM santral saglik kontrolu BASARISIZ: $cleanDetail"
    if ($noDesktop) {
        Write-Health 'INFO' "Masaustu bildirimi kapali; uyari dosyasi: $alertFile"
    } elseif ($sent) {
        Write-Health 'INFO' "Masaustu uyari penceresi gonderildi; uyari dosyasi: $alertFile"
    } else {
        $mailed = Send-AlertEmail 'failure' "Proars CRM santral saglik kontrolu BASARISIZ: $cleanDetail"
        if ($mailed) {
            Write-Health 'WARN' "Masaustu bildirimi gonderilemedi; e-posta kuyruguna eklendi; uyari dosyasi: $alertFile"
        } else {
            Write-Health 'WARN' "Masaustu bildirimi gonderilemedi; e-posta kuyruguna da eklenemedi; uyari dosyasi: $alertFile"
        }
    }
}
$state.last_check = (Get-Date).ToString('o')
Save-HealthState $state
Trim-LogFile $logFile
exit 1
