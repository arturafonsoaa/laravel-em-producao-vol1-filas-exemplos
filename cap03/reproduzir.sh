#!/usr/bin/env bash
# Reproduz o capítulo 3: um job que cobra um pedido roda de novo
# depois de cobrar, com os timeouts na ordem certa do capítulo 4
# (HTTP 20 s < #[Timeout(30)] < --timeout 35 < retry_after 40).
#
#   ./reproduzir.sh ingenuo   versoes/ChargeOrder.v1.php
#   ./reproduzir.sh certo     Jobs/ChargeOrder.php
#
# Dois cenários, nas duas versões:
#   1. a resposta do gateway se perde: a cobrança é feita, mas o
#      cliente HTTP desiste aos 20 s; o job falha e o retry roda
#   2. o worker morre (SIGKILL) depois da cobrança; o job volta
#      à fila pelo retry_after e outro worker o pega
#
# Precisa de Docker. Na primeira execução, cria uma app Laravel 13 em
# ./app (fora do git) com PHP 8.5, pcntl e Predis. Leva cerca de dois
# minutos, quase todo esperando a resposta lenta e o retry_after.

set -euo pipefail
cd "$(dirname "$0")"

case "${1:-}" in
  ingenuo) JOB=versoes/ChargeOrder.v1.php ;;
  certo)   JOB=Jobs/ChargeOrder.php ;;
  *) echo "uso: $0 ingenuo|certo" >&2; exit 2 ;;
esac

export HOST_UID HOST_GID RETRY_AFTER=40
HOST_UID="$(id -u)"
HOST_GID="$(id -g)"
PROJETO=livro-filas-cap03
dc() { docker compose --progress quiet -p "$PROJETO" "$@"; }
artisan() { dc run --rm app php artisan "$@"; }
work() { artisan queue:work redis --timeout=35 "$@"; }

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
cp "$JOB" app/app/Jobs/ChargeOrder.php

trap 'docker rm -f "${PROJETO}-w1" >/dev/null 2>&1; dc down --remove-orphans >/dev/null 2>&1' EXIT
dc up -d redis gateway
dc exec -T redis redis-cli flushall >/dev/null
artisan migrate:fresh --force >/dev/null

gateway() {
  dc exec -T gateway php -r \
    'echo file_get_contents("http://localhost:8080".$argv[1]);' "$1"
}

cobrancas() {
  echo "--- cobranças no gateway"
  gateway /charges | php -r '
    foreach (json_decode(stream_get_contents(STDIN), true) as $c) {
      printf("%s  %s  R$ %s\n", $c["id"], $c["reference"],
        number_format($c["amount"] / 100, 2, ",", "."));
    }'
}

pedido() {
  artisan tinker --execute '
    $o = App\Models\Order::find('"$1"');
    echo "--- pedido {$o->id}: {$o->charge_status}", PHP_EOL;'
}

despachar() {
  artisan tinker --execute '
    App\Jobs\ChargeOrder::dispatch(
      App\Models\Order::create(["total_cents" => 4990]),
    );' >/dev/null
}

atrasar() {
  dc exec -T gateway php -r '
    file_get_contents("http://localhost:8080/_atraso/".$argv[1],
      false, stream_context_create(["http" => ["method" => "POST"]]));
  ' "$1"
}

echo "=== $1: retry_after $RETRY_AFTER, job #[Timeout(30)], HTTP 20 s"
echo
echo "=== 1. a resposta do gateway se perde"
atrasar 25
despachar
# o retry vem 10 a 13 s depois da falha: os 10 do #[Backoff(10)]
# mais até 3 s do --sleep padrão do worker, que, com a fila vazia,
# só volta a olhar a cada 3 s
work --max-time=40
cobrancas
pedido 1

echo
echo "=== 2. o worker morre depois de cobrar"
atrasar 25
dc run -d --name "${PROJETO}-w1" app \
  php artisan queue:work redis --timeout=35 >/dev/null
despachar
until gateway /charges | grep -q order-2; do sleep 1; done
docker kill "${PROJETO}-w1" >/dev/null
docker rm -f "${PROJETO}-w1" >/dev/null
echo "worker 1 morto com SIGKILL depois de cobrar o pedido 2"
echo "outro worker pega o job quando o retry_after vencer"
work --max-time=50
cobrancas
pedido 2
