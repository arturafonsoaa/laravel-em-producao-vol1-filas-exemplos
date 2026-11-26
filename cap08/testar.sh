#!/usr/bin/env bash
# Roda os testes do capítulo 8 na app de reprodução (ver reproduzir.sh).
#
#   ./testar.sh                 todos (cerca de cinco minutos: os testes
#                               do Horizon esperam a checagem de espera
#                               longa, que roda uma vez por minuto)
#   ./testar.sh --filter heart  argumentos vão para o artisan test
set -euo pipefail
cd "$(dirname "$0")"

if [[ ! -f app/artisan ]]; then
  echo "rode ./reproduzir.sh uma vez para criar a app" >&2
  exit 1
fi

source ./copiar.sh
cp tests/*Test.php app/tests/Feature/

export HOST_UID HOST_GID
HOST_UID="$(id -u)"
HOST_GID="$(id -g)"
trap "docker compose --progress quiet -p livro-filas-cap08 down >/dev/null 2>&1" EXIT
docker compose --progress quiet -p livro-filas-cap08 run --rm app \
  php artisan test tests/Feature/MonitoringTest.php \
  tests/Feature/HorizonTest.php "$@"
