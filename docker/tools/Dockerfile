# PHP dev tools (PHPCS, PHPStan, PHPUnit, Infection) on the oldest supported PHP, so checks run
# against the floor the plugin promises. There is no PHP on the Windows host.
FROM php:8.2.30-cli-alpine

COPY --from=composer:2.10.3 /usr/bin/composer /usr/bin/composer

# git + unzip let Composer install packages from dist archives or source.
# pcov gives Infection its coverage.
RUN apk add --no-cache git unzip $PHPIZE_DEPS \
    && pecl install pcov \
    && docker-php-ext-enable pcov \
    && apk del $PHPIZE_DEPS

ENV COMPOSER_HOME=/tmp/composer
WORKDIR /app
