# PHP 8.5 com pcntl (sem ele o worker não aplica timeout) e pdo_pgsql,
# para os testes do driver database contra um Postgres de verdade.
FROM php:8.5-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip libpq-dev \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install pcntl pdo_pgsql

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app
