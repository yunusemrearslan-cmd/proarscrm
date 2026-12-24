# Proars CRM - gorev bekcisi
# Yedek, saglik ve tatbikat gorevlerinin son sonucunu denetler.
# Sonuc 0 degilse veya gorev beklenen surede calismadiysa uyarir.
# Log: C:\Users\yunemar\logs\task_watchdog.log   Cikis: 0 = temiz, 1 = sorun

$logFile  = 'C:\Users\yunemar\logs\task_watchdog.log'
$alertFile = 'C:\Users\yunemar\logs\task_watchdog_alert.txt'

# name: gorev adi, maxHours: bu sureden eski son calisma sorun sayilir
$watch = @(
    @{ name = 'Proars CRM Gunluk Yedek';                    maxHours = 30 },
    @{ name = 'Proars CRM Saglik Kontrolu';                 maxHours = 192 },
    @{ name = 'Proars CRM Haftalik Geri Yukleme Testi';     maxHours = 192 },
    # Santral saglik gorevi PBX kesintisinde 1 dondurur; sonucu degil, calisma zamanini denetle.
    @{ name = 'Proars CRM Santral Saglik Kontrolu';         maxHours = 1; ignoreResult = $true }
)

$logHelper = Join-Path (Split-Path -Parent $PSScriptRoot) 'common\log.ps1'
if (-not (Test-Path $logHelper)) { Write-Error "Ortak log yardimcisi bulunamadi: $logHelper"; exit 1 }
. $logHelper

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
    if (-not $w.ignoreResult -and $code -ne 0) {
        $problems += "$($w.name): sonuc $code ($last)"
    }
    $ageH = [math]::Round(((Get-Date) - $last).TotalHours, 1)
    if ($ageH -gt $w.maxHours) {
        $problems += "$($w.name): son calisma ${ageH} saat once (sinir $($w.maxHours))"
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
# msg.exe "&" karakterini yutar; pencerede gorunmesi icin "ve" yazilir.
$msgText = $text -replace '&', 've'
& msg.exe * /TIME:300 "Proars CRM gorev uyarisi: $msgText" 2>$null | Out-Null
if ($LASTEXITCODE -ne 0) {
    Set-Content -LiteralPath $alertFile -Value "$(Get-Date -Format 'yyyy-MM-dd HH:mm:ss') $text" -Encoding UTF8
}
Trim-LogFile $logFile
exit 1
