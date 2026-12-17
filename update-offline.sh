#!/usr/bin/env bash
# =============================================================================
# update-offline.sh — обновление SiMqa на целевом сервере БЕЗ GitHub и БЕЗ интернета.
#
# Отличие от deploy-astra.sh: здесь НЕТ git fetch/checkout — файлы уже лежат
# рядом (распакованы из архива, принесённого с локального компьютера).
# Используется, когда GitHub недоступен/нежелателен: смена зон, закрытый контур.
#
# Два сценария (определяются автоматически):
#   A. Рядом лежит ontrack-app-astra-1.0.tar — образ, собранный на локальном
#      компьютере (docker save). Тогда: docker load + пересоздание стека.
#      Интернет на сервере НЕ нужен вообще.
#   B. Tar-файла нет — образ ontrack-app:astra-1.0 уже загружен вручную
#      (docker load) либо собирается на самом сервере (нужен интернет).
#      Скрипт сразу переходит к пересозданию стека.
#
# Запуск (из каталога проекта с РАСПАКОВАННЫМИ свежими исходниками):
#     sudo ./update-offline.sh
#
# Что делает:
#   1. (если есть tar) docker load нового образа ontrack-app:astra-1.0;
#   2. чистит устаревший bootstrap/cache на хосте (защита от «призрака»
#      MailerSend в packages.php — причина 502 при повторных деплоях);
#   3. nginx -t ДО пересоздания: битый конфиг не роняет работающий сайт;
#   4. docker compose up -d --force-recreate (nginx сам перерезолвит IP
#      app/supervisor за 10с — resolver 127.0.0.11 в default.conf);
#   5. HTTP-проверка с retry (entrypoint контейнера мигрирует БД до старта
#      php-fpm — короткое 502 в этот момент не ошибка).
#
# ВАЖНО: исходники рядом должны быть уже свежими (распакованы поверх старых
# с заменой, например: tar -xzf ontrack-deploy-<дата>.tar.gz -C /opt/simqa
# --strip-components=1). Скрипт ничего не скачивает.
# =============================================================================
set -euo pipefail

COMPOSE_FILE="docker-compose.astra.yml"
IMAGE="ontrack-app:astra-1.0"
IMAGE_TAR="ontrack-app-astra-1.0.tar"

if [ -t 1 ]; then
    C_G=$'\033[32m'; C_Y=$'\033[33m'; C_R=$'\033[31m'; C_B=$'\033[1m\033[38;5;39m'; C_0=$'\033[0m'
else
    C_G=""; C_Y=""; C_R=""; C_B=""; C_0=""
fi
say()  { echo "${C_B}==>${C_0} $*"; }
ok()   { echo "${C_G}[OK]${C_0} $*"; }
warn() { echo "${C_Y}[!!]${C_0} $*" >&2; }
die()  { echo "${C_R}[XX]${C_0} $*" >&2; exit 1; }

[ "$(id -u)" -eq 0 ] || die "Запустите с правами администратора: sudo ./update-offline.sh"
cd "$(dirname "$0")"

[ -f "$COMPOSE_FILE" ] || die "Нет $COMPOSE_FILE — вы в каталоге проекта?"
command -v docker >/dev/null 2>&1 || die "Docker не установлен"
docker compose version >/dev/null 2>&1 || die "Docker Compose v2 недоступен"
DC=(docker compose -f "$COMPOSE_FILE")

say "Обновление SiMqa без GitHub (каталог: $(pwd))"

# --- 1. образ: docker load из tar (офлайн) ---
if [ -f "$IMAGE_TAR" ]; then
    say "Загрузка образа из $IMAGE_TAR (docker load)..."
    docker load -i "$IMAGE_TAR"
    ok "Образ $IMAGE обновлён в локальном хранилище Docker"
else
    if docker image inspect "$IMAGE" >/dev/null 2>&1; then
        warn "Файла $IMAGE_TAR нет — использую уже загруженный образ $IMAGE."
        warn "(Если образ устарел: принесите свежий tar и положите рядом, либо"
        warn " соберите на сервере: docker build -f Dockerfile.astra -t $IMAGE .)"
    else
        die "Образ $IMAGE не найден и $IMAGE_TAR рядом нет. Сначала: docker load -i <tar>"
    fi
fi

# --- 2. чистка устаревшего кэша bootstrap/cache на хосте ---
# Bind-mount переживает пересоздание контейнеров; устаревший packages.php
# (ServiceProvider удалённого пакета, класса уже нет в vendor) крашит бутстрап
# Laravel => config:cache падает => 502. Дублирующая защита — entrypoint
# контейнера чистит то же самое при старте (работает от root).
say "Очистка bootstrap/cache на хосте..."
if ! rm -f bootstrap/cache/config.php \
         bootstrap/cache/packages.php \
         bootstrap/cache/routes.php \
         bootstrap/cache/events.php \
         bootstrap/cache/services.json \
         bootstrap/cache/compiled.php 2>/dev/null; then
    warn "Не хватило прав — entrypoint контейнера почистит при старте."
fi
ok "bootstrap/cache очищен (entrypoint регенерирует при старте контейнера)"

# --- 3. nginx -t ДО пересоздания (битый конфиг не должен ронять сайт) ---
NGINX_CONF_OK="no"
if docker exec ontrack-nginx nginx -t >/dev/null 2>&1; then
    # работающий контейнер уже видит bind-mounted конфиг
    NGINX_CONF_OK="yes"
    ok "nginx -t: конфиг валиден"
elif docker run --rm -v "$PWD/deploy/nginx/default.conf:/etc/nginx/conf.d/default.conf:ro" \
        registry.astralinux.ru/library/astra/ubi18-nginx:latest nginx -t >/dev/null 2>&1; then
    # первый деплой / контейнер лежит — проверяем отдельным контейнером
    # (этот путь требует доступа к registry.astralinux.ru; если его нет и
    # ontrack-nginx не запускается — см. сообщение ниже)
    NGINX_CONF_OK="yes"
    ok "nginx -t: конфиг валиден"
else
    warn "nginx -t НЕ прошёл — ontrack-nginx НЕ будет пересоздан (работает старый конфиг)."
    warn "Проверьте deploy/nginx/default.conf, затем запустите скрипт повторно."
    docker exec ontrack-nginx nginx -t 2>&1 | sed 's/^/[nginx-t] /' || true
fi

# --- 4. пересоздание стека ---
say "Пересоздание контейнеров..."
if [ "$NGINX_CONF_OK" = "yes" ]; then
    "${DC[@]}" up -d --force-recreate --remove-orphans
else
    warn "Пересоздаю всё, КРОМЕ nginx."
    "${DC[@]}" up -d --force-recreate --remove-orphans app supervisor postgres redis
fi

# фронтенд: синхронизируем собранные JS/CSS из образа на диск
docker cp ontrack-app:/var/www/html/public/build/. public/build/ 2>/dev/null || true

# --- 5. HTTP-проверка с retry ---
# entrypoint контейнера до старта php-fpm делает migrate + config:cache —
# в это окно nginx честно отдаёт 502. Ждём до ~60 сек.
if "${DC[@]}" ps nginx 2>/dev/null | grep -qiE 'Up|running'; then
    ok "ontrack-nginx работает."
else
    warn "ontrack-nginx не поднялся: docker logs ontrack-nginx"
fi
if command -v curl >/dev/null 2>&1; then
    HTTP_CODE="000"; TRIES=0
    until echo "$HTTP_CODE" | grep -qE '^[23]'; do
        TRIES=$((TRIES + 1))
        [ "$TRIES" -gt 30 ] && break
        HTTP_CODE="$(curl -s -o /dev/null -w '%{http_code}' --max-time 5 http://127.0.0.1:8080/ 2>/dev/null || echo '000')"
        sleep 2
    done
    if echo "$HTTP_CODE" | grep -qE '^[23]'; then
        ok "HTTP от nginx: $HTTP_CODE — сайт отвечает."
    else
        warn "HTTP-код: $HTTP_CODE после $TRIES попыток."
        warn "502 — docker logs ontrack-app (entrypoint?), 404 на / — норм (server_name localhost)."
    fi
else
    warn "curl не установлен — проверьте вручную: curl -sI http://127.0.0.1:8080/"
fi

say "Миграции выполнит entrypoint контейнера (migrate --force, идемпотентно)."
ok "Обновление завершено. Проверка: curl -sI http://127.0.0.1:8080/"