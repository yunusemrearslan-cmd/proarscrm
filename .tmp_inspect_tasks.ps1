$ErrorActionPreference = 'Continue'
"WHOAMI=" + [Security.Principal.WindowsIdentity]::GetCurrent().Name
"COUNT=" + @(Get-ScheduledTask).Count
Get-ScheduledTask | Where-Object { $_.TaskName -like 'Proars CRM*' } | Sort-Object TaskName | ForEach-Object {
    $i = Get-ScheduledTaskInfo -TaskName $_.TaskPath$($_.TaskName) -ErrorAction SilentlyContinue
    [pscustomobject]@{ Name = $_.TaskName; Path = $_.TaskPath; State = $_.State; Author = $_.Author; LastResult = $i.LastTaskResult }
} | Format-Table -AutoSize
$svc = New-Object -ComObject Schedule.Service
$svc.Connect()
$folder = $svc.GetFolder('\')
"ROOT_SDDL=" + $folder.GetSecurityDescriptor(0)
$task = $folder.GetTask('Proars CRM Gunluk Yedek')
"BACKUP_SDDL=" + $task.GetSecurityDescriptor(0)
$task2 = $folder.GetTask('ProarsRepoYedek')
"REPO_SDDL=" + $task2.GetSecurityDescriptor(0)
