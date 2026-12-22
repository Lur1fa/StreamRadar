#!/bin/sh
# Keeps the nginx logs small: once an hour, a log over 50 MB becomes <name>.1, replacing the older one.
dir="${1:-/var/log/nginx}"
max_mb="${2:-50}"
interval="${3:-3600}"

while true; do
    for log in "$dir"/access.log "$dir"/error.log; do
        if [ -n "$(find "$log" -size +"${max_mb}"M 2>/dev/null)" ]; then
            mv -f "$log" "$log.1"
            reopen=1
        fi
    done
    [ -z "$reopen" ] || nginx -s reopen
    reopen=
    sleep "$interval"
done
