SiMqa (ontrack) — архив для переноса и запуска
================================================

Дата сборки архива: 2026-12-19 (ревизия realtime: runtime-конфиг Echo)
Версия проекта:    master @ 597424e (+ патчи поверх: 0037 — события live-
                   обновлений через ShouldBroadcastNow + poll-fallback
                   демо-прогона, 0039 — runtime-конфиг Reverb для браузера
                   + пересборка бандла, 0040 — этот манифест)

АРХИВ: ontrack-deploy-2026-12-18.tar.gz

------------------------------------------------------------------------
0. ЧТО ИЗМЕНИЛОСЬ С ПРЕДЫДУЩЕЙ СБОРКИ (2026-12-18, база 15ec6f5 + 0034/0035)
------------------------------------------------------------------------
Патчи 0034/0035 влиты в master (597424e «исправил печатки»); манифест
пересобран. Главное в этой ревизии — диагностика и исправление дефекта
live-обновлений панелей, проявлявшегося в демонстрации: «запустить
демо-смену» отрабатывает, тики пишутся в БД, но панели не обновляются
(таймер 0 мин, самосвалы «в отстое»), живая картина появляется только
после ручного «обновить»/«планировать смену». Дефект двусоставный.

ЧАСТЬ 1 — браузер (главная: объясняет «на VPS не работает, локально
работает»). Production-бандл в репозитории собирали без VITE_REVERB_*
переменных: import.meta.env запёкся пустым объектом, защитная проверка
ключа не проходила, и Echo (WebSocket-клиент) вообще не создавался —
все подписки панелей на события не регистрировались. Локально среда
разработки отдаёт скрипты через Vite, который берёт переменные из .env
на лету, поэтому локально realtime работал. Диагностика в консоли
браузера (F12): предупреждение «Ключ Reverb не задан» и отсутствие
строки «Echo + Reverb инициализирован».

Исправление (0039):
  • window.REVERB_CONFIG рендерится сервером в layout из .env на каждый
    ответ (ключ REVERB_APP_KEY + VITE_REVERB_HOST/PORT/SCHEME);
  • bootstrap.js берёт конфиг из window.REVERB_CONFIG, fallback —
    import.meta.env (npm run dev) и host/протокол текущей страницы
    (на VPS — домен, на https — wss). Один бандл работает и локально,
    и на VPS, пересборка ассетов на VPS не нужна;
  • бандл пересобран нейтрально (не содержит значений среды сборки);
  • guard-тест EchoRuntimeConfigTest: layout инжектит конфиг, bootstrap
    имеет fallback на host страницы, СОБРАННЫЙ бандл содержит runtime-
    путь (защита от регрессии «поправили исходники — забыли npm run
    build» — именно так бандл остался сломанным).

ЧАСТЬ 2 — сервер. События-обновляторы панелей вещали через очередь
(ShouldBroadcast), а задания BroadcastEvent обрабатываются только
запущенным queue:work — воркер в среде не гарантирован (в Docker он
есть — сервис supervisor; вне Docker при QUEUE_CONNECTION != sync
события молчали бы). Исправление (0037):
  • шесть событий переведены на ShouldBroadcastNow (синхронно, без
    зависимости от воркера): DispatcherNotification ('.truck-updated' —
    все 4 панели, каждый тик прогона), ShiftReset, ZoneChanged,
    MinerProductivityUpdated, ZoneFillWarning, BermProgress. Вызовы
    notifyDispatcher() обёрнуты в try/catch — недоступный Reverb не
    ломает смену статуса;
  • fallback в демо-блоке диспетчера: пока идёт прогон, панель каждые
    5с опрашивает сервер обычным HTTP (wire:poll, тот же onRefreshData,
    что у Echo-события) — таймер и данные живы даже при полностью
    недоступном Reverb; по завершении прогона опрос останавливается сам;
  • guard-тест RealtimeBroadcastEventsTest: события live-обновлений
    обязаны быть ShouldBroadcastNow, broadcastAs DispatcherNotification
    — строго 'truck-updated' (контракт фронта).

Проверки сборки (597424e + 0037 + 0039 + 0040): phpunit — 174 теста /
2673 assertions OK (оба guard-теста включены); смок demo:reset +
demo:run-shift --no-wait — смена завершена, вещания идут (990
truck-updated и др. в логе); npm run build без .env — бандл нейтральный
(не содержит значений среды сборки); контрольная распаковка + bash -n
(раздел 5) — OK.

Примечание для VPS-развёртывания (docker-compose + deploy/nginx):
nginx уже проксирует WebSocket (location /app → supervisor:8081,
Upgrade-заголовки на месте). В .env на VPS достаточно REVERB_APP_KEY —
тот же ключ сервер отдаёт браузеру через window.REVERB_CONFIG;
VITE_REVERB_HOST/PORT/SCHEME можно не задавать — host, протокол и порт
берутся из адреса страницы. Пересборка ассетов на VPS НЕ нужна — бандл
в архиве уже исправлен. Диагностика realtime: F12 → Console, строка
«Echo + Reverb инициализирован (wss://домен:443)» означает живую
подписку; её отсутствие — WebSocket не подключился.

Размещение: github.com/equelly/ontrack (основной); зеркало на GitFlic
(gitflic.ru) переносится по требованию Минцифры — адрес будет добавлен
в следующую ревизию манифеста.

Состав архива: полная история git (322 коммита, каталог .git ~120 МБ)
включена сознательно — она подтверждает авторство и непрерывность
разработки продукта с января 2026; рабочий код — 21 МБ в сжатом виде.
Каталог .git нужен регламенту (раздел 1) для деплой-скриптов и обновлений.

Поверх базы — три патча: 0037 (события + poll-fallback), 0039 (runtime-
конфиг Echo + пересобранный бандл), 0040 (этот манифест). Примените их
на GitHub, чтобы репозиторий совпал с архивом бит-в-бит.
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
  tar -xzf ontrack-deploy-2026-12-18.tar.gz -C /opt/simqa --strip-components=1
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
       tar -xzf ontrack-deploy-2026-12-18.tar.gz && cd ontrack
     (архив содержит свежие исходники и все скрипты, но НЕ содержит
      docker-образа — образ собирается на вашем компьютере, шаг 2)
  2. Соберите образ (интернет нужен ТУТ и ТОЛЬКО тут: базовые образы
     из registry.astralinux.ru + npm ci + composer install):
       docker build -f Dockerfile.astra -t ontrack-app:astra-1.0 .
  3. Запечатайте образ в файл (docker save — интернета уже не требует):
       docker save -o ontrack-app-astra-1.0.tar ontrack-app:astra-1.0
     Получите ДВА файла для переноса:
       ontrack-deploy-2026-12-18.tar.gz   — исходники + конфиги + скрипты
       ontrack-app-astra-1.0.tar          — собранный образ (~700 МБ)

  ЭТАП B — перенос (флешка / внешний диск / SCP по локальной сети):
  Перенесите ОБА файла на целевой сервер, например:
       scp ontrack-deploy-2026-12-18.tar.gz ontrack-app-astra-1.0.tar \
           user@<server>:/tmp/
     (или через флешку, если контур полностью закрытый)

  ЭТАП C — на целевом сервере (интернет НЕ нужен):
  1. Распаковать ПОВЕРХ старой установки с заменой (файлы обновятся,
     .env / postgres-data / storage сохранятся — их в архиве нет):
       cd /opt/simqa
       tar -xzf /tmp/ontrack-deploy-2026-12-18.tar.gz --strip-components=1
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
  tar -xzf ontrack-deploy-2026-12-18.tar.gz -C /tmp/simqa-build --strip-components=1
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
  tar -tzf ontrack-deploy-2026-12-18.tar.gz | head           # состав
  tar -tzf ontrack-deploy-2026-12-18.tar.gz | wc -l          # число записей
  test -f install.sh && test -x install.sh && echo OK        # установщик на месте
  # после распаковки на сервере:
  bash -n install.sh update-offline.sh                        # синтаксис обоих скриптов