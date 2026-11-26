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

sudo supervisorctl reread
sudo supervisorctl update
