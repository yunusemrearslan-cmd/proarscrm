# Proars CRM - acilis saglik kontrolu
# Apache ve MySQL servislerini, CRM veritabani sorgusunu ve CRM yanitini kontrol eder.
# Servis kapaliysa baslatir ve 45 saniye bekler.
# Sonuc: 0 = her sey calisiyor, 1 = sorun var. Log: logs\crm_health.log

$services = @('MySQLXampp', 'Apache2.4')
$url      = 'http://127.0.0.1:8080/crm/'
$logFile  = 'C:\Users\yunemar\logs\crm_health.log'
$mysqlExe = 'C:\xampp\mysql\bin\mysql.exe'
$phpExe   = 'C:\xampp\php\php.exe'
$dbName   = 'proars_crm'
# Uygulamanin kendi veritabani kullanicisi (proars_app) bu dosyadan okunur.
$credFile = if ($env:PROARS_APP_CNF) { $env:PROARS_APP_CNF } else { 'C:\Users\yunemar\.proars\crm-app.cnf' }
$alertFile = 'C:\Users\yunemar\logs\crm_health_alert.txt'

$logHelper = Join-Path $PSScriptRoot '..\common\log.ps1'
if (-not (Test-Path -LiteralPath $logHelper)) {
    Write-Error "Ortak log yardimcisi bulunamadi: $logHelper | Bu betik tools/common/log.ps1 dosyasi olmadan calismaz. Depoyu eksiksiz kopyalayin."
    exit 1
}
. $logHelper

function Write-Health($status, $message) { Write-LogEntry $logFile $status $message }

# Servis calismiyorsa baslatir ve hazir olmasini bekler. Sorun varsa metin dondurur.
function Ensure-Service($name) {
    $svc = Get-Service -Name $name -ErrorAction SilentlyContinue
    if (-not $svc) { return "servis yok: $name" }
    if ($svc.Status -eq 'Running') { return $null }

    Write-Health 'WARN' "$name calismiyor, baslatiliyor" | Out-Null
    Start-Service -Name $name -ErrorAction SilentlyContinue
    try { $svc.WaitForStatus('Running', '00:00:45') }
    catch { return "$name baslamadi" }
    return $null
}

# Portun acik olmasi yetmez: uygulama kullanicisiyla gercek sorgu atar.
# Basariliysa "<kullanici sayisi> <db kullanicisi>", degilse $null.
function Test-Db {
    if (-not (Test-Path -LiteralPath $credFile)) { return $null }
    $sql = "SELECT CONCAT(COUNT(*), ' ', CURRENT_USER()) FROM $dbName.users"
    $out = & $mysqlExe "--defaults-extra-file=$credFile" -N -e $sql 2>$null
    if ($LASTEXITCODE -ne 0) { return $null }
    $text = (($out | Select-Object -First 1) -as [string]).Trim()
    if ($text -match '^[1-9][0-9]*\s') { return $text }
    return $null
}

# PHP curl uzantisi yuklu mu? Eksikse dis servis cagrilari sessizce bozulur.
function Test-PhpCurl {
    if (-not (Test-Path -LiteralPath $phpExe)) { return $false }
    $modules = & $phpExe -m 2>$null
    return ($LASTEXITCODE -eq 0) -and ($modules -contains 'curl')
}

# Hata gorunur olsun: masaustune uyari penceresi gonder.
# msg.exe calismazsa uyari dosyasi birakilir.
function Send-Alert([string]$text) {
    $line = ($text -replace '\s+', ' ')
    if ($line.Length -gt 240) { $line = $line.Substring(0, 240) }
    & msg.exe * /TIME:300 "Proars CRM saglik kontrolu BASARISIZ: $line" 2>$null | Out-Null
    if ($LASTEXITCODE -eq 0) { return $true }
    Set-Content -LiteralPath $alertFile -Value "$(Get-Date -Format 'yyyy-MM-dd HH:mm:ss') $line" -Encoding UTF8
    return $false
}

function Test-Crm {
    try {
        $r = Invoke-WebRequest -Uri $url -UseBasicParsing -TimeoutSec 10
        return ($r.StatusCode -eq 200)
    } catch { return $false }
}

New-Item -ItemType Directory -Path (Split-Path $logFile) -Force | Out-Null
Write-Health 'INFO' 'Saglik kontrolu basladi'

$problems = @()
foreach ($name in $services) {
    $msg = Ensure-Service $name
    if ($msg) { $problems += $msg }
}

# Servis yeni basladiysa MySQL birkac saniye baglanti kabul etmez: kisa sure dene.
$dbUsers = $null
for ($i = 0; $i -lt 10 -and $null -eq $dbUsers; $i++) {
    $dbUsers = Test-Db
    if ($null -eq $dbUsers) { Start-Sleep -Seconds 2 }
}
if ($null -eq $dbUsers) { $problems += "veritabani sorgusu basarisiz ($dbName, kimlik: $credFile)" }
if (-not (Test-PhpCurl)) { $problems += "PHP curl uzantisi yuklu degil ($phpExe)" }
if (-not (Test-Crm)) { $problems += "CRM yanit vermiyor ($url)" }

if ($problems.Count -eq 0) {
    Write-Health 'OK' "Apache, MySQL, veritabani, PHP curl ve CRM calisiyor (${dbName}: $dbUsers)"
    if (Test-Path -LiteralPath $alertFile) { Remove-Item -LiteralPath $alertFile -Force }
} else {
    $detail = 'Saglik kontrolu basarisiz: ' + ($problems -join '; ')
    Write-Health 'FAIL' $detail
    if (Send-Alert $detail) {
        Write-Health 'INFO' 'Masaustu uyari penceresi gonderildi'
    } else {
        Write-Health 'WARN' "Masaustu bildirimi gonderilemedi, uyari dosyasi: $alertFile"
    }
}

Trim-LogFile $logFile
if ($problems.Count -eq 0) { exit 0 } else { exit 1 }
