ARG APP_IMAGE=payment-service:latest
FROM ${APP_IMAGE}

RUN apk add --no-cache oniguruma \
    && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS oniguruma-dev \
    && docker-php-ext-install mbstring \
    && apk del .build-deps

RUN composer install --no-interaction --no-progress --prefer-dist

COPY tests/ ./tests/
COPY phpunit.xml ./

ENTRYPOINT ["php", "vendor/bin/phpunit", "--testsuite", "Unit"]
CMD []
