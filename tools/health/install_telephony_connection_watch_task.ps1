# Proars CRM - santral baglanti hatasi izleme gorevini kurar (yonetici gerekir).
# tools\health\telephony_connection_watch.ps1 her 1 dakikada bir SYSTEM olarak calisir.
# telephony_worker_health.json icindeki baglanti hatasi 60 sn'den uzun surerse uyarir.
# Kurulum: powershell -NoProfile -ExecutionPolicy Bypass -File tools\health\install_telephony_connection_watch_task.ps1

param([switch]$RunOnce, [ValidateRange(1, 60)][int]$IntervalMinutes = 1)

$task   = 'Proars CRM Santral Baglanti Izleme'
$script = Join-Path $PSScriptRoot 'telephony_connection_watch.ps1'
if (-not (Test-Path -LiteralPath $script)) { Write-Error "Betik bulunamadi: $script"; exit 1 }

$action = New-ScheduledTaskAction -Execute 'powershell.exe' `
          -Argument "-NoProfile -ExecutionPolicy Bypass -File `"$script`""
$trigger   = New-ScheduledTaskTrigger -Once -At ((Get-Date).AddMinutes(1)) `
             -RepetitionInterval (New-TimeSpan -Minutes $IntervalMinutes)
$principal = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest
$settings  = New-ScheduledTaskSettingsSet -StartWhenAvailable `
             -ExecutionTimeLimit (New-TimeSpan -Minutes 2) -MultipleInstances IgnoreNew

Register-ScheduledTask -TaskName $task -Action $action -Trigger $trigger `
    -Principal $principal -Settings $settings `
    -Description 'Proars CRM santral worker baglanti hatasi izleme (60 sn esik)' -Force | Out-Null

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
