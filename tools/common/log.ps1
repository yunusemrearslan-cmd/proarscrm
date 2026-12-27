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

