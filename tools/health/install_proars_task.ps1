# Shared scheduled-task registration for Proars health and watch scripts.

function Install-ProarsScheduledTask {
    param(
        [Parameter(Mandatory)][string]$TaskName,
        [Parameter(Mandatory)][string]$ScriptPath,
        [Parameter(Mandatory)][int]$IntervalMinutes,
        [Parameter(Mandatory)][int]$ExecutionMinutes,
        [Parameter(Mandatory)][string]$Description,
        [switch]$RunOnce
    )
    if (-not (Test-Path -LiteralPath $ScriptPath -PathType Leaf)) {
        Write-Error "Betik bulunamadi: $ScriptPath"
        return $false
    }

    $action = New-ScheduledTaskAction -Execute 'powershell.exe' `
        -Argument "-NoProfile -ExecutionPolicy Bypass -File `"$ScriptPath`""
    $trigger = New-ScheduledTaskTrigger -Once -At ((Get-Date).AddMinutes(1)) `
        -RepetitionInterval (New-TimeSpan -Minutes $IntervalMinutes)
    $principal = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest
    $settings = New-ScheduledTaskSettingsSet -StartWhenAvailable `
        -ExecutionTimeLimit (New-TimeSpan -Minutes $ExecutionMinutes) -MultipleInstances IgnoreNew

    Register-ScheduledTask -TaskName $TaskName -Action $action -Trigger $trigger `
        -Principal $principal -Settings $settings `
        -Description $Description -Force | Out-Null

    Write-Output "Gorev kuruldu: $TaskName"
    $t = Get-ScheduledTask -TaskName $TaskName
    Write-Output ('  kullanici: ' + $t.Principal.UserId)
    Write-Output ('  komut: ' + $t.Actions[0].Execute + ' ' + $t.Actions[0].Arguments)
    Write-Output ('  zaman: ' + $t.Triggers[0].StartBoundary + ' / her ' + $IntervalMinutes + ' dakika')

    if ($RunOnce) {
        Start-ScheduledTask -TaskName $TaskName
        for ($i = 0; $i -lt 30; $i++) {
            Start-Sleep -Seconds 2
            if ((Get-ScheduledTask -TaskName $TaskName).State -ne 'Running') { break }
        }
        $info = Get-ScheduledTaskInfo -TaskName $TaskName
        Write-Output ('  son calisma: ' + $info.LastRunTime + ' / kod: ' + $info.LastTaskResult)
    }
    return $true
}
