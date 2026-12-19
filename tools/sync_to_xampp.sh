#!/usr/bin/env bash
# Sync workspace source to the XAMPP deployed copy.
# Usage: bash tools/sync_to_xampp.sh
set -euo pipefail

SRC="C:/Users/yunemar/Documents/Proars CRM"
DST="C:/xampp/htdocs/crm"

cp -r "$SRC/crm/." "$DST/crm/"
cp -r "$SRC/portal/." "$DST/portal/"

echo "Synced workspace to $DST"
