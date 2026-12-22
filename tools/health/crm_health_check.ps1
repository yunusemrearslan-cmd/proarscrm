# Proars CRM - acilis saglik kontrolu
# Apache ve MySQL servislerini, portlari ve CRM yanitini kontrol eder.
# Servis kapaliysa baslatmayi dener. Sonucu logs\crm_health.log dosyasina yazar.
# Cikis kodu: 0 = her sey calisiyor, 1 = sorun var.

$services = @(
    @{ Name = 'MySQLXampp'; Port = 3307 },
    @{ Name = 'Apache2.4';  Port = 8080 }
)
$url      = 'http://127.0.0.1:8080/crm/'
$logFile  = 'C:\Users\yunemar\logs\crm_health.log'
$maxTry   = 8
$waitSec  = 15

function Write-Health($status, $message) {
    $line = '{0} [{1}] {2}' -f (Get-Date -Format 'yyyy-MM-dd HH:mm:ss'), $status, $message
    Add-Content -Path $logFile -Value $line -Encoding UTF8
    Write-Output $line
}

function Trim-Log {
    if (-not (Test-Path $logFile)) { return }
    $lines = Get-Content -Path $logFile -Tail 500
    Set-Content -Path $logFile -Value $lines -Encoding UTF8
}

function Test-Port($port) {
    $client = New-Object System.Net.Sockets.TcpClient
    try {
        $iar = $client.BeginConnect('127.0.0.1', $port, $null, $null)
        if (-not $iar.AsyncWaitHandle.WaitOne(3000)) { return $false }
        $client.EndConnect($iar)
        return $client.Connected
    } catch { return $false } finally { $client.Close() }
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
for ($i = 1; $i -le $maxTry; $i++) {
    $problems = @()

    foreach ($s in $services) {
        $svc = Get-Service -Name $s.Name -ErrorAction SilentlyContinue
        if (-not $svc) {
            $problems += "servis yok: $($s.Name)"
            continue
        }
        if ($svc.Status -ne 'Running') {
            Write-Health 'WARN' "$($s.Name) calismiyor, baslatiliyor (deneme $i)"
            Start-Service -Name $s.Name -ErrorAction SilentlyContinue
            Start-Sleep -Seconds 5
            $svc.Refresh()
        }
        if ($svc.Status -ne 'Running') { $problems += "$($s.Name) durdu"; continue }
        if (-not (Test-Port $s.Port)) { $problems += "port $($s.Port) kapali" }
    }

    if (-not (Test-Crm)) { $problems += "CRM yanit vermiyor ($url)" }
    if ($problems.Count -eq 0) { break }

    Write-Health 'WARN' ('Sorun: ' + ($problems -join '; '))
    if ($i -lt $maxTry) { Start-Sleep -Seconds $waitSec }
}

if ($problems.Count -eq 0) {
    Write-Health 'OK' 'Apache, MySQL ve CRM calisiyor'
    Trim-Log
    exit 0
}

Write-Health 'FAIL' ('Saglik kontrolu basarisiz: ' + ($problems -join '; '))
Trim-Log
exit 1
