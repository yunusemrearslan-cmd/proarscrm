# Proars CRM - gorev bekcisi
# Yedek, saglik ve tatbikat gorevlerinin son sonucunu denetler.
# Sonuc 0 degilse veya gorev beklenen surede calismadiysa uyarir.
# Log: C:\Users\yunemar\logs\task_watchdog.log   Cikis: 0 = temiz, 1 = sorun

$logFile  = 'C:\Users\yunemar\logs\task_watchdog.log'
$alertFile = 'C:\Users\yunemar\logs\task_watchdog_alert.txt'

# name: gorev adi, maxHours: bu sureden eski son calisma sorun sayilir
$watch = @(
    @{ name = 'Proars CRM Gunluk Yedek';                    maxHours = 30 },
    @{ name = 'Proars CRM Saglik Kontrolu';                 maxHours = 192 },
    @{ name = 'Proars CRM Haftalik Geri Yukleme Testi';     maxHours = 192 },
    # Santral saglik gorevi PBX kesintisinde 1 dondurur; sonucu degil, calisma zamanini denetle.
    @{ name = 'Proars CRM Santral Saglik Kontrolu';         maxHours = 1; ignoreResult = $true }
)

. "$PSScriptRoot\..\common\load-log.ps1"

# E-posta uyarisi icin SMTP mailerini kullan; SMTP password yoksa atlar.
function Send-MailAlert {
    param([string]$Text)
    if ([string]::IsNullOrEmpty($env:SMTP_PASSWORD)) { return }
    if ([string]::IsNullOrEmpty($env:SMTP_HOST) -or [string]::IsNullOrEmpty($env:ALERT_TO) -or [string]::IsNullOrEmpty($env:MAIL_FROM)) { return }
    $smtp = New-Object System.Net.Mail.SmtpClient
    $smtp.Host = $env:SMTP_HOST
    $port = 587
    if (-not [string]::IsNullOrEmpty($env:SMTP_PORT)) { $port = [int]$env:SMTP_PORT }
    $smtp.Port = $port
    $smtp.Credentials = New-Object System.Net.NetworkCredential($env:SMTP_USER, $env:SMTP_PASSWORD)
    $mail = New-Object System.Net.Mail.MailMessage
    $mail.From = New-Object System.Net.Mail.MailAddress($env:MAIL_FROM)
    $mail.To.Add($env:ALERT_TO)
    $mail.Subject = 'Proars CRM gorev uyarisi'
    $mail.Body = $Text
    $smtp.Send($mail)
}

$problems = @()
foreach ($w in $watch) {
    $task = Get-ScheduledTask -TaskName $w.name -ErrorAction SilentlyContinue
    if (-not $task) { $problems += "gorev yok: $($w.name)"; continue }

    $info = Get-ScheduledTaskInfo -TaskName $w.name
    $code = $info.LastTaskResult
    $last = $info.LastRunTime

    if ($null -eq $last -or $last.Year -lt 2000) {
        $problems += "$($w.name): hic calismadi"
        continue
    }
    if (-not $w.ignoreResult -and $code -ne 0) {
        $problems += "$($w.name): sonuc $code ($last)"
    }
    $ageH = [math]::Round(((Get-Date) - $last).TotalHours, 1)
    if ($ageH -gt $w.maxHours) {
        $problems += "$($w.name): son calisma ${ageH} saat once (sinir $($w.maxHours))"
    }
}

# Offsite durumunu WARN olarak logla; $problems'a eklenmez.
$offsiteTask = Get-ScheduledTask -TaskName 'Proars CRM Ikinci Yedek Konum Kontrolu' -ErrorAction SilentlyContinue
if (-not $offsiteTask) {
    Write-LogEntry $logFile 'WARN' 'offsite gorevi yok'
} else {
    $offInfo = Get-ScheduledTaskInfo -TaskName 'Proars CRM Ikinci Yedek Konum Kontrolu'
    $offCode = $offInfo.LastTaskResult
    $offLast = $offInfo.LastRunTime
    if ($null -eq $offLast -or $offLast.Year -lt 2000) {
        Write-LogEntry $logFile 'WARN' 'offsite gorevi hic calismadi'
    } elseif ($offCode -ne 0) {
        Write-LogEntry $logFile 'WARN' "offsite gorevi sonucu $offCode"
    }
}

Write-LogEntry $logFile 'INFO' ('denetlendi: ' + (($watch | ForEach-Object { $_.name }) -join ', '))

if ($problems.Count -eq 0) {
    Write-LogEntry $logFile 'OK' 'tum gorevler saglikli: sonuc 0 ve zamaninda'
    Remove-Item -LiteralPath $alertFile -Force -ErrorAction SilentlyContinue
    Trim-LogFile $logFile
    exit 0
}

$text = ($problems -join '; ')
Write-LogEntry $logFile 'FAIL' $text
# msg.exe "&" karakterini yutar; pencerede gorunmesi icin "ve" yazilir.
$msgText = $text -replace '&', 've'
& msg.exe * /TIME:300 "Proars CRM gorev uyarisi: $msgText" 2>$null | Out-Null
if ($LASTEXITCODE -ne 0) {
    Set-Content -LiteralPath $alertFile -Value "$(Get-Date -Format 'yyyy-MM-dd HH:mm:ss') $text" -Encoding UTF8
}
Send-MailAlert -Text $text
Trim-LogFile $logFile
exit 1
