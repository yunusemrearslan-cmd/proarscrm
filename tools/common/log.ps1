# Proars CRM - ortak log yardimcilari

# Tek satir log yazar ve ekrana da basar.
function Write-LogEntry {
    param([string]$Path, [string]$Status, [string]$Message)
    $line = '{0} [{1}] {2}' -f (Get-Date -Format 'yyyy-MM-dd HH:mm:ss'), $Status, $Message
    Add-Content -Path $Path -Value $line -Encoding UTF8
    Write-Output $line
}

# Log dosyasini son 500 satirda tutar; boylece dosya sinirsiz buyumez.
function Trim-LogFile {
    param([string]$Path)
    if (-not (Test-Path -LiteralPath $Path)) { return }
    $tail = Get-Content -Path $Path -Tail 500
    Set-Content -Path $Path -Value $tail -Encoding UTF8
}

# Santral uyarilari: e-posta kuyrugu ve istege bagli masaustu bildirimi ortak kurallarla gonderilir.
function Send-TelephonyAlert {
    param(
        [string]$Kind,
        [string]$Text,
        [bool]$NoDesktop,
        [string]$MsgExe,
        [string]$PhpExe,
        [string]$MailerScript
    )
    $prefix = if ($Kind -eq 'recovery') { 'Toparlanma bildirimi: ' } else { '' }
    $mailed = $false
    if (Test-Path -LiteralPath $MailerScript -PathType Leaf) {
        try {
            $encoded = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($Text))
            & $PhpExe $MailerScript $Kind $encoded 2>$null | Out-Null
            $mailed = ($LASTEXITCODE -eq 0)
        } catch { $mailed = $false }
    }
    if ($NoDesktop) {
        $level = if ($mailed) { 'INFO' } else { 'WARN' }
        $result = if ($mailed) { 'E-posta kuyruguna eklendi.' } else { 'E-posta kuyruguna da eklenemedi.' }
        return @{ Level = $level; Message = "${prefix}Masaustu bildirimi kapali. $result"; Mailed = $mailed }
    }
    $desktopSent = $false
    $line = ($Text -replace '\s+', ' ').Trim()
    if ($line.Length -gt 240) { $line = $line.Substring(0, 240) }
    try {
        & $MsgExe * /TIME:300 $line 2>$null | Out-Null
        $desktopSent = ($LASTEXITCODE -eq 0)
    } catch { $desktopSent = $false }
    if ($desktopSent) {
        $level = if ($mailed) { 'INFO' } else { 'WARN' }
        $result = if ($mailed) { 'E-posta kuyruguna eklendi.' } else { 'E-posta kuyruguna da eklenemedi.' }
        return @{ Level = $level; Message = "${prefix}Masaustu uyari penceresi gonderildi. $result"; Mailed = $mailed }
    }
    $result = if ($mailed) { 'e-posta kuyruguna eklendi.' } else { 'e-posta kuyruguna da eklenemedi.' }
    return @{ Level = 'WARN'; Message = "${prefix}Masaustu bildirimi gonderilemedi; $result"; Mailed = $mailed }
}

