# Proars CRM - gunluk dosya arsivi yedek gorevini kurar (yonetici gerekir).
# tools\backup\crm_backup.ps1 her gun 02:00'de SYSTEM hesabiyla calisir.
# Kurulum: powershell -NoProfile -ExecutionPolicy Bypass -File tools\backup\install_task.ps1
# Ilk calismayi hemen denemek icin sonuna -RunOnce ekleyin.

param([switch]$RunOnce, [string]$At = '02:00')

$task   = 'Proars CRM Gunluk Yedek'
$script = Join-Path $PSScriptRoot 'crm_backup.ps1'
$action = New-ScheduledTaskAction -Execute 'powershell.exe' `
          -Argument "-NoProfile -ExecutionPolicy Bypass -File `"$script`""
$trigger   = New-ScheduledTaskTrigger -Daily -At $At
$principal = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest
$settings  = New-ScheduledTaskSettingsSet -StartWhenAvailable `
             -ExecutionTimeLimit (New-TimeSpan -Hours 2) -MultipleInstances IgnoreNew

if (-not (Test-Path -LiteralPath $script)) {
    Write-Error "Betik bulunamadi: $script"
    exit 1
}

# Kimlik dosyasini uretir (crm-app.cnf).
$genScript = Join-Path (Split-Path -Parent $PSScriptRoot) 'common\make_db_cnf.ps1'
powershell.exe -NoProfile -ExecutionPolicy Bypass -File $genScript
if ($LASTEXITCODE -ne 0) {
    Write-Error "Kimlik dosyasi uretilmedi: $genScript"
    exit 1
}

Register-ScheduledTask -TaskName $task -Action $action -Trigger $trigger `
    -Principal $principal -Settings $settings `
    -Description 'Proars CRM gunluk dosya arsivi (crm_backup.ps1)' -Force | Out-Null

Write-Output "Gorev kuruldu: $task"
Get-ScheduledTask -TaskName $task | ForEach-Object {
    Write-Output ("  kullanici: " + $_.Principal.UserId + " / " + $_.Principal.LogonType)
    $_.Actions | ForEach-Object { Write-Output ("  komut: " + $_.Execute + " " + $_.Arguments) }
    $_.Triggers | ForEach-Object { Write-Output ("  zaman: " + $_.StartBoundary) }
}

if ($RunOnce) {
    Write-Output 'Ilk calisma baslatiliyor...'
    Start-ScheduledTask -TaskName $task
    for ($i = 0; $i -lt 60; $i++) {
        Start-Sleep -Seconds 5
        $state = (Get-ScheduledTask -TaskName $task).State
        if ($state -ne 'Running') { break }
    }
    $info = Get-ScheduledTaskInfo -TaskName $task
    Write-Output ("  durum: " + (Get-ScheduledTask -TaskName $task).State)
    Write-Output ("  son calisma: " + $info.LastRunTime)
    Write-Output ("  sonuc kodu: " + $info.LastTaskResult)
}
