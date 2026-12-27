# Proars CRM - saglik kontrolu gorevini kurar (yonetici gerekir).
# Acilista 1 dakika sonra, SYSTEM hesabiyla calisir.
# Kurulum: powershell -NoProfile -ExecutionPolicy Bypass -File tools\health\install_task.ps1

param([switch]$RunOnce)

$task   = 'Proars CRM Saglik Kontrolu'
$script = Join-Path $PSScriptRoot 'crm_health_check.ps1'
$action  = New-ScheduledTaskAction -Execute 'powershell.exe' `
           -Argument "-NoProfile -ExecutionPolicy Bypass -File `"$script`""
$trigger = New-ScheduledTaskTrigger -AtStartup
try { $trigger.Delay = 'PT1M' } catch { }
$principal = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest

if (-not (Test-Path -LiteralPath $script)) {
    Write-Error "Betik bulunamadi: $script"
    exit 1
}

Register-ScheduledTask -TaskName $task -Action $action -Trigger $trigger `
    -Principal $principal -Description 'Proars CRM acilis saglik kontrolu' -Force | Out-Null

if ($RunOnce) {
    Start-ScheduledTask -TaskName $task
    Start-Sleep -Seconds 8
    Get-ScheduledTaskInfo -TaskName $task | Select-Object TaskName, LastRunTime, LastTaskResult | Format-List
}
