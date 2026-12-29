# Proars CRM - santral baglanti hatasi izleme gorevini kurar (yonetici gerekir).
# tools\health\telephony_connection_watch.ps1 her 1 dakikada bir SYSTEM olarak calisir.
# telephony_worker_health.json icindeki baglanti hatasi 60 sn'den uzun surerse uyarir.
# Kurulum: powershell -NoProfile -ExecutionPolicy Bypass -File tools\health\install_telephony_connection_watch_task.ps1

param([switch]$RunOnce, [ValidateRange(1, 60)][int]$IntervalMinutes = 1)

. (Join-Path $PSScriptRoot 'install_proars_task.ps1')

$ok = Install-ProarsScheduledTask `
    -TaskName 'Proars CRM Santral Baglanti Izleme' `
    -ScriptPath (Join-Path $PSScriptRoot 'telephony_connection_watch.ps1') `
    -IntervalMinutes $IntervalMinutes `
    -ExecutionMinutes 2 `
    -Description 'Proars CRM santral worker baglanti hatasi izleme (60 sn esik)' `
    -RunOnce:$RunOnce
if (-not $ok) { exit 1 }
