#!/usr/bin/env bash
set -e

git checkout -- public/build 2>/dev/null || true
git pull origin master
docker compose up -d --build app supervisor
docker compose exec -T app php artisan migrate --force
docker compose exec -T app php artisan optimize:clear
docker compose exec -T app php artisan config:cache
docker compose exec -T app php artisan route:cache
docker compose exec -T app php artisan view:cache
docker compose restart nginx supervisor
