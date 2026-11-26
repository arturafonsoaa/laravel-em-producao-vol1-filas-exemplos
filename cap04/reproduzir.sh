#!/usr/bin/env bash
# Reproduz a abertura do capítulo 4: um job mais longo que o
# retry_after roda em dois workers e falha sem ter lançado exceção.
#
#   ./reproduzir.sh errado   retry_after 10, menor que o job (25 s)
#   ./reproduzir.sh certo    retry_after 40, maior que o timeout (30 s)
#
# Precisa de Docker. Na primeira execução, cria uma app Laravel 13 em
# ./app (fora do git) com PHP 8.5, pcntl e Predis.

set -euo pipefail
cd "$(dirname "$0")"

case "${1:-}" in
  errado) export RETRY_AFTER=10 ;;
  certo)  export RETRY_AFTER=40 ;;
  *) echo "uso: $0 errado|certo" >&2; exit 2 ;;
esac

export HOST_UID HOST_GID
HOST_UID="$(id -u)"
HOST_GID="$(id -g)"
PROJETO=livro-filas-cap04
dc() { docker compose --progress quiet -p "$PROJETO" "$@"; }

if [[ ! -f app/artisan ]]; then
  # criada antes, senão o Docker a cria como root ao montar o volume
  mkdir -p app
  dc build
  dc run --rm --no-deps -v "$PWD":/work -w /work app sh -c \
    'composer create-project laravel/laravel /tmp/app "^13.0" -n &&
     cp -a /tmp/app/. app/ &&
     cd app && composer require -n -W predis/predis \
       "laravel/framework:13.43.*"'
fi

cp Jobs/*.php app/app/Jobs/ 2>/dev/null || {
  mkdir -p app/app/Jobs && cp Jobs/*.php app/app/Jobs/
}

trap 'docker rm -f "${PROJETO}-w1" "${PROJETO}-w2" >/dev/null 2>&1; dc down --remove-orphans >/dev/null 2>&1' EXIT
dc up -d redis
dc exec -T redis redis-cli flushall >/dev/null
: > app/storage/logs/laravel.log
dc run --rm app php artisan queue:flush >/dev/null

echo "retry_after = $RETRY_AFTER; dois workers; o job leva 25 s"
for w in 1 2; do
  dc run -d --name "${PROJETO}-w$w" app \
    php artisan queue:work redis >/dev/null
done

dc run --rm app php artisan tinker --execute \
  'App\Jobs\GenerateReport::dispatch(42);' >/dev/null

sleep 70

echo
echo "--- storage/logs/laravel.log"
grep -v -E '^(#|\[stacktrace\]|"\})' app/storage/logs/laravel.log |
  sed -E 's/^\[[0-9-]+ ([0-9:]+)\] local\./\1 /' | cut -c1-110
echo
for w in 1 2; do
  echo "--- worker $w"
  docker logs "${PROJETO}-w$w" 2>&1 | sed -E 's/\.{3,}/ ... /'
done
echo
echo "--- queue:failed"
dc run --rm app php artisan queue:failed
