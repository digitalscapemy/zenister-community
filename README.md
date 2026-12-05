<div align="center">

<img src="public/logo.png" alt="Zenister" width="112" height="112">

# Zenister

**The open-source social media scheduler.**<br>
Plan, publish, reply and measure across 14 platforms from one workspace, and drive it all from a REST API or an MCP server for AI agents.

[![CI](https://github.com/digitalscapemy/zenister-community/actions/workflows/ci.yml/badge.svg)](https://github.com/digitalscapemy/zenister-community/actions/workflows/ci.yml)
[![License: AGPL v3](https://img.shields.io/badge/license-AGPL--3.0-blue.svg)](LICENSE)
[![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777BB4?logo=php&logoColor=white)](composer.json)
[![Laravel 13](https://img.shields.io/badge/Laravel-13-FF2D20?logo=laravel&logoColor=white)](composer.json)
[![React 19](https://img.shields.io/badge/React-19-61DAFB?logo=react&logoColor=black)](package.json)
[![PostgreSQL](https://img.shields.io/badge/PostgreSQL-17-4169E1?logo=postgresql&logoColor=white)](docker-compose.yml)
[![Docker](https://img.shields.io/badge/self--host-Docker-2496ED?logo=docker&logoColor=white)](#-self-host-with-docker)

[Website](https://zenister.ai) ·
[Self-host](#-self-host-with-docker) ·
[Docs](#-documentation) ·
[API](docs/openapi.yaml) ·
[Contributing](CONTRIBUTING.md) ·
[Security](SECURITY.md)

</div>

---

## Table of contents

- [Why Zenister](#-why-zenister)
- [Features](#-features)
- [Supported platforms](#-supported-platforms)
- [Self-hosted or Cloud](#-self-hosted-or-cloud)
- [Self-host with Docker](#-self-host-with-docker)
- [Architecture](#-architecture)
- [Local development](#-local-development)
- [Admin panel](#-admin-panel)
- [Testing and CI](#-testing-and-ci)
- [Production image](#-production-image)
- [Documentation](#-documentation)
- [Contributing](#-contributing)
- [License](#-license)

## 💡 Why Zenister

- **Every feature, no limits.** All of the product is in this repository. A self-hosted copy has no plan limits and no billing screens.
- **Direct platform APIs.** Zenister talks to each network through its official API with your own developer apps. No middleman service, no per-post fees.
- **One place for the whole loop.** Write and schedule, answer comments and messages, then see what worked, all in the same workspace.
- **Built for automation.** A versioned REST API, signed webhooks, flows and an MCP server let scripts and AI agents do anything a person can do in the app.
- **Simple to run.** One Docker image, Postgres and Valkey. No extra queue broker, no separate frontend server.

## ✨ Features

<table>
<tr>
<td width="50%" valign="top">

<img src="public/logo-channels.webp" alt="" width="40" align="left">

**Publishing**<br>
One composer for every channel with per-platform options and validation, a calendar and list plan, queue slots, recurring series, CSV and batch import, media library, automatic retries and channel health checks.

</td>
<td width="50%" valign="top">

<img src="public/logo-inbox.webp" alt="" width="40" align="left">

**Inbox**<br>
Comments, direct messages, reviews and mentions from every connected account in one list. Reply, assign, add internal notes, use saved replies and refresh on demand.

</td>
</tr>
<tr>
<td width="50%" valign="top">

<img src="public/logo-insights.webp" alt="" width="40" align="left">

**Insights**<br>
Account and post metrics, best times to post and a full post history across channels, including posts published outside Zenister.

</td>
<td width="50%" valign="top">

<img src="public/logo-flows.webp" alt="" width="40" align="left">

**Flows**<br>
Automations that turn RSS and Atom feeds into scheduled posts, with a run log for every execution and a switch to turn each flow on or off.

</td>
</tr>
<tr>
<td width="50%" valign="top">

<img src="public/logo-agent.webp" alt="" width="40" align="left">

**API and MCP**<br>
REST API v1 with scoped API keys and an [OpenAPI document](docs/openapi.yaml), outbound webhooks, and an MCP server with 40+ tools so AI agents can plan, publish and answer the inbox.

</td>
<td width="50%" valign="top">

<img src="public/logo.webp" alt="" width="40" align="left">

**Teams and security**<br>
Unlimited workspaces and members, roles, invitations, audit log, two-factor sign-in and passkeys, Google and GitHub sign-in, and a superadmin panel.

</td>
</tr>
</table>

## 🌐 Supported platforms

| Platform                           | Publish | Inbox | Insights | Connects with                       |
| ---------------------------------- | :-----: | :---: | :------: | ----------------------------------- |
| Facebook Pages                     |   ✅    |  ✅   |    ✅    | Meta app (OAuth 2.0)                |
| Instagram (Business, Creator)      |   ✅    |  ✅   |    ✅    | Meta app, Instagram Login           |
| Threads                            |   ✅    |  ✅   |    ✅    | Meta app, Threads product           |
| X                                  |   ✅    |  ✅   |    ✅    | OAuth 2.0 + PKCE                    |
| LinkedIn (profiles, Company Pages) |   ✅    |  ✅   |    ✅    | OAuth 2.0                           |
| YouTube                            |   ✅    |  ✅   |    ✅    | Google OAuth                        |
| Google Business Profile            |   ✅    |  ✅   |    ✅    | Google OAuth                        |
| TikTok                             |   ✅    |       |    ✅    | OAuth 2.0                           |
| Pinterest                          |   ✅    |       |    ✅    | OAuth 2.0                           |
| Bluesky                            |   ✅    |  ✅   |    ✅    | Handle + app password               |
| Mastodon (any server)              |   ✅    |  ✅   |    ✅    | OAuth, app registered automatically |
| Telegram                           |   ✅    |  ✅   |          | Shared bot + one-time code          |
| WordPress (5.6+)                   |   ✅    |  ✅   |          | Application password                |
| Tumblr                             |   ✅    |       |          | OAuth 2.0                           |

Bluesky, Mastodon, Telegram, WordPress and Tumblr need no app review. The others need a developer app and, for use beyond your own accounts, the platform's review. [docs/CONNECTORS.md](docs/CONNECTORS.md) walks through each one: scopes, redirect URLs and what each review asks for.

## ☁️ Self-hosted or Cloud

Every feature is in this repository. The hosted edition, [Zenister Cloud](https://zenister.ai), runs the same code; with Cloud the platform apps are already approved and the servers, backups and updates are taken care of.

|                                           | Self-hosted                                  | Cloud         |
| ----------------------------------------- | -------------------------------------------- | ------------- |
| Features                                  | All                                          | All           |
| Limits                                    | None                                         | By plan       |
| Platform apps (Meta, Google, TikTok, ...) | Your own, through each platform's app review | Ready to use  |
| Servers, backups, updates                 | You                                          | Us            |
| Support                                   | GitHub issues and discussions                | Zenister team |

Feature-by-feature comparison: [docs/EDITIONS.md](docs/EDITIONS.md).

## 🐳 Self-host with Docker

**Requirements:** Docker with Compose, and a domain with HTTPS for anything beyond your own machine (most platforms only accept HTTPS redirect URLs).

**1. Get the code and configure it**

```bash
git clone https://github.com/digitalscapemy/zenister-community.git
cd zenister-community
cp .env.selfhost.example .env.selfhost
```

Fill in `APP_KEY` (generate one with `echo "base64:$(openssl rand -base64 32)"`), `APP_URL` and `DB_PASSWORD` in `.env.selfhost`.

**2. Start it**

```bash
docker compose --env-file .env.selfhost up -d --build
```

This builds the production image and runs it with Postgres and Valkey. The app listens on http://127.0.0.1:8091.

**3. Create your admin account**

Register in the app, then make that account a superadmin:

```bash
docker compose --env-file .env.selfhost exec web php artisan zenister:make-superadmin you@example.com
```

**4. Connect platforms**

Open `/admin`:

- **Connectors:** create a developer app on each platform you want, paste its credentials and switch the connector on. The redirect URL to register with the platform is shown next to each one.
- **Integrations:** mail, file storage (S3 or R2), Google and GitHub sign-in, Sentry and PostHog. All optional.

> [!NOTE]
> A self-hosted copy runs with `SELF_HOSTED=true` (the default): no plan limits and no billing screens. Set `SELF_HOSTED=false` to use the built-in billing engine (Stripe and CHIP) for your own paid service.

Every environment variable, reverse proxy and security headers, backups and updating are in [docs/DEPLOY.md](docs/DEPLOY.md).

## 🏗️ Architecture

```mermaid
flowchart LR
    U[Browser] --> W
    A[API clients<br>and AI agents] -->|REST v1 / MCP| W
    P[Social platforms] -->|webhooks| W
    subgraph Zenister image
        W[web<br>FrankenPHP]
        S[scheduler<br>schedule:work]
        Q[worker<br>queue:work]
    end
    W --> DB[(Postgres)]
    W --> R[(Valkey)]
    S -->|claims due posts| DB
    S -->|queues one job per channel| R
    R --> Q
    Q -->|publish, sync inbox and insights| P
    Q --> DB
```

One image, three roles picked with `CONTAINER_ROLE`. The scheduler claims what is due in Postgres (`FOR UPDATE SKIP LOCKED`) and queues one job per channel; workers publish with a per-channel lock, record every attempt and retry what can be retried.

| Layer    | Technology                                                    |
| -------- | ------------------------------------------------------------- |
| Backend  | PHP 8.3+, Laravel 13, Laravel MCP                             |
| Frontend | Inertia 3, React 19, TypeScript, Tailwind CSS 4, Vite         |
| Admin    | Filament 5                                                    |
| Data     | PostgreSQL 17, Valkey (Redis compatible) for queues and cache |
| Runtime  | FrankenPHP, Docker                                            |
| Quality  | Pest 4, PHPStan, Pint, ESLint, Prettier                       |

More: [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) and [docs/DATA-MODEL.md](docs/DATA-MODEL.md).

## 💻 Local development

Everything runs in Docker. You do not need PHP or Node on your machine, and you should not use a host PHP for this project.

```bash
cp .env.example .env          # first time only
# first time only: put a key in .env (artisan cannot boot without one)
sed -i "s|^APP_KEY=.*|APP_KEY=base64:$(openssl rand -base64 32)|" .env
docker compose -f docker-compose.dev.yml up -d --build
docker compose -f docker-compose.dev.yml exec app php artisan db:seed --class=DemoSeeder
```

The `sed` line works in Git Bash, macOS and Linux. On another shell, run `openssl rand -base64 32` and paste the result into `.env` as `APP_KEY=base64:<result>`.

| Service     | Address                                                                     |
| ----------- | --------------------------------------------------------------------------- |
| App         | http://127.0.0.1:8090 (demo login `demo@zenister.test` / `zenister-demo-1`) |
| Admin panel | http://127.0.0.1:8090/admin (superadmins only)                              |
| Mailpit     | http://127.0.0.1:8050                                                       |
| Postgres    | host port 5450                                                              |
| Valkey      | host port 6390                                                              |

The first start installs Composer and pnpm packages into Docker volumes and builds the frontend, which takes a few minutes. Later starts take seconds.

The stack also starts a `worker` (`queue:listen`) and a `scheduler` (`schedule:work`, runs `routes/console.php` every minute). Posts are only published while both run. Watch them with `docker compose -f docker-compose.dev.yml logs -f worker scheduler`, or run one round by hand with `exec app php artisan posts:dispatch`.

<details>
<summary><b>After pulling changes</b></summary>

```bash
docker compose -f docker-compose.dev.yml exec app composer install
docker compose -f docker-compose.dev.yml exec app pnpm install
docker compose -f docker-compose.dev.yml exec app pnpm run build
docker compose -f docker-compose.dev.yml exec app php artisan migrate
```

</details>

<details>
<summary><b>Everyday commands</b></summary>

Run these through the `app` container (`docker compose -f docker-compose.dev.yml exec app ...`):

| Task                  | Command                                          |
| --------------------- | ------------------------------------------------ |
| Run the tests         | `php artisan test`                               |
| Fix code style        | `vendor/bin/pint`                                |
| Check code style      | `vendor/bin/pint --test`                         |
| Static analysis       | `vendor/bin/phpstan analyse --memory-limit=1G`   |
| Build the frontend    | `pnpm run build`                                 |
| Lint and format check | `pnpm run check` (fix with `pnpm run check:fix`) |
| Route helpers         | `php artisan wayfinder:generate --with-form`     |
| Type check            | `pnpm run types:check`                           |

</details>

## 🛡️ Admin panel

`/admin` is a Filament panel for superadmins: users, workspaces, plans, connectors, integration keys and the audit log. It has no login page of its own; signed-out visitors go to the app's `/login`.

It only opens for a superadmin with two-factor authentication or a passkey; anyone else is sent to **Settings → Security** to turn it on. On a developer machine, `ADMIN_REQUIRE_2FA=false` in `.env` switches that off (only when `APP_ENV=local`), which is how the demo account gets in.

```bash
# give an account access, or take it away with --revoke
docker compose -f docker-compose.dev.yml exec app php artisan zenister:make-superadmin demo@zenister.test
```

Keys saved under **/admin → Integrations** are stored encrypted and override the matching `.env` values.

## 🧪 Testing and CI

Tests run with [Pest](https://pestphp.com) against an in-memory SQLite database and never touch the dev Postgres data. New tests are written in Pest (helpers in `tests/Pest.php`); older PHPUnit class tests run in the same command.

```bash
docker compose -f docker-compose.dev.yml exec app php artisan test                       # everything
docker compose -f docker-compose.dev.yml exec app php artisan test tests/Feature/Audit   # one folder
docker compose -f docker-compose.dev.yml exec app php artisan test --filter="two-factor"
```

<details>
<summary><b>Postgres tests</b></summary>

A few tests need a real Postgres because SQLite cannot do what they check (the publish engine's claim with `FOR UPDATE SKIP LOCKED`, the per-channel publish lock across two sessions). They live in `tests/Postgres` (group `postgres`) and run with the rest of the suite:

```bash
docker compose -f docker-compose.dev.yml exec app php artisan test tests/Postgres
docker compose -f docker-compose.dev.yml exec app php artisan test --group=postgres
```

- They use the dev stack's Postgres server but **their own database, `zenister_testing`**, created when missing, migrated once per run and emptied before every test.
- The database name never comes from `DB_DATABASE`. It is `PG_TEST_DATABASE` (default `zenister_testing`), and any name that does not end in `_testing` is refused before and after connecting (`tests/Postgres/PostgresTestDatabase.php`). The dev database can never be the target.
- `PG_TEST_HOST`, `PG_TEST_PORT`, `PG_TEST_USERNAME` and `PG_TEST_PASSWORD` override the connection.
- When Postgres is not reachable they are skipped. `PG_TEST_REQUIRED=true` turns that into a failure; CI sets it.

</details>

[`ci.yml`](.github/workflows/ci.yml) runs on every push and pull request:

| Job        | Checks                                                        |
| ---------- | ------------------------------------------------------------- |
| PHP        | Pint, PHPStan, the full test suite with a Postgres 17 service |
| JavaScript | Type check, lint, production build                            |
| Docker     | Builds the production image (not pushed)                      |

## 📦 Production image

[`docker/Dockerfile`](docker/Dockerfile) builds one image with three roles, chosen with the `CONTAINER_ROLE` environment variable:

| Role        | Runs                                                           |
| ----------- | -------------------------------------------------------------- |
| `web`       | FrankenPHP in classic mode on port 8080, health check on `/up` |
| `worker`    | `queue:work`                                                   |
| `scheduler` | `schedule:work`                                                |

It runs as a non-root user.

```bash
docker build -f docker/Dockerfile -t zenister:local .
```

Pushing a `v*` tag publishes `ghcr.io/digitalscapemy/zenister-community:<version>` and `:latest` for linux/amd64 ([`release.yml`](.github/workflows/release.yml)). [docs/DEPLOY.md](docs/DEPLOY.md) covers Easypanel and any other Docker host, and explains why the image does not use Octane worker mode or `config:cache`.

## 📚 Documentation

| Document                                                                                            | What it covers                                                  |
| --------------------------------------------------------------------------------------------------- | --------------------------------------------------------------- |
| [DEPLOY.md](docs/DEPLOY.md)                                                                         | Production setup, every environment variable, backups, updating |
| [CONNECTORS.md](docs/CONNECTORS.md)                                                                 | Creating the developer app for each platform                    |
| [EDITIONS.md](docs/EDITIONS.md)                                                                     | Self-hosted and Cloud, feature by feature                       |
| [openapi.yaml](docs/openapi.yaml)                                                                   | The public REST API, also served by the app                     |
| [ARCHITECTURE.md](docs/ARCHITECTURE.md), [DATA-MODEL.md](docs/DATA-MODEL.md), [API.md](docs/API.md) | Internals (written in Malay)                                    |
| [CHANGELOG.md](CHANGELOG.md)                                                                        | What changed in each release                                    |

## 🤝 Contributing

Contributions are welcome: bug reports, connector fixes, translations and features.

1. Read [CONTRIBUTING.md](CONTRIBUTING.md) and the [Code of Conduct](CODE_OF_CONDUCT.md).
2. Open an issue first for anything larger than a small fix, so we can agree on the approach.
3. Sign off your commits (DCO) and sign the [CLA](CLA.md) when the bot asks.
4. Make sure `pint --test`, `phpstan`, `php artisan test` and `pnpm run check` pass.

Found a security issue? Please do not open a public issue; follow [SECURITY.md](SECURITY.md).

## 📄 License

Copyright © 2026 Digital Scape and contributors.

Zenister is free software: you can redistribute it and/or modify it under the terms of the [GNU Affero General Public License v3.0](LICENSE). If you run a modified version as a network service, the AGPL requires you to offer its source code to its users.

The code is AGPL; the Zenister name and logo are not. A public service built on this code must use its own name and logo. See [TRADEMARK.md](TRADEMARK.md).

<div align="center">
<br>
<sub>Made in Malaysia by <a href="https://zenister.ai">Digital Scape</a> and contributors.</sub>
</div>
