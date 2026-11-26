#!/usr/bin/env bash
# Reproduz o capítulo 6 com dois workers de verdade.
#
#   ./reproduzir.sh ingenuo   o IssueInvoice do capítulo 5: o retry de
#                             um pedido e um dispatch novo do mesmo
#                             pedido rodam juntos e emitem duas notas
#   ./reproduzir.sh certo     o mesmo cenário com WithoutOverlapping:
#                             uma nota
#   ./reproduzir.sh preso     o worker morre com SIGKILL no meio do job
#                             e o lock do WithoutOverlapping fica no
#                             Redis: sem prazo sem expireAfter, com
#                             prazo com ele
#
# Precisa de Docker. Na primeira execução, cria uma app Laravel 13 em
# ./app (fora do git) com PHP 8.5, pcntl e Predis. Cada cenário leva
# cerca de meio minuto.

set -euo pipefail
cd "$(dirname "$0")"

cenario="${1:-}"
case "$cenario" in
  ingenuo | certo | preso) ;;
  *) echo "uso: $0 ingenuo|certo|preso" >&2; exit 1 ;;
esac

export HOST_UID HOST_GID
HOST_UID="$(id -u)"
HOST_GID="$(id -g)"
PROJETO=livro-filas-cap06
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
       "laravel/framework:13.43.*"'
fi

source ./copiar.sh

limpar() {
  docker rm -f cap06-w1 cap06-w2 >/dev/null 2>&1 || true
  dc down --remove-orphans >/dev/null 2>&1
}
trap limpar EXIT

preparar() {
  cp "$1" app/app/Jobs/IssueInvoice.php
  docker rm -f cap06-w1 cap06-w2 >/dev/null 2>&1 || true
  dc up -d redis
  redis flushall >/dev/null
  artisan migrate:fresh --force >/dev/null
}

# worker em segundo plano, num container com nome
worker() {
  dc run -d --name "$1" app \
    php artisan queue:work redis --max-time="$2" >/dev/null
}

pedido() {
  tinker '
    $o = App\Models\Order::first();
    echo "pedido {$o->id}: {$o->invoice_status} ",
      $o->invoice_number ?? "", PHP_EOL,
      "notas emitidas pela API: ",
      App\Services\InvoiceApi::issuedFor($o), PHP_EOL;'
}

# chave do lock do WithoutOverlapping no Redis, com o TTL
lock() {
  for db in 0 1; do
    for k in $(redis -n "$db" --scan --pattern '*queue-overlap*'); do
      echo "$k  TTL $(redis -n "$db" ttl "$k")"
    done
  done
}

retry_e_dispatch() {
  echo "=== 1. a API recusa a nota; o job vai para failed_jobs"
  tinker '
    Illuminate\Support\Facades\Redis::set("invoice-api:reject", 1);
    App\Jobs\IssueInvoice::dispatch(App\Models\Order::create());' \
    >/dev/null
  artisan queue:work redis --stop-when-empty
  tinker 'Illuminate\Support\Facades\Redis::del("invoice-api:reject");' >/dev/null
  pedido

  echo
  echo "=== 2. dois workers; queue:retry all e um dispatch novo"
  echo "===    do mesmo pedido, no mesmo instante"
  worker cap06-w1 25
  worker cap06-w2 25
  sleep 3 # os workers sobem
  tinker '
    Artisan::call("queue:retry", ["id" => ["all"]]);
    App\Jobs\IssueInvoice::dispatch(App\Models\Order::first());'
  docker wait cap06-w1 cap06-w2 >/dev/null
  for w in cap06-w1 cap06-w2; do
    echo "--- worker ${w#cap06-w}"
    docker logs "$w" 2>&1 | grep IssueInvoice || true
  done
  pedido
}

case "$cenario" in
  ingenuo)
    preparar versoes/IssueInvoice.ingenuo.php
    retry_e_dispatch
    ;;
  certo)
    preparar Jobs/IssueInvoice.php
    retry_e_dispatch
    ;;
  preso)
    for versao in versoes/IssueInvoice.sem-expire.php \
      Jobs/IssueInvoice.php; do
      echo "=== $(basename "$(dirname "$versao")")/$(basename "$versao")"
      preparar "$versao"
      tinker 'App\Jobs\IssueInvoice::dispatch(App\Models\Order::create());' \
        >/dev/null
      worker cap06-w1 60
      # espera o job pegar o lock e mata o worker no meio da emissão
      until [[ -n "$(lock)" ]]; do sleep 0.2; done
      docker kill -s KILL cap06-w1 >/dev/null
      echo "worker morto com SIGKILL; o lock continua no Redis:"
      lock
      echo
    done
    ;;
esac
