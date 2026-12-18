#!/usr/bin/env bash
set -euo pipefail

BRANCH="master"
PROJECT_DIR=""
NO_CACHE=""
PRUNE="no"
COMPOSE_FILE="docker-compose.astra.yml"
DOCKERFILE="Dockerfile.astra"
APP_IMAGE="ontrack-app:astra-1.0"

while [ $# -gt 0 ]; do
    case "$1" in
        --dir)      PROJECT_DIR="$2"; shift 2 ;;
        --branch)   BRANCH="$2"; shift 2 ;;
        --no-cache) NO_CACHE="--no-cache"; shift ;;
        --prune)    PRUNE="yes"; shift ;;
        *) echo "Неизвестный флаг: $1" >&2; exit 1 ;;
    esac
done

# ---------- самозащита от перезаписи скрипта при git checkout ----------
if [ -z "${ONTRACK_DEPLOY_REEXEC:-}" ]; then
    _SELF_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" 2>/dev/null && pwd || true)"
    if [ -n "${_SELF_DIR:-}" ] && [ -f "$_SELF_DIR/$COMPOSE_FILE" ] && [ -d "$_SELF_DIR/.git" ]; then
        _SELF_TMP="$(mktemp /tmp/ontrack-deploy-astra.XXXXXXXX 2>/dev/null || true)"
        if [ -n "${_SELF_TMP:-}" ] && cp "${BASH_SOURCE[0]}" "$_SELF_TMP" 2>/dev/null; then
            export ONTRACK_DEPLOY_REEXEC=1
            export ONTRACK_DEPLOY_SELF_DIR="$_SELF_DIR"
            exec bash "$_SELF_TMP" "$@"
        fi
    fi
fi
if [ -n "${ONTRACK_DEPLOY_REEXEC:-}" ]; then
    trap 'rm -f "${BASH_SOURCE[0]}"' EXIT
fi

# ---------- вывод ----------
if [ -t 1 ]; then
    C_G=$'\033[32m'; C_Y=$'\033[33m'; C_R=$'\033[31m'; C_B=$'\033[1;34m'; C_0=$'\033[0m'
else
    C_G=""; C_Y=""; C_R=""; C_B=""; C_0=""
fi
say()  { echo "${C_B}==>${C_0} $*"; }
ok()   { echo "${C_G}[OK]${C_0} $*"; }
warn() { echo "${C_Y}[!!]${C_0} $*" >&2; }
die()  { echo "${C_R}[XX]${C_0} $*" >&2; exit 1; }

heal_ownership() {
    local dir="$1"
    warn "В $dir есть файлы, принадлежащие root — меняю владельца на $(id -u):$(id -g) ..."
    if command -v sudo >/dev/null 2>&1 && sudo -n true 2>/dev/null; then
        sudo chown -R "$(id -u):$(id -g)" "$dir" && return 0
    fi
    if docker run --rm -v "$dir:/w" registry.astralinux.ru/library/astra/ubi18:latest chown -R "$(id -u):$(id -g)" /w 2>/dev/null; then
        return 0
    fi
    die "Не хватило прав починить владельца $dir. Выполните вручную: sudo chown -R $(id -u):$(id -g) $dir"
}

clean_with_heal() {
    local out status
    out="$(git clean -fd 2>&1)" && status=0 || status=$?
    [ -z "$out" ] || echo "$out" | sed 's/^/    /' >&2
    if [ "$status" -ne 0 ] || echo "$out" | grep -qiE 'permission denied|отказано в доступе'; then
        heal_ownership "$PROJECT_DIR"
        git clean -fd || die "git clean -fd не смог очистить untracked-файлы"
    fi
}

# ---------- 0. пре-чеки ----------
SCRIPT_DIR="${ONTRACK_DEPLOY_SELF_DIR:-}"
[ -n "$SCRIPT_DIR" ] || SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
if [ -z "$PROJECT_DIR" ] && [ -f "$SCRIPT_DIR/$COMPOSE_FILE" ] && [ -d "$SCRIPT_DIR/.git" ]; then
    PROJECT_DIR="$SCRIPT_DIR"
elif [ -z "$PROJECT_DIR" ]; then
    PROJECT_DIR="$(pwd)"
fi
[ -d "$PROJECT_DIR/.git" ]           || die "$PROJECT_DIR — не git-репозиторий."
[ -f "$PROJECT_DIR/$COMPOSE_FILE" ]  || die "В $PROJECT_DIR нет $COMPOSE_FILE"
[ -f "$PROJECT_DIR/$DOCKERFILE" ]    || die "В $PROJECT_DIR нет $DOCKERFILE"
cd "$PROJECT_DIR"

command -v git >/dev/null 2>&1    || die "git не установлен"
command -v docker >/dev/null 2>&1 || die "docker не установлен"

DC=(docker compose -f "$COMPOSE_FILE")
if ! docker compose version >/dev/null 2>&1; then
    command -v docker-compose >/dev/null 2>&1 && DC=(docker-compose -f "$COMPOSE_FILE") || die "docker compose не установлен"
fi

say "Проект:  $PROJECT_DIR"
say "Compose: ${DC[*]}"

# ---------- 1. fetch и синхронизация ----------
say "git fetch origin ..."
git fetch origin "$BRANCH" || die "git fetch не смог связаться с origin"

LOCAL_HEAD="$(git rev-parse --short HEAD)"
REMOTE_HEAD="$(git rev-parse --short "origin/$BRANCH")"
DIRTY="no"; [ -n "$(git status --porcelain)" ] && DIRTY="yes"
AHEAD="$(git rev-list --count "origin/$BRANCH"..HEAD 2>/dev/null || echo 0)"

if [ "$AHEAD" != "0" ] || [ "$DIRTY" = "yes" ]; then
    BACKUP_DIR="$HOME/ontrack-deploy-backups/$(date +%Y%m%d-%H%M%S)"
    mkdir -p "$BACKUP_DIR"
    git diff >"$BACKUP_DIR/uncommitted.patch" 2>/dev/null || true
    [ -s "$BACKUP_DIR/uncommitted.patch" ] || rm -f "$BACKUP_DIR/uncommitted.patch"
    ok "Локальные правки сохранены в $BACKUP_DIR"
fi

if [ "$PRUNE" = "yes" ]; then
    clean_with_heal
fi
if ! git checkout -f -B "$BRANCH" "origin/$BRANCH" 2>/dev/null; then
    clean_with_heal
    git checkout -f -B "$BRANCH" "origin/$BRANCH" || die "не удалось переключиться на $BRANCH"
fi
ok "Рабочая копия = origin/$BRANCH ($(git rev-parse --short HEAD))"

# ---------- 2. Подготовка каталогов и прав для PostgreSQL и Laravel ----------
mkdir -p storage bootstrap/cache postgres-data
PG_UID=$(docker run --rm registry.astralinux.ru/library/astra/ubi18-postgresql:latest id -u 2>/dev/null || echo 101)
if [ "$(stat -c '%u' postgres-data 2>/dev/null || echo 0)" != "$PG_UID" ]; then
    say "Настраиваю владельца postgres-data (UID $PG_UID)..."
    chown -R "$PG_UID:$PG_UID" postgres-data 2>/dev/null || sudo chown -R "$PG_UID:$PG_UID" postgres-data
    chmod 700 postgres-data 2>/dev/null || sudo chmod 700 postgres-data
fi

# ---------- 2.5 очистка устаревшего кэша bootstrap/cache на хосте ----------
# Каталог примонтирован в app/supervisor (bind-mount) и ПЕРЕЖИВАЕТ пересоздание
# контейнеров. Устаревший packages.php (например, от удалённого mailersend/laravel-driver,
# чей ServiceProvider всё ещё кэширован, а класса уже нет в vendor) крашит бутстрап
# Laravel => config:cache падает => 502. Entrypoint контейнера чистит кэш при старте
# (он работает от root), здесь чистим на хосте заранее — дублирующая защита.
if ! rm -f bootstrap/cache/config.php \
         bootstrap/cache/packages.php \
         bootstrap/cache/routes.php \
         bootstrap/cache/events.php \
         bootstrap/cache/services.json \
         bootstrap/cache/compiled.php 2>/dev/null; then
    warn "Не хватило прав удалить bootstrap/cache на хосте — entrypoint контейнера почистит при старте."
fi
say "bootstrap/cache на хосте очищен (entrypoint регенерирует при старте)."

# ---------- 3. Сборка единого образа Astra Linux и запуск стека ----------
say "Сборка образа $APP_IMAGE из $DOCKERFILE ..."
docker build $NO_CACHE -f "$DOCKERFILE" -t "$APP_IMAGE" .

# Валидируем конфиг nginx ДО пересоздания контейнеров.
# Конфиг bind-mounted с хоста (deploy/nginx/default.conf) — nginx при рестарте
# перечитает его. Если конфиг битый, force-recreate уронит ontrack-nginx в
# crash-loop => сайт целиком уйдёт в 502. Поэтому при ошибке пересоздаём всё,
# КРОМЕ nginx: старый контейнер остаётся работать со старым in-memory конфигом.
NGINX_CONF_OK="no"
if docker exec ontrack-nginx nginx -t >/dev/null 2>&1; then
    # Работающий контейнер уже видит новый bind-mounted конфиг — валидируем в нём.
    NGINX_CONF_OK="yes"
    ok "nginx -t: конфиг валиден (resolver + переменные в fastcgi_pass/proxy_pass)."
elif docker run --rm -v "$PWD/deploy/nginx/default.conf:/etc/nginx/conf.d/default.conf:ro" \
        registry.astralinux.ru/library/astra/ubi18-nginx:latest nginx -t >/dev/null 2>&1; then
    # Контейнер ещё не поднят (первый деплой) — валидируем отдельным контейнером.
    NGINX_CONF_OK="yes"
    ok "nginx -t: конфиг валиден (resolver + переменные в fastcgi_pass/proxy_pass)."
else
    warn "nginx -t НЕ прошёл — ontrack-nginx НЕ будет пересоздан (работает старый конфиг)."
    warn "Проверьте deploy/nginx/default.conf и перезапустите деплой после исправления."
    docker exec ontrack-nginx nginx -t 2>&1 | sed 's/^/[nginx-t] /' || true
    docker run --rm -v "$PWD/deploy/nginx/default.conf:/etc/nginx/conf.d/default.conf:ro" \
        registry.astralinux.ru/library/astra/ubi18-nginx:latest nginx -t 2>&1 | sed 's/^/[nginx-t] /' || true
fi

say "Пересоздание и запуск контейнеров Astra Linux ..."
if [ "$NGINX_CONF_OK" = "yes" ]; then
    "${DC[@]}" up -d --force-recreate --remove-orphans
else
    # nginx пропускаем: старый контейнер продолжает работать со старым конфигом.
    "${DC[@]}" up -d --force-recreate --remove-orphans app supervisor postgres redis
fi

# Обновляем том public-build фронтендом на случай изменения JS/CSS
docker cp ontrack-app:/var/www/html/public/build/. public/build/ 2>/dev/null || true

# ---------- 4. проверка результата ----------
say "=== ПРОВЕРКА ==="
if "${DC[@]}" ps nginx 2>/dev/null | grep -qiE 'Up|running'; then
    ok "ontrack-nginx работает."
else
    warn "ontrack-nginx не поднялся — смотрите: docker logs ontrack-nginx"
fi
# Ждём готовности app: entrypoint контейнера перед стартом php-fpm делает
# migrate + config:cache — в это время nginx честно отдаёт 502. Проверяем
# HTTP с retry до ~40 сек, чтобы не ловить 502 в момент старта.
if command -v curl >/dev/null 2>&1; then
    HTTP_CODE="000"; HTTP_TRIES=0
    until echo "$HTTP_CODE" | grep -qE '^[23]'; do
        HTTP_TRIES=$((HTTP_TRIES + 1))
        [ "$HTTP_TRIES" -gt 20 ] && break
        HTTP_CODE="$(curl -s -o /dev/null -w '%{http_code}' --max-time 5 http://127.0.0.1:8080/ 2>/dev/null || echo '000')"
        # Пауза на любой неуспешный код: 000 = nginx не отвечает, 502 = app ещё
        # мигрирует/кэширует — без паузы цикл закрутится без ожидания.
        sleep 2
    done
    if echo "$HTTP_CODE" | grep -qE '^[23]'; then
        ok "HTTP от nginx: $HTTP_CODE."
    else
        warn "HTTP-код от nginx: $HTTP_CODE после ${HTTP_TRIES} попыток."
        warn "502 — смотрите docker logs ontrack-app; 404 на / без домена — норм (server_name localhost)."
    fi
else
    warn "curl не установлен — проверьте вручную: curl -sI http://127.0.0.1:8080/"
fi
ok "Деплой на Astra Linux 18 завершён!"
"${DC[@]}" ps