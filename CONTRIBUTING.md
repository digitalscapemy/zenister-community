# Contributing

Thanks for helping. Bug reports, fixes, new platform connectors and docs are
all welcome.

## Before you start

- For anything larger than a small fix, open an issue first so we can agree on
  the approach.
- Security problems: see [SECURITY.md](SECURITY.md), not the issue tracker.

## Development

Everything runs in Docker; see "Run locally" in the [README](README.md). The
checks CI runs (`.github/workflows/ci.yml`):

```bash
docker compose -f docker-compose.dev.yml exec app vendor/bin/pint --test
docker compose -f docker-compose.dev.yml exec app vendor/bin/phpstan analyse --memory-limit=1G
docker compose -f docker-compose.dev.yml exec app php artisan test
docker compose -f docker-compose.dev.yml exec app pnpm run types:check
docker compose -f docker-compose.dev.yml exec app pnpm run check
docker compose -f docker-compose.dev.yml exec app pnpm run build
```

## Pull requests

- One topic per pull request, with a short description of what and why.
- Add or update tests for behaviour you change (Pest, `tests/Feature`).
- Keep the UI and code in English.
- Never commit secrets, `.env` files or real account data.

## License of contributions

Zenister is licensed under the GNU Affero General Public License v3.0
([LICENSE](LICENSE)). Two things apply to every pull request:

1. **Sign off every commit** (Developer Certificate of Origin,
   <https://developercertificate.org>). It says you wrote the change, or have
   the right to submit it under the project's license:

    ```bash
    git commit -s -m "Fix the queue slot order"
    ```

    This adds a `Signed-off-by: Your Name <you@example.com>` line. Use your real
    name and an address you can be reached at.

2. **Sign the [Contributor License Agreement](CLA.md) once.** A bot comments on your
   first pull request with a link; it takes a minute. You keep the copyright of
   your work. The agreement lets the maintainers also offer the project under
   other license terms in the future (for example a commercial license next to
   the AGPL), so contributions never block that. Pull requests are merged only
   after it is signed.
