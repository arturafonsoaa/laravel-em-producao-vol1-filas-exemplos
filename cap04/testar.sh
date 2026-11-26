#!/usr/bin/env bash
# Roda os testes do capítulo 4 na app de reprodução (ver reproduzir.sh).
set -euo pipefail
cd "$(dirname "$0")"

if [[ ! -f app/artisan ]]; then
  echo "rode ./reproduzir.sh certo uma vez para criar a app" >&2
  exit 1
fi

mkdir -p app/app/Jobs app/app/Models
cp Jobs/*.php app/app/Jobs/
cp Models/*.php app/app/Models/
cp tests/*.php app/tests/Feature/

export HOST_UID HOST_GID
HOST_UID="$(id -u)"
HOST_GID="$(id -g)"
trap "docker compose --progress quiet -p livro-filas-cap04 down >/dev/null 2>&1" EXIT
docker compose --progress quiet -p livro-filas-cap04 run --rm app \
  php artisan test tests/Feature/SyncCustomerToCrmTest.php \
    tests/Feature/QueueRoutingAttributesTest.php \
    tests/Feature/RetriesTest.php
