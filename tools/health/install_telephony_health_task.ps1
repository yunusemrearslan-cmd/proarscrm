# Proars CRM - santral iscisi saglik kontrolu gorevini kurar (yonetici gerekir).
# tools\health\telephony_health_check.ps1 her 15 dakikada bir SYSTEM olarak calisir.
# Kurulum: powershell -NoProfile -ExecutionPolicy Bypass -File tools\health\install_telephony_health_task.ps1

param([switch]$RunOnce, [ValidateRange(1, 1440)][int]$IntervalMinutes = 15)

$task   = 'Proars CRM Santral Saglik Kontrolu'
$script = Join-Path $PSScriptRoot 'telephony_health_check.ps1'
if (-not (Test-Path -LiteralPath $script)) { Write-Error "Betik bulunamadi: $script"; exit 1 }

$action = New-ScheduledTaskAction -Execute 'powershell.exe' `
          -Argument "-NoProfile -ExecutionPolicy Bypass -File `"$script`""
$trigger   = New-ScheduledTaskTrigger -Once -At ((Get-Date).AddMinutes(1)) `
             -RepetitionInterval (New-TimeSpan -Minutes $IntervalMinutes)
$principal = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest
$settings  = New-ScheduledTaskSettingsSet -StartWhenAvailable `
             -ExecutionTimeLimit (New-TimeSpan -Minutes 5) -MultipleInstances IgnoreNew

Register-ScheduledTask -TaskName $task -Action $action -Trigger $trigger `
    -Principal $principal -Settings $settings `
    -Description 'Proars CRM santral iscisi kilit, veritabani ve AMI/ARI saglik kontrolu' -Force | Out-Null

Write-Output "Gorev kuruldu: $task"
$t = Get-ScheduledTask -TaskName $task
Write-Output ('  kullanici: ' + $t.Principal.UserId)
Write-Output ('  komut: ' + $t.Actions[0].Execute + ' ' + $t.Actions[0].Arguments)
Write-Output ('  zaman: ' + $t.Triggers[0].StartBoundary + ' / her ' + $IntervalMinutes + ' dakika')

if ($RunOnce) {
    Start-ScheduledTask -TaskName $task
    for ($i = 0; $i -lt 30; $i++) {
        Start-Sleep -Seconds 2
        if ((Get-ScheduledTask -TaskName $task).State -ne 'Running') { break }
    }
    $info = Get-ScheduledTaskInfo -TaskName $task
    Write-Output ('  son calisma: ' + $info.LastRunTime + ' / kod: ' + $info.LastTaskResult)
}
