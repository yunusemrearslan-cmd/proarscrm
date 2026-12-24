# Proars CRM - offsite yedek konum kontrolü
# offsite.txt yoksa veya yalniz C: diskinde uzerindeyse uyarir.
# Log: C:\Users\yunemar\logs\check_offsite_path.log
# Cikis: 0 her zaman (uyari kayitildi, gorev basarisiz olmayabilir)

$logFile  = 'C:\Users\yunemar\logs\check_offsite_path.log'

$logHelper = Join-Path (Split-Path -Parent $PSScriptRoot) 'common\log.ps1'
if (-not (Test-Path $logHelper)) { Write-Error "Ortak log yardimcisi bulunamadi: $logHelper"; exit 1 }
. $logHelper

function Write-Chk($status, $message) { Write-LogEntry $logFile $status $message }

$offsiteCfg = 'C:\Users\yunemar\.proars\offsite.txt'
$offsiteDir = if ($env:PROARS_OFFSITE_DIR) { $env:PROARS_OFFSITE_DIR }
              elseif (Test-Path -LiteralPath $offsiteCfg) { (Get-Content $offsiteCfg -TotalCount 1).Trim() }
              else { '' }

if (-not $offsiteDir) {
    Write-Chk 'WARN' 'ikinci yedek konumu tanimli degil (offsite.txt)'
} elseif ($offsiteDir -match '^[Cc]:' -and $offsiteDir -notmatch '\\OneDrive\\') {
    Write-Chk 'WARN' "ikinci yedek konumu C: uzerinde: $offsiteDir"
} else {
    Write-Chk 'OK' "ikinci yedek konumu tanimli: $offsiteDir"
}

Trim-LogFile $logFile
exit 0
