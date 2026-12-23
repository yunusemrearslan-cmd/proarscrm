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
$credFile = if ($env:PROARS_DB_CNF) { $env:PROARS_DB_CNF } else { 'C:\Users\yunemar\.proars\db-backup.cnf' }

function Write-Health($status, $message) {
    $line = '{0} [{1}] {2}' -f (Get-Date -Format 'yyyy-MM-dd HH:mm:ss'), $status, $message
    Add-Content -Path $logFile -Value $line -Encoding UTF8
    Write-Output $line
}

. (Join-Path $PSScriptRoot '..\common\log.ps1')

# Servis calismiyorsa baslatir ve hazir olmasini bekler. Sorun varsa metin dondurur.
function Ensure-Service($name) {
    $svc = Get-Service -Name $name -ErrorAction SilentlyContinue
    if (-not $svc) { return "servis yok: $name" }
    if ($svc.Status -eq 'Running') { return $null }

    Write-Health 'WARN' "$name calismiyor, baslatiliyor"
    Start-Service -Name $name -ErrorAction SilentlyContinue
    try { $svc.WaitForStatus('Running', '00:00:45') }
    catch { return "$name baslamadi" }
    return $null
}

# Portun acik olmasi yetmez: CRM veritabanina gercek sorgu atar.
# Basariliysa kullanici sayisi, degilse $null.
function Test-Db {
    if (-not (Test-Path -LiteralPath $credFile)) { return $null }
    $out = & $mysqlExe "--defaults-extra-file=$credFile" -N -e "SELECT COUNT(*) FROM $dbName.users" 2>$null
    if ($LASTEXITCODE -ne 0) { return $null }
    $count = [int]($out | Select-Object -First 1)
    if ($count -gt 0) { return $count }
    return $null
}

# PHP curl uzantisi yuklu mu? Eksikse dis servis cagrilari sessizce bozulur.
function Test-PhpCurl {
    if (-not (Test-Path -LiteralPath $phpExe)) { return $false }
    $modules = & $phpExe -m 2>$null
    if ($LASTEXITCODE -ne 0) { return $false }
    return (@($modules | Where-Object { $_ -match '^curl$' }).Count -gt 0)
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

$dbUsers = Test-Db
if ($null -eq $dbUsers) { $problems += "veritabani sorgusu basarisiz ($dbName)" }
if (-not (Test-PhpCurl)) { $problems += "PHP curl uzantisi yuklu degil ($phpExe)" }
if (-not (Test-Crm)) { $problems += "CRM yanit vermiyor ($url)" }

if ($problems.Count -eq 0) {
    Write-Health 'OK' "Apache, MySQL, veritabani, PHP curl ve CRM calisiyor (${dbName}: $dbUsers kullanici)"
} else {
    Write-Health 'FAIL' ('Saglik kontrolu basarisiz: ' + ($problems -join '; '))
}

Trim-LogFile $logFile
if ($problems.Count -eq 0) { exit 0 } else { exit 1 }
