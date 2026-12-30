# Proars CRM - ortak log yardimcilari

# Metni ayni klasorde gecici dosyaya yazar, sonra hedef dosyanin yerine atomik tasir.
function Write-AtomicTextFile {
    param([string]$Path, [string]$Text)
    $dir = Split-Path -Parent $Path
    if ($dir -and -not (Test-Path -LiteralPath $dir -PathType Container)) {
        New-Item -ItemType Directory -Path $dir -Force | Out-Null
    }
    $tmp = $Path + '.tmp.' + $PID + '.' + [Guid]::NewGuid().ToString('N')
    $enc = New-Object System.Text.UTF8Encoding($false)
    try {
        [System.IO.File]::WriteAllText($tmp, [string]$Text, $enc)
        if ([System.IO.File]::Exists($Path)) {
            try {
                [System.IO.File]::Replace($tmp, $Path, $null, $true)
            } catch {
                Move-Item -LiteralPath $tmp -Destination $Path -Force
            }
        } else {
            [System.IO.File]::Move($tmp, $Path)
        }
    } catch {
        if ([System.IO.File]::Exists($tmp)) {
            try { [System.IO.File]::Delete($tmp) } catch { }
        }
        throw
    }
}

# Varsayilan log klasorunu cozer: repo C:\Users\<ad> altindaysa gorunur profil,
# degilse sistem profili kullanilir. PROARS_LOG_DIR ve PROARS_USER_HOME onceliklidir.
# .proars isaret dosyasina bagimli degildir; konum Users altinda olup olmadigina bakilir.
function Get-ProarsLogDir {
    param([string]$RepoRoot)
    $profileCandidate = Split-Path -Parent (Split-Path -Parent $RepoRoot)
    $visibleUserProfile = (Test-Path -LiteralPath $profileCandidate -PathType Container) -and `
        ((Split-Path -Leaf (Split-Path -Parent $profileCandidate)) -ieq 'Users')
    $userHome = if ($env:PROARS_USER_HOME) { $env:PROARS_USER_HOME } elseif ($visibleUserProfile) { $profileCandidate } elseif ($HOME) { $HOME } else { [Environment]::GetFolderPath('UserProfile') }
    if ($env:PROARS_LOG_DIR) { return $env:PROARS_LOG_DIR }
    return (Join-Path $userHome 'logs')
}

# Ayni durum dosyasi icin tek calisma kilidi (dosya tanitici kapaninca kendiliginden acilir).
function Enter-FileLock {
    param([string]$Path, [int]$TimeoutMs = 10000)
    $lockPath = $Path + '.lock'
    $dir = Split-Path -Parent $lockPath
    if ($dir -and -not (Test-Path -LiteralPath $dir -PathType Container)) {
        New-Item -ItemType Directory -Path $dir -Force | Out-Null
    }
    $deadline = [DateTime]::UtcNow.AddMilliseconds([Math]::Max(0, $TimeoutMs))
    while ($true) {
        try {
            $stream = [System.IO.File]::Open($lockPath, [System.IO.FileMode]::OpenOrCreate, [System.IO.FileAccess]::ReadWrite, [System.IO.FileShare]::None)
            return @{ Stream = $stream; Path = $lockPath; Acquired = $true }
        } catch [System.IO.IOException] {
            if ([DateTime]::UtcNow -ge $deadline) {
                return @{ Stream = $null; Path = $lockPath; Acquired = $false }
            }
            Start-Sleep -Milliseconds 100
        } catch {
            return @{ Stream = $null; Path = $lockPath; Acquired = $false }
        }
    }
}

function Exit-FileLock {
    param($Lock)
    if ($null -eq $Lock) { return }
    if ($null -ne $Lock.Stream) {
        try { $Lock.Stream.Dispose() } catch { }
    }
}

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
    try {
        $tail = @(Get-Content -Path $Path -Tail 500)
        Write-AtomicTextFile -Path $Path -Text (($tail -join [Environment]::NewLine) + [Environment]::NewLine)
    } catch { }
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

