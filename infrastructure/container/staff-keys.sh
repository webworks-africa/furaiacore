#!/bin/bash
set -euo pipefail
cd /var/www/html
php infrastructure/container/staff-keys-preflight.php
# The sidecar has its own container filesystem; no application secrets or cached config.
child=''
stop() {
    trap - TERM INT
    if [ -n "$child" ]; then
        kill -TERM "$child" 2>/dev/null || true
        wait "$child" || true
    fi
    exit 0
}
trap stop TERM INT
while true; do
    # timeout forwards termination to the command's process group; hard bound is 20s.
    timeout --signal=TERM --kill-after=5s 15s php artisan staff:refresh-cognito-keys --fetch --no-interaction &
    child=$!
    if wait "$child"; then
        echo 'Staff key refresh completed.'
    else
        echo 'Staff key refresh failed; retained bundle expires at its original timestamp.' >&2
    fi
    child=''
    sleep 60 &
    child=$!
    wait "$child"
    child=''
done
