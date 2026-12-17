#!/bin/sh
# === ontrack Docker entrypoint ===
# Инициализация при старте контейнера app/supervisor:
#   .env + APP_KEY, права на storage, ожидание БД, миграции,
#   storage:link, кэш config/routes/views.
# Делает `git pull && docker compose up -d` беспроблемным — без ручных
# artisan-команд после каждого деплоя. Все шаги идемпотентны.
#
# Контейнер не падает, если некритичный шаг завершился ошибкой:
# migrate/config:cache могут подтолкнуться при недоступной БД — воркер
# повторит при следующем старте, а php-fpm/supervisord всё равно поднимется.

echo "[entrypoint] ontrack init starting..."

# --- Очистка устаревшего кэша bootstrap/cache (bind-mounted с хоста) ---
# Каталог bootstrap/cache примонтирован с хоста и переживает пересоздание контейнеров.
# В нём могут остаться устаревшие config.php/packages.php от прошлых версий — например,
# от удалённого пакета mailersend/laravel-driver, чей ServiceProvider всё ещё кэширован
# в packages.php, но класса уже нет в vendor. Laravel при бутстрапе инстанцирует этот
# провайдер и падает: Class "MailerSend\LaravelDriver\LaravelDriverServiceProvider" not found.
# Это ломает и сами artisan-команды (config:cache тоже бутстрапит приложение) => контейнер
# не поднимается => nginx отдаёт 502. Поэтому физически удаляем кэш ДО любого artisan-вызова
# и регенерируем package-манифест из актуального vendor/composer/installed.json (без mailersend).
rm -f /var/www/html/bootstrap/cache/config.php \
      /var/www/html/bootstrap/cache/packages.php \
      /var/www/html/bootstrap/cache/routes.php \
      /var/www/html/bootstrap/cache/events.php \
      /var/www/html/bootstrap/cache/services.json \
      /var/www/html/bootstrap/cache/compiled.php 2>/dev/null || true
echo "[entrypoint] Cleared stale bootstrap/cache — regenerating package manifest."
php artisan package:discover --ansi 2>&1 | sed 's/^/[discover] /' || echo "[entrypoint] WARN: package:discover failed."

# 0. .env — если отсутствует (свежий клон без .env на хосте), создаём из example.
if [ ! -f /var/www/html/.env ]; then
  echo "[entrypoint] .env not found — copying from .env.example"
  cp /var/www/html/.env.example /var/www/html/.env
fi

# 1. APP_KEY — если пустой, генерируем.
#    Для СТАБИЛЬНОГО ключа across container recreates задайте APP_KEY в host .env
#    (он попадает в образ через COPY . в Dockerfile). Иначе ключ живёт только
#    в ephemeral-файловой системе контейнера и регенерируется при recreate.
if ! grep -q "^APP_KEY=[a-zA-Z0-9]" /var/www/html/.env; then
  echo "[entrypoint] APP_KEY is empty — generating..."
  php artisan key:generate --force 2>/dev/null || echo "[entrypoint] WARN: key:generate failed."
fi

# 2. Права на bind-mounted storage/bootstrap/cache.
#    Примонтированы с хоста и принадлежат тому, кто делал git clone.
#    PHP-FPM работает от www-data → без chown не пишет сессии/логи/кэш.
chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache 2>/dev/null \
  || echo "[entrypoint] WARN: chown storage/cache failed (not root?)."

# 3. Ждём PostgreSQL (pg_isready из postgresql-client, установлен в Dockerfile).
DB_HOST="${DB_HOST:-postgres}"
DB_USER="${DB_USERNAME:-postgres}"
echo "[entrypoint] Waiting for PostgreSQL at ${DB_HOST}..."
i=0
until pg_isready -h "$DB_HOST" -U "$DB_USER" -q 2>/dev/null; do
  i=$((i + 1))
  if [ $i -gt 30 ]; then
    echo "[entrypoint] WARN: PostgreSQL not ready after 30s — continuing anyway."
    break
  fi
  sleep 1
done
if [ $i -le 30 ]; then
  echo "[entrypoint] PostgreSQL is ready."
fi

# 4. Миграции (идемпотентно, БЕЗ --seed — сидирование одноразовое).
#    Laravel использует advisory lock → безопасно при одновременном старте
#    app и supervisor (оба запускают этот entrypoint).
echo "[entrypoint] Running migrate --force..."
php artisan migrate --force 2>&1 | sed 's/^/[migrate] /' \
  || echo "[entrypoint] WARN: migrate failed — continuing."

# 5. storage:link (идемпотентно — Laravel сам проверяет существование symlink).
php artisan storage:link 2>/dev/null || true

# 6. Кэш конфигов/routes/views.
#    config:cache бережёт значения env в immutable-режиме: переменные из
#    docker-compose environment: ПЕРЕКРЫВАЮТ .env (BROADCAST_DRIVER и т.д.).
echo "[entrypoint] Caching config/routes/views..."
php artisan config:cache 2>&1 | sed 's/^/[config] /' || echo "[entrypoint] WARN: config:cache failed."
php artisan route:cache 2>&1 | sed 's/^/[route] /'  || echo "[entrypoint] WARN: route:cache failed."
php artisan view:cache 2>&1  | sed 's/^/[view] /'   || echo "[entrypoint] WARN: view:cache failed."

echo "[entrypoint] Init done. Handing off to: $*"
exec "$@"