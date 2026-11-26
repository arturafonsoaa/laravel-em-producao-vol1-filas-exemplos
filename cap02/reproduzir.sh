#!/usr/bin/env bash
# Reproduz o capítulo 2: a queue e o cache no mesmo Redis, como no
# config padrão do Laravel (banco 0 e banco 1 do mesmo servidor), com
# pouca memória. Cada política de eviction falha de um jeito.
#
#   ./reproduzir.sh allkeys     allkeys-lru: a fila some inteira
#   ./reproduzir.sh noeviction  noeviction: o dispatch e o cache falham
#   ./reproduzir.sh volatile    volatile-lru: o lock do unique some
#   ./reproduzir.sh separado    o cache num Redis só dele, com
#                               allkeys-lru; a queue em noeviction
#   ./reproduzir.sh reinicio    o Redis cai depois de um snapshot RDB
#                               e volta com jobs que já tinham rodado
#
# Precisa de Docker. Na primeira execução, cria uma app Laravel 13.43
# em ./app (fora do git) com PHP 8.5, pcntl, pdo_pgsql, Predis e o SDK
# da AWS. Cada cenário leva poucos segundos.

set -euo pipefail
cd "$(dirname "$0")"

case "${1:-}" in
  allkeys)    POLITICA=allkeys-lru ;;
  noeviction) POLITICA=noeviction ;;
  volatile)   POLITICA=volatile-lru ;;
  separado)   POLITICA=noeviction; CACHE_HOST=redis-cache ;;
  reinicio)   POLITICA=noeviction; REINICIO=1 ;;
  *) sed -n '2,14p' "$0" >&2; exit 2 ;;
esac

export HOST_UID HOST_GID
HOST_UID="$(id -u)"
HOST_GID="$(id -g)"
PROJETO=livro-filas-cap02
dc() { docker compose --progress quiet -p "$PROJETO" "$@"; }
tinker() {
  dc run --rm ${CACHE_HOST:+-e REDIS_CACHE_HOST="$CACHE_HOST"} app \
    php artisan tinker --execute "$1"
}
redis() { dc exec -T redis redis-cli "$@"; }

if [[ ! -f app/artisan ]]; then
  # criada antes, senão o Docker a cria como root ao montar o volume
  mkdir -p app
  dc build
  dc run --rm --no-deps -v "$PWD":/work -w /work app sh -c \
    'composer create-project laravel/laravel /tmp/app "^13.0" -n &&
     cp -a /tmp/app/. app/ &&
     cd app && composer require -n -W predis/predis aws/aws-sdk-php \
       "laravel/framework:13.43.*"'
fi

source ./copiar.sh

trap 'dc down >/dev/null 2>&1' EXIT
dc up -d redis redis-cache postgres
until dc exec -T postgres pg_isready -U app >/dev/null 2>&1; do sleep 1; done
sleep 2
dc run --rm app php artisan migrate:fresh --force >/dev/null

redis flushall >/dev/null
redis config resetstat >/dev/null

if [[ -n "${REINICIO:-}" ]]; then
  # snapshots RDB, o padrão do Redis; sem AOF
  redis config set appendonly no >/dev/null
  tamanho='echo "jobs na fila: ", Queue::size(), PHP_EOL;'
  work() {
    dc run --rm app php artisan queue:work redis --stop-when-empty |
      grep -c DONE | sed 's/^/jobs processados: /'
  }

  echo "=== 3 jobs na fila; o Redis grava um snapshot (SAVE)"
  tinker 'foreach (range(1, 3) as $id) {
    App\Jobs\SendOrderConfirmation::dispatch($id); }'"$tamanho"
  redis save >/dev/null
  echo "=== o worker processa os 3"
  work
  tinker "$tamanho"
  echo "=== o Redis cai (SIGKILL) e volta do snapshot"
  docker kill -s KILL "$(dc ps -q redis)" >/dev/null
  dc start redis >/dev/null
  until redis ping >/dev/null 2>&1; do sleep 1; done
  tinker "$tamanho"
  echo "=== o worker processa de novo"
  work
  exit 0
fi
redis config set maxmemory 4mb >/dev/null
redis config set maxmemory-policy "$POLITICA" >/dev/null
echo "=== Redis com maxmemory 4mb e maxmemory-policy $POLITICA"
if [[ -n "${CACHE_HOST:-}" ]]; then
  dc exec -T redis-cache redis-cli flushall >/dev/null
  dc exec -T redis-cache redis-cli config set maxmemory 4mb >/dev/null
  dc exec -T redis-cache redis-cli config set \
    maxmemory-policy allkeys-lru >/dev/null
  echo "=== cache em outro Redis, com maxmemory 4mb e allkeys-lru"
fi

# uma linha de estado; o erro, se houver, vem antes
estado='
  echo "jobs na fila: ", Queue::size(),
    "   failed_jobs: ", DB::table("failed_jobs")->count(), PHP_EOL;'
cache='
  try {
    foreach (range(1, 20000) as $i) {
      Cache::put("product:$i", str_repeat("x", 500), 3600);
    }
  } catch (Throwable $e) {
    echo "Cache::put(): ", $e->getMessage(), PHP_EOL;
  }'

echo "=== 500 jobs na fila, nenhum worker rodando"
tinker 'foreach (range(1, 500) as $id) {
  App\Jobs\SendOrderConfirmation::dispatch($id); }'"$estado"

echo "=== a aplicação grava 20 mil entradas no cache, por 1 hora"
tinker "$cache$estado"

echo "=== um dispatch novo"
tinker '
  try {
    App\Jobs\SendOrderConfirmation::dispatch(501);
  } catch (Throwable $e) {
    echo "dispatch(): ", $e->getMessage(), PHP_EOL;
  }'"$estado"

echo "Redis da queue: $(redis info stats | grep evicted_keys)"
if [[ -n "${CACHE_HOST:-}" ]]; then
  echo "Redis do cache: $(dc exec -T redis-cache redis-cli info stats |
    grep evicted_keys)"
fi
