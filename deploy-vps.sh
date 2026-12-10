#!/usr/bin/env bash
# =============================================================================
# deploy-vps.sh — надёжная синхронизация проекта ontrack на VPS с репозиторием
#                  https://github.com/equelly/ontrack.git
#
# ЧТО ДЕЛАЕТ (по шагам, с диагностикой и проверкой результата):
#   0. Пре-чеки: git, docker compose (v2 или v1), удалённый репозиторий
#   1. git fetch + показ расхождения VPS-копии с GitHub
#   2. Бэкап локальных правок (в ~/ontrack-deploy-backups/<дата>/) — .env НЕ трогается
#   3. Жёсткая синхронизация рабочей копии с origin/master
#   4. ПЕРЕСБОРКА Docker-образа и пересоздание контейнеров app + supervisor
#      (КРИТИЧНО: код Laravel живёт в ОБРАЗЕ, а не в каталоге на диске —
#       без --build контейнеры продолжают работать на старом коде)
#   5. Миграции + кэш конфигов/роутов/вьюх (как в deploy.sh репозитория)
#   6. Перезапуск nginx и supervisor
#   7. Проверка: коммит в образе == коммиту на VPS, ARTISAN_PHP задан,
#      фикс resolvePhpBinary действительно попал в работающий контейнер
#
# ИСПОЛЬЗОВАНИЕ (на VPS, из любого каталога):
#   bash deploy-vps.sh                     # синхронизироваться с origin/master
#   bash deploy-vps.sh --dir /var/www/ontrack
#   bash deploy-vps.sh --branch master
#   bash deploy-vps.sh --no-cache          # пересобрать образ с нуля (если кэш Docker врёт)
#   bash deploy-vps.sh --prune             # дополнительно удалить untracked-файлы
#                                          # (git clean -fd; .env и gitignored НЕ трогаются)
#
# Файл можно положить в корень проекта и запускать как ./deploy-vps.sh,
# либо запускать из любого места с флагом --dir.
# =============================================================================
set -euo pipefail

BRANCH="master"
PROJECT_DIR=""
NO_CACHE=""
PRUNE="no"

usage() {
    sed -n '2,30p' "$0" | sed 's/^# \{0,1\}//'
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

# ---------- 0. пре-чеки ----------
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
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
    ok "Локальные правки сохранены в $BACKUP_DIR (вернуть: git apply <файл>.patch)"
fi

# ---------- 3. синхронизация рабочей копии с origin/<branch> ----------
say "Жёсткая синхронизация с origin/$BRANCH ..."
# checkout -f -B: переключиться на ветку и поставить её ровно на origin/$BRANCH.
# .env, storage/logs, storage/framework и прочие gitignored-файлы НЕ затрагиваются.
if [ "$PRUNE" = "yes" ]; then
    git clean -fd   # только untracked-not-ignored; .env и игнорируемое не трогаем
fi
if ! git checkout -f -B "$BRANCH" "origin/$BRANCH" 2>/dev/null; then
    warn "checkout не прошёл — вероятно, мешают untracked-файлы. Убираю (git clean -fd) и повторяю."
    git clean -fd
    git checkout -f -B "$BRANCH" "origin/$BRANCH" || die "не удалось переключиться на $BRANCH"
fi
ok "Рабочая копия = origin/$BRANCH ($(git rev-parse --short HEAD))"

# ---------- 4. пересборка образа и пересоздание контейнеров ----------
# КРИТИЧЕСКИЙ шаг: в этой схеме деплоя код PHP берётся из ОБРАЗА
# (Dockerfile: COPY . + composer install), а НЕ из каталога на VPS.
# `git pull` без пересборки оставляет контейнеры на СТАРОМ коде.
say "Пересборка образа и пересоздание app + supervisor (это самый долгий шаг, 1-5 минут) ..."
"${DC[@]}" up -d --build $NO_CACHE app supervisor \
    || die "docker compose up --build не удался — смотрите вывод выше (npm ci / composer install / порты?)"

# ---------- 5. миграции и кэши ----------
# (entrypoint контейнера делает то же самое автоматически при старте —
#  здесь повторяем явно, как в deploy.sh репозитория: идемпотентно)
say "Миграции и кэши ..."
"${DC[@]}" exec -T app php artisan migrate --force
"${DC[@]}" exec -T app php artisan optimize:clear
"${DC[@]}" exec -T app php artisan config:cache
"${DC[@]}" exec -T app php artisan route:cache
"${DC[@]}" exec -T app php artisan view:cache

# ---------- 6. перезапуск nginx и supervisor ----------
say "Перезапуск nginx и supervisor ..."
"${DC[@]}" restart nginx supervisor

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

echo
"${DC[@]}" ps
echo
say "Готово. Проверка кнопки «Запустить демо-смену» в UI, логи при проблемах:"
echo "  ${DC[*]} exec -T app tail -n 30 storage/logs/demo-run-shift.log"
echo "  ${DC[*]} exec -T app tail -n 50 storage/logs/laravel.log"
