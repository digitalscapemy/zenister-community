# Zenister

Open-source social media scheduler. Plan and publish to Facebook, Instagram,
Threads, YouTube, TikTok, LinkedIn, X, Pinterest, Bluesky, Mastodon, Telegram,
Tumblr, WordPress and Google Business Profile; answer comments and messages in
one inbox; read insights; automate with flows; and drive it all from a public
REST API or an MCP server for AI agents.

Built with Laravel 13, Inertia, React and Postgres. Licensed under the
[GNU AGPL v3.0](LICENSE).

## Self-hosted or Cloud

Every feature is in this repository and a self-hosted copy has no limits. The
hosted edition, [Zenister Cloud](https://zenister.ai), runs the same code. With
Cloud, the platform apps are already set up and the servers, backups and
updates are taken care of.

|                                           | Self-hosted                                             | Cloud        |
| ----------------------------------------- | ------------------------------------------------------- | ------------ |
| Features                                  | All                                                     | All          |
| Limits                                    | None                                                    | By plan      |
| Platform apps (Meta, Google, TikTok, ...) | Your own, and you go through each platform's app review | Ready to use |
| Servers, backups, updates                 | You                                                     | Us           |

Details: [docs/EDITIONS.md](docs/EDITIONS.md). Platform setup:
[docs/CONNECTORS.md](docs/CONNECTORS.md).

## Self-host with Docker

You need Docker with Compose. This builds the production image and runs it with
Postgres and Valkey.

```bash
git clone https://github.com/digitalscapemy/zenister-community.git && cd zenister-community
cp .env.selfhost.example .env.selfhost
# fill in APP_KEY (echo "base64:$(openssl rand -base64 32)"), APP_URL and DB_PASSWORD
docker compose --env-file .env.selfhost up -d --build
```

Open the app at http://127.0.0.1:8091, register an account, then make it a
superadmin to reach `/admin`:

```bash
docker compose --env-file .env.selfhost exec web php artisan zenister:make-superadmin you@example.com
```

Then, in `/admin`:

- **Connectors**: create a developer app on each platform you want (Meta,
  Google, TikTok, X, ...), paste its credentials and switch the connector on.
  The redirect URL to register with the platform is shown next to each one.
- **Integrations**: mail, file storage (S3 or R2), Google/GitHub sign-in,
  Sentry and PostHog, all optional.

A self-hosted copy has **no plan limits and no billing screens**
(`SELF_HOSTED=true`, the default). Set `SELF_HOSTED=false` if you want to run
the built-in billing engine (Stripe and CHIP) for your own paid service.

Put a reverse proxy with HTTPS in front of it for anything beyond your own
machine; most platforms only accept HTTPS redirect URLs. `docs/DEPLOY.md` covers
every variable, backups and updating.

## Docs

- `docs/ARCHITECTURE.md`, `docs/DATA-MODEL.md`, `docs/API.md` (written in Malay)
- `docs/openapi.yaml`: the public API, also served by the app
- `docs/DEPLOY.md`: production setup (English)
- `docs/CONNECTORS.md`: creating the developer app for each platform
- `docs/EDITIONS.md`: self-hosted and Cloud, feature by feature
- `CHANGELOG.md`: what changed in each release

## Run locally

Everything runs in Docker. You do not need PHP or Node on your machine, and you
should not use a host PHP for this project.

```bash
cp .env.example .env          # first time only
# first time only: put a key in .env (artisan cannot boot without one)
sed -i "s|^APP_KEY=.*|APP_KEY=base64:$(openssl rand -base64 32)|" .env
docker compose -f docker-compose.dev.yml up -d --build
docker compose -f docker-compose.dev.yml exec app php artisan db:seed --class=DemoSeeder
```

The `sed` line works in Git Bash, macOS and Linux. On another shell, run
`openssl rand -base64 32` and paste the result into `.env` as
`APP_KEY=base64:<result>`.

- App: http://127.0.0.1:8090 (demo login `demo@zenister.test` / `zenister-demo-1`)
- Admin panel: http://127.0.0.1:8090/admin (superadmins only, see below)
- Mailpit: http://127.0.0.1:8050
- Postgres on host port 5450, Valkey on 6390

The first start installs Composer and pnpm packages into Docker volumes and builds
the frontend, which takes a few minutes. Later starts skip that and take seconds.

The stack also starts a `worker` (`queue:listen`, runs queued jobs) and a
`scheduler` (`schedule:work`, runs `routes/console.php` every minute). Posts
are only published while both run: the scheduler's `posts:dispatch` claims
what is due in Postgres and queues one job per channel, and the worker
publishes it. Watch them with
`docker compose -f docker-compose.dev.yml logs -f worker scheduler`, or run
one round by hand with `exec app php artisan posts:dispatch`.

After pulling changes that touch dependencies or the frontend:

```bash
docker compose -f docker-compose.dev.yml exec app composer install
docker compose -f docker-compose.dev.yml exec app pnpm install
docker compose -f docker-compose.dev.yml exec app pnpm run build
docker compose -f docker-compose.dev.yml exec app php artisan migrate
```

## Admin panel

`/admin` is a Filament panel for superadmins: users, workspaces, plans,
connectors, integration keys and the audit log. It has no login page of its
own; signed-out visitors are sent to the app's `/login`.

It only opens for a superadmin with two-factor authentication on (or a
passkey); anyone else is sent to Settings → Security to turn it on. On a
developer machine `ADMIN_REQUIRE_2FA=false` in `.env` switches that off, which
is how the demo account gets in. The switch does nothing unless
`APP_ENV=local`.

Give an existing account access (or take it away with `--revoke`):

```bash
docker compose -f docker-compose.dev.yml exec app php artisan zenister:make-superadmin demo@zenister.test
```

Keys saved under `/admin` → Integrations are stored encrypted and override the
matching `.env` values.

## Everyday commands

Run these through the `app` container:

```bash
# PHP
docker compose -f docker-compose.dev.yml exec app php artisan test
docker compose -f docker-compose.dev.yml exec app vendor/bin/pint            # fix code style
docker compose -f docker-compose.dev.yml exec app vendor/bin/pint --test     # check only
docker compose -f docker-compose.dev.yml exec app vendor/bin/phpstan analyse --memory-limit=1G

# Frontend
docker compose -f docker-compose.dev.yml exec app pnpm run build
docker compose -f docker-compose.dev.yml exec app pnpm run check             # lint + format check
docker compose -f docker-compose.dev.yml exec app pnpm run check:fix
docker compose -f docker-compose.dev.yml exec app php artisan wayfinder:generate --with-form
docker compose -f docker-compose.dev.yml exec app pnpm run types:check
```

Tests use an in-memory SQLite database and do not touch the dev Postgres data.
`php artisan test` runs them with Pest. New tests are written in Pest
(`it('...', function () { ... })`, helpers in `tests/Pest.php`); the older
PHPUnit class tests stay as they are and run in the same command. One test or
folder: `php artisan test tests/Feature/Audit`, or `--filter="two-factor"`.
The type check needs the Wayfinder route helpers; the build generates them, or
run `wayfinder:generate --with-form` first.

### Postgres tests

A few tests need a real Postgres because SQLite cannot do what they check
(the publish engine's claim with `FOR UPDATE SKIP LOCKED`, the per-channel
publish lock with two sessions). They live in `tests/Postgres` (group
`postgres`) and run with the rest of the suite:

```bash
docker compose -f docker-compose.dev.yml exec app php artisan test tests/Postgres
docker compose -f docker-compose.dev.yml exec app php artisan test --group=postgres
```

- They use the dev stack's Postgres (host, port and login of the app's `pgsql`
  connection) but **their own database, `zenister_testing`**, created when
  missing, migrated from scratch once per run and emptied before every test.
- The database name never comes from `DB_DATABASE`. It is `PG_TEST_DATABASE`
  (default `zenister_testing`), and any name that does not end in `_testing`
  is refused before anything is connected to, and again after connecting, with
  the name the server reports (`tests/Postgres/PostgresTestDatabase.php`). The
  dev database `zenister` can never be the target.
- `PG_TEST_HOST`, `PG_TEST_PORT`, `PG_TEST_USERNAME`, `PG_TEST_PASSWORD`
  override the connection (CI uses them for its Postgres service).
- When Postgres is not reachable they are skipped. `PG_TEST_REQUIRED=true`
  turns that into a failure; CI sets it.

## CI

`.github/workflows/ci.yml` runs on every push and pull request: a PHP job
(Pint, PHPStan, tests), a JS job (type check, lint, build) and a job that
builds the production image without pushing it. The commands are the ones
listed above. The PHP job has a Postgres 17 service for `tests/Postgres`
(database `zenister_testing`, `PG_TEST_REQUIRED=true`).

## Production image

`docker/Dockerfile` builds one image with three roles, chosen with the
`CONTAINER_ROLE` environment variable: `web` (FrankenPHP in classic mode on
port 8080), `worker` (`queue:work`) and `scheduler` (`schedule:work`). It
runs as a non-root user and has a health check on `/up`.

```bash
docker build -f docker/Dockerfile -t zenister:local .
```

Released versions are published as `ghcr.io/digitalscapemy/zenister-community:<version>`
(and `:latest`) for linux/amd64 when a `v*` tag is pushed
(`.github/workflows/release.yml`).

`docker-compose.yml` runs this image with its own Postgres and Valkey (see
"Self-host with Docker" above). It is a separate compose project from the dev
stack and does not touch its data.

Deployment to Easypanel, every environment variable, first-run steps, backups
and updating are in `docs/DEPLOY.md`. It also explains why the image does not
use Octane worker mode or `config:cache`.

## Contributing, security and trademark

- [CONTRIBUTING.md](CONTRIBUTING.md): how to send changes
- [SECURITY.md](SECURITY.md): report vulnerabilities privately
- [TRADEMARK.md](TRADEMARK.md): the code is AGPL; the Zenister name and logo are not

## License

Copyright (C) 2026 Digital Scape and contributors. Zenister is free software:
you can redistribute it and/or modify it under the terms of the
[GNU Affero General Public License v3.0](LICENSE). If you run a modified
version as a network service, the AGPL requires you to offer its source code to
its users.
