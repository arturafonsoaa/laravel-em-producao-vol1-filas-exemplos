#!/usr/bin/env bash
# Roda os testes do capítulo 3 na app de reprodução (ver
# reproduzir.sh), com o gateway de mentira no ar. Leva cerca de dois
# minutos, quase todo no teste da resposta perdida.
set -euo pipefail
cd "$(dirname "$0")"

if [[ ! -f app/artisan ]]; then
  echo "rode ./reproduzir.sh uma vez para criar a app" >&2
  exit 1
fi

source ./copiar.sh
cp Jobs/ChargeOrder.php app/app/Jobs/
cp tests/*.php app/tests/Feature/

export HOST_UID HOST_GID
HOST_UID="$(id -u)"
HOST_GID="$(id -g)"
PROJETO=livro-filas-cap03
trap "docker compose --progress quiet -p $PROJETO down >/dev/null 2>&1" EXIT
docker compose --progress quiet -p "$PROJETO" up -d redis gateway 2>/dev/null
docker compose --progress quiet -p "$PROJETO" run --rm app \
  php artisan test tests/Feature/IdempotencyTest.php
