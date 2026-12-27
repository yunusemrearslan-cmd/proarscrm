# Proars CRM - uygulama veritabani kimligi icin .cnf uretir.
# Parola crm/config/local.php dosyasindan okunur; betikte parola yoktur.
# Cikti dosyasi yalnizca kullaniciya ve SYSTEM'e okunur.
# Kullanim: powershell -NoProfile -ExecutionPolicy Bypass -File tools\common\make_db_cnf.ps1

param(
    [string]$LocalPhp = 'C:\xampp\htdocs\crm\crm\config\local.php',
    [string]$Out      = 'C:\Users\yunemar\.proars\crm-app.cnf'
)

if (-not (Test-Path -LiteralPath $LocalPhp)) {
    Write-Error "local.php bulunamadi: $LocalPhp"
    exit 1
}

$cfg = Get-Content -Raw -LiteralPath $LocalPhp
$get = {
    param($key)
    if ($cfg -match "define\('$key',\s*'([^']*)'\)") { return $Matches[1] }
    return ''
}

$host_ = $get.Invoke('DB_HOST'); if (-not $host_) { $host_ = '127.0.0.1' }
$port  = $get.Invoke('DB_PORT')
if (-not $port) { $port = "$env:CRM_DB_PORT" }
if (-not $port) {
    # local.php vermezse database.php icindeki varsayilan portu kullan.
    $dbPhp = Join-Path (Split-Path -Parent $LocalPhp) 'database.php'
    if (Test-Path -LiteralPath $dbPhp) {
        $dbSrc = Get-Content -Raw -LiteralPath $dbPhp
        if ($dbSrc -match "define\('DB_PORT',\s*(\d+)\)") { $port = $Matches[1] }
    }
}
if (-not $port) { $port = '3306' }
$user  = $get.Invoke('DB_USER')
$pass  = $get.Invoke('DB_PASS')

if (-not $user) {
    Write-Error "DB_USER okunamadi: $LocalPhp"
    exit 1
}

$dir = Split-Path -Parent $Out
if (-not (Test-Path -LiteralPath $dir)) {
    New-Item -ItemType Directory -Path $dir -Force | Out-Null
}

$pwd = $pass.Replace('\', '\\').Replace('"', '\"').Replace("`r", '\r').Replace("`n", '\n').Replace("`t", '\t')
$lines = @('[client]', "host=$host_", "port=$port", "user=$user", "password=`"$pwd`"")
Set-Content -LiteralPath $Out -Value $lines -Encoding ASCII

# Kisitli izin: kalitim kapali, yalniz kullanici ve SYSTEM okuyabilir.
$me = "$env:USERDOMAIN\$env:USERNAME"
& icacls.exe $Out /inheritance:r /grant:r "${me}:(R,W)" 'SYSTEM:(R)' | Out-Null
if ($LASTEXITCODE -ne 0) {
    Write-Error 'icacls izinleri ayarlayamadi'
    exit 1
}

Write-Output "kimlik dosyasi yazildi: $Out"
Write-Output "kullanici: $user @ ${host_}:$port"
Write-Output (& icacls.exe $Out | Select-Object -Skip 1)
