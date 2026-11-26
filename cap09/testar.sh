#!/usr/bin/env bash
# Roda os testes do capítulo 9 na app de reprodução (ver reproduzir.sh).
#
#   ./testar.sh                  todos (cerca de um minuto)
#   ./testar.sh --filter tenant  argumentos vão para o artisan test
set -euo pipefail
cd "$(dirname "$0")"

if [[ ! -f app/artisan ]]; then
  echo "rode ./reproduzir.sh uma vez para criar a app" >&2
  exit 1
fi

source ./copiar.sh
# os testes usam a versão final do job (com Interruptible)
cp Jobs/SendNewsletter.php app/app/Jobs/
cp tests/*Test.php app/tests/Feature/

export HOST_UID HOST_GID
HOST_UID="$(id -u)"
HOST_GID="$(id -g)"
trap "docker compose --progress quiet -p livro-filas-cap09 down >/dev/null 2>&1" EXIT
docker compose --progress quiet -p livro-filas-cap09 run --rm app \
  php artisan test tests/Feature/DeployTest.php \
  tests/Feature/HorizonDeployTest.php "$@"
