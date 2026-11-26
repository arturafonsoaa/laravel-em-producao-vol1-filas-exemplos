#!/usr/bin/env bash
# Roda os testes do capítulo 7 na app de reprodução (ver reproduzir.sh).
set -euo pipefail
cd "$(dirname "$0")"

if [[ ! -f app/artisan ]]; then
  echo "rode ./reproduzir.sh uma vez para criar a app" >&2
  exit 1
fi

source ./copiar.sh
cp Jobs/IssueInvoice.php app/app/Jobs/
cp Actions/CloseMonth.php app/app/Actions/
cp tests/*.php app/tests/Feature/

export HOST_UID HOST_GID
HOST_UID="$(id -u)"
HOST_GID="$(id -g)"
trap "docker compose --progress quiet -p livro-filas-cap07 down >/dev/null 2>&1" EXIT
docker compose --progress quiet -p livro-filas-cap07 run --rm app \
  php artisan test tests/Feature/BatchesTest.php
