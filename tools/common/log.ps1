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
    Set-Content -Path $Path -Value (Get-Content -Path $Path -Tail 500) -Encoding UTF8
}


# Log yardimcilari dosyasini varsa yukler; yoksa hata verir ve cikis yapar.
function Import-LogHelper {
    param([string]$ScriptRoot)
    $logHelper = Join-Path (Split-Path -Parent $ScriptRoot) 'common\log.ps1'
    if (-not (Test-Path $logHelper)) {
        Write-Error "Ortak log yardimcisi bulunamadi: $logHelper"
        exit 1
    }
    . $logHelper
}
