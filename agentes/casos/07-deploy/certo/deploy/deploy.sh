#!/usr/bin/env bash
# roda em cada servidor, chamado pelo CI depois do merge na main
set -euo pipefail
cd /var/www/app

git fetch origin main
git reset --hard origin/main

composer install --no-dev --optimize-autoloader --no-interaction
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache

# workers terminam o job atual e sobem com o código novo; o sinal
# vai pelo cache (Redis), que os quatro servidores compartilham
php artisan queue:restart

sudo supervisorctl reread
sudo supervisorctl update
