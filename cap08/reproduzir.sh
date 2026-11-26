#!/usr/bin/env bash
# Reproduz o ponto cego da espera longa do Horizon (capítulo 8): com o
# único worker travado e 30 jobs na fila, a estimativa de espera do
# Horizon cai a zero depois de um horizon:snapshot, e o LongWaitDetected
# não tem o que disparar. O queue:monitor mostra a fila parada.
#
#   ./reproduzir.sh
#
# Precisa de Docker. Na primeira execução, cria uma app Laravel 13 com
# Horizon em ./app (fora do git), com PHP 8.5, pcntl, posix e Predis.
# Leva cerca de meio minuto.

set -euo pipefail
cd "$(dirname "$0")"

export HOST_UID HOST_GID
HOST_UID="$(id -u)"
HOST_GID="$(id -g)"
PROJETO=livro-filas-cap08
export COMPOSE_IGNORE_ORPHANS=true
dc() { docker compose --progress quiet -p "$PROJETO" "$@"; }
artisan() { dc run --rm app php artisan "$@"; }
tinker() { artisan tinker --execute "$1"; }
redis() { dc exec -T redis redis-cli "$@"; }

if [[ ! -f app/artisan ]]; then
  # criada antes, senão o Docker a cria como root ao montar o volume
  mkdir -p app
  dc build
  dc run --rm --no-deps -v "$PWD":/work -w /work app sh -c \
    'composer create-project laravel/laravel /tmp/app "^13.0" -n &&
     cp -a /tmp/app/. app/ &&
     cd app && composer require -n -W predis/predis \
       "laravel/framework:13.43.*" "laravel/horizon:5.52.*" &&
     php artisan horizon:install'
fi

source ./copiar.sh

trap 'dc down --remove-orphans >/dev/null 2>&1' EXIT

dc up -d redis
redis flushall >/dev/null
artisan migrate:fresh --force >/dev/null

# Horizon com um processo (ambiente "testing" do config/horizon.php)
dc run -d --name "$PROJETO-horizon" --rm \
  -e APP_ENV=testing -e HORIZON_TIMEOUT=150 \
  -e REDIS_QUEUE_RETRY_AFTER=200 \
  app php artisan horizon >/dev/null
trap 'docker rm -f "$PROJETO-horizon" >/dev/null 2>&1;
  dc down --remove-orphans >/dev/null 2>&1' EXIT
sleep 5

espera() {
  tinker '
    $w = app(Laravel\Horizon\WaitTimeCalculator::class)->calculate();
    $r = app(Laravel\Horizon\Contracts\MetricsRepository::class)
      ->runtimeForQueue("default");
    echo "jobs na fila: ", Queue::size("default"),
      "   runtime médio: ", round($r), " ms",
      "   espera estimada: ", $w["redis:default"] ?? 0, " s", PHP_EOL;'
}

echo "=== três jobs de 1 s, para o Horizon medir o runtime"
tinker 'foreach (range(1, 3) as $i) {
  App\Jobs\Probes\Sleeper::dispatch(1); }' >/dev/null
sleep 6

echo
echo "=== um job de 100 s trava o único worker; 30 jobs atrás dele"
tinker 'App\Jobs\Probes\Sleeper::dispatch(100);
  foreach (range(1, 30) as $i) {
    App\Jobs\Probes\Sleeper::dispatch(1); }' >/dev/null
# mede só depois que o worker pegou o job de 100 s (reservado);
# laravel-database- é o prefixo padrão das chaves no Redis
fim=$((SECONDS + 30))
until [[ "$(redis zcard laravel-database-queues:default:reserved)" == 1 ]]
do
  if ((SECONDS > fim)); then
    echo "o worker não pegou o job de 100 s" >&2
    exit 1
  fi
  sleep 0.2
done
espera

echo
echo "=== horizon:snapshot (a doc manda agendar a cada 5 min)"
artisan horizon:snapshot >/dev/null
espera

echo
echo "=== queue:monitor"
artisan queue:monitor redis:default --max=1000
