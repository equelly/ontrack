#!/usr/bin/env bash
set -euo pipefail

DIST_NAME="simqa-astra-1.0"
DIST_DIR="./dist/$DIST_NAME"

echo "==> 1. Подготовка чистой папки дистрибутива $DIST_DIR..."
rm -rf "$DIST_DIR"
mkdir -p "$DIST_DIR/images" "$DIST_DIR/deploy"

echo "==> 2. Копирование конфигураций..."
cp docker-compose.astra.yml "$DIST_DIR/docker-compose.yml"
cp .env.example "$DIST_DIR/.env.example"
cp -r deploy/nginx "$DIST_DIR/deploy/"
cp -r deploy/supervisor "$DIST_DIR/deploy/"

# Убираем блок build: из docker-compose.yml дистрибутива, чтобы использовался готовый образ
sed -i '/build:/,+2d' "$DIST_DIR/docker-compose.yml"

echo "==> 3. Выгрузка всех образов Astra Linux в единый архив (займёт 1-2 минуты)..."
docker save \
  ontrack-app:astra-1.0 \
  registry.astralinux.ru/library/astra/ubi18-nginx:latest \
  registry.astralinux.ru/library/astra/ubi18-postgresql:latest \
  registry.astralinux.ru/library/astra/ubi18-redis:latest \
  | gzip > "$DIST_DIR/images/simqa-images.tar.gz"

echo "==> 4. Создание скрипта автономной установки install.sh..."
cat << 'INNER_EOF' > "$DIST_DIR/install.sh"
#!/usr/bin/env bash
set -euo pipefail

echo "==> [1/4] Загрузка Docker-образов SiMqa из офлайн-архива..."
docker load -i images/simqa-images.tar.gz

echo "==> [2/4] Подготовка конфигурационного файла .env..."
if [ ! -f .env ]; then
    cp .env.example .env
    echo "Создан файл .env из шаблона. При необходимости отредактируйте пароли и параметры."
fi

echo "==> [3/4] Подготовка каталогов и прав доступа для PostgreSQL..."
mkdir -p storage bootstrap/cache postgres-data
PG_UID=$(docker run --rm registry.astralinux.ru/library/astra/ubi18-postgresql:latest id -u 2>/dev/null || echo 101)
chown -R "$PG_UID:$PG_UID" postgres-data
chmod 700 postgres-data

echo "==> [4/4] Запуск сервисов SiMqa..."
docker compose up -d

if ! grep -q "^APP_KEY=base64:" .env; then
    sleep 3
    APP_KEY=$(docker exec ontrack-app php artisan key:generate --show)
    sed -i "s|^APP_KEY=.*|APP_KEY=$APP_KEY|" .env
    docker compose up -d --force-recreate app supervisor
    docker exec ontrack-app php artisan config:cache
fi

echo "==> Установка SiMqa завершена! Приложение доступно на http://localhost:8080"
INNER_EOF

chmod +x "$DIST_DIR/install.sh"

echo "==> 5. Упаковка итогового дистрибутива в .tar.gz..."
tar -czf "./dist/${DIST_NAME}.tar.gz" -C "./dist" "$DIST_NAME"
echo "[OK] Готово! Итоговый файл дистрибутива: ./dist/${DIST_NAME}.tar.gz"
du -h "./dist/${DIST_NAME}.tar.gz"
