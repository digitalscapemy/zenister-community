#!/bin/sh
# Container health check. The web role answers on Laravel's /up route; the
# worker and scheduler are healthy while their artisan process is PID 1.
role="$(cat /tmp/container-role 2>/dev/null || echo starting)"

case "$role" in
    web)
        exec curl -fsS -o /dev/null "http://127.0.0.1:${PORT:-8080}/up"
        ;;
    worker | scheduler)
        tr '\0' ' ' < /proc/1/cmdline | grep -q "artisan"
        ;;
    *)
        # Entrypoint has not chosen a role yet (or this is a one-off command).
        exit 1
        ;;
esac
