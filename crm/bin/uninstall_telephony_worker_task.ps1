#Requires -Version 5.1
#Requires -RunAsAdministrator
<#
.SYNOPSIS
    Proars CRM santral işçisinin Windows Görev Zamanlayıcı kaydını kaldırır ve log dosyasını temizler.

.DESCRIPTION
    "Proars CRM Telephony Worker" görevini siler ve telephony_worker.log dosyasını siler.
    Görevi başlatmaz veya kurmaz; yalnızca temizler.

.EXAMPLE
    powershell.exe -NoProfile -ExecutionPolicy Bypass -File crm\bin\uninstall_telephony_worker_task.ps1
#>
[CmdletBinding()]
param(
    [string]$TaskName = 'Proars CRM Telephony Worker',
    [string]$CrmRoot = 'C:\Users\yunemar\Documents\Proars CRM'
)

$ErrorActionPreference = 'Stop'

$logsDir = Join-Path $CrmRoot 'crm\logs'
$logPath = Join-Path $logsDir 'telephony_worker.log'

# Remove scheduled task if it exists
$task = Get-ScheduledTask -TaskName $TaskName -ErrorAction SilentlyContinue
if ($task) {
    Unregister-ScheduledTask -TaskName $TaskName -Confirm:$false
    Write-Host "Görev kaldırıldı: $TaskName"
} else {
    Write-Host "Görev bulunamadı: $TaskName (zaten kaldırılmış)"
}

# Remove log file if it exists
if (Test-Path -LiteralPath $logPath -PathType Leaf) {
    Remove-Item -LiteralPath $logPath -Force
    Write-Host "Log dosyası silindi: $logPath"
} else {
    Write-Host "Log dosyası bulunamadı: $logPath (zaten temiz)"
}

Write-Host ''
Write-Host 'Temizlik tamamlandı.'