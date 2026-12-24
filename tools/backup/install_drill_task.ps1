# Proars CRM - haftalik geri yukleme tatbikati gorevini kurar (yonetici gerekir).
# tools\backup\restore_drill_weekly.ps1 her pazartesi 03:30'da SYSTEM olarak calisir.
# Kurulum: powershell -NoProfile -ExecutionPolicy Bypass -File tools\backup\install_drill_task.ps1

param([switch]$RunOnce, [string]$At = '03:30', [string]$Day = 'Monday')

$task    = 'Proars CRM Haftalik Geri Yukleme Testi'
$script  = Join-Path $PSScriptRoot 'restore_drill_weekly.ps1'
$action  = New-ScheduledTaskAction -Execute 'powershell.exe' `
           -Argument "-NoProfile -ExecutionPolicy Bypass -File `"$script`""
$trigger = New-ScheduledTaskTrigger -Weekly -DaysOfWeek $Day -At $At
$principal = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest
$settings  = New-ScheduledTaskSettingsSet -StartWhenAvailable `
             -ExecutionTimeLimit (New-TimeSpan -Hours 2) -MultipleInstances IgnoreNew

if (-not (Test-Path -LiteralPath $script)) {
    Write-Error "Betik bulunamadi: $script"
    exit 1
}

Register-ScheduledTask -TaskName $task -Action $action -Trigger $trigger `
    -Principal $principal -Settings $settings `
    -Description 'Proars CRM haftalik yedek geri yukleme tatbikati' -Force | Out-Null

Write-Output "Gorev kuruldu: $task"
$t = Get-ScheduledTask -TaskName $task
Write-Output ('  kullanici: ' + $t.Principal.UserId + ' / ' + $t.Principal.LogonType)
Write-Output ('  komut: ' + $t.Actions[0].Execute + ' ' + $t.Actions[0].Arguments)

if ($RunOnce) {
    Write-Output 'Ilk calisma baslatiliyor...'
    Start-ScheduledTask -TaskName $task
    for ($i = 0; $i -lt 90; $i++) {
        Start-Sleep -Seconds 2
        if ((Get-ScheduledTask -TaskName $task).State -ne 'Running') { break }
    }
    $info = Get-ScheduledTaskInfo -TaskName $task
    Write-Output ('  son calisma: ' + $info.LastRunTime + ' / kod: ' + $info.LastTaskResult)
}
