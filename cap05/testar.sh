#!/usr/bin/env bash
# Roda os testes do capítulo 5 na app de reprodução (ver reproduzir.sh).
# Sobe também um MySQL e um PostgreSQL para o teste da consulta em
# failed_jobs.
set -euo pipefail
cd "$(dirname "$0")"

if [[ ! -f app/artisan ]]; then
  echo "rode ./reproduzir.sh uma vez para criar a app" >&2
  exit 1
fi

source ./copiar.sh
cp Jobs/IssueInvoice.php app/app/Jobs/
cp tests/*.php app/tests/Feature/

export HOST_UID HOST_GID
HOST_UID="$(id -u)"
HOST_GID="$(id -g)"
dc() { docker compose --progress quiet -p livro-filas-cap05 "$@"; }
trap "dc --profile sql down >/dev/null 2>&1" EXIT
dc build -q app
dc up -d --wait mysql postgres
dc run --rm app php artisan test tests/Feature/FailedJobsTest.php "$@"
