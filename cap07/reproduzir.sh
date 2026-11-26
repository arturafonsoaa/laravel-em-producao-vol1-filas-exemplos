#!/usr/bin/env bash
# Reproduz o fechamento do mês do capítulo 7: um batch emite as notas
# de três pedidos, e a API recusa a nota do pedido 2.
#
#   ./reproduzir.sh ingenuo   o batch só com then: o pedido 2 falha, o
#                             batch é cancelado, o then nunca roda e o
#                             fechamento fica em "processing"
#   ./reproduzir.sh certo     allowFailures(), then e finally: o
#                             fechamento fica "incomplete"; depois de
#                             corrigir o pedido, queue:retry-batch
#                             completa o batch, o then roda e o
#                             relatório sai
#
# Precisa de Docker. Na primeira execução, cria uma app Laravel 13 em
# ./app (fora do git) com PHP 8.5, pcntl e Predis. Cada cenário leva
# cerca de meio minuto.

set -euo pipefail
cd "$(dirname "$0")"

cenario="${1:-}"
case "$cenario" in
  ingenuo | certo) ;;
  *) echo "uso: $0 ingenuo|certo" >&2; exit 1 ;;
esac

export HOST_UID HOST_GID
HOST_UID="$(id -u)"
HOST_GID="$(id -g)"
PROJETO=livro-filas-cap07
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

trap 'dc down --remove-orphans >/dev/null 2>&1' EXIT

case "$cenario" in
  ingenuo)
    cp versoes/IssueInvoice.ingenuo.php app/app/Jobs/IssueInvoice.php
    cp versoes/CloseMonth.ingenuo.php app/app/Actions/CloseMonth.php
    ;;
  certo)
    cp Jobs/IssueInvoice.php app/app/Jobs/IssueInvoice.php
    cp Actions/CloseMonth.php app/app/Actions/CloseMonth.php
    ;;
esac

dc up -d redis
redis flushall >/dev/null
artisan migrate:fresh --force >/dev/null

trabalhar() {
  artisan queue:work redis --stop-when-empty 2>&1 \
    | grep -E 'RUNNING|DONE|FAIL' || true
}

estado() {
  tinker '
    $c = App\Models\MonthlyClosing::first();
    echo "fechamento {$c->month}: {$c->status}",
      $c->missing ? " (faltam {$c->missing})" : "", PHP_EOL;
    $b = DB::table("job_batches")->first();
    echo "job_batches: total_jobs={$b->total_jobs}",
      " pending_jobs={$b->pending_jobs}",
      " failed_jobs={$b->failed_jobs}", PHP_EOL,
      "             cancelled_at=", $b->cancelled_at ?? "null",
      " finished_at=", $b->finished_at ?? "null", PHP_EOL;
    echo "relatórios enviados: ", count(
      App\Services\Mailbox::sentTo("financeiro@example.com")), PHP_EOL;'
}

echo "=== três pedidos; a API recusa a nota do pedido 2"
tinker '
  foreach (range(1, 3) as $i) { App\Models\Order::create(); }
  App\Services\InvoiceApi::reject(App\Models\Order::find(2));
  $closing = App\Models\MonthlyClosing::create(["month" => "2026-10"]);
  (new App\Actions\CloseMonth)($closing);' >/dev/null
trabalhar
estado

if [[ "$cenario" == certo ]]; then
  echo
  echo "=== cadastro do pedido 2 corrigido; queue:retry-batch"
  tinker 'App\Services\InvoiceApi::reject(App\Models\Order::find(2), false);' \
    >/dev/null
  artisan queue:retry-batch \
    "$(tinker 'echo App\Models\MonthlyClosing::first()->batch_id;')" \
    >/dev/null
  trabalhar
  estado
fi
