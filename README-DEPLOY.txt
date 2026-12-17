SiMqa (ontrack) — архив для переноса и запуска
================================================

Дата сборки архива: 2026-12-17
Версия проекта:    master @ 26cdb9e (+ правка лендинга: 6-е направление
                   «Уровень безопасности (контроль обваловки рабочих зон)»
                   + фикс повторного деплоя, см. CHANGELOG ниже)

АРХИВ: ontrack-deploy-2026-12-17.tar.gz

------------------------------------------------------------------------
0. ЧТО ИЗМЕНИЛОСЬ С ПРЕДЫДУЩЕГО АРХИВА (2026-12-16)
------------------------------------------------------------------------
Исправлена проблема 502 Bad Gateway при ПОВТОРНЫХ деплоях/обновлениях
(первое развёртывание всегда проходило без проблем):

  1. nginx кэшировал IP контейнера app при старте. После пересоздания
     контейнера (docker compose up --force-recreate / деплой) app получал
     новый IP, nginx продолжал стучаться по старому => 502.
     ФИКС: deploy/nginx/default.conf — resolver 127.0.0.11 valid=10s
     + переменные в fastcgi_pass/proxy_pass. nginx теперь сам
     перерезолвляет имена app/supervisor каждые 10 секунд, рестарт не нужен.

  2. Устаревший packages.php в bind-mounted bootstrap/cache (провайдер
     удалённого пакета mailersend/laravel-driver «призраком» оставался
     в кэше, класса уже нет в vendor) крашил бутстрап Laravel => все
     artisan-команды падали => контейнер не поднимался => 502.
     ФИКС: deploy/docker-entrypoint.sh чистит bootstrap/cache и
     регенерирует package-манифест при каждом старте контейнера;
     deploy-astra.sh / deploy-vps.sh / update-offline.sh чистят кэш
     на хосте ДО пересоздания контейнеров (дублирующая защита).

  3. Битый nginx-конфиг мог уронить сайт целиком: force-recreate
     перечитывал конфиг, и ontrack-nginx уходил в crash-loop.
     ФИКС: nginx -t валидирует конфиг ДО пересоздания; при ошибке
     nginx НЕ пересоздаётся (старый продолжает работать со старым
     in-memory конфигом), остальные сервисы поднимаются.

  4. Короткое 502 в момент старта (entrypoint мигрирует БД до старта
     php-fpm) ошибочно считалось провалом. ФИКС: HTTP-проверка с retry
     до ~60 сек в конце деплоя.

  Обновлённые файлы: deploy/nginx/default.conf, deploy/docker-entrypoint.sh,
  deploy-astra.sh, deploy-vps.sh, install.sh, update-offline.sh (НОВЫЙ),
  README-DEPLOY.txt (этот файл), resources/views/landing.blade.php,
  resources/css/app.css, public/build/* (пересборка фронта).

------------------------------------------------------------------------
1. ЧТО ВНУТРИ АРХИВА
------------------------------------------------------------------------
Полный исходный код проекта ontrack (Laravel 10 + Livewire + Reverb),
готовый к развёртыванию. Включает:

  • исходники приложения          app/, resources/, routes/, database/...
  • собранный фронтенд            public/build/   (Vite, готов к раздаче nginx)
  • Dockerfile.astra              многоэтапная сборка образа на базе Astra Linux 1.8
  • docker-compose.astra.yml      стек app + nginx + postgres + redis + supervisor
  • install.sh                    скрипт автономной установки (метод 3.1 руководства)
  • update-offline.sh             (НОВЫЙ) обновление на сервере БЕЗ GitHub и интернета
  • deploy-astra.sh               деплой-скрипт сборки-на-целевом-сервере (через git)
  • deploy-vps.sh                 деплой-скрипт синхронизации VPS с GitHub
  • deploy/                       конфиги nginx, supervisor, docker-entrypoint.sh
  • .env.example                  шаблон конфигурации (единственный)
  • composer.json / composer.lock, package.json / package-lock.json
  • public/docs/                  руководства: admin-manual.pdf, user-manual.pdf,
                                  functional-description.pdf, инструкция импорта шаблона
  • README.md, deploy/README.md   документация проекта
  • .git/                         история репозитория (для обновлений и deploy-astra.sh)

ИСКЛЮЧЕНО из архива (регенерируется сборкой / это runtime-данные):
  • node_modules/   — ставится внутри образа (Dockerfile.astra, этап 1: npm ci)
  • vendor/         — ставится внутри образа (Dockerfile.astra, этап 2: composer install)
  • .env            — создаётся install.sh из .env.example
  • postgres-data/, storage/logs, storage/*.key  — runtime-данные БД и логов

------------------------------------------------------------------------
2. КАК ЗАПУСТИТЬ (по руководству администратора, раздел 3)
------------------------------------------------------------------------

Руководство описывает ДВА способа. Ниже — как применить каждый к этому архиву.

............................
2.1. Способ 3.1 — автономная установка (РЕКОМЕНДУЕТСЯ, Docker)
............................
Целевой сервер: Astra Linux SE 1.8 / РЕД ОС 8 + Docker + Docker Compose v2.
Для сборки образа на сервере нужен доступ к registry.astralinux.ru и интернет
(для composer install и npm ci). Для ПОЛНОСТЬЮ офлайн-поставки см. раздел 3 ниже.

  # 0. Установить Docker (если нет):
  sudo apt update && sudo apt install -y docker.io docker-compose-v2        # Astra
  # или:
  sudo dnf install -y docker-ce docker-compose-plugin && sudo systemctl enable --now docker  # РЕД ОС

  # 1. Распаковать архив на целевой сервер:
  mkdir -p /opt/simqa
  tar -xzf ontrack-deploy-2026-12-17.tar.gz -C /opt/simqa --strip-components=1
  cd /opt/simqa

  # 2. Запустить установщик (он соберёт/загрузит образ, создаст .env,
  #    сгенерирует APP_KEY и DB_PASSWORD, выставит права, поднимет стек):
  sudo ./install.sh

  # 3. Первичное сидирование справочников (однократно):
  sudo docker exec -it ontrack-app php artisan migrate --seed --force

  # 4. Открыть в браузере:  http://<IP-сервера>:8080

Что делает install.sh (подробно):
  • проверяет Docker и Compose v2;
  • загружает образ из ontrack-app-astra-1.0.tar (если есть — офлайн) ИЛИ
    собирает из Dockerfile.astra (docker build);
  • создаёт .env из .env.example;
  • генерирует случайный DB_PASSWORD (чтобы postgres и app совпадали) и
    стабильный APP_KEY (base64);
  • готовит postgres-data (chown 999:999), storage, bootstrap/cache;
  • docker compose -f docker-compose.astra.yml up -d.
Внутренний docker-entrypoint.sh контейнера app автоматически выполнит:
  migrate --force, storage:link, config:cache, route:cache, view:cache.

............................
2.2. ОБНОВЛЕНИЕ УЖЕ РАЗВЁРНУТОЙ СИСТЕМЫ БЕЗ GITHUB (локальный компьютер)
............................
Сценарий: GitHub недоступен или нежелателен (закрытый контур, смена зон,
диплинк-инфраструктура). Весь путь — локальный компьютер с интернетом
и Docker -> перенос архива -> целевой сервер. Пошагово:

  ЭТАП A — на локальном компьютере (нужен интернет + Docker):
  1. Распакуйте поставленный архив и перейдите в каталог:
       tar -xzf ontrack-deploy-2026-12-17.tar.gz && cd ontrack
     (архив содержит свежие исходники и все скрипты, но НЕ содержит
      docker-образа — образ собирается на вашем компьютере, шаг 2)
  2. Соберите образ (интернет нужен ТУТ и ТОЛЬКО тут: базовые образы
     из registry.astralinux.ru + npm ci + composer install):
       docker build -f Dockerfile.astra -t ontrack-app:astra-1.0 .
  3. Запечатайте образ в файл (docker save — интернета уже не требует):
       docker save -o ontrack-app-astra-1.0.tar ontrack-app:astra-1.0
     Получите ДВА файла для переноса:
       ontrack-deploy-2026-12-17.tar.gz   — исходники + конфиги + скрипты
       ontrack-app-astra-1.0.tar          — собранный образ (~700 МБ)

  ЭТАП B — перенос (флешка / внешний диск / SCP по локальной сети):
  Перенесите ОБА файла на целевой сервер, например:
       scp ontrack-deploy-2026-12-17.tar.gz ontrack-app-astra-1.0.tar \
           user@<server>:/tmp/
     (или через флешку, если контур полностью закрытый)

  ЭТАП C — на целевом сервере (интернет НЕ нужен):
  1. Распаковать ПОВЕРХ старой установки с заменой (файлы обновятся,
     .env / postgres-data / storage сохранятся — их в архиве нет):
       cd /opt/simqa
       tar -xzf /tmp/ontrack-deploy-2026-12-17.tar.gz --strip-components=1
  2. Запустить обновление (автоматически: docker load образа, чистка
     bootstrap/cache, nginx -t, force-recreate, HTTP-проверка с retry):
       sudo ./update-offline.sh
  3. Проверить:
       curl -sI http://127.0.0.1:8080/ | head -1      # 2xx/3xx/404, не 502
       docker exec ontrack-app grep -c MailerSend \
         bootstrap/cache/packages.php                  # 0

  ВАЖНО для update-offline.sh: образ должен лежать рядом с исходниками
  (ontrack-app-astra-1.0.tar в корне проекта) — тогда интернет не нужен
  ВООБЩЕ. Если tar с образом не положить, скрипт использует уже
  загруженный образ (docker load -i <tar> вручную) или соберёт на сервере
  (тогда нужен интернет на сервере).

  ВАЖНО про .env: архив его не содержит — при обновлении поверх старой
  установки ваш .env с паролем БД и APP_KEY остаётся на месте. Не удаляйте
  его: APP_KEY привязан к шифрованию, его смена инвалидирует сессии и
  зашифрованные данные.

............................
2.3. Способ 3.2 — установка из исходного кода (без Docker)
............................
Целевой сервер: Nginx + PHP 8.2 (php-fpm, php-cli + расширения pgsql, redis,
gd, zip, mbstring, xml, bcmath, curl, pcntl) + PostgreSQL/Postgres Pro + Redis
+ Supervisor. Нужен composer (для установки vendor) — см. шаг 0.

  # 0. На машине с интернетом (или на целевом, если есть доступ к packagist):
  cd /var/www/simqa     # куда распакован архив
  composer install --no-dev --prefer-dist --optimize-autoloader
  #   (vendor/ исключён из архива — ставится отдельно)

  # 1. Разместить файлы в /var/www/simqa и настроить .env:
  cp .env.example .env
  php artisan key:generate
  #   заполнить DB_*, REDIS_*, REVERB_* — см. раздел 4 руководства администратора

  # 2. Инициализация БД:
  php artisan migrate --seed --force

  # 3. Nginx vhost: root /var/www/simqa/public; проксировать /app на
  #    WebSocket Reverb (порт 8081).

  # 4. Фоновые службы через Supervisor + cron:
  #    php artisan queue:work, php artisan reverb:start, php artisan schedule:run

  # 5. Прогрев кэша:
  php artisan config:cache && php artisan route:cache && php artisan view:cache

------------------------------------------------------------------------
3. КАК СДЕЛАТЬ ПОЛНЫЙ ОФЛАЙН-ДИСТРИБУТИВ simqa-astra-1.0.tar.gz
   (с предсобранным образом, доступ в интернет на целевом сервере НЕ нужен)
------------------------------------------------------------------------
Этот архив (ontrack-deploy-*.tar.gz) собирает образ НА целевом сервере.
Для объектов КИИ / закрытого контура нужен дистрибутив с УЖЕ собранным образом.
Соберите его на ЛЮБОЙ машине, где есть Docker + доступ к registry.astralinux.ru
и интернету (для composer/npm), затем перенесите на целевой сервер.

  # на машине-сборщике (с Docker и интернетом):
  tar -xzf ontrack-deploy-2026-12-17.tar.gz -C /tmp/simqa-build --strip-components=1
  cd /tmp/simqa-build
  docker build -f Dockerfile.astra -t ontrack-app:astra-1.0 .
  docker save -o ontrack-app-astra-1.0.tar ontrack-app:astra-1.0

  # упаковать офлайн-дистрибутив (образ + конфиги + install.sh + update-offline.sh):
  tar -czf simqa-astra-1.0.tar.gz \
        ontrack-app-astra-1.0.tar \
        docker-compose.astra.yml Dockerfile.astra \
        deploy/ .env.example install.sh update-offline.sh README-DEPLOY.txt \
        public/docs/admin-manual.pdf

  # переносим simqa-astra-1.0.tar.gz на целевой (офлайн) сервер:
  mkdir -p /opt/simqa && tar -xzf simqa-astra-1.0.tar.gz -C /opt/simqa --strip-components=1
  cd /opt/simqa
  sudo ./install.sh              # увидит ontrack-app-astra-1.0.tar → сделает docker load
  sudo docker exec -it ontrack-app php artisan migrate --seed --force

Примечание: базовые образы (ubi18, ubi18-nginx, ubi18-postgresql, ubi18-redis)
тянутся из registry.astralinux.ru. Для ПОЛНОСТЬЮ автономного контура их также
следует docker pull + docker save и docker load на целевом сервере заранее.

------------------------------------------------------------------------
4. ДОКУМЕНТАЦИЯ
------------------------------------------------------------------------
  • public/docs/admin-manual.pdf        — Руководство администратора (установка,
                                          конфигурация .env, БД, Reverb, очередь,
                                          демо-режим). ОСНОВНОЙ документ по запуску.
  • public/docs/user-manual.pdf         — Руководство пользователя.
  • public/docs/functional-description.pdf — Функциональное описание.
  • README.md, deploy/README.md         — краткие инструкции и архитектура деплоя.

------------------------------------------------------------------------
5. ПРОВЕРКА АРХИВА (целостность)
------------------------------------------------------------------------
  tar -tzf ontrack-deploy-2026-12-17.tar.gz | head           # состав
  tar -tzf ontrack-deploy-2026-12-17.tar.gz | wc -l          # число записей
  test -f install.sh && test -x install.sh && echo OK        # установщик на месте
  # после распаковки на сервере:
  bash -n install.sh update-offline.sh                        # синтаксис обоих скриптов