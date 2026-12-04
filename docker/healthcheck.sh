#!/bin/sh
# Container health check. The web role answers on Laravel's /up route; the
# worker and scheduler are healthy while their artisan process is PID 1.
role="$(cat /tmp/container-role 2>/dev/null || echo starting)"

case "$role" in
    web)
        exec curl -fsS -o /dev/null "http://127.0.0.1:${PORT:-8080}/up"
        ;;
    worker | scheduler)
        # Healthy while an artisan process runs anywhere in the container. With
        # WORKER_PROCESSES > 1 the worker's PID 1 is the entrypoint shell, not
        # artisan, so checking only PID 1 failed every time and Swarm kept
        # replacing the container (dozens piled up and filled the server's RAM).
        # "[a]rtisan" keeps grep from matching its own command line.
        for cmdline in /proc/[0-9]*/cmdline; do
            tr '\0' ' ' < "$cmdline" 2>/dev/null | grep -q "[a]rtisan" && exit 0
        done
        exit 1
        ;;
    *)
        # Entrypoint has not chosen a role yet (or this is a one-off command).
        exit 1
        ;;
esac
