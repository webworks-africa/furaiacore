#!/bin/bash
set -euo pipefail
cd /var/www/html
mode="${1:-api}"
case "$mode" in api|worker|refresher|migrate|bootstrap|staff-keys) ;; *) echo 'Unknown workload' >&2; exit 64;; esac
if [ "$mode" = staff-keys ]; then exec /bin/bash infrastructure/container/staff-keys.sh; fi
if [ "$mode" = bootstrap ]; then exec php infrastructure/container/bootstrap-db.php; fi
php infrastructure/container/preflight.php "$mode"
# Secrets arrive at startup. Never cache configuration in the build image.
php artisan config:cache
php artisan package:discover --no-interaction
if [ "$mode" = api ]; then exec apache2-foreground; fi
if [ "$mode" = migrate ]; then
    php artisan migrate --force --no-interaction
    exec php artisan furaia:apply-grants --no-interaction
fi
child=''
stop() {
    trap - TERM INT
    if [ -n "$child" ]; then kill -TERM "$child" 2>/dev/null || true; wait "$child" || true; fi
    exit 0
}
trap stop TERM INT
if [ "$mode" = refresher ]; then
    php artisan governance:refresh-flag &
    child=$!
    echo "$child" > storage/refresher.pid
    wait "$child"
    exit $?
fi
# Real outbox application worker, rather than Laravel's unused queue backend.
# Each process is bounded. Failed commands exit so ECS can restart the task.
while true; do
    for command in furaia:outbox-publish furaia:expire-holds furaia:expire-maker-checker-cases; do
        timeout --signal=TERM --kill-after=5s 60s php artisan "$command" --no-interaction &
        child=$!
        wait "$child"
        child=''
    done
    date +%s > storage/worker.heartbeat
    sleep 5 &
    child=$!
    wait "$child"
    child=''
done
