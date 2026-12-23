# Proars CRM - gorev bekcisi gorevini kurar (yonetici gerekir).
# tools\health\task_watchdog.ps1 her gun 08:00'de SYSTEM olarak calisir.
# Kurulum: powershell -NoProfile -ExecutionPolicy Bypass -File tools\health\install_watchdog_task.ps1

param([switch]$RunOnce, [string]$At = '08:00')

$task   = 'Proars CRM Gorev Bekcisi'
$script = 'C:\Users\yunemar\Documents\Proars CRM\tools\health\task_watchdog.ps1'
$action = New-ScheduledTaskAction -Execute 'powershell.exe' `
          -Argument "-NoProfile -ExecutionPolicy Bypass -File `"$script`""
$trigger   = New-ScheduledTaskTrigger -Daily -At $At
$principal = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest
$settings  = New-ScheduledTaskSettingsSet -StartWhenAvailable `
             -ExecutionTimeLimit (New-TimeSpan -Minutes 30) -MultipleInstances IgnoreNew

if (-not (Test-Path -LiteralPath $script)) {
    Write-Error "Betik bulunamadi: $script"
    exit 1
}

Register-ScheduledTask -TaskName $task -Action $action -Trigger $trigger `
    -Principal $principal -Settings $settings `
    -Description 'Proars CRM yedek ve saglik gorevlerini her gun denetler' -Force | Out-Null

Write-Output "Gorev kuruldu: $task"
$t = Get-ScheduledTask -TaskName $task
Write-Output ('  kullanici: ' + $t.Principal.UserId)
Write-Output ('  komut: ' + $t.Actions[0].Execute + ' ' + $t.Actions[0].Arguments)
Write-Output ('  zaman: ' + $t.Triggers[0].StartBoundary)

if ($RunOnce) {
    Start-ScheduledTask -TaskName $task
    for ($i = 0; $i -lt 30; $i++) {
        Start-Sleep -Seconds 2
        if ((Get-ScheduledTask -TaskName $task).State -ne 'Running') { break }
    }
    $info = Get-ScheduledTaskInfo -TaskName $task
    Write-Output ('  son calisma: ' + $info.LastRunTime + ' / kod: ' + $info.LastTaskResult)
}
