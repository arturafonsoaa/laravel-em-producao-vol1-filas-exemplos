#!/usr/bin/env bash
# Reproduz a seção "Código novo, payload velho" do capítulo 5: um job
# falha, o deploy corrige o bug mudando o construtor, e o queue:retry
# dos jobs que falharam antes do deploy quebra de outro jeito.
#
#   1. v1: a API rejeita a nota, o job vai para failed_jobs
#   2. v2 errada: o job ganha $series; o retry falha com
#      "must not be accessed before initialization"
#   3. v2 certa (Jobs/IssueInvoice.php): o retry emite a nota
#
# Precisa de Docker. Na primeira execução, cria uma app Laravel 13 em
# ./app (fora do git) com PHP 8.5, pcntl e Predis. Leva cerca de um
# minuto, quase todo no backoff da etapa 2.

set -euo pipefail
cd "$(dirname "$0")"

export HOST_UID HOST_GID
HOST_UID="$(id -u)"
HOST_GID="$(id -g)"
PROJETO=livro-filas-cap05
dc() { docker compose --progress quiet -p "$PROJETO" "$@"; }
artisan() { dc run --rm app php artisan "$@"; }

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
dc up -d redis
dc exec -T redis redis-cli flushall >/dev/null
artisan migrate:fresh --force >/dev/null

falhas() {
  echo "--- failed_jobs"
  artisan tinker --execute '
    $falhas = DB::table("failed_jobs")->get();
    if ($falhas->isEmpty()) { echo "(vazia)", PHP_EOL; }
    foreach ($falhas as $f) {
      echo substr($f->uuid, 0, 8), "  ",
        strtok($f->exception, "\n"), PHP_EOL;
    }'
}

pedido() {
  artisan tinker --execute '
    $o = App\Models\Order::first();
    echo "pedido {$o->id}: {$o->invoice_status} ",
      $o->invoice_number ?? "", PHP_EOL;'
}

echo "=== 1. v1 no ar: a API rejeita a nota"
cp versoes/IssueInvoice.v1.php app/app/Jobs/IssueInvoice.php
artisan tinker --execute \
  'App\Jobs\IssueInvoice::dispatch(App\Models\Order::create());' \
  >/dev/null
artisan queue:work redis --stop-when-empty
falhas
pedido

echo
echo "=== 2. deploy da v2 errada e queue:retry all"
cp versoes/IssueInvoice.v2-errado.php app/app/Jobs/IssueInvoice.php
artisan queue:retry all
# o erro não é InvoiceRejected: o job usa as 3 tentativas, com o
# backoff de 10 e 30 s gravado no payload pela v1
artisan queue:work redis --max-time=50
falhas
pedido

echo
echo "=== 3. deploy da v2 certa e queue:retry all"
cp Jobs/IssueInvoice.php app/app/Jobs/IssueInvoice.php
artisan queue:retry all
artisan queue:work redis --stop-when-empty
falhas
pedido
