# Development container for ThreadCare: PHP CLI with Composer, unzip, the MariaDB client and WP-CLI.
FROM php:8.4-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip mariadb-client \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install pdo_mysql mysqli

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

# WP-CLI seeds the WordPress test sites. A tool of the stack, never a dependency of ThreadCare.
COPY --from=wordpress:cli-php8.4 /usr/local/bin/wp /usr/local/bin/wp

ENV COMPOSER_HOME=/composer \
    COMPOSER_ALLOW_SUPERUSER=1

WORKDIR /app
