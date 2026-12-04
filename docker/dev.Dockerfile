# Development image: PHP (FrankenPHP base, same family as production), Composer, Node and pnpm.
FROM dunglas/frankenphp:1-php8.4

RUN install-php-extensions \
        pdo_pgsql pgsql redis intl gd zip bcmath exif pcntl opcache

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY --from=node:22-slim /usr/local/bin/node /usr/local/bin/node
COPY --from=node:22-slim /usr/local/lib/node_modules /usr/local/lib/node_modules
# ffmpeg + ffprobe for the media library (video probe and poster). Static builds:
# two binaries, no apt dependency tree. Keep the tag in step with docker/Dockerfile.
COPY --from=mwader/static-ffmpeg:7.1.1 /ffmpeg /ffprobe /usr/local/bin/

RUN ln -s /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -s /usr/local/lib/node_modules/corepack/dist/corepack.js /usr/local/bin/corepack \
    && npm install -g pnpm@11 \
    && apt-get update \
    && apt-get install -y --no-install-recommends git unzip \
    && rm -rf /var/lib/apt/lists/*

ENV COMPOSER_ALLOW_SUPERUSER=1 \
    CI=true

WORKDIR /app
