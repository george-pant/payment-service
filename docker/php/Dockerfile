ARG PHP_VERSION=8.4-fpm-alpine
FROM composer:2 AS composer
FROM php:${PHP_VERSION}

RUN apk add --no-cache libpq \
    && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS postgresql-dev \
    && docker-php-ext-install pdo_pgsql \
    && apk del .build-deps

COPY --from=composer /usr/bin/composer /usr/local/bin/composer
WORKDIR /var/www/html

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist

COPY src/ ./src/
COPY public/ ./public/
COPY config/ ./config/
COPY templates/ ./templates/
COPY bin/ ./bin/
