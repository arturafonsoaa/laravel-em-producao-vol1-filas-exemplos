# PHP 8.5 com pcntl e posix (o Horizon exige os dois; sem pcntl o
# worker não aplica timeout).
FROM php:8.5-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip procps \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install pcntl posix

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app
