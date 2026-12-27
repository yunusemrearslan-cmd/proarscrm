# Proars CRM - ortak log yardimcisini yukler.
# Tek yerde kontrol: dosya yoksa net hata verir ve cikis kodu 1 olur.
# Kullanim: . (Join-Path (Split-Path -Parent $PSScriptRoot) 'common\load-log.ps1')

$helper = Join-Path $PSScriptRoot 'log.ps1'
if (-not (Test-Path -LiteralPath $helper)) {
    Write-Error "Ortak log yardimcisi bulunamadi: $helper"
    exit 1
}
. $helper
