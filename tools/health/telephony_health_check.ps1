# Proars CRM - santral iscisi saglik kontrolu
# telephony_worker.php --health-check calistirir; kilit, veritabani veya AMI/ARI hatasi varsa uyarir.
# Sonuc: 0 = saglikli, 1 = sorun var. Log: C:\Users\yunemar\logs\telephony_health.log
# Uyari dosyasi (basarisizlikta her zaman yazilir): C:\Users\yunemar\logs\telephony_health_alert.txt

$logFile   = 'C:\Users\yunemar\logs\telephony_health.log'
$alertFile = 'C:\Users\yunemar\logs\telephony_health_alert.txt'
$phpExe    = if ($env:PROARS_PHP_EXE) { $env:PROARS_PHP_EXE } else { 'C:\xampp\php\php.exe' }
$worker    = if ($env:PROARS_TELEPHONY_WORKER) { $env:PROARS_TELEPHONY_WORKER } else { 'C:\xampp\htdocs\crm\crm\bin\telephony_worker.php' }

$logHelper = Join-Path (Split-Path -Parent $PSScriptRoot) 'common\log.ps1'
if (-not (Test-Path -LiteralPath $logHelper)) { Write-Error "Ortak log yardimcisi bulunamadi: $logHelper"; exit 1 }
. $logHelper

function Write-Health($status, $message) { Write-LogEntry $logFile $status $message }

function Send-Alert([string]$text) {
    $clean = ($text -replace '\s+', ' ').Trim()
    Set-Content -LiteralPath $alertFile -Value "$(Get-Date -Format 'yyyy-MM-dd HH:mm:ss') $clean" -Encoding UTF8
    $line = if ($clean.Length -gt 240) { $clean.Substring(0, 240) } else { $clean }
    & msg.exe * /TIME:300 "Proars CRM santral saglik kontrolu BASARISIZ: $line" 2>$null | Out-Null
    return ($LASTEXITCODE -eq 0)
}

New-Item -ItemType Directory -Path (Split-Path $logFile) -Force | Out-Null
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
    if (Test-Path -LiteralPath $alertFile) { Remove-Item -LiteralPath $alertFile -Force }
    Trim-LogFile $logFile
    exit 0
}

$detail = 'Santral saglik kontrolu basarisiz: ' + ($problems -join '; ')
Write-Health 'FAIL' $detail
if (Send-Alert $detail) {
    Write-Health 'INFO' "Masaustu uyari penceresi gonderildi; uyari dosyasi: $alertFile"
} else {
    Write-Health 'WARN' "Masaustu bildirimi gonderilemedi; uyari dosyasi: $alertFile"
}
Trim-LogFile $logFile
exit 1
