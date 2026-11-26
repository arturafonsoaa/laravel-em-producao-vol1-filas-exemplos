# PHP 8.5 com pcntl e posix (sem pcntl o worker não trata SIGTERM nem
# aplica timeout) e o Supervisor, para a reprodução do deploy.
FROM php:8.5-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
       git unzip procps supervisor \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install pcntl posix

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app
