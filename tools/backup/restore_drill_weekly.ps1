# Proars CRM - haftalik geri yukleme tatbikati
# En yeni yedek dokumunu gecici bir veritabanina yukler, canli ile karsilastirir,
# sonucu loga yazar ve gecici veritabanini siler.
# Log: <profil>\logs\restore_drill.log   Cikis: 0 = gecti, 1 = sorun

$repoRoot = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
$backupDir = Join-Path $repoRoot 'crm\backup'
$live     = 'proars_crm'
$dumpDb   = 'proars_restore_drill_' + (Get-Date -Format 'yyyyMMdd')
$profileCandidate = Split-Path -Parent (Split-Path -Parent $repoRoot)
$userHome = if ($env:PROARS_USER_HOME) { $env:PROARS_USER_HOME } elseif ($profileCandidate -and (Test-Path -LiteralPath (Join-Path $profileCandidate '.proars'))) { $profileCandidate } elseif ($env:USERPROFILE) { $env:USERPROFILE } else { $HOME }
$logDir   = Join-Path $userHome 'logs'
$logFile  = Join-Path $logDir 'restore_drill.log'
$mysqlExe = if ($env:PROARS_MYSQL_EXE) { $env:PROARS_MYSQL_EXE } else { 'C:\xampp\mysql\bin\mysql.exe' }
$credFile = if ($env:PROARS_APP_CNF) { $env:PROARS_APP_CNF } else { Join-Path $userHome '.proars\crm-app.cnf' }

. "$PSScriptRoot\..\common\log.ps1"

class DrillAbortException extends System.Exception {}

function Write-Drill($status, $message) { Write-LogEntry $logFile $status $message }

# Hata: log ve masaustu uyarisi yazilir; finally temizligi yine calisir.
function Stop-Drill($message) {
    Write-Drill 'FAIL' $message
    & msg.exe * /TIME:300 "Proars CRM yedek geri yukleme testi BASARISIZ: $message" 2>$null | Out-Null
    $script:drillFailed = $true
    throw [DrillAbortException]::new()
}

# Sorgu calistirir.
function Invoke-Sql([string]$sql) {
    $out = & $mysqlExe "--defaults-extra-file=$credFile" -N -e $sql 2>&1
    $text = (@($out) | Where-Object { $_ -ne $null }) -join "`n"
    if ($text -match 'ERROR') { throw "SQL hatasi: $text" }
    return $text
}

$problems = @()
$script:drillFailed = $false
try {
    $dump = Get-ChildItem -LiteralPath $backupDir -Filter 'proars_crm_*.sql' -File |
        Sort-Object LastWriteTime -Descending | Select-Object -First 1
    if (-not $dump) { Stop-Drill "yedek dokumu bulunamadi: $backupDir" }
    Write-Drill 'INFO' "tatbikat basladi: $($dump.Name)"

    & $mysqlExe "--defaults-extra-file=$credFile" -e "DROP DATABASE IF EXISTS $dumpDb; CREATE DATABASE $dumpDb CHARACTER SET utf8mb4 COLLATE utf8mb4_turkish_ci" 2>&1 | Out-Null
    if ($LASTEXITCODE -ne 0) { Stop-Drill "gecici veritabani acilamadi: $dumpDb" }

    $sw = [Diagnostics.Stopwatch]::StartNew()
    & $mysqlExe "--defaults-extra-file=$credFile" $dumpDb -e "source $($dump.FullName)" 2>&1 | Out-Null
    if ($LASTEXITCODE -ne 0) { Stop-Drill "dokum yuklenemedi: $($dump.Name)" }
    $sw.Stop()

    # Tablo seti ve satir saylari canli ile karsilastirilir.
    $liveTables = (Invoke-Sql "SELECT table_name FROM information_schema.tables WHERE table_schema='$live' AND table_type='BASE TABLE'") -split "`n" | Where-Object { $_ }
    $restTables = (Invoke-Sql "SELECT table_name FROM information_schema.tables WHERE table_schema='$dumpDb' AND table_type='BASE TABLE'") -split "`n" | Where-Object { $_ }
    $tables = @($liveTables) + @($restTables) | Sort-Object -Unique
    $rLive = 0
    $rRest = 0
    foreach ($t in $tables) {
        if ($liveTables -notcontains $t -or $restTables -notcontains $t) {
            $problems += "$t tablo " + [int]($restTables -contains $t) + "/" + [int]($liveTables -contains $t)
            continue
        }
        $rLive += [int](Invoke-Sql "SELECT COUNT(*) FROM $live.$t")
        $rRest += [int](Invoke-Sql "SELECT COUNT(*) FROM $dumpDb.$t")
    }
    if ($rRest -le 0) { $problems += 'geri yuklenen veritabaninda satir yok' }

    # View sayisi esit olmali.
    $vLive = [int](Invoke-Sql "SELECT COUNT(*) FROM information_schema.views WHERE table_schema='$live'")
    $vRest = [int](Invoke-Sql "SELECT COUNT(*) FROM information_schema.views WHERE table_schema='$dumpDb'")
    if ($vRest -ne $vLive) { $problems += "view $vRest/$vLive" }

    $secs = [math]::Round($sw.Elapsed.TotalSeconds, 1)
    $detail = "dosya=$($dump.Name) sure=${secs}sn tablo=$($restTables.Count)/$($liveTables.Count) view=$vRest/$vLive satir=$rRest/$rLive"
    if ($problems.Count -eq 0) {
        Write-Drill 'OK' "geri yukleme testi gecti: $detail"
    } else {
        Stop-Drill ("$detail | " + ($problems -join '; '))
    }
} catch {
    if ($_.Exception -is [DrillAbortException]) {
        $script:drillFailed = $true
    } else {
        Write-Drill 'FAIL' "beklenmeyen hata: $($_.Exception.Message)"
        $script:drillFailed = $true
    }
} finally {
    # Gecici veritabani her durumda silinir.
    & $mysqlExe "--defaults-extra-file=$credFile" -e "DROP DATABASE IF EXISTS $dumpDb" 2>&1 | Out-Null
    Trim-LogFile $logFile
}

if ($script:drillFailed) { exit 1 }
exit 0
