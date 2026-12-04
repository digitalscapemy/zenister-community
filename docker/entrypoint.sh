#!/bin/sh
# Entrypoint of the production image.
#
#   web | worker | scheduler    start that role (also selectable with CONTAINER_ROLE)
#   anything else               run it as a command, e.g. `php artisan migrate --force`
#
# Environment toggles (all optional):
#
#   CONTAINER_ROLE     web (default) | worker | scheduler
#   RUN_MIGRATIONS     true (default) | false   web role only: `migrate --force` at start
#   INERTIA_SSR_ENABLED true (default) | false  web role only: run the SSR server
#   CACHE_CONFIG       false (default) | true   run `config:cache` at start; read the
#                                               warning in docs/DEPLOY.md before enabling
#   DB_WAIT_SECONDS    60    how long to wait for the database before giving up
#   WORKER_COMMAND     queue:work   long-lived worker; it re-reads the admin settings
#                                   before every job (docs/DEPLOY.md, section 1)
#   WORKER_ARGS        --tries=3 --timeout=60 --sleep=1
#   WORKER_PROCESSES   3     queue workers in the one container. Publishing waits
#                            a few seconds inside a job for a platform to be ready
#                            (config/publishing.php, `poll`), so one worker alone
#                            would make every other post wait behind it.
#   WORKER_QUEUES      the queues to work, comma separated. Default: all of them,
#                      one publish queue per platform first (`php artisan
#                      publishing:queues`). Set it to give a platform workers of
#                      its own, e.g. a second worker service with
#                      WORKER_QUEUES=publish-threads,publish-instagram
set -e

cd /app

case "${1:-}" in
    web | worker | scheduler)
        role="$1"
        ;;
    "")
        role="${CONTAINER_ROLE:-web}"
        ;;
    *)
        exec "$@"
        ;;
esac

case "$role" in
    web | worker | scheduler) ;;
    *)
        echo "entrypoint: unknown role '$role' (use web, worker or scheduler)" >&2
        exit 64
        ;;
esac

log() {
    echo "entrypoint[$role]: $*"
}

echo "$role" > /tmp/container-role

# A volume mounted over storage/ starts empty: make sure the tree exists.
mkdir -p storage/app/public storage/app/private storage/logs \
    storage/framework/cache/data storage/framework/sessions storage/framework/views

if [ -z "${APP_KEY:-}" ]; then
    # The app does boot without a key, but nothing it stores encrypted (admin
    # settings, connector credentials, sessions) would work: refuse to start.
    echo "entrypoint: APP_KEY is not set. Generate one with either of:" >&2
    echo "  docker run --rm <this image> php artisan key:generate --show" >&2
    echo "  echo \"base64:\$(openssl rand -base64 32)\"" >&2
    exit 78
fi

php artisan storage:link --force >/dev/null

# The database may still be starting (first deploy, host reboot).
wait_seconds="${DB_WAIT_SECONDS:-60}"
waited=0
until php artisan db:show >/dev/null 2>&1; do
    if [ "$waited" -ge "$wait_seconds" ]; then
        log "database not reachable after ${wait_seconds}s"
        php artisan db:show || true
        exit 69
    fi
    sleep 2
    waited=$((waited + 2))
done

if [ "$role" = "web" ]; then
    if [ "${RUN_MIGRATIONS:-true}" = "true" ]; then
        log "running migrations"
        php artisan migrate --force
    fi
else
    # Workers and the scheduler must not start on a schema that is not there
    # yet; the web role (or a manual `migrate`) creates it.
    until php artisan migrate:status >/dev/null 2>&1; do
        if [ "$waited" -ge "$wait_seconds" ]; then
            log "migrations table still missing after ${wait_seconds}s; has the web role migrated?"
            exit 69
        fi
        sleep 2
        waited=$((waited + 2))
    done
fi

# Caches are built at start, not at image build, because they depend on the
# runtime environment. Each container builds its own copy.
if [ "${CACHE_CONFIG:-false}" = "true" ]; then
    php artisan config:cache
fi
php artisan route:cache
php artisan view:cache
php artisan event:cache
php artisan filament:optimize

case "$role" in
    web)
        # Server rendering of the public site (AppServiceProvider::configureSsr).
        # Restarted if it stops; while it is down, pages fall back to browser
        # rendering, so the site never goes offline because of it.
        if [ "${INERTIA_SSR_ENABLED:-true}" = "true" ] && [ -f bootstrap/ssr/ssr.js ]; then
            log "starting the Inertia SSR server"
            (while true; do php artisan inertia:start-ssr || true; sleep 2; done) &
        fi
        log "starting FrankenPHP on :${PORT:-8080}"
        exec frankenphp run --config /etc/caddy/Caddyfile --adapter caddyfile
        ;;
    worker)
        queues="${WORKER_QUEUES:-}"
        if [ -z "$queues" ]; then
            queues="$(php artisan publishing:queues 2>/dev/null || true)"
        fi
        if [ -z "$queues" ]; then
            queues="publish,media,default"
        fi
        # shellcheck disable=SC2086
        set -- php artisan ${WORKER_COMMAND:-queue:work} --queue="$queues" ${WORKER_ARGS:---tries=3 --timeout=60 --sleep=1}
        processes="${WORKER_PROCESSES:-3}"
        log "starting $processes x: $*"
        if [ "$processes" -le 1 ] 2>/dev/null; then
            exec "$@"
        fi
        pids=""
        i=0
        while [ "$i" -lt "$processes" ]; do
            "$@" &
            pids="$pids $!"
            i=$((i + 1))
        done
        # Stop: every worker finishes its job and exits. One worker stopping on
        # its own ends the container, so the platform starts a fresh one.
        # shellcheck disable=SC2086
        trap 'kill -TERM $pids 2>/dev/null; wait; exit 0' TERM INT
        while :; do
            for pid in $pids; do
                if ! kill -0 "$pid" 2>/dev/null; then
                    log "worker $pid stopped; stopping the others"
                    # shellcheck disable=SC2086
                    kill -TERM $pids 2>/dev/null || true
                    wait
                    exit 1
                fi
            done
            sleep 5 &
            wait $! || true
        done
        ;;
    scheduler)
        log "starting: php artisan schedule:work"
        exec php artisan schedule:work
        ;;
esac
