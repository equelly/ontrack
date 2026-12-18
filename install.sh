#!/usr/bin/env bash
# =============================================================================
# install.sh — автономная установка SiMqa (метод 3.1 руководства администратора).
#
# Запускать с правами администратора на целевом сервере
# (Astra Linux Special Edition 1.8 / РЕД ОС 8), находясь в каталоге проекта:
#
#     sudo ./install.sh
#
# Что делает скрипт:
#   1. Проверяет наличие Docker и Docker Compose v2.
#   2. Загружает предсобранный образ ontrack-app:astra-1.0 из файла
#      ontrack-app-astra-1.0.tar (офлайн-сценарий, доступа в интернет не нужно),
#      ЛИБО — если tar-файла рядом нет — собирает образ из Dockerfile.astra
#      (требуется доступ к registry.astralinux.ru и интернет для composer/npm).
#   3. Создаёт .env из .env.example, задаёт пароль БД и стабильный APP_KEY.
#   4. Настраивает права на bind-mounted каталог postgres-data.
#   5. Запускает стек docker-compose.astra.yml (app, nginx, postgres, redis,
#      supervisor). Внутренний docker-entrypoint.sh контейнера app выполнит:
#      миграции (migrate --force), storage:link, кэш config/route/view.
#   6. Выводит дальнейшие шаги: первичное сидирование и проверку в браузере.
#
# Полная офлайн-поставка (с предсобранным образом) собирается отдельно на
# машине с Docker: см. README-DEPLOY.txt в корне архива.
# =============================================================================
set -euo pipefail

COMPOSE_FILE="docker-compose.astra.yml"
IMAGE="ontrack-app:astra-1.0"
IMAGE_TAR="ontrack-app-astra-1.0.tar"
ENV_EXAMPLE=".env.example"

# --- цветной вывод (только в терминале) ---
if [ -t 1 ]; then
    C_G=$'\033[32m'; C_Y=$'\033[33m'; C_R=$'\033[31m'; C_B=$'\033[1;34m'; C_0=$'\033[0m'
else
    C_G=""; C_Y=""; C_R=""; C_B=""; C_0=""
fi
say()  { echo "${C_B}==>${C_0} $*"; }
ok()   { echo "${C_G}[OK]${C_0} $*"; }
warn() { echo "${C_Y}[!!]${C_0} $*" >&2; }
die()  { echo "${C_R}[XX]${C_0} $*" >&2; exit 1; }

# --- 0. права root ---
[ "$(id -u)" -eq 0 ] || die "Запустите с правами администратора: sudo ./install.sh"

# каталог скрипта = корень проекта (все пути относительны него)
cd "$(dirname "$0")"

# --- 1. проверка Docker ---
say "Проверка окружения Docker..."
command -v docker >/dev/null 2>&1 \
    || die "Docker не установлен. Установите:
         Astra Linux SE 1.8:  sudo apt update && sudo apt install -y docker.io docker-compose-v2
         РЕД ОС 8:           sudo dnf install -y docker-ce docker-compose-plugin && sudo systemctl enable --now docker"
docker compose version >/dev/null 2>&1 \
    || die "Docker Compose v2 недоступен. Установите плагин docker-compose-v2 / docker-compose-plugin."
ok "Docker $(docker --version 2>/dev/null) и Compose v2 доступны"

# --- 2. образ: load (офлайн) или build (онлайн) ---
if [ -f "$IMAGE_TAR" ]; then
    say "Загрузка предсобранного образа из $IMAGE_TAR (офлайн-сценарий)..."
    docker load -i "$IMAGE_TAR"
    ok "Образ $IMAGE загружен в локальное хранилище Docker"
else
    warn "Файл $IMAGE_TAR не найден — собираю образ из Dockerfile.astra."
    warn "Требуется доступ к registry.astralinux.ru и интернету (composer install, npm ci)."
    say "Сборка образа $IMAGE (это может занять несколько минут)..."
    docker build -f Dockerfile.astra -t "$IMAGE" .
    ok "Образ $IMAGE собран"
fi

# --- 3. конфигурация .env ---
if [ ! -f .env ]; then
    say "Создание .env из $ENV_EXAMPLE..."
    cp "$ENV_EXAMPLE" .env
    ok ".env создан из шаблона"
else
    warn ".env уже существует — оставляю без изменений (проверьте параметры БД)"
fi

# 3.1. Пароль БД: в .env.example DB_PASSWORD пустой.
#      docker-compose.astra.yml: postgres POSTGRES_PASSWORD=${DB_PASSWORD:-secret}
#      => при пустом значении postgres получит "secret", а app — пусто => рассинхрон.
#      Задаём случайный пароль, если он пуст, чтобы postgres и app совпадали.
if ! grep -qE "^DB_PASSWORD=[^[:space:]]" .env; then
    DB_PASS="$(head -c 18 /dev/urandom | base64 | tr -d '/+=' | head -c 20)" || \
        DB_PASS="simqa_$(date +%s)_$(head -c 4 /dev/urandom | od -An -tx1 | tr -d ' ')"
    if grep -qE "^DB_PASSWORD=" .env; then
        sed -i "s|^DB_PASSWORD=.*|DB_PASSWORD=${DB_PASS}|" .env
    else
        echo "DB_PASSWORD=${DB_PASS}" >> .env
    fi
    ok "Сгенерирован случайный DB_PASSWORD (postgres и app используют один пароль)"
else
    ok "DB_PASSWORD уже задан в .env"
fi

# 3.2. APP_KEY: генерируем стабильный ключ на хосте (контейнерный entrypoint
#      тоже это умеет, но ключ в host .env сохраняется между пересозданиями
#      контейнера — см. комментарий в deploy/docker-entrypoint.sh).
if ! grep -qE "^APP_KEY=base64:" .env; then
    say "Генерация ключа шифрования APP_KEY..."
    APP_KEY="base64:$(head -c 32 /dev/urandom | base64)"
    if grep -qE "^APP_KEY=" .env; then
        sed -i "s|^APP_KEY=.*|APP_KEY=${APP_KEY}|" .env
    else
        echo "APP_KEY=${APP_KEY}" >> .env
    fi
    ok "APP_KEY сгенерирован и записан в .env"
else
    ok "APP_KEY уже задан в .env"
fi

# --- 4. права на bind-mounted каталоги ---
# 4.1. postgres-data: контейнер ubi18-postgresql работает от uid 999 (postgres).
say "Подготовка каталога postgres-data..."
mkdir -p postgres-data
chown -R 999:999 postgres-data 2>/dev/null \
    || warn "Не удалось chown postgres-data на 999:999 — проверьте вручную: sudo chown -R 999:999 postgres-data"
chmod 700 postgres-data
ok "postgres-data подготовлен"

# 4.2. storage / bootstrap/cache: entrypoint чревает их на www-data,
#      но каталоги должны существовать на хосте до старта контейнера.
say "Подготовка storage и bootstrap/cache..."
mkdir -p storage bootstrap/cache
chown -R www-data:www-data storage bootstrap/cache 2>/dev/null \
    || warn "Не удалось chown storage/bootstrap/cache на www-data — entrypoint контейнера сделает это сам"
chmod -R 775 storage bootstrap/cache 2>/dev/null || true
ok "storage и bootstrap/cache подготовлены"

# --- 5. запуск стека ---
say "Запуск контейнеров (app, nginx, postgres, redis, supervisor)..."
docker compose -f "$COMPOSE_FILE" up -d
ok "Стек запущен"

# --- 6. дальнейшие шаги ---
cat <<EOF

${C_G}============================================================
             Установка SiMqa завершена
============================================================${C_0}

Внутренний docker-entrypoint.sh контейнера app уже выполнил:
  • migrate --force  (создал таблицы БД)
  • storage:link, config:cache, route:cache, view:cache

Осталось сделать вручную (раздел 3.1 руководства администратора):

  1. Первичное сидирование справочников (однократно):
       sudo docker exec -it ontrack-app php artisan migrate --seed --force

  2. Проверьте работоспособность в браузере:
       http://<IP-адрес_сервера>:8080

Полезные команды:
  Логи стека:     docker compose -f $COMPOSE_FILE logs -f
  Стоп:           docker compose -f $COMPOSE_FILE down
  Перезапуск:     docker compose -f $COMPOSE_FILE restart

Конфигурация (БД, Redis, Reverb, режим): файл .env в корне проекта,
раздел 4 «Конфигурация (.env)» руководства администратора
(public/docs/admin-manual.pdf).
EOF