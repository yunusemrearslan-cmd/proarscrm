# Proars CRM - ortak log yardimcisi
# Log dosyasini son N satirda tutar; boylece dosya sinirsiz buyumez.

function Trim-LogFile {
    param(
        [Parameter(Mandatory = $true)][string]$Path,
        [int]$Keep = 500
    )
    if (-not (Test-Path -LiteralPath $Path)) { return }
    Set-Content -Path $Path -Value (Get-Content -Path $Path -Tail $Keep) -Encoding UTF8
}
