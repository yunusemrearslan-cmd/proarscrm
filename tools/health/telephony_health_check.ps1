# Proars CRM - santral iscisi saglik kontrolu
# telephony_worker.php --health-check calistirir; kilit, veritabani veya AMI/ARI hatasi varsa uyarir.
# Sorun surerken masaustu uyarisi yalniz ilk hatada gonderilir; sonraki denemeler log ve
# uyari dosyasini gunceller. Sorun duzelince "TOPARLANDI" bildirimi gonderilir, uyari dosyasi
# silinir ve sonraki hata yeniden masaustu uyarisi gonderir.
# Sonuc: 0 = saglikli, 1 = sorun var. Log: C:\Users\yunemar\logs\telephony_health.log
# Uyari dosyasi (basarisizlikta her zaman yazilir): C:\Users\yunemar\logs\telephony_health_alert.txt
# Durum dosyasi: C:\Users\yunemar\logs\telephony_health_state.json

$logFile   = if ($env:PROARS_TELEPHONY_HEALTH_LOG) { $env:PROARS_TELEPHONY_HEALTH_LOG } else { 'C:\Users\yunemar\logs\telephony_health.log' }
$alertFile = if ($env:PROARS_TELEPHONY_HEALTH_ALERT) { $env:PROARS_TELEPHONY_HEALTH_ALERT } else { 'C:\Users\yunemar\logs\telephony_health_alert.txt' }
$stateFile = if ($env:PROARS_TELEPHONY_HEALTH_STATE) { $env:PROARS_TELEPHONY_HEALTH_STATE } else { 'C:\Users\yunemar\logs\telephony_health_state.json' }
$noDesktop = ($env:PROARS_TELEPHONY_HEALTH_NO_MSG -eq '1')
$phpExe    = if ($env:PROARS_PHP_EXE) { $env:PROARS_PHP_EXE } else { 'C:\xampp\php\php.exe' }
$worker    = if ($env:PROARS_TELEPHONY_WORKER) { $env:PROARS_TELEPHONY_WORKER } else { 'C:\xampp\htdocs\crm\crm\bin\telephony_worker.php' }

$logHelper = Join-Path (Split-Path -Parent $PSScriptRoot) 'common\log.ps1'
if (-not (Test-Path -LiteralPath $logHelper)) { Write-Error "Ortak log yardimcisi bulunamadi: $logHelper"; exit 1 }
. $logHelper

function Write-Health($status, $message) { Write-LogEntry $logFile $status $message }

function Send-Desktop([string]$text) {
    if ($noDesktop) { return $false }
    $line = ($text -replace '\s+', ' ').Trim()
    if ($line.Length -gt 240) { $line = $line.Substring(0, 240) }
    & msg.exe * /TIME:300 $line 2>$null | Out-Null
    return ($LASTEXITCODE -eq 0)
}

function Read-HealthState {
    $state = @{ failing = $false; signature = ''; since = ''; last_check = ''; last_alert = '' }
    if (Test-Path -LiteralPath $stateFile) {
        try {
            $parsed = Get-Content -LiteralPath $stateFile -Raw -Encoding UTF8 | ConvertFrom-Json
            if ($parsed) {
                $state.failing = [bool]$parsed.failing
                $state.signature = [string]$parsed.signature
                $state.since = [string]$parsed.since
                $state.last_check = [string]$parsed.last_check
                $state.last_alert = [string]$parsed.last_alert
            }
        } catch { }
    }
    return $state
}

function Save-HealthState($state) {
    $dir = Split-Path -Parent $stateFile
    if ($dir -and -not (Test-Path -LiteralPath $dir)) { New-Item -ItemType Directory -Path $dir -Force | Out-Null }
    try {
        $state | ConvertTo-Json -Compress | Set-Content -LiteralPath $stateFile -Encoding UTF8
    } catch { }
}

foreach ($file in @($logFile, $alertFile, $stateFile)) {
    $dir = Split-Path -Parent $file
    if ($dir) { New-Item -ItemType Directory -Path $dir -Force | Out-Null }
}

$state = Read-HealthState
Write-Health 'INFO' 'Santral saglik kontrolu basladi'
try { [Console]::OutputEncoding = [System.Text.Encoding]::UTF8 } catch { }

$problems = @()
$healthy = $false
if (-not (Test-Path -LiteralPath $phpExe -PathType Leaf)) {
    $problems += "PHP bulunamadi: $phpExe"
}
if (-not (Test-Path -LiteralPath $worker -PathType Leaf)) {
    $problems += "Worker betigi bulunamadi: $worker"
}

if ($problems.Count -eq 0) {
    $lines = @(& $phpExe $worker --health-check 2>&1 | ForEach-Object { $_.ToString() })
    $exitCode = $LASTEXITCODE
    if ($exitCode -eq 0) {
        $healthy = $true
    } else {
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

if ($healthy) {
    Write-Health 'OK' 'Kilit, veritabani ve AMI/ARI saglikli'
    if ($state.failing) {
        $recovered = Send-Desktop 'Proars CRM santral saglik kontrolu TOPARLANDI: Kilit, veritabani ve AMI/ARI saglikli.'
        if ($noDesktop) {
            Write-Health 'INFO' 'Toparlanma bildirimi (masaustu kapali): sorun duzeldi.'
        } elseif ($recovered) {
            Write-Health 'INFO' 'Toparlanma masaustu bildirimi gonderildi.'
        } else {
            Write-Health 'WARN' 'Toparlanma masaustu bildirimi gonderilemedi.'
        }
    }
    if (Test-Path -LiteralPath $alertFile) { Remove-Item -LiteralPath $alertFile -Force }
    $state.failing = $false
    $state.signature = ''
    $state.since = ''
    $state.last_check = (Get-Date).ToString('o')
    Save-HealthState $state
    Trim-LogFile $logFile
    exit 0
}

$detail = 'Santral saglik kontrolu basarisiz: ' + ($problems -join '; ')
$cleanDetail = ($detail -replace '\s+', ' ').Trim()
Set-Content -LiteralPath $alertFile -Value "$(Get-Date -Format 'yyyy-MM-dd HH:mm:ss') $cleanDetail" -Encoding UTF8

if ($state.failing) {
    if ($state.signature -eq $cleanDetail) {
        Write-Health 'INFO' "Ayni hata suruyor; masaustu uyarisi tekrar gonderilmedi: $cleanDetail"
    } else {
        Write-Health 'INFO' "Hata suruyor; masaustu uyarisi tekrar gonderilmedi: $cleanDetail"
        $state.signature = $cleanDetail
    }
} else {
    Write-Health 'FAIL' $cleanDetail
    $state.since = (Get-Date).ToString('o')
    $state.failing = $true
    $state.signature = $cleanDetail
    $state.last_alert = (Get-Date).ToString('o')
    $sent = Send-Desktop "Proars CRM santral saglik kontrolu BASARISIZ: $cleanDetail"
    if ($noDesktop) {
        Write-Health 'INFO' "Masaustu bildirimi kapali; uyari dosyasi: $alertFile"
    } elseif ($sent) {
        Write-Health 'INFO' "Masaustu uyari penceresi gonderildi; uyari dosyasi: $alertFile"
    } else {
        Write-Health 'WARN' "Masaustu bildirimi gonderilemedi; uyari dosyasi: $alertFile"
    }
}
$state.last_check = (Get-Date).ToString('o')
Save-HealthState $state
Trim-LogFile $logFile
exit 1
