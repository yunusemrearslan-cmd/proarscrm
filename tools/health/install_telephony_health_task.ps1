# Proars CRM - santral iscisi saglik kontrolu gorevini kurar (yonetici gerekir).
# tools\health\telephony_health_check.ps1 her 15 dakikada bir SYSTEM olarak calisir.
# Kurulum: powershell -NoProfile -ExecutionPolicy Bypass -File tools\health\install_telephony_health_task.ps1

param([switch]$RunOnce, [ValidateRange(1, 1440)][int]$IntervalMinutes = 15)

. (Join-Path $PSScriptRoot 'install_proars_task.ps1')

$ok = Install-ProarsScheduledTask `
    -TaskName 'Proars CRM Santral Saglik Kontrolu' `
    -ScriptPath (Join-Path $PSScriptRoot 'telephony_health_check.ps1') `
    -IntervalMinutes $IntervalMinutes `
    -ExecutionMinutes 5 `
    -Description 'Proars CRM santral iscisi kilit, veritabani ve AMI/ARI saglik kontrolu' `
    -RunOnce:$RunOnce
if (-not $ok) { exit 1 }
