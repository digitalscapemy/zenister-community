# Deploying Zenister (VPS + Easypanel)

This is the production setup for the image built by `docker/Dockerfile`.

The quickest way to run it on one server is `docker-compose.yml` (see
[Local smoke test](#local-smoke-test) and the README). The Easypanel steps below
show the same image on a VPS managed with Easypanel; any platform that runs a
Docker image with environment variables works the same way. Where a screen or
option name may differ in your Easypanel version it says "untested".

## 1. What runs

One image, three roles. The role is chosen with the `CONTAINER_ROLE`
environment variable (or by passing `web`, `worker` or `scheduler` as the
container command).

| Role        | Process                                   | Port | Count                 |
| ----------- | ----------------------------------------- | ---- | --------------------- |
| `web`       | FrankenPHP, classic mode                  | 8080 | 1 (see section 9)     |
| `worker`    | `php artisan queue:work`                  | —    | 1 or more             |
| `scheduler` | `php artisan schedule:work`               | —    | exactly 1             |

Plus two managed services: PostgreSQL 17 and Redis (or Valkey 8).

The image runs as the non-root user `www-data`, listens on an unprivileged port
and expects TLS to be terminated by the proxy in front of it (Traefik on
Easypanel).

### Admin settings and long-lived processes

Settings saved in `/admin` (integration keys, sign-in switches, the mail
transport) are written over `config()` when the framework boots
(`App\Providers\SettingsServiceProvider`). A process that boots once and then
keeps running would hold on to the values it booted with, so the app checks
for changes itself:

- Every save puts a new version in the shared cache
  (`system_settings.version`).
- Each web request (`ApplySystemSettings` middleware) and each queued job
  (a `JobProcessing` / `Looping` listener) compares that version with the one
  the process last applied: one cache read. When it differs, the settings are
  read and applied again, and mailers and sign-in drivers built from the old
  values are dropped.

This is why `CACHE_STORE` must be `redis` or `database`: with `file` or
`array` each container would have its own version and never see another
container's save.

What runs today:

- **Worker** runs the long-lived `queue:work`. It picks up an admin save
  before the next job, without a restart, and finishes the job it is running
  when the container is stopped. Tested: a single `queue:work` process saw
  three different values of one setting across three jobs while an admin
  changed it between them (dev stack, database queue and cache), and the same
  with the production image on Redis (see [Local smoke test](#local-smoke-test)).
  `WORKER_COMMAND=queue:listen` brings back one process per job if you ever
  need it. A worker still runs the **code** it started with: after a deploy
  the worker container must be replaced, which a redeploy does.
- **Web** still runs FrankenPHP in classic mode: the framework boots for
  every request, like PHP-FPM. `docs/ARCHITECTURE.md` plans Octane + FrankenPHP
  worker mode, Horizon and Reverb; none of those packages are installed yet.
  The settings check above removes the known blocker for worker mode, but
  nothing else in the app has been tested under Octane, so do not switch
  without testing it.
- **Scheduler** runs `schedule:work`, which starts a fresh process for each
  run.

### Why `config:cache` is off by default

The entrypoint runs `route:cache`, `view:cache`, `event:cache` and
`filament:optimize` at start. It does **not** run `config:cache` unless
`CACHE_CONFIG=true`. Tested result with `config:cache` on, in the smoke stack:

- `config:cache` boots the app, so values saved in `/admin` are baked into
  `bootstrap/cache/config.php` — a saved Sendscape API key appeared there in
  plain text, although it is stored encrypted in the database.
- After the admin then removed that key and switched Sendscape off,
  `config('mail.default')` was still `sendscape` and the key was still set,
  because "fall back to the environment value" now falls back to the baked
  value. Without the config cache the same steps gave `log` and `null`.

So leave `CACHE_CONFIG` unset. The cost is small: there is no `.env` file to
parse in the container, and the config files are in OPcache. The version
check described above does not change this: a cached config file would still
hold decrypted secrets on disk.

## 2. Before you start

- A VPS with Easypanel installed, and a domain (for example `app.example.com`)
  whose DNS A record points at the VPS.
- The code in a GitHub repository that Easypanel can read.
- An application key. Generate it on any machine with OpenSSL, or with the
  image itself (artisan boots without a key for exactly this command; the
  three roles still refuse to start without one):

    ```bash
    echo "base64:$(openssl rand -base64 32)"
    # or
    docker run --rm <image> php artisan key:generate --show
    ```

  Keep this value safe and never change it casually: everything saved in
  `/admin` → Integrations and Connectors is encrypted with it, and passkeys
  use it too. If it is lost, those saved credentials cannot be read any more.
  To rotate it, put the old value in `APP_PREVIOUS_KEYS`.

## 3. Create the services in Easypanel

Create one project (for example `zenister`) and five services in it.

### 3.1 Postgres

Add a **Postgres** service (version 17). Note the internal host name, database,
user and password that Easypanel shows; they go into `DB_*` below. Do not
expose it to the internet.

### 3.2 Redis

Add a **Redis** service (Valkey works the same; the app talks the Redis
protocol through the `phpredis` extension). Note the internal host name and
password for `REDIS_*`.

### 3.3 App service `web`

- Source: the GitHub repository and branch (`main`).
- Build: **Dockerfile**, file path `docker/Dockerfile`, build context the
  repository root. (Untested: the exact field names in Easypanel.)
- Environment: the shared block from section 4, plus `CONTAINER_ROLE=web`.
- Domain: your domain, HTTPS on, target port **8080**.
- Mount: a **volume** at `/app/storage/app` (uploaded files until media moves
  to R2). Use a named volume, not a host bind mount: the container runs as
  `www-data` (uid 33) and a root-owned bind mount would not be writable.
  (Untested on Easypanel.)

### 3.4 App service `worker`

Same source, build and environment as `web`, with `CONTAINER_ROLE=worker`. No
domain. Mount the same volume at `/app/storage/app` if Easypanel lets two
services share one; otherwise leave it out until a feature needs files in jobs.

### 3.5 App service `scheduler`

Same again with `CONTAINER_ROLE=scheduler`. No domain, one replica only.

Each of the three app services builds the same Dockerfile, so one push means
three builds. That is acceptable for now. Later, CI can build once, push to
GHCR and Easypanel can pull that image by tag (the plan in
`ARCHITECTURE.md`); that is not set up.

## 4. Environment variables

Set the same block on `web`, `worker` and `scheduler`. Only `CONTAINER_ROLE`
differs.

### 4.1 Required

| Variable                 | Value / example                     | What it is for                                                                                         |
| ------------------------ | ----------------------------------- | ------------------------------------------------------------------------------------------------------ |
| `CONTAINER_ROLE`         | `web` / `worker` / `scheduler`      | Which process this container runs                                                                      |
| `APP_KEY`                | `base64:…` (section 2)              | Encryption key. Must be identical on all three services                                                |
| `APP_URL`                | `https://app.example.com`           | Base URL for links in email, OAuth callbacks and the passkey relying-party ID. No trailing slash       |
| `TRUSTED_PROXIES`        | `*`                                 | Makes Laravel trust Traefik's `X-Forwarded-*` headers. Without it the app builds `http://` links       |
| `DB_CONNECTION`          | `pgsql`                             | Database driver                                                                                        |
| `DB_HOST`                | internal host of the Postgres service | Database host                                                                                        |
| `DB_PORT`                | `5432`                              | Database port                                                                                          |
| `DB_DATABASE`            | from Easypanel                      | Database name                                                                                          |
| `DB_USERNAME`            | from Easypanel                      | Database user                                                                                          |
| `DB_PASSWORD`            | from Easypanel                      | Database password                                                                                      |
| `REDIS_HOST`             | internal host of the Redis service  | Redis host                                                                                             |
| `REDIS_PORT`             | `6379`                              | Redis port                                                                                             |
| `REDIS_PASSWORD`         | from Easypanel                      | Redis password                                                                                         |
| `SESSION_DRIVER`         | `redis`                             | Where sessions live. The image has no shared disk, so not `file`                                       |
| `CACHE_STORE`            | `redis`                             | Cache. Must be `redis` or `database` so all three services share it (admin settings are cached there)  |
| `QUEUE_CONNECTION`       | `redis`                             | Queue the worker reads                                                                                 |
| `SESSION_SECURE_COOKIE`  | `true`                              | Session cookie over HTTPS only                                                                         |
| `MAIL_FROM_ADDRESS`      | `hello@your-domain`                 | Sender address; can instead be set in `/admin` → Integrations → Sendscape                              |
| `MAIL_FROM_NAME`         | `Zenister`                          | Sender name; can instead be set in `/admin`                                                            |

`DB_URL` and `REDIS_URL` can replace the separate host/port/user/password
variables if you prefer one connection string.

**Never set `ADMIN_REQUIRE_2FA` in production.** `/admin` only opens for a
superadmin who has two-factor authentication on (or a passkey). The variable
exists so a developer machine can switch that off: it is read only when
`APP_ENV=local`, and the image sets `APP_ENV=production`, where the rule is
always enforced whatever the variable says. Leave both alone.

Already set inside the image, override only if needed: `APP_ENV=production`,
`APP_DEBUG=false`, `LOG_CHANNEL=stderr` (logs go to the container log, which
Easypanel shows), `PORT=8080`.

### 4.2 Optional

| Variable                  | Default            | What it is for                                                                                   |
| ------------------------- | ------------------ | ------------------------------------------------------------------------------------------------ |
| `APP_NAME`                | `Laravel`          | Name in email and page titles. Set `Zenister`                                                    |
| `APP_PREVIOUS_KEYS`       | —                  | Comma-separated old `APP_KEY` values, for key rotation                                           |
| `LOG_LEVEL`               | `debug`            | Set `info` in production                                                                         |
| `SESSION_LIFETIME`        | `120`              | Minutes before an idle session expires                                                           |
| `SESSION_DOMAIN`          | —                  | Only needed to share the cookie across subdomains                                                |
| `FILESYSTEM_DISK`         | `local`            | Default disk; `local` writes under `/app/storage/app` (the volume)                               |
| `BCRYPT_ROUNDS`           | `12`               | Password hashing cost                                                                            |
| `REDIS_QUEUE_RETRY_AFTER` | `90`               | Seconds before an unfinished job is handed out again. Keep it above the worker `--timeout`       |
| `RUN_MIGRATIONS`          | `true`             | `web` only: run `php artisan migrate --force` at container start                                 |
| `CACHE_CONFIG`            | `false`            | Run `config:cache` at start. Leave off (section 1)                                               |
| `DB_WAIT_SECONDS`         | `60`               | How long the entrypoint waits for the database before exiting                                    |
| `WORKER_COMMAND`          | `queue:work`       | `worker` only. `queue:listen` starts one process per job instead (section 1)                     |
| `WORKER_ARGS`             | `--tries=3 --timeout=60 --sleep=1` | `worker` only: arguments for the queue command                                   |
| `WORKER_PROCESSES`        | `3`                | `worker` only: queue workers in the container. A publish waits a few seconds in its job for the platform (config `publishing.poll`), so keep more than one |
| `WORKER_QUEUES`           | all queues         | `worker` only: the queues to work, comma separated. Default: every platform's publish queue (`publish-facebook`, `publish-threads`, ...) then the shared ones, from `php artisan publishing:queues`. To give a platform workers of its own, add a worker service with e.g. `WORKER_QUEUES=publish-threads` |
| `PUBLISH_QUEUE_PER_PLATFORM` | `true`         | `false` puts every publish job back on one queue (`PUBLISH_QUEUE`)                                      |

### 4.3 Integrations: environment or `/admin`

Every value in this table can be left out of the environment and entered in
`/admin` → Integrations instead, where it is stored encrypted and takes effect
without a deploy. A value saved in `/admin` wins over the environment variable.
Prefer `/admin`; the variables exist as a fallback.

| Variable(s)                                                                 | `/admin` → Integrations | Notes                                                                 |
| --------------------------------------------------------------------------- | ----------------------- | --------------------------------------------------------------------- |
| `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GOOGLE_SIGN_IN_ENABLED`        | Google sign-in          | `GOOGLE_REDIRECT_URI` defaults to `/auth/google/callback`             |
| `GITHUB_CLIENT_ID`, `GITHUB_CLIENT_SECRET`, `GITHUB_SIGN_IN_ENABLED`        | GitHub sign-in          | `GITHUB_REDIRECT_URI` defaults to `/auth/github/callback`             |
| `SENDSCAPE_API_KEY`, `SENDSCAPE_WEBHOOK_SECRET`, `MAIL_MAILER=sendscape`    | Sendscape               | `SENDSCAPE_BASE_URL` (default `https://api.sendscape.ai/v1`) and `SENDSCAPE_TIMEOUT` (15) are environment-only |
| `STRIPE_KEY`, `STRIPE_SECRET`, `STRIPE_WEBHOOK_SECRET`, `STRIPE_MODE`       | Stripe                  | Billing gateway; only used when `SELF_HOSTED=false`                    |
| `CHIP_BRAND_ID`, `CHIP_API_KEY`, `CHIP_WEBHOOK_PUBLIC_KEY`, `CHIP_MODE`     | CHIP                    | Billing gateway for MYR; only used when `SELF_HOSTED=false`            |
| `R2_ACCOUNT_ID`, `R2_ACCESS_KEY_ID`, `R2_SECRET_ACCESS_KEY`, `R2_BUCKET`, `R2_PUBLIC_URL` | Cloudflare R2 | Media storage (instead of the local disk)                              |
| `TURNSTILE_SITE_KEY`, `TURNSTILE_SECRET_KEY`, `TURNSTILE_ENABLED`           | Cloudflare Turnstile    | Bot check on the register and password forms                           |
| `SENTRY_LARAVEL_DSN`, `SENTRY_ENVIRONMENT`, `SENTRY_ENABLED`                | Sentry                  | Errors from web, worker and scheduler; set in /admin (DSN + Enabled)  |
| `POSTHOG_PROJECT_KEY`, `POSTHOG_HOST`, `POSTHOG_ENABLED`                    | PostHog                 | Page views and masked clicks; set in /admin (key, host, Enabled)      |

Connector app credentials (Meta, TikTok, LinkedIn and so on) have no
environment variables at all; they are entered in `/admin` → Connectors.

Mail before Sendscape is configured: `MAIL_MAILER` defaults to `log`, which
only writes messages to the log. Nobody receives a verification or reset email
until Sendscape is enabled in `/admin` (or `MAIL_MAILER=sendscape` plus
`SENDSCAPE_API_KEY` is set). Plain SMTP also works through `MAIL_MAILER=smtp`
and `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_SCHEME`.

## 5. Domain and HTTPS

- Add the domain on the `web` service with HTTPS enabled; Easypanel's Traefik
  requests the Let's Encrypt certificate. Target port is 8080.
- `APP_URL` must be the same `https://` address, and `TRUSTED_PROXIES=*` must be
  set. Tested locally: with `X-Forwarded-Proto: https` and a forwarded host,
  redirects and asset URLs came out as `https://<forwarded host>/…`.
- `*` is safe only because the container is reachable through the proxy alone.
  Do not publish port 8080 on the host.
- Passkeys are bound to the host name in `APP_URL`. Changing the domain later
  invalidates registered passkeys.
- **The client's IP address must reach the app.** Sign-in, registration and
  password-reset limits count per IP address (`ProtectAuthForms`, the `login`
  limiter). Traefik on its own passes the real address on. If a CDN or another
  proxy (Cloudflare, for one) sits in front of Traefik, list that proxy's
  address ranges under Traefik's `forwardedHeaders.trustedIPs`; otherwise every
  visitor appears to come from the proxy and shares one limit.

### Security headers

`App\Http\Middleware\SecurityHeaders` adds `X-Content-Type-Options`,
`Referrer-Policy`, `X-Frame-Options: DENY`, `Permissions-Policy`, a
`Content-Security-Policy` on the app's pages and, on https outside `local`,
`Strict-Transport-Security`. Settings are in `config/security.php`:

| Variable                     | Default    | What it is for                                                                                  |
| ---------------------------- | ---------- | ----------------------------------------------------------------------------------------------- |
| `SECURITY_HSTS`              | `true`     | Send `Strict-Transport-Security` on https                                                       |
| `SECURITY_HSTS_MAX_AGE`      | `31536000` | Its `max-age`, in seconds                                                                       |
| `SECURITY_HSTS_SUBDOMAINS`   | `false`    | Add `includeSubDomains`. Only when every subdomain of the domain is on https                    |
| `SECURITY_CSP`               | `true`     | Send the Content-Security-Policy                                                                |
| `SECURITY_CSP_REPORT_ONLY`   | `false`    | Send it as report-only (nothing is blocked): for trying a policy change on staging              |
| `SECURITY_CSP_SCRIPT_SRC`, `…_STYLE_SRC`, `…_CONNECT_SRC`, `…_IMG_SRC`, `…_FONT_SRC`, `…_FRAME_SRC` | — | Extra sources for a directive, space separated (an error reporter or analytics script added later) |

The policy has not been exercised in a browser against every screen. Deploy to
staging with `SECURITY_CSP_REPORT_ONLY=true` first and watch the browser
console for violations before enforcing it.

## 6. First deploy

1. Deploy Postgres and Redis and wait until they are running.
2. Deploy `web`. At start it waits for the database, runs the migrations,
   builds the route, view and event caches and starts the server. Check the log
   for `starting FrankenPHP on :8080`, then open `https://app.example.com/up`:
   it must return 200.
3. Deploy `worker` and `scheduler`. They wait until the migrations table
   exists, so the order matters only on the very first deploy.
4. Register the first account at `https://app.example.com/register`.
5. Make that account a superadmin. Open a console on the `web` service
   (Easypanel's service console; untested) and run:

    ```bash
    php artisan zenister:make-superadmin you@example.com
    ```

   The user must already exist. Use `--revoke` to remove the access again.
   Both are written to the audit log.
6. Turn on two-factor authentication for that account: sign in, open
   **Settings → Security**, and enable two-factor authentication (or add a
   passkey). `/admin` does not open without it: a superadmin without a second
   factor is sent to that Security page with a notice, and signed-out visitors
   to `/admin` are redirected to `/login`. Store the recovery codes: if the
   only superadmin loses their authenticator, another superadmin has to reset
   it from `/admin` → Users → Reset two-factor, or you run
   `php artisan tinker` on the server.
7. In `/admin` → Integrations set up, in this order:
    - **Sendscape**: API key, webhook signing secret, from address (on a sender
      domain verified in Sendscape), then switch "Send all mail through
      Sendscape" on. In Sendscape, add a webhook pointing at
      `https://app.example.com/webhooks/sendscape` for bounce and complaint
      events, using the same signing secret.
    - **Google sign-in**: in Google Cloud Console add the authorized redirect
      URI `https://app.example.com/auth/google/callback`, then enter the client
      ID and secret and switch it on.
    - **GitHub sign-in**: in the GitHub OAuth app set the authorization
      callback URL to `https://app.example.com/auth/github/callback`, then
      enter the client ID and secret and switch it on.

   The callback pattern is `/auth/{provider}/callback`. (Sending real mail
   through Sendscape and completing a real OAuth round trip have not been
   tested against this image.)

## 7. Updating

1. Push to the deployed branch and deploy `web` first (or let Easypanel
   auto-deploy; untested). The new `web` container runs pending migrations
   before it starts serving.
2. Deploy `worker` and `scheduler` so they run the same code.

Rules that keep this safe:

- Write migrations so the previous release still works with the new schema
  (add first, remove in a later release). During a deploy the old `worker` can
  be running against the new schema for a short time.
- With more than one `web` replica, set `RUN_MIGRATIONS=false` on the service
  and run `php artisan migrate --force` once from a console before deploying,
  so two containers never migrate at the same time.
- A rollback is a redeploy of the previous commit. Migrations are not rolled
  back automatically.
- Whether Easypanel waits for the image's health check before switching
  traffic has not been tested. Expect a few seconds of downtime per deploy
  until it has.

## 8. Backups

What must be backed up:

| What                                   | Why                                                                           |
| -------------------------------------- | ----------------------------------------------------------------------------- |
| The Postgres database                  | All application data, including the encrypted admin settings                  |
| `APP_KEY`                              | Without it the encrypted settings and connector credentials are unreadable    |
| The volume at `/app/storage/app`       | Uploaded files, until media is stored in R2                                   |

Redis holds sessions, cache and queued jobs. Losing it signs everyone out and
drops jobs that were waiting; it does not need a backup.

- Easypanel's Postgres service offers scheduled backups to S3-compatible
  storage (untested here). Turn it on, send it off the VPS, and run a restore
  once to prove it works.
- Manual dump from the Postgres service console:

    ```bash
    pg_dump -U "$POSTGRES_USER" -Fc "$POSTGRES_DB" > /tmp/zenister-$(date +%F).dump
    ```

  and restore with `pg_restore --clean --if-exists -U <user> -d <database> <file>`.
- Store `APP_KEY` in a password manager, separately from the database backups.

## 9. Scaling notes

- `web` can run more than one replica: sessions, cache and queue are in Redis.
  Files on the local disk are not shared between replicas, so move media to R2
  first, and read the migration rule in section 7.
- `worker` can run more than one replica.
- `scheduler` must stay at one replica.
- The image contains no `ffmpeg` and no Horizon, Reverb or Octane; they are
  planned in `ARCHITECTURE.md` and get added with the features that need them.

## 10. Health checks

The image has a Docker `HEALTHCHECK`:

- `web`: `GET http://127.0.0.1:8080/up` (Laravel's health route) must succeed.
  `/up` proves the framework boots; it does not query the database.
- `worker` and `scheduler`: healthy while their artisan process is the
  container's main process. If it exits, the container exits and is restarted.

## Local smoke test

`docker-compose.yml` runs the production image with its own Postgres and
Valkey as the compose project `zenister`, separate from the dev stack. It reads
`APP_KEY`, `APP_URL` and `DB_PASSWORD` from an env file
(`.env.selfhost.example` lists them):

```bash
cp .env.selfhost.example .env.selfhost      # fill it in
docker compose --env-file .env.selfhost up -d --build
# ... http://127.0.0.1:8091
docker compose --env-file .env.selfhost down -v
```

Observed on 2026-11-25 with this stack:

- `/up` 200; `/login` 200 and all 32 files it references (CSS, JS, fonts, icons) 200;
  `/admin` 302 to `/login`; `/.env` 404.
- Registration over HTTP worked (302 to the new workspace's Plan page); after
  `zenister:make-superadmin`, `/admin` returned 200 and its Filament and
  Livewire assets 200.
- The worker took a job from Redis and finished it; worker and scheduler ran
  as `www-data` with no restarts.
- Hashed build assets were served with `Cache-Control: immutable` and zstd
  compression.

Observed later on 2026-11-25, after the worker became `queue:work` and `/admin`
began to require two-factor authentication:

- The worker's main process was `php artisan queue:work --tries=3 --timeout=60
  --sleep=3` and it ran six jobs without a restart. Between the jobs a setting
  was saved, changed and removed from the `web` container (Redis cache and
  queue): the jobs saw, in order, the default value twice, the first saved
  value, the second saved value together with `mail.default = sendscape`, and
  the default value twice again.
- A superadmin without two-factor authentication got `302` to
  `/settings/security` from `/admin` and `/admin/users`. With two-factor on,
  `/admin` and `/admin/audit-log` returned 200, and the audit log listed
  `workspace.created`, `admin.user.superadmin_granted` and `auth.login`.
  (Two-factor was switched on directly in the database for this check, not
  through the Security page.)
- With `ADMIN_REQUIRE_2FA=false` in the environment, the rule still applied
  (`APP_ENV=production`).
- `docker run --rm -e APP_KEY= zenister:local php artisan key:generate
  --show` printed a key; the `web` role without a key exited with the message
  that says how to generate one.
