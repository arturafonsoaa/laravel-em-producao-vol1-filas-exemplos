#!/usr/bin/env bash
# Reproduz o deploy que mata o worker no meio do job (capítulo 9).
#
#   ./reproduzir.sh padrao     worker no Supervisor sem stopwaitsecs (o
#                              padrão é 10 s); o restart do deploy mata o
#                              SendNewsletter no meio, e o job volta
#                              depois do retry_after e reenvia
#   ./reproduzir.sh certo      o mesmo deploy com stopwaitsecs=75: o
#                              Supervisor espera o job terminar
#   ./reproduzir.sh container  docker compose stop em dois containers de
#                              worker: com sh -c e com o php como PID 1
#   ./reproduzir.sh horizon    horizon:terminate rodado em outro container
#                              e no container do Horizon
#
# Precisa de Docker. Na primeira execução, cria uma app Laravel 13 com
# Horizon em ./app (fora do git). "padrao" leva cerca de um minuto e
# meio; os outros, menos de um minuto.

set -euo pipefail
cd "$(dirname "$0")"

CENARIO="${1:-}"
case "$CENARIO" in
  padrao | certo | container | horizon) ;;
  *) sed -n '2,15p' "$0" >&2; exit 1 ;;
esac

export HOST_UID HOST_GID
HOST_UID="$(id -u)"
HOST_GID="$(id -g)"
PROJETO=livro-filas-cap09
export COMPOSE_IGNORE_ORPHANS=true
dc() { docker compose --progress quiet -p "$PROJETO" "$@"; }
artisan() { dc run --rm app php artisan "$@"; }
tinker() { artisan tinker --execute "$1"; }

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

limpar() {
  docker rm -f "$PROJETO-supervisor" "$PROJETO-horizon" \
    >/dev/null 2>&1 || true
  dc --profile container down --remove-orphans >/dev/null 2>&1 || true
}
trap limpar EXIT

dc up -d redis
dc exec -T redis redis-cli flushall >/dev/null
artisan migrate:fresh --force >/dev/null

# espera até a expressão PHP devolver verdadeiro (no máximo $2 s)
esperar() {
  local fim=$((SECONDS + $2))
  until [[ "$(tinker "echo ($1) ? 'sim' : 'nao';")" == sim ]]; do
    if ((SECONDS > fim)); then
      echo "tempo esgotado esperando: $1" >&2
      exit 1
    fi
    sleep 1
  done
}

# UTC, como o log do supervisord no container
relogio() { date -u +%H:%M:%S; }

deploy_supervisor() {
  local conf="$1"
  # a versão do início do capítulo, sem Interruptible
  cp versoes/SendNewsletter.ingenuo.php app/app/Jobs/SendNewsletter.php

  tinker '
    foreach (range(1, 20) as $i) {
      App\Models\Subscriber::create(["email" => "a$i@example.com"]);
    }
    App\Jobs\SendNewsletter::dispatch(
      App\Models\NewsletterIssue::create(["subject" => "Novembro"]));' \
    >/dev/null

  dc run -d --name "$PROJETO-supervisor" app \
    supervisord -c "/supervisor/$conf" >/dev/null
  # O deploy sai logo depois do 5º envio. A consulta roda dentro do
  # container do Supervisor, direto no SQLite, a cada 20 ms: um tinker
  # leva mais que o intervalo de 1 s entre dois envios. Os 0,2 s de
  # folga põem o SIGTERM no meio do intervalo, longe do 6º envio.
  local contar='
    $db = new PDO("sqlite:" . getenv("DB_DATABASE"));
    $n = fn (): int => (int) $db
      ->query("select count(*) from deliveries")->fetchColumn();
    $fim = microtime(true) + 60;
    while ($n() < 5 && microtime(true) < $fim) {
      usleep(20_000);
    }
    usleep(200_000);
    echo $n();'
  docker exec "$PROJETO-supervisor" sh -c '
    n="$(php -r "$1")"
    echo "=== $(date -u +%H:%M:%S) deploy: supervisorctl restart," \
      "com $n de 20 enviados"
    supervisorctl -c "$2" restart "laravel-worker:*"' \
    sh "$contar" "/supervisor/$conf"
  echo "=== $(relogio) restart concluído"
  docker exec "$PROJETO-supervisor" \
    grep -E 'waiting|SIGKILL|stopped|exited|spawned' /tmp/supervisord.log |
    sed 's/^[0-9-]* //; s/,[0-9]* / /' | tail -n 4

  echo
  echo "=== esperando o envio terminar"
  esperar 'App\Models\NewsletterIssue::first()->sent_at !== null' 120
  echo "=== $(relogio) newsletter marcada como enviada"
  tinker '
    $d = DB::table("deliveries");
    echo "envios: ", $d->count(), " para ",
      $d->distinct()->count("subscriber_id"), " assinantes", PHP_EOL;
    echo "failed_jobs: ", DB::table("failed_jobs")->count(), PHP_EOL;
    foreach (DB::table("deliveries")
      ->selectRaw("worker_pid, count(*) as n")
      ->groupBy("worker_pid")->orderBy("id")->get() as $w) {
      echo "  worker $w->worker_pid: $w->n envios", PHP_EOL;
    }'
}

parar_container() {
  local servico="$1"
  local r='Illuminate\Support\Facades\Redis'
  dc --profile container up -d "$servico"
  sleep 3
  echo "=== $servico"
  dc exec -T "$servico" ps -o pid,args | sed 1d | grep -v ' ps '
  # dois jobs de 8 s; o docker compose stop espera 10 s pelo padrão
  tinker "App\Jobs\Probes\Sleeper::dispatch(8, '$servico-1');
    App\Jobs\Probes\Sleeper::dispatch(8, '$servico-2');" >/dev/null
  esperar "in_array('$servico-1', $r::lrange('probe:started', 0, -1))" 30

  local inicio=$SECONDS
  dc --profile container stop "$servico"
  local id
  id="$(dc --profile container ps -aq "$servico")"
  echo "docker compose stop: $((SECONDS - inicio)) s," \
    "código de saída $(docker inspect -f '{{.State.ExitCode}}' "$id")"
  tinker "
    \$s = $r::lrange('probe:started', 0, -1);
    \$f = array_map(fn (\$x) => explode(':', \$x)[0],
      $r::lrange('probe:ran', 0, -1));
    foreach (['$servico-1', '$servico-2'] as \$j) {
      echo \$j, ': ', match (true) {
        in_array(\$j, \$f) => 'terminou',
        in_array(\$j, \$s) => 'começou e não terminou',
        default => 'ficou na fila',
      }, PHP_EOL;
    }"
}

case "$CENARIO" in
  padrao) deploy_supervisor padrao.conf ;;
  certo) deploy_supervisor certo.conf ;;
  container)
    parar_container worker-shell
    echo
    parar_container worker-exec
    ;;
  horizon)
    dc run -d --name "$PROJETO-horizon" -e APP_ENV=testing app \
      php artisan horizon >/dev/null
    sleep 5
    echo "=== horizon:terminate num container à parte (docker compose run)"
    artisan horizon:terminate
    sleep 2
    echo "Horizon: $(docker inspect -f '{{.State.Status}}' \
      "$PROJETO-horizon")"
    echo
    echo "=== horizon:terminate no container do Horizon (docker exec)"
    docker exec "$PROJETO-horizon" php artisan horizon:terminate
    sleep 5
    echo "Horizon: $(docker inspect -f '{{.State.Status}}' \
      "$PROJETO-horizon")"
    ;;
esac
