#!/usr/bin/env bash
# Sync dev source to the live deployed copy.
# Usage: bash tools/sync_to_xampp.sh
set -euo pipefail

SRC="C:/dev/Proars CRM"
DST="C:/Users/yunemar/Documents/Proars CRM"

cp -r "$SRC/crm/." "$DST/crm/"
cp -r "$SRC/portal/." "$DST/portal/"

echo "Synced dev source to $DST"
