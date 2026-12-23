# Proars CRM - servis kurtarma tatbikati (yonetici gerekir)
# Apache ve MySQL sureclerini zorla oldurur, sonra kurtarma ayarinin
# onlari yeniden baslatmasini bekler ve sonucu yazar.
# Kullanim: powershell -NoProfile -ExecutionPolicy Bypass -File tools\health\crash_drill.ps1

$targets = @(
    @{ Service = 'MySQLXampp'; Image = 'mysqld.exe'; Port = 3307 },
    @{ Service = 'Apache2.4';  Image = 'httpd.exe';  Port = 8080 }
)

function Snap($svc) {
    $s = Get-Service -Name $svc
    $p = (Get-CimInstance Win32_Service -Filter "Name='$svc'").ProcessId
    [pscustomobject]@{ Service = $svc; Status = $s.Status; Pid = $p }
}

Write-Output '--- once ---'
$before = foreach ($t in $targets) { Snap $t.Service }
$before | Format-Table -AutoSize | Out-String | Write-Output

Write-Output '--- zorla sonlandirma ---'
foreach ($t in $targets) {
    $s = Get-Service -Name $t.Service
    if ($s.Status -eq 'Running') {
        Stop-Process -Name ($t.Image -replace '\.exe$', '') -Force -ErrorAction SilentlyContinue
        Write-Output "$($t.Service): $($t.Image) olduruldu"
    } else {
        Write-Output "$($t.Service): zaten durmus"
    }
}
Start-Sleep -Seconds 2

Write-Output '--- bekleme (en fazla 120 sn) ---'
$deadline = (Get-Date).AddSeconds(120)
$ok = $false
while ((Get-Date) -lt $deadline) {
    $states = foreach ($t in $targets) { (Get-Service -Name $t.Service).Status }
    if (-not ($states | Where-Object { $_ -ne 'Running' })) { $ok = $true; break }
    Start-Sleep -Seconds 3
}
Write-Output ("sonuc: " + $(if ($ok) { 'ikisi de yeniden basladi' } else { 'ZAMAN ASIMI' }))

Write-Output '--- sonra ---'
$after = foreach ($t in $targets) { Snap $t.Service }
$after | Format-Table -AutoSize | Out-String | Write-Output

Write-Output '--- port kontrolu ---'
foreach ($t in $targets) {
    $listen = (Get-NetTCPConnection -State Listen -LocalPort $t.Port -ErrorAction SilentlyContinue) -ne $null
    Write-Output "$($t.Service): port $($t.Port) " + $(if ($listen) { 'acik' } else { 'KAPALI' })
}

Write-Output '--- CRM yaniti ---'
try {
    $r = Invoke-WebRequest -Uri 'http://127.0.0.1:8080/crm/' -UseBasicParsing -TimeoutSec 15
    Write-Output "HTTP $($r.StatusCode)"
} catch {
    Write-Output "HATA: $($_.Exception.Message)"
}
