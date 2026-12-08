FROM node:20-alpine AS frontend
WORKDIR /app
COPY package*.json ./
RUN npm ci
COPY . .
RUN npm run build

FROM php:8.3-fpm-alpine

# Системные пакеты
# ВАЖНО: каждый пакет — отдельная строка с обратным слэшем продолжения.
# Раньше после `curl` (без \) шли две «висящие» строки `linux-headers \` и
# `nginx \` — Docker трактовал их как неизвестную директиву LINUX-HEADERS и
# сборка образа падала с ошибкой парсинга. Дублирующий `nginx` убран.
RUN apk add --no-cache \
    nginx \
    supervisor \
    postgresql-client \
    postgresql-dev \
    $PHPIZE_DEPS \
    libpng-dev \
    libzip-dev \
    oniguruma-dev \
    libxml2-dev \
    librdkafka-dev \
    bash \
    git \
    curl \
    linux-headers

# PHP расширения (ИСПРАВЛЕНО: добавлено корректное расширение redis через pecl)
RUN docker-php-ext-install \
    pdo_pgsql \
    gd \
    zip \
    mbstring \
    xml \
    bcmath \
    pcntl \
    opcache \
&& pecl install redis \
&& docker-php-ext-enable redis

# Composer
COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

# Код приложения
WORKDIR /var/www/html
COPY . /var/www/html
COPY --from=frontend /app/public/build /var/www/html/public/build

# Права (ИСПРАВЛЕНО: даем права и пользователю root, так как supervisor в докере работает от root)
RUN chown -R www-data:www-data /var/www/html \
    && chmod -R 775 /var/www/html/storage \
    && chmod -R 775 /var/www/html/bootstrap/cache \
    && mkdir -p /var/log/supervisor # Создаем директорию для логов самого супервизора

# Composer install (без dev для прода)
# ВАЖНО: запускаем от имени www-data или используем флаг --allow-plugins
RUN composer install --no-interaction --no-dev --optimize-autoloader

# Конфиг supervisor
COPY deploy/supervisor/supervisord.conf /etc/supervisor/supervisord.conf
COPY deploy/supervisor/laravel-worker.conf /etc/supervisor/conf.d/laravel-worker.conf
COPY deploy/supervisor/laravel-reverb.conf /etc/supervisor/conf.d/laravel-reverb.conf
COPY deploy/supervisor/laravel-scheduler.conf /etc/supervisor/conf.d/laravel-scheduler.conf

# Entrypoint — автоматическая инициализация при старте контейнера:
# .env/APP_KEY, права storage, ожидание БД, migrate, storage:link,
# config/route/view:cache. Делает `git pull && docker compose up -d`
# беспроблемным — без ручных artisan-команд после каждого деплоя.
COPY deploy/docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN chmod +x /usr/local/bin/docker-entrypoint.sh

EXPOSE 9000 8081

ENTRYPOINT ["docker-entrypoint.sh"]
CMD ["php-fpm"]