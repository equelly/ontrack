# Ontrack

Система диспетчеризации карьерного автотранспорта: панель диспетчера, панели водителя и
экскаваторщика, real-time обновления (Reverb WebSocket), офлайн-режим для планшетов в карьере,
фоновые задачи и AI-анализ автопарка через очереди Redis.

**Стек:** Laravel 10 (PHP 8.1+) · Livewire · PostgreSQL 16 · Redis 7 (кэш/очередь/сессии) ·
Reverb (WebSocket) · Vite + Tailwind. Всё упаковано в Docker Compose — на VPS нужен только
Docker и git.

Подробный гайд по настройке карьерной среды (Redis, Reverb, supervisor без Docker,
мониторинг, офлайн-режим): [`deploy/README.md`](deploy/README.md).

---

## Архитектура деплоя

| Сервис | Что делает | Порт (на хосте) |
|---|---|---|
| `app` | PHP-FPM + Laravel (код **из Docker-образа**) | 9000 — только внутри сети |
| `nginx` | reverse proxy, статика `public/` с диска VPS | `127.0.0.1:8080` |
| `supervisor` | queue workers + Reverb + scheduler | `127.0.0.1:8081` (WebSocket) |
| `postgres` | БД | изолирован внутри сети |
| `redis` | кэш, очередь, сессии | изолирован внутри сети |

> ⚠️ **Главное правило:** PHP-код работает **из образа** (`Dockerfile: COPY .` +
> `composer install`), а не из каталога на VPS. Поэтому `git pull` без пересборки образа
> (`docker compose up -d --build`) не обновляет приложение — контейнеры продолжают работать
> на старом коде. Каталог на диске важен для `docker-compose.yml`, `deploy/*` и статики `public/`.
>
> В `app` задана переменная `ARTISAN_PHP=/usr/local/bin/php` — через неё UI-кнопки
> (например «Запустить демо-смену») запускают artisan-команды корректным CLI-бинарником
> (под php-fpm `PHP_BINARY` указывает на FPM, а не на CLI).
>
> Второй подводный камень — `public/build`: nginx раздаёт его с диска, а HTML ссылается
> на сборку из образа, и хэши не совпадают. `deploy-vps.sh` копирует свежую сборку из
> контейнера на диск автоматически (шаг «Синхронизация public/build»).

---

## Первый деплой на VPS (одноразово)

```bash
git clone https://github.com/equelly/ontrack.git && cd ontrack

cp .env.example .env
# стабильный APP_KEY сразу в host .env — переживает пересборки. Если оставить пустым,
# entrypoint будет генерировать новый ключ при каждом recreate → разлогин всех после деплоя.
sed -i "s|^APP_KEY=.*|APP_KEY=base64:$(openssl rand -base64 32)|" .env
nano .env        # заполнить DB_PASSWORD; REVERB_APP_ID/KEY/SECRET — любые свои значения

docker compose up -d --build

# стили: nginx раздаёт public/ с диска — копируем сборку из образа:
docker compose exec -T app tar -C public -cf - build | tar -C public -xf -

# сидирование БД — ОДИН раз на свежем стенде:
docker compose exec app php artisan db:seed --force
```

Что происходит при старте контейнеров (`deploy/docker-entrypoint.sh`, автоматически):
права на `storage/`, ожидание PostgreSQL, `migrate --force`, `storage:link`,
кэширование config/route/view. Вручную ничего запускать не нужно.

Приложение: `http://<vps>:8080` (nginx слушает на `127.0.0.1:8080` — при публикации в
интернет проксируйте внешним nginx/caddy с TLS).

## Обновление (регулярный деплой)

```bash
bash deploy-vps.sh
```

Скрипт сам: сделает `git fetch` и покажет расхождение с GitHub → забэкапит локальные правки
и untracked-файлы в `~/ontrack-deploy-backups/` → принудительно поставит рабочую копию на
`origin/master` (`.env` и данные в `storage/` не трогаются) → **пересоберёт образ** и
пересоздаст `app` + `supervisor` → скопирует свежую сборку фронта из образа на диск для
nginx → прогонит миграции и кэши → перезапустит nginx/supervisor → проверит, что фикс
попал в работающий контейнер и nginx отдаёт стили (HTTP 200). Скрипт сам защищается
от перезаписи: он лежит в репо, и шаг синхронизации перезаписывает его прямо посреди
выполнения — поэтому скрипт автоматически перезапускается из своей копии в `/tmp`.

Флаги: `--dir <путь>` — каталог проекта; `--no-cache` — сборка образа с нуля;
`--prune` — дополнительно убрать untracked-файлы (`git clean -fd`, `.env` не трогается).

Минимальный вариант без скрипта:

```bash
git pull                      # или: git checkout -f -B master origin/master
docker compose up -d --build app supervisor   # ключевой шаг — пересборка образа!
docker compose exec -T app tar -C public -cf - build | tar -C public -xf -   # стили для nginx
docker compose exec -T app php artisan migrate --force
docker compose restart nginx supervisor
```

## Проверка после деплоя

```bash
docker compose ps                                     # все сервисы Up
docker compose exec app php artisan health:check      # ✅ Ошибок нет
docker compose exec app printenv ARTISAN_PHP          # /usr/local/bin/php

# стили (deploy-vps.sh проверяет это сам) — должно быть 200:
curl -s -o /dev/null -w '%{http_code}\n' \
  "http://127.0.0.1:8080/$(grep -o 'assets/[^"]*\.css' public/build/manifest.json | head -1)"

# UI-кнопка «Запустить демо-смену», затем логи прогона:
docker compose exec app tail -n 30 storage/logs/demo-run-shift.log
```

## Типичные проблемы

| Симптом | Причина | Решение |
|---|---|---|
| `git pull`: «local changes would be overwritten» / «divergent branches» | На VPS правили отслеживаемые файлы или коммитили напрямую на сервере | `bash deploy-vps.sh` (бэкапит правки и синхронизирует), либо руками `git checkout -f -B master origin/master` |
| Правки в репо есть, на VPS приложение старое | Образ не пересобран — `git pull` сам по себе код не обновляет | `docker compose up -d --build app supervisor` |
| `docker: 'compose' is not a docker command` | Установлен только Compose v1 | `apt install docker-compose-plugin` или используйте `docker-compose ...` |
| `port is already allocated` (8080/8081) | Остались старые контейнеры от другого запуска | `docker ps -a \| grep laravel-` → `docker rm -f <id>` |
| Кнопки UI не запускают команды | Контейнер `app` пересоздан из старого `docker-compose.yml` (нет `ARTISAN_PHP`) | Обновить рабочую копию и пересоздать: `docker compose up -d --build --force-recreate app` |
| После деплоя страницы «без стилей» (голый HTML) | nginx раздаёт `public/build` с диска, а HTML ссылается на сборку из образа — хэши не совпадают | `deploy-vps.sh` делает это сам; вручную: `docker compose exec -T app tar -C public -cf - build \| tar -C public -xf -` |

---

Разработка: правки — только через GitHub (`git push origin master`), деплой на VPS —
`bash deploy-vps.sh`. Правки «прямо на сервере» (включая правки самого `deploy-vps.sh`)
скрипт забэкапит в `~/ontrack-deploy-backups/` и перезапишет версиями из репозитория —
поэтому скрипт обновляется тоже только через репо. Если пришлось править на сервере —
перенесите правки в репо и запустите скрипт снова.
