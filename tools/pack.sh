#!/bin/bash
# Makes the one-file installer for CloudPanel from the last commit: tools/pack.sh /tmp/auxoraship-install.sh
set -euo pipefail
cd "$(dirname "$0")/.."
out=${1:?Give the file to write}
{ cat deploy/cloudpanel.sh; git archive --format=tar HEAD backend web docs deploy | gzip -9 | base64; } > "$out"
