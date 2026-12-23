# Proars CRM - gorev bekcisi
# Yedek, saglik ve tatbikat gorevlerinin son sonucunu denetler.
# Sonuc 0 degilse veya gorev beklenen surede calismadiysa uyarir.
# Log: C:\Users\yunemar\logs\task_watchdog.log   Cikis: 0 = temiz, 1 = sorun

param([string[]]$Tasks = @())

$logFile  = 'C:\Users\yunemar\logs\task_watchdog.log'
$alertFile = 'C:\Users\yunemar\logs\task_watchdog_alert.txt'

# name: gorev adi, maxHours: bu sureden eski son calisma sorun sayilir
$watch = @(
    @{ name = 'Proars CRM Gunluk Yedek';                    maxHours = 30 },
    @{ name = 'Proars CRM Saglik Kontrolu';                 maxHours = 192 },
    @{ name = 'Proars CRM Haftalik Geri Yukleme Testi';     maxHours = 192 }
)
# -Tasks verilirse yalniz o adlar denetlenir, sinir 30 saat.
# -File ile cagrilirsa adlar tek metin gelir; virgulden bolunur.
$Tasks = @($Tasks | ForEach-Object { $_ -split ',' } | Where-Object { $_.Trim() } | ForEach-Object { $_.Trim() })
if ($Tasks.Count -gt 0) {
    $watch = @($Tasks | ForEach-Object { @{ name = $_; maxHours = 30 } })
}

$logHelper = Join-Path (Split-Path -Parent $PSScriptRoot) 'common\log.ps1'
if (-not (Test-Path $logHelper)) { Write-Error "Ortak log yardimcisi bulunamadi: $logHelper"; exit 1 }
. $logHelper

function Write-Chk($status, $message) { Write-LogEntry $logFile $status $message }

$problems = @()
foreach ($w in $watch) {
    $task = Get-ScheduledTask -TaskName $w.name -ErrorAction SilentlyContinue
    if (-not $task) { $problems += "gorev yok: $($w.name)"; continue }

    $info = Get-ScheduledTaskInfo -TaskName $w.name
    $code = $info.LastTaskResult
    $last = $info.LastRunTime

    if ($null -eq $last -or $last.Year -lt 2000) {
        $problems += "$($w.name): hic calismadi"
        continue
    }
    if ($code -ne 0) {
        $problems += "$($w.name): sonuc $code ($last)"
    }
    $ageH = [math]::Round(((Get-Date) - $last).TotalHours, 1)
    if ($ageH -gt $w.maxHours) {
        $problems += "$($w.name): son calisma ${ageH} saat once (sinir $($w.maxHours))"
    }
}

# Ikinci yedek konumu sabit C: diskinde mi? Disk arizasina karsi koruma saglamaz.
$offsiteCfg = 'C:\Users\yunemar\.proars\offsite.txt'
$offsiteDir = if ($env:PROARS_OFFSITE_DIR) { $env:PROARS_OFFSITE_DIR }
              elseif (Test-Path -LiteralPath $offsiteCfg) { (Get-Content $offsiteCfg -TotalCount 1).Trim() }
              else { '' }
if (-not $offsiteDir) {
    $problems += 'ikinci yedek konumu tanimli degil (offsite.txt)'
} elseif ($offsiteDir -match '^[Cc]:' -and $offsiteDir -notmatch '\\OneDrive\\') {
    $problems += "ikinci yedek konumu C: uzerinde: $offsiteDir"
}

Write-Chk 'INFO' ('denetlendi: ' + (($watch | ForEach-Object { $_.name }) -join ', '))

if ($problems.Count -eq 0) {
    Write-Chk 'OK' 'tum gorevler saglikli: sonuc 0 ve zamaninda'
    if (Test-Path -LiteralPath $alertFile) { Remove-Item -LiteralPath $alertFile -Force }
    Trim-LogFile $logFile
    exit 0
}

$text = ($problems -join '; ')
Write-Chk 'FAIL' $text
# msg.exe "&" karakterini yutar; pencerede gorunmesi icin "ve" yazilir.
$msgText = $text -replace '&', 've'
& msg.exe * /TIME:300 "Proars CRM gorev uyarisi: $msgText" 2>$null | Out-Null
if ($LASTEXITCODE -ne 0) {
    Set-Content -LiteralPath $alertFile -Value "$(Get-Date -Format 'yyyy-MM-dd HH:mm:ss') $text" -Encoding UTF8
    Write-Chk 'WARN' "masaustu bildirimi gonderilemedi, uyari dosyasi: $alertFile"
}
Trim-LogFile $logFile
exit 1
