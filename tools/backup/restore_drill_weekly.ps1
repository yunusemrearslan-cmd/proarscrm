# Proars CRM - haftalik sifreli off-PC yedekten geri yukleme tatbikati
# bin/restore_drill.php calistirir: off-PC sifreli DB dokumu ve dosya arsivini cozer,
# gecici bir veritabanina ve gecici bir klasore geri yukler, dogrular ve temizler.
# Hata: PHP is durumunu kaydeder ve yoneticilere uyari e-postasi gonderir;
# bu betik loglar, masaustu uyarisi verir ve 1 ile cikar.
# Log: <profil>\logs\restore_drill.log   Cikis: 0 = gecti, 1 = sorun

$repoRoot = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
$profileCandidate = Split-Path -Parent (Split-Path -Parent $repoRoot)
$visibleUserProfile = (Test-Path -LiteralPath $profileCandidate -PathType Container) -and (
    (Test-Path -LiteralPath (Join-Path $profileCandidate '.proars')) -or
    ((Split-Path -Leaf (Split-Path -Parent $profileCandidate)) -ieq 'Users')
)
$userHome = if ($env:PROARS_USER_HOME) { $env:PROARS_USER_HOME } elseif ($visibleUserProfile) { $profileCandidate } elseif ($env:USERPROFILE) { $env:USERPROFILE } else { $HOME }
$logDir = if ($env:PROARS_LOG_DIR) { $env:PROARS_LOG_DIR } else { Join-Path $userHome 'logs' }
$logFile = Join-Path $logDir 'restore_drill.log'
$drillScript = if ($env:PROARS_RESTORE_DRILL_SCRIPT) { $env:PROARS_RESTORE_DRILL_SCRIPT } else { Join-Path $repoRoot 'bin\restore_drill.php' }
$phpExe = if ($env:PROARS_PHP_EXE) { $env:PROARS_PHP_EXE } elseif (Test-Path -LiteralPath 'C:\tools\php83\php.exe' -PathType Leaf) { 'C:\tools\php83\php.exe' } else { 'php' }
$noDesktop = ($env:PROARS_WATCHDOG_NO_MSG -eq '1') -or ($env:OS -ne 'Windows_NT')

. "$PSScriptRoot\..\common\log.ps1"

New-Item -ItemType Directory -Path $logDir -Force | Out-Null

if (-not (Test-Path -LiteralPath $drillScript -PathType Leaf)) {
    $exitCode = 1
    $text = "geri yukleme betigi bulunamadi: $drillScript"
} else {
    $output = & $phpExe $drillScript 2>&1
    $exitCode = $LASTEXITCODE
    $text = ($output -join "`n").Trim()
    if ($exitCode -ne 0 -and $text -eq '') {
        $text = "cikis kodu $exitCode"
    }
}

$ok = ($exitCode -eq 0)
if ($ok) {
    Write-LogEntry $logFile 'OK' ("geri yukleme testi gecti: " + $text)
} else {
    Write-LogEntry $logFile 'FAIL' ("geri yukleme testi BASARISIZ: " + $text)
    if (-not $noDesktop) {
        $msgText = ($text -replace '&', 've') -replace "\r|\n", ' '
        if ($msgText.Length -gt 240) { $msgText = $msgText.Substring(0, 240) }
        & msg.exe * /TIME:300 "Proars CRM yedek geri yukleme testi BASARISIZ: $msgText" 2>$null | Out-Null
    }
}
Trim-LogFile $logFile
if ($ok) { exit 0 }
exit 1
