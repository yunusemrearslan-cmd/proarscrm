# Proars CRM - ortak log yardimcisini yukler; dosya yoksa script 1 koduyla durur.
$helper = Join-Path $PSScriptRoot 'log.ps1'
if (-not (Test-Path -LiteralPath $helper)) { throw "Ortak log yardimcisi bulunamadi: $helper" }
. $helper
