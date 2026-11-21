#!/usr/bin/env bash
# setup-reverb-tls.sh — локальный dev: mkcert-сертификат, чтобы Reverb сервил wss.
#
# Решает предупреждение консоли браузера:
#   WebSocket connection to 'wss://localhost:8080/app/local?...' failed:
#   WebSocket is closed before the connection is established.
#
# Причина: страница открыта по https:// → Pusher-js (Echo) шлёт wss, а Reverb
# без TLS отдаёт ws → крах рукопожатия. mkcert создаёт доверенный сертификат
# для localhost, Reverb поднимает TLS (wss:8080) — транспорты совпадают.
#
# Запуск на машине разработки (Ubuntu, /home/and/):
#   bash scripts/setup-reverb-tls.sh
#
# Не трогает БД и код проекта — только ставит mkcert, генерирует сертификат
# и печатает строки для .env. На VPS этот скрипт НЕ нужен (там TLS терминирует
# nginx, см. deploy/nginx/default.conf).

set -euo pipefail

CERT_DIR="${HOME}/.reverb-tls"          # итоговое место: /home/and/.reverb-tls
HOSTS="localhost 127.0.0.1 ::1"

echo "==> 1/5  Готовим mkcert (нужен sudo для apt и установки CA)"

if ! command -v mkcert >/dev/null 2>&1; then
    sudo apt-get update -y
    sudo apt-get install -y libnss3-tools curl

    ARCH="$(uname -m)"
    case "$ARCH" in
        x86_64)  DL_ARCH="linux-amd64" ;;
        aarch64) DL_ARCH="linux-arm64" ;;
        *) echo "Неподдерживаемая архитектура: $ARCH"; exit 1 ;;
    esac

    TMP="$(mktemp -d)"
    ( cd "$TMP" && curl -JLO "https://dl.filippo.io/mkcert/latest?for=${DL_ARCH}" )
    sudo install "$TMP"/mkcert-v*-linux-* /usr/local/bin/mkcert
    rm -rf "$TMP"
else
    echo "    mkcert уже установлен: $(command -v mkcert)"
fi

echo "==> 2/5  Устанавливаем локальный CA в системный trust + браузеры (NSS)"
mkcert -install            # доверяет CA для curl, Chrome/Chromium, Firefox

echo "==> 3/5  Генерируем сертификат для: $HOSTS"
mkdir -p "$CERT_DIR"
( cd "$CERT_DIR" && mkcert $HOSTS )      # → localhost+2.pem + localhost+2-key.pem
chmod 600 "$CERT_DIR"/*-key.pem

echo "==> 4/5  Сертификаты в ${CERT_DIR}:"
ls -l "$CERT_DIR"

# Имя файла зависит от числа хостов (2 хоста → +1, 3 хоста → +2).
CERT_FILE="$(ls "$CERT_DIR"/localhost*.pem | grep -v -- '-key.pem' | head -1)"
KEY_FILE="$(ls "$CERT_DIR"/localhost*-key.pem | head -1)"

echo
echo "==> 5/5  Добавьте в .env (пути АБСОЛЮТНЫЕ — env() не раскрывает ~):"
echo
echo "REVERB_APP_ID=local"
echo "REVERB_APP_KEY=local"
echo "REVERB_APP_SECRET=local"
echo "REVERB_HOST=localhost"
echo "REVERB_PORT=8080"
echo "REVERB_SCHEME=https"
echo "REVERB_TLS_CERT=${CERT_FILE}"
echo "REVERB_TLS_KEY=${KEY_FILE}"
echo
echo "VITE_REVERB_APP_KEY=\"\${REVERB_APP_KEY}\""
echo "VITE_REVERB_HOST=localhost"
echo "VITE_REVERB_PORT=8080"
echo
echo "Затем применить:"
echo "  php artisan config:clear"
echo "  # перезапустить 'npm run dev', чтобы Vite перечитал VITE_REVERB_*"
echo "  php artisan reverb:start    # теперь сервит wss:8080"
echo
echo "Проверить, что браузер доверяет сертификату:"
echo "  откройте https://localhost:8080 — должно быть 'соединение защищено'."
echo "  Если браузер НЕ видит CA mkcert (Snap-Chromium и т.п.) — импортируйте"
echo "  корневой сертификат вручную: mkcert -CAROOT покажет папку с rootCA.pem."