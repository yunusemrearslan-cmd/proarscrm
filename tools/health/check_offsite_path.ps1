# Proars CRM - off-PC yedek konum kontrolü
# offsite.txt yoksa veya yol C: diskindeyse FAIL döner.
# Log: PROARS_OFFSITE_LOG veya C:\Users\yunemar\logs\check_offsite_path.log
# Çıkış: 0 yol geçerliyse, 1 yol yoksa veya C: üzerindeyse

$logFile = if ($env:PROARS_OFFSITE_LOG) { $env:PROARS_OFFSITE_LOG } else { 'C:\Users\yunemar\logs\check_offsite_path.log' }

$logHelper = Join-Path (Split-Path -Parent $PSScriptRoot) 'common\log.ps1'
if (-not (Test-Path $logHelper)) { Write-Error "Ortak log yardimcisi bulunamadi: $logHelper"; exit 1 }
. $logHelper

if ($env:PROARS_OFFSITE_CONFIG) {
    $offsiteCfg = $env:PROARS_OFFSITE_CONFIG
} else {
    $homeDir = if ($env:PROARS_USER_HOME) { $env:PROARS_USER_HOME } elseif ($env:USERPROFILE) { $env:USERPROFILE } else { $HOME }
    $offsiteCfg = Join-Path ([string]$homeDir) '.proars\offsite.txt'
}
$offsiteDir = ([string]$env:PROARS_OFFSITE_DIR).Trim()
if (-not $offsiteDir -and (Test-Path -LiteralPath $offsiteCfg -PathType Leaf)) {
    $offsiteDir = ([string](Get-Content -LiteralPath $offsiteCfg -TotalCount 1 -ErrorAction SilentlyContinue)).Trim()
}

$exitCode = 0
if (-not $offsiteDir) {
    Write-LogEntry $logFile 'FAIL' 'off-PC konumu tanimli degil (offsite.txt)'
    $exitCode = 1
} elseif ($offsiteDir -match '^[Cc]:') {
    Write-LogEntry $logFile 'FAIL' "off-PC konumu C: uzerinde: $offsiteDir"
    $exitCode = 1
} else {
    Write-LogEntry $logFile 'OK' "off-PC konumu tanimli: $offsiteDir"
}

Trim-LogFile $logFile
exit $exitCode
