# Proars CRM - haftalik geri yukleme tatbikati
# En yeni zip arsivini gecici bir veritabanina yukler, canli ile karsilastirir,
# sonucu loga yazar ve gecici veritabanini siler.
# Kimlik: uygulama kullanicisi (proars_app) - C:\Users\yunemar\.proars\crm-app.cnf
# Log: C:\Users\yunemar\logs\restore_drill.log   Cikis: 0 = gecti, 1 = sorun

$root     = 'C:\Users\yunemar\backups\crm_daily'
$live     = 'proars_crm'
$dumpDb   = 'proars_restore_drill_' + (Get-Date -Format 'yyyyMMdd')
$logFile  = 'C:\Users\yunemar\logs\restore_drill.log'
$mysqlExe = 'C:\xampp\mysql\bin\mysql.exe'
$tarExe   = "$env:SystemRoot\System32\tar.exe"
$credFile = if ($env:PROARS_APP_CNF) { $env:PROARS_APP_CNF } else { 'C:\Users\yunemar\.proars\crm-app.cnf' }
$work     = Join-Path $env:TEMP ('restore_drill_' + (Get-Date -Format 'yyyyMMdd-HHmmss'))

. "$PSScriptRoot\..\common\load-log.ps1"

function Write-Drill($status, $message) { Write-LogEntry $logFile $status $message }

function Stop-Drill($message) {
    Write-Drill 'FAIL' $message
    & msg.exe * /TIME:300 "Proars CRM yedek geri yukleme testi BASARISIZ: $message" 2>$null | Out-Null
    throw 'drill-failed'
}

# Sorgu calistirir.
function Invoke-Sql([string]$sql) {
    $out = & $mysqlExe "--defaults-extra-file=$credFile" -N -e $sql 2>&1
    $text = (@($out) | Where-Object { $_ -ne $null }) -join "`n"
    if ($text -match 'ERROR') { throw "SQL hatasi: $text" }
    return $text
}

$problems = @()
$failed = $false
try {
    if (-not (Test-Path -LiteralPath $credFile)) { Stop-Drill "kimlik dosyasi yok: $credFile" }
    $zip = Get-ChildItem $root -Filter '*.zip' -File | Sort-Object Name -Descending | Select-Object -First 1
    if (-not $zip) { Stop-Drill "arsiv yok: $root" }
    Write-Drill 'INFO' "tatbikat basladi: $($zip.Name)"

    New-Item -ItemType Directory -Path $work -Force | Out-Null
    & $tarExe -xf $zip.FullName -C $work 2>&1 | Out-Null
    if ($LASTEXITCODE -ne 0) { Stop-Drill "arsiv acilamadi: $($zip.Name)" }

    $folder = Join-Path $work $zip.BaseName
    $dump = Get-ChildItem $folder -Filter '*.sql' -File | Where-Object { $_.Name -ne 'views.sql' } | Select-Object -First 1
    if (-not $dump) { Stop-Drill 'arsivde SQL dokumu yok' }
    $views = Join-Path $folder 'views.sql'

    & $mysqlExe "--defaults-extra-file=$credFile" -e "DROP DATABASE IF EXISTS $dumpDb; CREATE DATABASE $dumpDb CHARACTER SET utf8mb4 COLLATE utf8mb4_turkish_ci" 2>&1 | Out-Null
    if ($LASTEXITCODE -ne 0) { Stop-Drill "gecici veritabani acilamadi: $dumpDb" }

    $sw = [Diagnostics.Stopwatch]::StartNew()
    & $mysqlExe "--defaults-extra-file=$credFile" $dumpDb -e "source $($dump.FullName)" 2>&1 | Out-Null
    if ($LASTEXITCODE -ne 0) { Stop-Drill "dokum yuklenemedi: $($dump.Name)" }
    if (Test-Path -LiteralPath $views) {
        & $mysqlExe "--defaults-extra-file=$credFile" $dumpDb -e "source $views" 2>&1 | Out-Null
        if ($LASTEXITCODE -ne 0) { Stop-Drill 'views.sql yuklenemedi' }
    }
    $sw.Stop()

    # Tablo seti ve satir saylari canli ile karsilastirilir.
    $tables = (Invoke-Sql "SELECT DISTINCT table_name FROM information_schema.tables WHERE table_schema IN ('$live', '$dumpDb') AND table_type='BASE TABLE'") -split "`n" | Where-Object { $_ }
    $liveTables = (Invoke-Sql "SELECT table_name FROM information_schema.tables WHERE table_schema='$live' AND table_type='BASE TABLE'") -split "`n" | Where-Object { $_ }
    $restTables = (Invoke-Sql "SELECT table_name FROM information_schema.tables WHERE table_schema='$dumpDb' AND table_type='BASE TABLE'") -split "`n" | Where-Object { $_ }
    $tLive = $liveTables.Count
    $tRest = $restTables.Count
    $rLive = 0
    $rRest = 0
    foreach ($t in $tables) {
        if ($liveTables -notcontains $t -or $restTables -notcontains $t) {
            $problems += "$t tablo " + [int]($restTables -contains $t) + "/" + [int]($liveTables -contains $t)
            continue
        }
        $a = [int](Invoke-Sql "SELECT COUNT(*) FROM $live.$t")
        $b = [int](Invoke-Sql "SELECT COUNT(*) FROM $dumpDb.$t")
        $rLive += $a
        $rRest += $b
        if ($b -ne $a) { $problems += "$t satir $b/$a" }
    }

    # View sayisi esit olmali.
    $vLive = [int](Invoke-Sql "SELECT COUNT(*) FROM information_schema.views WHERE table_schema='$live'")
    $vRest = [int](Invoke-Sql "SELECT COUNT(*) FROM information_schema.views WHERE table_schema='$dumpDb'")
    if ($vRest -ne $vLive) { $problems += "view $vRest/$vLive" }

    $secs = [math]::Round($sw.Elapsed.TotalSeconds, 1)
    $detail = "arsiv=$($zip.Name) sure=${secs}sn tablo=$tRest/$tLive view=$vRest/$vLive satir=$rRest/$rLive"
    if ($problems.Count -eq 0) {
        Write-Drill 'OK' "geri yukleme testi gecti: $detail"
    } else {
        Stop-Drill ("$detail | " + ($problems -join '; '))
    }
} catch {
    if ($_.Exception.Message -ne 'drill-failed') { Write-Drill 'FAIL' "beklenmeyen hata: $($_.Exception.Message)" }
    $failed = $true
} finally {
    # Gecici veritabani ve klasor her durumda silinir.
    & $mysqlExe "--defaults-extra-file=$credFile" -e "DROP DATABASE IF EXISTS $dumpDb" 2>&1 | Out-Null
    Remove-Item $work -Recurse -Force -ErrorAction SilentlyContinue
    Trim-LogFile $logFile
}
if ($problems.Count -eq 0 -and -not $failed) { exit 0 } else { exit 1 }
