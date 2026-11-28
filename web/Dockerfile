# Stages: `assets` builds the Vue app, `test` runs the test suite, `app` (the default) is the
# image for the API and web app, the indexer and the keeper.

FROM node:22-alpine AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY vite.config.ts tsconfig.json ./
COPY resources ./resources
RUN npm run build

FROM dunglas/frankenphp:1-php8.4 AS base
RUN install-php-extensions bcmath gmp pdo_pgsql pcntl intl zip opcache
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /app

#   docker build --target test -t holder-lottery-test web && docker run --rm holder-lottery-test
FROM base AS test
COPY composer.json composer.lock ./
RUN composer install --no-scripts --no-autoloader --prefer-dist --no-interaction
COPY . .
RUN composer dump-autoload
ENTRYPOINT []
CMD ["./vendor/bin/pest"]

FROM base AS app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction
COPY . .
COPY --from=assets /app/public/build ./public/build
RUN composer dump-autoload --optimize --no-dev \
    && rm -rf node_modules tests \
    && chown -R www-data:www-data storage bootstrap/cache
ENV SERVER_NAME=:80 APP_ENV=production LOG_CHANNEL=stderr
ENTRYPOINT ["sh", "/app/docker/entrypoint.sh"]
CMD ["frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile"]
