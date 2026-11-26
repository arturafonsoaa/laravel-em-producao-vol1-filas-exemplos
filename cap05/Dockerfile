# PHP 8.5 com pcntl (sem pcntl o worker não aplica timeout) e os
# drivers de MySQL e PostgreSQL (o teste da consulta em failed_jobs).
FROM php:8.5-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip libpq-dev \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install pcntl pdo_mysql pdo_pgsql

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app
