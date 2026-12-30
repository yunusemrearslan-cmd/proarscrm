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

