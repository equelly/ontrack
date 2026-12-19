SiMqa (ontrack) — архив для переноса и запуска
================================================

Дата сборки архива: 2026-12-19 (лёгкий архив без git-истории; факт/сброс/расстояния)
Версия проекта:    master @ d628cd2 (= 597424e + влитые патчи 0037/0039/0040 —
                   коммиты 07190f5 «демо исправление трансляции»,
                   e545de9 «runtime-echo config», d628cd2 «исправил
                   README-DEPLOY») + патчи поверх: 0041 — факт/ожидание
                   демо + полный сброс demo:reset --fresh + обязательность
                   расстояний забой→отвал, 0042 — этот манифест

АРХИВ: ontrack-deploy-2026-12-19.tar.gz (лёгкий, ~26 МБ, без .git)

------------------------------------------------------------------------
0. ЧТО ИЗМЕНИЛОСЬ С ПРЕДЫДУЩЕЙ СБОРКИ (2026-12-19, база d628cd2 = 597424e + 0037/0039/0040)
------------------------------------------------------------------------
Три правки по итогам эксплуатации демо на VPS (патч 0041) и новый состав
архива (этот манифест, 0042).

1) «Забои: цель/факт» — факт (время погрузки) не выводился. Причина —
накопленные в БД старые/мусорные записи без полных таймстампов рейсов:
факт колонки считается как load_start→loaded_at последних 5 завершённых
рейсов забоя, а часть накопленных рейсов этих полей не имела. Решение —
новый флаг полного сброса:
    php artisan demo:reset --fresh
стирает ВСЁ (справочники, «лишнее» оборудование без расстояний,
пользователей, рейсы) и пересевает демо-мир с нуля (эквивалент
demo:prepare). После пересева факт выводится у всех забоёв
(контрольный прогон: 154 рейса, load_start/loaded_at у 153, цель/факт
300с/300с по всем четырём забоям). demo:reset без флага — прежний
быстрый сброс операционных данных между прогонами.

2) Колонка «Ожидание» в демо всегда была пустой: симулятор не ставил
wait_start при постановке самосвала в очередь на погрузку (в реале его
ставит машинист экскаватора). Исправлено; контрольный прогон — 9 рейсов
с ожиданием погрузки.

3) Расстояние «забой→отвал» — обязательное условие маршрута:
   • вкладка «Забои» панели диспетчера помечает красным бейджем
     «нет расстояний» забои без записей в miner_dump_distances;
   • demo:prepare и demo:reset --fresh предупреждают о них в консоли;
   • система распределения такие пары не использует (фильтр
     NO_DISTANCE_DATA в RouteAssignmentService; guard-тест
     RouteDistanceGuardTest: битый маршрут не выбирается даже с весом
     100000 против 1 у рабочего).

4) НОВЫЙ СОСТАВ АРХИВА — лёгкий, без git-истории: из 147 МБ удалено
121 МБ каталога .git (полная история — 322 коммита — остаётся на
GitHub) и dev-файлы: scripts/ (инструменты разработки), отладочные
check-blade-balance.php и test-db.php, .clineignore, .gitattributes.
Ни один из них не используется ни установщиком, ни рантаймом
(проверено: install.sh и update-offline.sh работают без git и scripts/).
Итог — ~26 МБ. Патчи 0037/0039/0040/0041/0042 остаются средством
синхронизации GitHub-репозитория с архивом.

Проверки сборки (597424e + все патчи): phpunit — 192 теста / 2679
assertions OK (guard-тесты расстояний включены); смок полного цикла
demo:reset --fresh + demo:run-shift --no-wait — смена завершена
(154 рейса, потери 522 мин), факт 300с/300с у всех забоёв, ожидание
у 9 рейсов, забоёв без расстояний — 0.

Размещение: github.com/equelly/ontrack (основной + история разработки);
зеркало на GitFlic (gitflic.ru) переносится по требованию Минцифры.

Поверх базы — ДВА патча: 0041 (факт/ожидание демо, полный сброс --fresh,
гвард расстояний) и 0042 (этот манифест). Примените их на GitHub по
порядку, чтобы репозиторий совпал с архивом. Патчи 0037/0039/0040 уже
влиты в master владельцем (коммиты 07190f5, e545de9, d628cd2).
1. ЧТО ВНУТРИ АРХИВА
------------------------------------------------------------------------
ЛЁГКИЙ рабочий архив (без git-истории). Полный исходный код ontrack
(Laravel 10 + Livewire + Reverb), готовый к развёртыванию. Включает:

  • исходники приложения          app/, resources/, routes/, database/...
  • собранный фронтенд            public/build/   (Vite, готов к раздаче nginx)
  • Dockerfile.astra               многоэтапная сборка образа на базе Astra Linux 1.8
  • docker-compose.astra.yml       стек app + nginx + postgres + redis + supervisor
  • install.sh                     скрипт автономной установки (метод 3.1 руководства)
  • update-offline.sh              обновление на сервере БЕЗ GitHub и интернета
  • deploy-astra.sh                деплой-скрипт сборки-на-целевом-сервере (через git)
  • deploy-vps.sh                  деплой-скрипт синхронизации VPS с GitHub
  • deploy/                        конфиги nginx, supervisor, docker-entrypoint.sh
  • .env.example                   шаблон конфигурации (единственный)
  • composer.json / composer.lock, package.json / package-lock.json
  • public/docs/                   руководства: admin-manual.pdf, user-manual.pdf,
                                   functional-description.pdf, инструкция импорта
  • README.md, deploy/README.md    документация проекта
  • tests/ + phpunit.xml           192 тестов (в т.ч. guard-тесты инцидентов)

ИСКЛЮЧЕНО из архива:
  • .git/                          git-история (121 МБ) — остаётся на GitHub;
                                   архиву git не нужен: install.sh и
                                   update-offline.sh работают без него
  • scripts/                       инструменты разработки (анализаторы blade,
                                   сплиттеры панелей, генераторы иконок/PDF)
  • check-blade-balance.php, test-db.php, .clineignore, .gitattributes
                                   отладочные скрипты и IDE-мусор
  • node_modules/                  ставится внутри образа (Dockerfile.astra, npm ci)
  • vendor/                        ставится внутри образа (composer install)
  • .env                           создаётся install.sh из .env.example
  • postgres-data/, storage/logs, storage/*.key
                                   runtime-данные БД и логи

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
  tar -xzf ontrack-deploy-2026-12-19.tar.gz -C /opt/simqa --strip-components=1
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
       tar -xzf ontrack-deploy-2026-12-19.tar.gz && cd ontrack
     (архив содержит свежие исходники и все скрипты, но НЕ содержит
      docker-образа — образ собирается на вашем компьютере, шаг 2)
  2. Соберите образ (интернет нужен ТУТ и ТОЛЬКО тут: базовые образы
     из registry.astralinux.ru + npm ci + composer install):
       docker build -f Dockerfile.astra -t ontrack-app:astra-1.0 .
  3. Запечатайте образ в файл (docker save — интернета уже не требует):
       docker save -o ontrack-app-astra-1.0.tar ontrack-app:astra-1.0
     Получите ДВА файла для переноса:
       ontrack-deploy-2026-12-19.tar.gz   — исходники + конфиги + скрипты
       ontrack-app-astra-1.0.tar          — собранный образ (~700 МБ)

  ЭТАП B — перенос (флешка / внешний диск / SCP по локальной сети):
  Перенесите ОБА файла на целевой сервер, например:
       scp ontrack-deploy-2026-12-19.tar.gz ontrack-app-astra-1.0.tar \
           user@<server>:/tmp/
     (или через флешку, если контур полностью закрытый)

  ЭТАП C — на целевом сервере (интернет НЕ нужен):
  1. Распаковать ПОВЕРХ старой установки с заменой (файлы обновятся,
     .env / postgres-data / storage сохранятся — их в архиве нет):
       cd /opt/simqa
       tar -xzf /tmp/ontrack-deploy-2026-12-19.tar.gz --strip-components=1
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
  tar -xzf ontrack-deploy-2026-12-19.tar.gz -C /tmp/simqa-build --strip-components=1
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
  tar -tzf ontrack-deploy-2026-12-19.tar.gz | head           # состав
  tar -tzf ontrack-deploy-2026-12-19.tar.gz | wc -l          # число записей
  test -f install.sh && test -x install.sh && echo OK        # установщик на месте
  # после распаковки на сервере:
  bash -n install.sh update-offline.sh                        # синтаксис обоих скриптов
  test ! -d .git && echo OK                                 # лёгкий архив: без git-истории
  test ! -d scripts && echo OK                              # dev-инструменты исключены