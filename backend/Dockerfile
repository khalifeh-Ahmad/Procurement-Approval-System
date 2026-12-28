# Local development only (compose.yaml): PHP's built-in server and the dev dependencies.
# The minimum PHP version the project supports, as in CI.
FROM php:8.4-cli

# unzip: Composer. procps: pkill, which one test uses to stop its server.
RUN apt-get update \
    && apt-get install -y --no-install-recommends unzip procps \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install pdo_mysql

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
ENV COMPOSER_HOME=/tmp/composer

WORKDIR /app
RUN chown www-data:www-data /app
USER www-data

COPY --chown=www-data:www-data composer.json composer.lock ./
RUN composer install --no-interaction --no-progress --prefer-dist --no-scripts --no-autoloader

COPY --chown=www-data:www-data . .
# The empty .env: every setting comes from the container's environment, as in CI.
RUN composer dump-autoload && touch .env
