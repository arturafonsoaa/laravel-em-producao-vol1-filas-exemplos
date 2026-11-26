#!/usr/bin/env bash
# Roda os testes do capítulo 2 na app de reprodução (ver reproduzir.sh):
# políticas de eviction num Redis com pouca memória, driver database
# num Postgres e fila FIFO no ElasticMQ, um emulador local do SQS.
#
#   ./testar.sh                  todos (menos de um minuto)
#   ./testar.sh --filter fifo    argumentos vão para o artisan test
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
PROJETO=livro-filas-cap02
dc() { docker compose --progress quiet -p "$PROJETO" "$@"; }
trap 'dc down >/dev/null 2>&1' EXIT

dc up -d redis redis-cache postgres sqs
until dc exec -T postgres pg_isready -U app >/dev/null 2>&1; do sleep 1; done
sleep 2
dc run --rm app php artisan migrate:fresh --force >/dev/null
dc run --rm app php artisan test tests/Feature/RedisEvictionTest.php \
  tests/Feature/DatabaseQueueTest.php tests/Feature/SqsFifoTest.php \
  tests/Feature/QueueRoutingTest.php "$@"
