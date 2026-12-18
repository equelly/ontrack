#!/usr/bin/env bash
# =============================================================================
# deploy-vps.sh (v2) — надёжная синхронизация проекта ontrack на VPS с репозиторием
#                  https://github.com/equelly/ontrack.git
#
# ЧТО ДЕЛАЕТ (по шагам, с диагностикой и проверкой результата):
#   0. Пре-чеки: git, docker compose (v2 или v1), удалённый репозиторий
#   1. git fetch + показ расхождения VPS-копии с GitHub
#   2. Бэкап локальных правок и untracked-файлов (~/ontrack-deploy-backups/<дата>/)
#      — .env и gitignored НЕ трогаются
#   3. Жёсткая синхронизация рабочей копии с origin/master (+ самолечение прав root)
#   4. ПЕРЕСБОРКА Docker-образа и пересоздание контейнеров app + supervisor
#      (КРИТИЧНО: код Laravel живёт в ОБРАЗЕ, а не в каталоге на диске —
#       без --build контейнеры продолжают работать на старом коде)
#   4.5 Синхронизация public/build из образа на диск: nginx раздаёт статику С ДИСКА
#       (bind-mount ./public:ro), а HTML ссылается на сборку из образа — без этого
#       шага после деплоя «пропадают стили» (404 на /build/assets/*)
#   5. Миграции + кэш конфигов/роутов/вьюх
#   6. Перезапуск nginx и supervisor
#   7. Проверка: коммит в образе == коммиту на VPS, ARTISAN_PHP задан,
#      фикс resolvePhpBinary в работающем контейнере, nginx отдаёт стили (HTTP 200)
#
# v2: шаг 4.5 (стили), бэкап untracked-файлов, самолечение прав root,
#     самозащита от перезаписи самого себя во время выполнения (копия в /tmp)
# v2.1: проверка стилей запрашивает /build/<ассет> (раньше — без /build: ложный 404,
#     поле "file" в манифесте указано относительно public/build)
#
# ИСПОЛЬЗОВАНИЕ (на VPS, из любого каталога):
#   bash deploy-vps.sh                     # синхронизироваться с origin/master
#   bash deploy-vps.sh --dir /var/www/ontrack
#   bash deploy-vps.sh --branch master
#   bash deploy-vps.sh --no-cache          # пересобрать образ с нуля (если кэш Docker врёт)
#   bash deploy-vps.sh --prune             # дополнительно удалить untracked-файлы
#                                          # (git clean -fd; .env и gitignored НЕ трогаются)
#
# Скрипт — tracked-файл: шаг 3 (git checkout -f) перезаписывает его прямо во время
# выполнения, а bash читает скрипт по мере работы. Поэтому, если скрипт лежит в
# каталоге проекта, он сам перезапускается из копии в /tmp — синхронизация не
# ломает идущий деплой.
# =============================================================================
set -euo pipefail

BRANCH="master"
PROJECT_DIR=""
NO_CACHE=""
PRUNE="no"

usage() {
    sed -n '2,40p' "$0" | sed 's/^# \{0,1\}//'
    exit 0
}

while [ $# -gt 0 ]; do
    case "$1" in
        --dir)      PROJECT_DIR="$2"; shift 2 ;;
        --branch)   BRANCH="$2"; shift 2 ;;
        --no-cache) NO_CACHE="--no-cache"; shift ;;
        --prune)    PRUNE="yes"; shift ;;
        -h|--help)  usage ;;
        *) echo "Неизвестный флаг: $1 (см. --help)" >&2; exit 1 ;;
    esac
done

# ---------- самозащита: не даём шагу 3 перезаписать работающий скрипт ----------
# deploy-vps.sh — tracked-файл: git checkout -f (шаг 3) перезаписывает его прямо
# посреди выполнения, а bash читает скрипт по мере работы — выполнение может
# «съехать». Если скрипт лежит в каталоге проекта — перезапускаемся из копии /tmp.
if [ -z "${ONTRACK_DEPLOY_REEXEC:-}" ]; then
    _SELF_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" 2>/dev/null && pwd || true)"
    if [ -n "${_SELF_DIR:-}" ] && [ -f "$_SELF_DIR/docker-compose.yml" ] && [ -d "$_SELF_DIR/.git" ]; then
        _SELF_TMP="$(mktemp /tmp/ontrack-deploy-vps.XXXXXXXX 2>/dev/null || true)"
        if [ -n "${_SELF_TMP:-}" ] && cp "${BASH_SOURCE[0]}" "$_SELF_TMP" 2>/dev/null; then
            export ONTRACK_DEPLOY_REEXEC=1
            export ONTRACK_DEPLOY_SELF_DIR="$_SELF_DIR"
            exec bash "$_SELF_TMP" "$@"
        fi
        # не получилось скопировать — продолжаем как есть (обычно прокатывает)
    fi
fi
# работаем из временной копии — приберём за собой по выходу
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

# Лечение файлов, принадлежащих root: остаются от старых bind-mount'ов, когда
# контейнер писал на диск VPS. Пробуем sudo без пароля, затем docker (alpine).
heal_ownership() {
    local dir="$1"
    warn "В $dir есть файлы, принадлежащие root — меняю владельца на $(id -u):$(id -g) ..."
    if command -v sudo >/dev/null 2>&1 && sudo -n true 2>/dev/null; then
        sudo chown -R "$(id -u):$(id -g)" "$dir" && return 0
    fi
    if docker run --rm -v "$dir:/w" alpine:latest chown -R "$(id -u):$(id -g)" /w 2>/dev/null; then
        return 0
    fi
    die "Не хватило прав починить владельца $dir. Выполните вручную: sudo chown -R $(id -u):$(id -g) $dir — и запустите скрипт снова."
}

# Копирует свежую сборку фронта из контейнера app (из образа) на диск VPS — для nginx
sync_public_build() {
    "${DC[@]}" exec -T app tar -C public -cf - build | tar -C "$PROJECT_DIR/public" -xf -
}

# git clean -fd с лечением прав root при неудаче
clean_with_heal() {
    local out status
    out="$(git clean -fd 2>&1)" && status=0 || status=$?
    [ -z "$out" ] || echo "$out" | sed 's/^/    /' >&2
    if [ "$status" -ne 0 ] || echo "$out" | grep -qiE 'permission denied|отказано в доступе'; then
        heal_ownership "$PROJECT_DIR"
        git clean -fd || die "git clean -fd не смог очистить untracked-файлы (даже после лечения прав)"
    fi
}

# ---------- 0. пре-чеки ----------
SCRIPT_DIR="${ONTRACK_DEPLOY_SELF_DIR:-}"
[ -n "$SCRIPT_DIR" ] || SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# Если скрипт лежит в корне проекта — используем его каталог, иначе текущий.
if [ -z "$PROJECT_DIR" ] && [ -f "$SCRIPT_DIR/docker-compose.yml" ] && [ -d "$SCRIPT_DIR/.git" ]; then
    PROJECT_DIR="$SCRIPT_DIR"
elif [ -z "$PROJECT_DIR" ]; then
    PROJECT_DIR="$(pwd)"
fi
[ -d "$PROJECT_DIR/.git" ]      || die "$PROJECT_DIR — не git-репозиторий. Укажите каталог проекта: --dir /путь/к/ontrack"
[ -f "$PROJECT_DIR/docker-compose.yml" ] || die "в $PROJECT_DIR нет docker-compose.yml — это точно каталог проекта ontrack?"
cd "$PROJECT_DIR"

command -v git >/dev/null 2>&1 || die "git не установлен"
command -v docker >/dev/null 2>&1 || die "docker не установлен"

# docker compose v2 (плагин) или старый docker-compose v1
DC=(docker compose)
if ! "${DC[@]}" version >/dev/null 2>&1; then
    if command -v docker-compose >/dev/null 2>&1; then
        DC=(docker-compose)
    else
        die "не найден 'docker compose' (v2) ни 'docker-compose' (v1). Установите: apt install docker-compose-plugin (или docker-compose)"
    fi
fi

say "Проект:  $PROJECT_DIR"
say "Remote:  $(git remote get-url origin)"
say "Compose: ${DC[*]}"

# Старые контейнеры от прошлых запусков (могут держать порты 8080/8081)
if docker ps -a --format '{{.Names}}\t{{.Status}}' 2>/dev/null | grep -E '^laravel-'; then
    say "Существующие laravel-* контейнеры показаны выше (они будут пересозданы/перезапущены)."
fi

# ---------- 1. fetch + диагностика расхождения ----------
say "git fetch origin ..."
git fetch origin "$BRANCH" || die "git fetch не смог связаться с origin — проверьте сеть/доступ к github.com"

LOCAL_HEAD="$(git rev-parse --short HEAD)"
REMOTE_HEAD="$(git rev-parse --short "origin/$BRANCH")"
DIRTY="no"; [ -n "$(git status --porcelain)" ] && DIRTY="yes"
AHEAD="$(git rev-list --count "origin/$BRANCH"..HEAD 2>/dev/null || echo 0)"
BEHIND="$(git rev-list --count HEAD.."origin/$BRANCH" 2>/dev/null || echo 0)"

say "Локально:  $LOCAL_HEAD   На GitHub ($BRANCH): $REMOTE_HEAD"
say "Локальных коммитов сверх GitHub: $AHEAD; отстаём от GitHub на: $BEHIND; рабочая копия изменена: $DIRTY"
if [ "$AHEAD" = "0" ] && [ "$BEHIND" = "0" ] && [ "$DIRTY" = "no" ]; then
    ok "Рабочая копия уже синхронна с GitHub ($REMOTE_HEAD) — переходим к пересборке образа."
else
    warn "Есть расхождения — сейчас синхронизируем принудительно (правки не потеряются, см. бэкап ниже)."
fi

# ---------- 2. бэкап локальных правок ----------
if [ "$AHEAD" != "0" ] || [ "$DIRTY" = "yes" ]; then
    BACKUP_DIR="$HOME/ontrack-deploy-backups/$(date +%Y%m%d-%H%M%S)"
    mkdir -p "$BACKUP_DIR"
    git diff >"$BACKUP_DIR/uncommitted.patch" 2>/dev/null || true
    git diff --cached >"$BACKUP_DIR/staged.patch" 2>/dev/null || true
    [ -s "$BACKUP_DIR/uncommitted.patch" ] || rm -f "$BACKUP_DIR/uncommitted.patch"
    [ -s "$BACKUP_DIR/staged.patch" ]       || rm -f "$BACKUP_DIR/staged.patch"
    if [ "$AHEAD" != "0" ]; then
        git format-patch "origin/$BRANCH..HEAD" -o "$BACKUP_DIR" >/dev/null 2>&1 || true
        git log --oneline "origin/$BRANCH..HEAD" >"$BACKUP_DIR/local-commits.txt"
    fi
    # untracked-файлы: git clean/checkout могут их удалить — сохраняем копию на всякий случай
    if [ -n "$(git ls-files --others --exclude-standard)" ]; then
        if ( cd "$PROJECT_DIR" && git ls-files --others --exclude-standard -z \
                | tar --null -czf "$BACKUP_DIR/untracked-files.tar.gz" -T - ) 2>/dev/null; then
            ok "Untracked-файлы сохранены в $BACKUP_DIR/untracked-files.tar.gz"
        else
            warn "Не удалось забэкапить untracked-файлы (tar) — продолжаю."
        fi
    fi
    ok "Локальные правки сохранены в $BACKUP_DIR (вернуть: git apply <файл>.patch / распаковать untracked-files.tar.gz)"
fi

# ---------- 3. синхронизация рабочей копии с origin/<branch> ----------
say "Жёсткая синхронизация с origin/$BRANCH ..."
# checkout -f -B: переключиться на ветку и поставить её ровно на origin/$BRANCH.
# Файлы, УДАЛЁННЫЕ из репозитория, корректно исчезнут и из рабочей копии.
# .env, storage/logs, storage/framework и прочие gitignored-файлы НЕ затрагиваются.
if [ "$PRUNE" = "yes" ]; then
    clean_with_heal   # только untracked-not-ignored; .env и игнорируемое не трогаем
fi
if ! git checkout -f -B "$BRANCH" "origin/$BRANCH" 2>/dev/null; then
    warn "checkout не прошёл — вероятно, мешают untracked-файлы. Убираю (git clean -fd) и повторяю."
    clean_with_heal || die "git clean -fd не смог очистить untracked-файлы"
    git checkout -f -B "$BRANCH" "origin/$BRANCH" || die "не удалось переключиться на $BRANCH (после git clean)"
fi
ok "Рабочая копия = origin/$BRANCH ($(git rev-parse --short HEAD))"

# ---------- 3.5 очистка устаревшего кэша bootstrap/cache на хосте ----------
# bootstrap/cache примонтирован в контейнер (bind-mount) и переживает пересоздание.
# В нём мог остаться packages.php от удалённого пакета (напр. mailersend/laravel-driver),
# чей ServiceProvider кэширован, но класса уже нет в vendor => при бутстрапе Laravel падает
# "Class ...ServiceProvider not found" => config:cache крашится => контейнер не поднимается => 502.
# Контейнерный entrypoint тоже чистит (см. deploy/docker-entrypoint.sh), но почистим и на хосте —
# чтобы старт прошёл без багажа.
say "Очистка устаревшего bootstrap/cache на хосте..."
rm -f "$PROJECT_DIR"/bootstrap/cache/{config,packages,routes,events,compiled}.php \
      "$PROJECT_DIR"/bootstrap/cache/services.json 2>/dev/null || true
ok "bootstrap/cache на хосте очищен (будет регенерирован entrypoint-контейнера)"

# ---------- 4. пересборка образа и пересоздание контейнеров ----------
# КРИТИЧЕСКИЙ шаг: в этой схеме деплоя код PHP берётся из ОБРАЗА
# (Dockerfile: COPY . + composer install), а НЕ из каталога на VPS.
# `git pull` без пересборки оставляет контейнеры на СТАРОМ коде.
say "Пересборка образа и пересоздание app + supervisor (это самый долгий шаг, 1-5 минут) ..."
"${DC[@]}" up -d --build $NO_CACHE app supervisor \
    || die "docker compose up --build не удался — смотрите вывод выше (npm ci / composer install / порты?)"

# ---------- 4.5 синхронизация статики public/build (образ → диск) ----------
# nginx раздаёт public/ С ДИСКА (bind-mount ./public:ro), а HTML рендерится
# в контейнере app по манифесту сборки ИЗ ОБРАЗА (npm run build при docker build).
# Хэши этих двух сборок не совпадают → без этого шага после деплоя «пропадают
# стили» (404 на /build/assets/*). Копируем сборку из контейнера на диск.
say "Синхронизация public/build из образа на диск (для nginx) ..."
if ! sync_public_build; then
    warn "Не получилось — вероятно, мешают файлы root. Чиню владельца и повторяю ..."
    heal_ownership "$PROJECT_DIR/public"
    sync_public_build || die "не удалось скопировать public/build из контейнера app"
fi
ok "public/build на диске = сборке в образе (стили и скрипты будут отдаваться)."

# ---------- 5. миграции и кэши ----------
# (entrypoint контейнера делает то же самое автоматически при старте —
#  здесь повторяем явно, идемпотентно)
say "Миграции и кэши ..."
"${DC[@]}" exec -T app php artisan migrate --force
"${DC[@]}" exec -T app php artisan optimize:clear
"${DC[@]}" exec -T app php artisan config:cache
"${DC[@]}" exec -T app php artisan route:cache
"${DC[@]}" exec -T app php artisan view:cache

# ---------- 6. перезапуск nginx и supervisor ----------
say "Перезапуск nginx и supervisor ..."
# Валидируем конфиг nginx (bind-mounted с хоста: deploy/nginx/default.conf) ПЕРЕД рестартом.
# Если конфиг сломан — рестарт перечитает битый файл и nginx упадёт → 502.
# Поэтому при ошибке НЕ рестартим: работающий nginx держит прошлый in-memory конфиг.
if "${DC[@]}" exec -T nginx nginx -t >/dev/null 2>&1; then
    "${DC[@]}" exec -T nginx nginx -t 2>&1 | sed 's/^/[nginx-t] /'
    "${DC[@]}" restart nginx
else
    "${DC[@]}" exec -T nginx nginx -t 2>&1 | sed 's/^/[nginx-t] /'
    warn "nginx -t НЕ прошёл — рестарт nginx пропущен, чтобы не сломать работающий сервер. Проверьте deploy/nginx/default.conf."
fi
"${DC[@]}" restart supervisor

# ---------- 7. проверка результата ----------
echo
say "=== ПРОВЕРКА ==="
HOST_COMMIT="$(git rev-parse --short HEAD)"
IMG_COMMIT="$("${DC[@]}" exec -T app git -c safe.directory=/var/www/html -C /var/www/html rev-parse --short HEAD 2>/dev/null || echo 'н/д')"

echo "Коммит на диске VPS : $HOST_COMMIT"
echo "Коммит в контейнере : $IMG_COMMIT"
if [ "$HOST_COMMIT" = "$IMG_COMMIT" ]; then
    ok "Код в контейнере соответствует GitHub-коммиту."
else
    warn "Контейнер работает на другом коде, чем рабочая копия! Если '.git' нет в образе — это ожидаемо, ориентируйтесь на проверки ниже."
fi

ARTISAN_PHP_ENV="$("${DC[@]}" exec -T app printenv ARTISAN_PHP 2>/dev/null || true)"
if [ -n "$ARTISAN_PHP_ENV" ]; then
    ok "ARTISAN_PHP=$ARTISAN_PHP_ENV — CLI-бинарник для artisan-команд из UI задан."
else
    warn "ARTISAN_PHP не задан в контейнере app — проверьте, что docker-compose.yml свежий и контейнер пересоздан."
fi

CFG_ARTISAN="$("${DC[@]}" exec -T app php artisan config:get app.artisan_php 2>/dev/null | tr -d '\r\n' || true)"
if [ -n "$CFG_ARTISAN" ] && [ "$CFG_ARTISAN" != "null" ]; then
    ok "config('app.artisan_php') = $CFG_ARTISAN"
else
    warn "config('app.artisan_php') пуст — artisan из UI снова пойдёт через PHP_BINARY (= php-fpm)."
fi

MARKER="$("${DC[@]}" exec -T app sh -c "grep -c resolvePhpBinary /var/www/html/app/Livewire/Traits/Dispatcher/WithDemoControl.php 2>/dev/null" || echo 0)"
if [ "${MARKER:-0}" -ge 1 ]; then
    ok "Фикс resolvePhpBinary присутствует в работающем контейнере — кнопки UI будут запускать artisan корректно."
else
    warn "Фикс resolvePhpBinary НЕ найден в контейнере — образ собран из старого кода. Запустите с --no-cache."
fi

# Стили: nginx (порт 8080 на 127.0.0.1, см. docker-compose.yml) должен отдавать
# ассет, на который ссылается манифест, — HTTP 200. Поле "file" в манифесте
# указано относительно public/build, поэтому URL = /build/<файл>.
ASSET="$(sed -n 's/.*"file": *"\(assets\/[^"]*\.css\)".*/\1/p' "$PROJECT_DIR/public/build/manifest.json" 2>/dev/null | head -n 1 || true)"
[ -n "$ASSET" ] || ASSET="$(sed -n 's/.*"file": *"\(assets\/[^"]*\.js\)".*/\1/p' "$PROJECT_DIR/public/build/manifest.json" 2>/dev/null | head -n 1 || true)"
if [ -n "$ASSET" ] && command -v curl >/dev/null 2>&1; then
    HTTP_CODE="$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:8080/build/$ASSET" || echo 000)"
    if [ "$HTTP_CODE" = "200" ]; then
        ok "nginx отдаёт /build/$ASSET (HTTP 200) — стили на месте."
    else
        warn "nginx ответил HTTP $HTTP_CODE на /build/$ASSET — стили могут не подгрузиться."
    fi
fi

echo
"${DC[@]}" ps
echo
say "Готово. Проверка кнопки «Запустить демо-смену» в UI, логи при проблемах:"
echo "  ${DC[*]} exec -T app tail -n 30 storage/logs/demo-run-shift.log"
echo "  ${DC[*]} exec -T app tail -n 50 storage/logs/laravel.log"
echo "  (storage/ смонтирован на диск VPS — логи видны и напрямую: tail -n 30 storage/logs/demo-run-shift.log)"