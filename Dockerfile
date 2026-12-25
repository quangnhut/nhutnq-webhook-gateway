# syntax=docker/dockerfile:1

# Production image: one image for the web server, Horizon, the scheduler, Reverb and Pulse; the command
# chooses which. Build with: docker build -t webhook-gateway .

# PHP dependencies, without dev packages.
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --prefer-dist --ignore-platform-reqs
COPY . .
RUN composer dump-autoload --optimize --no-dev --no-scripts

# Front-end assets. The CSS imports Flux from vendor/. Echo's Reverb settings are read at build time.
FROM node:22-alpine AS assets
ARG VITE_REVERB_APP_KEY=""
ARG VITE_REVERB_HOST=""
ARG VITE_REVERB_PORT="443"
ARG VITE_REVERB_SCHEME="https"
ENV VITE_REVERB_APP_KEY=$VITE_REVERB_APP_KEY \
    VITE_REVERB_HOST=$VITE_REVERB_HOST \
    VITE_REVERB_PORT=$VITE_REVERB_PORT \
    VITE_REVERB_SCHEME=$VITE_REVERB_SCHEME
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY . .
COPY --from=vendor /app/vendor ./vendor
RUN npm run build

# Runtime: FrankenPHP serving public/ on port 8000, as a user without root rights.
FROM dunglas/frankenphp:1-php8.6 AS app

RUN install-php-extensions bcmath intl mbstring mongodb opcache pcntl pdo_pgsql redis zip

COPY docker/php.ini $PHP_INI_DIR/conf.d/zz-gateway.ini

ENV APP_ENV=production \
    APP_DEBUG=false \
    SERVER_NAME=:8000

RUN useradd --create-home --uid 1000 gateway \
    && chown -R gateway:gateway /config/caddy /data/caddy

WORKDIR /app
COPY --chown=gateway:gateway . .
COPY --chown=gateway:gateway --from=vendor /app/vendor ./vendor
COPY --chown=gateway:gateway --from=assets /app/public/build ./public/build
COPY --chmod=755 docker/entrypoint.sh /usr/local/bin/gateway-entrypoint

# The vendor stage skipped the extension checks; fail the build here if this image lacks one.
RUN --mount=from=composer:2,source=/usr/bin/composer,target=/usr/bin/composer \
    composer check-platform-reqs --no-dev

USER gateway
EXPOSE 8000 8080

ENTRYPOINT ["gateway-entrypoint"]
CMD ["frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile"]
