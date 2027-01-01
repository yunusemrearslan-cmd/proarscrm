#Requires -Version 5.1
#Requires -RunAsAdministrator
<#
.SYNOPSIS
    Proars CRM santral işçisini Windows Görev Zamanlayıcı'ya kaydeder/günceller.

.DESCRIPTION
    "Proars CRM Telephony Worker" görevini oluşturur:
    - Başlangıçta 1 dakika gecikmeyle çalışır.
    - Kullanıcı oturum açmamışken de çalışır (S4U, parola saklanmaz).
    - Aynı anda tek örnek çalışır (IgnoreNew).
    - Çalışma süresi sınırsızdır.
    - Hata olursa 1 dakika arayla yeniden başlatılır.
    Görevi başlatmaz; yalnızca tanımlar.

.EXAMPLE
    powershell.exe -NoProfile -ExecutionPolicy Bypass -File crm\bin\install_telephony_worker_task.ps1
#>
[CmdletBinding()]
param(
    [string]$TaskName = 'Proars CRM Telephony Worker',
    [string]$PhpPath = 'C:\tools\php83\php.exe',
    [string]$CrmRoot = 'C:\Users\yunemar\Documents\Proars CRM',
    [ValidateRange(1, 60)]
    [int]$IntervalSeconds = 3,
    [string]$UserId = "$env:USERDOMAIN\$env:USERNAME"
)

$ErrorActionPreference = 'Stop'

$workerPath = Join-Path $CrmRoot 'crm\bin\telephony_worker.php'
$crmConfig  = Join-Path $CrmRoot 'crm\config\local.php'
$logsDir    = Join-Path $CrmRoot 'crm\logs'
$logPath    = Join-Path $logsDir 'telephony_worker.log'

if (-not (Test-Path -LiteralPath $PhpPath -PathType Leaf)) {
    throw "PHP bulunamadı: $PhpPath"
}
if (-not (Test-Path -LiteralPath $workerPath -PathType Leaf)) {
    throw "Worker betiği bulunamadı: $workerPath"
}
if (-not (Test-Path -LiteralPath $crmConfig -PathType Leaf)) {
    Write-Warning "Canlı ayar dosyası bulunamadı: $crmConfig"
}
if (-not (Test-Path -LiteralPath $logsDir -PathType Container)) {
    New-Item -ItemType Directory -Path $logsDir -Force | Out-Null
}

$arguments = '/c ""{0}" "{1}" --interval={2} >> "{3}" 2>&1"' -f $PhpPath, $workerPath, $IntervalSeconds, $logPath

$action = New-ScheduledTaskAction -Execute 'C:\Windows\System32\cmd.exe' -Argument $arguments -WorkingDirectory $CrmRoot

$trigger = New-ScheduledTaskTrigger -AtStartup
$trigger.Delay = 'PT1M'

$principal = New-ScheduledTaskPrincipal -UserId $UserId -LogonType S4U -RunLevel Limited

$settings = New-ScheduledTaskSettingsSet `
    -AllowStartIfOnBatteries `
    -DontStopIfGoingOnBatteries `
    -StartWhenAvailable `
    -MultipleInstances IgnoreNew `
    -ExecutionTimeLimit ([TimeSpan]::Zero) `
    -RestartCount 999 `
    -RestartInterval (New-TimeSpan -Minutes 1)

Register-ScheduledTask `
    -TaskName $TaskName `
    -Action $action `
    -Trigger $trigger `
    -Principal $principal `
    -Settings $settings `
    -Description 'Proars CRM santral olayları ve otomatik çağrı kurtarması (telephony_worker.php).' `
    -Force | Out-Null

Write-Host "Görev kaydedildi: $TaskName"
Write-Host "PHP: $PhpPath"
Write-Host "Worker: $workerPath"
Write-Host "Log: $logPath"
Write-Host "Kullanıcı: $UserId (S4U)"
Write-Host ''
Write-Host 'Kontrol komutları:'
Write-Host "  Get-ScheduledTask -TaskName '$TaskName' | Select-Object TaskName, State, @{n='LogonType';e={`$_.Principal.LogonType}}"
Write-Host "  Get-ScheduledTaskInfo -TaskName '$TaskName'"
Write-Host "  Get-Content '$logPath' -Tail 20"
