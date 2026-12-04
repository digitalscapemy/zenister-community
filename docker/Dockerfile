# syntax=docker/dockerfile:1.7
#
# Production image. One image, three roles (see docker/entrypoint.sh):
#
#   web        FrankenPHP in classic mode on :8080   (default)
#   worker     php artisan queue:work
#   scheduler  php artisan schedule:work
#
# Build from the repository root:
#
#   docker build -f docker/Dockerfile -t zenister:local .
#
# Web runs in classic mode: Octane is not installed. Settings saved in /admin
# are written over config at boot and checked again on every request and
# before every queued job, so the long-lived worker sees them. See docs/DEPLOY.md.

ARG PHP_VERSION=8.4
ARG NODE_VERSION=22

# ---------------------------------------------------------------------------
# base: PHP + extensions, shared by the build and runtime stages
# ---------------------------------------------------------------------------
FROM dunglas/frankenphp:1-php${PHP_VERSION} AS base

RUN install-php-extensions \
        pdo_pgsql pgsql redis intl gd zip bcmath exif pcntl opcache

WORKDIR /app

# ---------------------------------------------------------------------------
# build: Composer (no dev) + frontend assets
# The Vite build runs `php artisan wayfinder:generate`, so Node needs PHP and
# vendor/ next to it. That is why this is one stage and not a plain node image.
# ---------------------------------------------------------------------------
FROM node:${NODE_VERSION}-slim AS node

FROM base AS build

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules

RUN ln -s /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && npm install -g pnpm@11 \
    && apt-get update \
    && apt-get install -y --no-install-recommends git unzip \
    && rm -rf /var/lib/apt/lists/*

ENV COMPOSER_ALLOW_SUPERUSER=1 \
    CI=true

# Dependencies first, so these layers are reused until a lock file changes.
COPY composer.json composer.lock ./
RUN --mount=type=cache,target=/root/.composer/cache \
    composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress

COPY package.json pnpm-lock.yaml pnpm-workspace.yaml .npmrc ./
RUN --mount=type=cache,target=/pnpm-store \
    pnpm install --frozen-lockfile --store-dir /pnpm-store

COPY . .

# dump-autoload runs the post-autoload-dump scripts (package:discover and
# filament:upgrade). artisan cannot boot without an APP_KEY, so the build uses
# a random one that exists only inside this RUN; nothing is encrypted with it
# and no real secret is needed to build.
RUN mkdir -p storage/app/public storage/app/private storage/logs \
        storage/framework/cache/data storage/framework/sessions storage/framework/views \
        bootstrap/cache \
    && export APP_KEY="base64:$(head -c 32 /dev/urandom | base64)" \
    && composer dump-autoload --no-dev --classmap-authoritative --no-interaction \
    && php artisan filament:assets \
    && pnpm run build:ssr \
    && rm -rf node_modules storage/logs/* storage/framework/views/*

# ---------------------------------------------------------------------------
# runtime
# ---------------------------------------------------------------------------
FROM base AS runtime

ENV APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr \
    PORT=8080 \
    XDG_CONFIG_HOME=/config \
    XDG_DATA_HOME=/data

RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && chown -R www-data:www-data /config /data

COPY docker/php.ini "$PHP_INI_DIR/conf.d/zz-zenister.ini"
COPY docker/Caddyfile /etc/caddy/Caddyfile
COPY --chmod=755 docker/entrypoint.sh /usr/local/bin/zenister-entrypoint
COPY --chmod=755 docker/healthcheck.sh /usr/local/bin/zenister-healthcheck

# ffmpeg + ffprobe for the media library (video probe and poster). Static builds:
# two binaries, no apt dependency tree. Keep the tag in step with docker/dev.Dockerfile.
COPY --from=mwader/static-ffmpeg:7.1.1 /ffmpeg /ffprobe /usr/local/bin/

# Node runs the Inertia SSR server (bootstrap/ssr/ssr.js, self-contained: no
# node_modules) next to FrankenPHP in the web role. Only the binary is needed.
COPY --from=node /usr/local/bin/node /usr/local/bin/node

COPY --from=build --chown=www-data:www-data /app /app

USER www-data

EXPOSE 8080

HEALTHCHECK --interval=30s --timeout=5s --start-period=90s --retries=3 \
    CMD ["zenister-healthcheck"]

# No CMD: with no arguments the role comes from CONTAINER_ROLE (default web).
# `docker run <image> worker` or `docker run <image> php artisan ...` also work.
ENTRYPOINT ["zenister-entrypoint"]
