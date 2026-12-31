#!/bin/sh
# Packs the OpenCart extension. OpenCart takes the folder name from the file name, so the name must stay auxoraship.ocmod.zip.
set -e
cd "$(dirname "$0")/../stores/opencart"
out=../../web/public/downloads/auxoraship.ocmod.zip
mkdir -p ../../web/public/downloads
rm -f "$out"
find . -exec touch -t 202601010000 {} +
find . -type f | sort | sed 's#^\./##' | zip -q -X "$out" -@
echo "web/public/downloads/auxoraship.ocmod.zip"
