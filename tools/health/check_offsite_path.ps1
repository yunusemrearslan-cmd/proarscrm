# Proars CRM - off-PC yedek konum kontrolu
# offsite.txt yoksa veya off-PC yolu C: surucusunde ise uyarir.
# Log: <user profile>\logs\check_offsite_path.log
# Cikis: 0 normal durumda, 1 off-PC yolu C: surucusunde ise

$profile = $env:USERPROFILE
if ($profile) { $profile = $profile.Trim() }
if (-not $profile) {
    $profile = [Environment]::GetFolderPath('UserProfile')
}
$logDir = Join-Path $profile 'logs'
if (-not (Test-Path -LiteralPath $logDir -PathType Container)) {
    New-Item -ItemType Directory -Path $logDir -Force | Out-Null
}
$logFile = Join-Path $logDir 'check_offsite_path.log'

$logHelper = Join-Path (Split-Path -Parent $PSScriptRoot) 'common\log.ps1'
if (-not (Test-Path $logHelper)) { Write-Error "Ortak log yardimcisi bulunamadi: $logHelper"; exit 1 }
. $logHelper

$offsiteCfg = Join-Path $profile '.proars\offsite.txt'

$offsiteDir = ''
if ($env:PROARS_OFFSITE_DIR) {
    $offsiteDir = $env:PROARS_OFFSITE_DIR.Trim()
} elseif (Test-Path -LiteralPath $offsiteCfg -PathType Leaf) {
    try {
        $firstLine = Get-Content -LiteralPath $offsiteCfg -TotalCount 1 -ErrorAction Stop
        if ($null -ne $firstLine) {
            $offsiteDir = [string]$firstLine
            $offsiteDir = $offsiteDir.Trim()
        }
    } catch {
        $offsiteDir = ''
    }
}

if (-not $offsiteDir) {
    Write-LogEntry $logFile 'WARN' 'off-PC yedek konumu tanimli degil (offsite.txt)'
} elseif ($offsiteDir -match '^[Cc]:') {
    Write-LogEntry $logFile 'FAIL' "off-PC yedek konumu C: surucusunde: $offsiteDir"
    exit 1
} else {
    Write-LogEntry $logFile 'OK' "off-PC yedek konumu tanimli: $offsiteDir"
}

Trim-LogFile $logFile
exit 0
