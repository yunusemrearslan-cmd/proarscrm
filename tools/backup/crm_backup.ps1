# Proars CRM - gunluk yedek
# Veritabani dokumu + C:/xampp/htdocs/crm dosyalari, gunluk tek zip arsivi.
# Sifre betikte yok; baglanti bilgileri kimlik dosyasindan okunur.
# Arsiv: <root>\yyyyMMdd-HHmmss.zip icinde <stamp>\files ve <stamp>\*.sql
# Basarisiz calismada yarim kalan klasor/arsiv silinir; son $keep arsiv tutulur.

$stamp     = Get-Date -Format 'yyyyMMdd-HHmmss'
$root      = 'C:\Users\yunemar\backups\crm_daily'
$keep      = 14
$srcFiles  = 'C:\xampp\htdocs\crm'
$dumpExe   = 'C:\xampp\mysql\bin\mysqldump.exe'
$mysqlExe  = 'C:\xampp\mysql\bin\mysql.exe'
$tarExe    = "$env:SystemRoot\System32\tar.exe"
$dbName    = 'proars_crm'
$credFile  = if ($env:PROARS_DB_CNF) { $env:PROARS_DB_CNF } else { 'C:\Users\yunemar\.proars\db-backup.cnf' }
$logFile   = 'C:\Users\yunemar\logs\crm_backup.log'
# Ikinci konum (baska disk, USB veya ag paylasimi). C: disinda olmali.
# PROARS_OFFSITE_DIR ortam degiskeni, yoksa config dosyasindaki tek satir okunur.
$offsiteCfg = 'C:\Users\yunemar\.proars\offsite.txt'
$offsiteDir = if ($env:PROARS_OFFSITE_DIR) { $env:PROARS_OFFSITE_DIR }
              elseif (Test-Path $offsiteCfg) { (Get-Content $offsiteCfg -TotalCount 1).Trim() }
              else { '' }

$work   = Join-Path $root '.work'
$stage  = Join-Path $work $stamp
$files  = Join-Path $stage 'files'
$sql    = Join-Path $stage "$stamp`_$dbName.sql"
$viewsSql = Join-Path $stage 'views.sql'
$zip    = Join-Path $root "$stamp.zip"

function Write-Log($status, $message) {
    $line = '{0} [{1}] {2}' -f (Get-Date -Format 'yyyy-MM-dd HH:mm:ss'), $status, $message
    Add-Content -Path $logFile -Value $line -Encoding UTF8
    Write-Output $line
}

function Trim-Log {
    if (-not (Test-Path $logFile)) { return }
    $lines = Get-Content -Path $logFile -Tail 500
    Set-Content -Path $logFile -Value $lines -Encoding UTF8
}

# Baska bir veritabanina geri yuklenebilsin diye DEFINER kaldirilir.
# Aksi halde view/trigger tanimlayan kullanici yeni veritabaninda yetkisiz kalir.
# Latin1 bayt-es-bayt esler; boylece dokumdeki ikili ek dosyalari bozulmaz.
function Strip-Definer($path) {
    $latin1 = [Text.Encoding]::GetEncoding(28591)
    $text = $latin1.GetString([IO.File]::ReadAllBytes($path))
    $text = $text -replace 'DEFINER=`[^`]+`@`[^`]+`', ''
    [IO.File]::WriteAllBytes($path, $latin1.GetBytes($text))
}

# Ikinci konum hatasi yerel arsivi silmez: yerel yedek gecerli kalir.
function FailMirror($message) {
    Write-Log 'FAIL' $message
    Trim-Log
    exit 1
}

function Fail($message) {
    Write-Log 'FAIL' $message
    Remove-Item $stage -Recurse -Force -ErrorAction SilentlyContinue
    Remove-Item $zip -Force -ErrorAction SilentlyContinue
    Trim-Log
    exit 1
}

New-Item -ItemType Directory -Path $root -Force | Out-Null
New-Item -ItemType Directory -Path $stage -Force | Out-Null
Write-Log 'INFO' "Yedek basladi: $zip"

# 1) Veritabani dokumu
if (-not (Test-Path -LiteralPath $credFile)) { Fail "Kimlik dosyasi bulunamadi: $credFile" }

# View'lar ana dokumden cikarilir: sira bagimliligi yuzunden ayri dosyaya yazilirlar.
$viewQuery = "SELECT table_name FROM information_schema.views WHERE table_schema='$dbName' ORDER BY table_name"
$viewNames = @(& $mysqlExe "--defaults-extra-file=$credFile" -N -e $viewQuery | Where-Object { $_ })

$dumpArgs = @(
    "--defaults-extra-file=$credFile",
    '--single-transaction', '--quick', '--routines', '--triggers', '--events',
    '--default-character-set=utf8mb4', '--skip-lock-tables'
)
foreach ($v in $viewNames) { $dumpArgs += "--ignore-table=$dbName.$v" }
$dumpArgs += $dbName

$p = Start-Process -FilePath $dumpExe -ArgumentList $dumpArgs -RedirectStandardOutput $sql `
     -RedirectStandardError (Join-Path $stage 'dump_errors.txt') -NoNewWindow -Wait -PassThru

if ($p.ExitCode -ne 0) {
    $detail = Get-Content (Join-Path $stage 'dump_errors.txt') -Raw -ErrorAction SilentlyContinue
    Fail "mysqldump hata verdi (kod $($p.ExitCode)): $($detail -replace '\s+', ' ')"
}
if (-not (Test-Path $sql) -or (Get-Item $sql).Length -lt 1024) {
    Fail 'Veritabani dokumu bos veya cok kucuk.'
}
Remove-Item (Join-Path $stage 'dump_errors.txt') -ErrorAction SilentlyContinue
Strip-Definer $sql

# 2) Dosya kopyasi
# Acik kalan gunluk/gecici dosyalar kopyayi kilitlemesin diye bu klasorler atlanir.
$rc = Start-Process -FilePath 'robocopy.exe' -ArgumentList @(
    $srcFiles, $files, '/E', '/R:1', '/W:1', '/NFL', '/NDL', '/NJH', '/NJS', '/NP',
    '/XD', "$srcFiles\crm\logs", "$srcFiles\crm\tmp", "$srcFiles\crm\storage\tmp"
) -NoNewWindow -Wait -PassThru
if ($rc.ExitCode -ge 8) { Fail "Dosya kopyasi basarisiz (robocopy kod $($rc.ExitCode))." }

# 3) Gorunumler: bagimlilik sirasi ile ayri dosya (restore: once dokum, sonra views.sql)
if ($viewNames.Count -gt 0) {
    $defs = @{}
    $defQuery = "SELECT table_name, replace(view_definition, char(9), ' ') FROM information_schema.views WHERE table_schema='$dbName'"
    & $mysqlExe "--defaults-extra-file=$credFile" -N -e $defQuery |
        ForEach-Object { $p = $_ -split "`t", 2; if ($p.Count -eq 2) { $defs[$p[0]] = $p[1] } }

    $ordered = @()
    $pending = @($viewNames)
    while ($pending.Count -gt 0) {
        $ready = $pending | Where-Object {
            $name = $_
            -not ($pending | Where-Object { $_ -ne $name -and $defs[$name] -match "\b$([regex]::Escape($_))\b" })
        }
        if (-not $ready) { $ready = $pending }   # dongusel bagimlilik: kalanlari oldugu gibi yaz
        $ordered += $ready
        $pending = $pending | Where-Object { $ready -notcontains $_ }
    }

    $vp = Start-Process -FilePath $dumpExe -ArgumentList (@(
        "--defaults-extra-file=$credFile", '--no-data', '--skip-triggers', '--skip-comments', $dbName
    ) + $ordered) -RedirectStandardOutput $viewsSql `
        -RedirectStandardError (Join-Path $stage 'views_errors.txt') -NoNewWindow -Wait -PassThru
    Remove-Item (Join-Path $stage 'views_errors.txt') -ErrorAction SilentlyContinue
    if ($vp.ExitCode -ne 0 -or -not (Test-Path $viewsSql) -or (Get-Item $viewsSql).Length -lt 100) {
        Fail "Gorunum dosyasi yazilamadi (kod $($vp.ExitCode))."
    }
    Strip-Definer $viewsSql
}

# 4) Ozet dosyasi
$sqlMB = [math]::Round((Get-Item $sql).Length / 1MB, 1)
$fileStats = Get-ChildItem $files -Recurse -File | Measure-Object Length -Sum
$fileMB = [math]::Round($fileStats.Sum / 1MB, 1)
@(
    "Tarih        : $(Get-Date -Format 'yyyy-MM-dd HH:mm:ss')",
    "Veritabani   : $dbName (kimlik dosyasi: $credFile)",
    "Dokum        : $(Split-Path $sql -Leaf) ($sqlMB MB)",
    "Dosyalar     : $srcFiles -> files ($($fileStats.Count) dosya, $fileMB MB)",
    "Gorunumler   : views.sql ($($viewNames.Count) view)",
    "Geri yukleme: arsivi ac; mysql db < dokum.sql ; mysql db < views.sql",
    "Ikinci konum  : $(if ($offsiteDir) { $offsiteDir } else { 'tanimli degil' })",
    "Saklama      : son $keep arsiv (her iki konumda)"
) | Set-Content -Path (Join-Path $stage 'YEDEK_OZET.txt') -Encoding UTF8

# 5) Arsivle ve gecici klasoru sil
$tp = Start-Process -FilePath $tarExe -ArgumentList @('-a', '-c', '-f', $zip, '-C', $work, $stamp) `
      -NoNewWindow -Wait -PassThru
if ($tp.ExitCode -ne 0 -or -not (Test-Path $zip)) { Fail "Arsiv olusturulamadi (tar kod $($tp.ExitCode))." }
$zipMB = [math]::Round((Get-Item $zip).Length / 1MB, 1)
Remove-Item $stage -Recurse -Force -ErrorAction SilentlyContinue

Write-Log 'OK' "Yedek alindi: $stamp.zip ($zipMB MB; DB $sqlMB MB, dosya $fileMB MB / $($fileStats.Count))"

# 6) Ikinci konuma kopyala
if (-not $offsiteDir) {
    Write-Log 'WARN' "Ikinci konum tanimli degil ($offsiteCfg). Kopya atlandi."
} else {
    if ($offsiteDir -match '^[Cc]:') {
        Write-Log 'WARN' "Ikinci konum C: uzerinde: $offsiteDir. Disk arizasina karsi koruma saglamaz."
    }
    if (-not (Test-Path $offsiteDir)) {
        try { New-Item -ItemType Directory -Path $offsiteDir -Force -ErrorAction Stop | Out-Null }
        catch { FailMirror "Ikinci konum acilamadi: $offsiteDir" }
    }
    $copy = Join-Path $offsiteDir "$stamp.zip"
    try { Copy-Item $zip $copy -Force -ErrorAction Stop }
    catch { FailMirror "Ikinci konuma kopyalanamadi: $($_.Exception.Message)" }
    if ((Get-Item $copy).Length -ne (Get-Item $zip).Length) { FailMirror "Kopya boyutu tutmuyor: $copy" }
    Write-Log 'OK' "Ikinci konuma kopyalandi: $copy"

    Get-ChildItem $offsiteDir -Filter '*.zip' -File | Sort-Object Name -Descending | Select-Object -Skip $keep | ForEach-Object {
        Remove-Item $_.FullName -Force -ErrorAction SilentlyContinue
        Write-Log 'INFO' "Ikinci konumdan eski arsiv silindi: $($_.Name)"
    }
}

# 7) Eski arsivleri temizle
Get-ChildItem $root -Filter '*.zip' -File | Sort-Object Name -Descending | Select-Object -Skip $keep | ForEach-Object {
    Remove-Item $_.FullName -Force -ErrorAction SilentlyContinue
    Write-Log 'INFO' "Eski arsiv silindi: $($_.Name)"
}

Trim-Log
exit 0
