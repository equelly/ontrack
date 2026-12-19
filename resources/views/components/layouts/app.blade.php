@props(['title' => 'SiMqa'])

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>{{ $title }}</title>

    <!-- CSRF-токен для Livewire и fetch -->
    <meta name="csrf-token" content="{{ csrf_token() }}">

    {{-- ============================================================= --}}
    {{-- PWA (Progressive Web App) — SiMqa                            --}}
    {{-- Превращает веб-приложение в устанавливаемое на рабочий стол --}}
    {{-- со standalone-режимом (без рамки браузера)                  --}}
    {{-- ============================================================= --}}

    {{-- Манифест — название, иконки, цвета, display: standalone --}}
    <link rel="manifest" href="/manifest.webmanifest">

    {{-- Цвет темы — slate-800 (#1e293b), индустриальный тёмно-серый --}}
    <meta name="theme-color" content="#1e293b">
    <meta name="msapplication-TileColor" content="#1e293b">

    {{-- iOS Safari — standalone mode + цвет status bar --}}
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="SiMqa">

    {{-- Иконки для iOS (apple-touch-icon) и старых favicon --}}
    {{-- ?v=3 — cache-busting: браузеры кэшируют favicon агрессивно.
        При следующей замене иконок поднять до ?v=4 --}}
    <link rel="apple-touch-icon" sizes="180x180" href="/icons/apple-touch-icon.png?v=3">
    <link rel="icon" type="image/png" sizes="192x192" href="/icons/icon-192.png?v=3">
    <link rel="icon" type="image/png" sizes="512x512" href="/icons/icon-512.png?v=3">
    <link rel="icon" type="image/svg+xml" href="/icons/icon.svg?v=3">
    <link rel="shortcut icon" href="/favicon.ico?v=3">
    <link rel="mask-icon" href="/icons/icon.svg?v=3" color="#1e293b">

    {{-- Безопасные отступы для устройств с вырезами/челками (notch) --}}
    {{-- standalone-режим использует весь экран, нужно учесть safe-area --}}
    {{-- Фиксация цифр: .tnum — табличные цифры (постоянная ширина символов),
        чтобы переход 9→10 / 99→100 не сдвигал соседние элементы (KPI, статусы, бейджи). --}}
    <style>
        html, body {
            --safe-area-inset-top: env(safe-area-inset-top, 0px);
            --safe-area-inset-bottom: env(safe-area-inset-bottom, 0px);
            padding-top: var(--safe-area-inset-top);
            padding-bottom: var(--safe-area-inset-bottom);
        }
        .tnum {
            font-variant-numeric: tabular-nums;
            font-feature-settings: "tnum" 1;
        }
    </style>

    {{-- Подключение Service Worker (только в production; dev-режим с ?sw=1) --}}
    <script src="{{ asset('js/pwa-register.js') }}" defer></script>

    <!-- Стили (локально — закрытый контур / Минцифры) -->
    <link rel="stylesheet" href="{{ asset('plugins/fontawesome-free/css/all.min.css') }}">
    <link rel="stylesheet" href="{{ asset('fonts/roboto/roboto.css') }}">
    {{-- Runtime-конфиг Reverb для браузера: рендерится из .env сервера на
         каждый ответ, а НЕ запекается в бандл при сборке. Фикс инцидента
         2026-12-19: бандл собирали без VITE_REVERB_APP_KEY → Echo не
         создавался → на VPS панели не получали live-обновления (локально
         работало через npm run dev, где env берётся на лету). Имена
         переменных — те же VITE_*, что документированы в .env.example и
         deploy/README.md. Пустые значения → bootstrap.js берёт fallback:
         host/протокол текущей страницы (на VPS — домен, wss на https). --}}
    @php
        $reverbRuntime = [
            'key'    => (string) config('broadcasting.connections.reverb.key'),
            'host'   => (string) env('VITE_REVERB_HOST', ''),
            'port'   => (int) env('VITE_REVERB_PORT', 0) ?: null,
            'scheme' => (string) env('VITE_REVERB_SCHEME', ''),
        ];
    @endphp
    <script>window.REVERB_CONFIG = @js($reverbRuntime);</script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])

    {{-- Chart.js v4.4.0 для графиков в Аналитике (локально, plugins/chart.js; подключаем в layout, чтобы не реинжектить при Livewire-обновлениях) --}}
    <script src="{{ asset('plugins/chart.js/chart.umd.min.js') }}"></script>

    {{-- Livewire Styles в HEAD --}}
    @livewireStyles
</head>
<body class="font-roboto">
    {{-- Глобальный контейнер для toast-уведомлений --}}
    <div id="global-toast-container" class="fixed top-4 right-4 p-4 z-[100000] flex flex-col items-end gap-2 pointer-events-none"></div>

    {{-- Офлайн-индикатор (показывается когда нет связи с сервером) --}}
    {{-- Использует события window.online/offline + Livewire:disconnect/connect --}}
    {{-- Логика вынесена в Alpine.data('offlineIndicator', ...) в нижнем блоке --}}
    <div x-data="offlineIndicator"
         x-show="show"
         x-cloak
         x-transition
         class="fixed top-0 left-0 right-0 z-[100001] bg-red-600 text-white text-center py-2 text-sm font-semibold shadow-lg">
        <div class="flex items-center justify-center gap-2">
            <i class="fas fa-wifi text-lg animate-pulse"></i>
            <span>Нет связи с сервером. Ждём восстановления Wi-Fi...</span>
            <span x-text="lastSeen ? '(посл. онлайн: ' + lastSeen.toLocaleTimeString() + ')' : ''"></span>
            <span x-show="pendingCount > 0"
                  x-text="'• В очереди: ' + pendingCount + ' действ.'"
                  class="ml-2 px-2 py-0.5 bg-white/20 rounded"></span>
        </div>
    </div>

    {{-- Индикатор очереди офлайн-действий (показывается когда есть pending actions) --}}
    <div x-data="offlineQueueIndicator"
         x-show="count > 0"
         x-cloak
         x-transition
         class="fixed bottom-4 right-4 z-[100000] bg-blue-600 text-white px-4 py-2 rounded-lg shadow-lg flex items-center gap-2 cursor-pointer hover:bg-blue-700"
         @click="flush()"
         title="Клик — отправить сейчас">
        <i class="fas fa-cloud-upload-alt text-lg" :class="flushing ? 'animate-pulse' : ''"></i>
        <span x-text="flushing ? 'Отправляем...' : ('В очереди: ' + count)"></span>
    </div>

    {{-- Модалка входа при истечении сессии (419 Page Expired) --}}
    @include('includes.session-guard-modal')

    {{ $slot }}

    <script>
        document.addEventListener('livewire:init', () => {
            // === Сетевой статус: обрыв/восстановление связи ===
            // Оборудование остаётся «в системе» при обрыве: статусы/рейсы/паузы
            // живут на сервере, а не в браузере — водителю/оператору индикация.
            // Повторный клик после реконнекта безопасен: серверная смена
            // статуса идемпотентна (TruckStatusService/MinerStatusService).

            // === Офлайн-очередь действий ===
            // В очередь попадает только действие, меняющее состояние системы
            // (установка статуса), с фиксацией времени клика. Открытие модалок —
            // локальный UI: сервера не требует и в очередь не идёт.
            window.OfflineActionQueue = {
                key: 'lavue:offq:v1',

                // «Бизнес-время» сейчас: на страницах с сим-часами
                // (#demo-sim-clock) — simNow (как таймеры), иначе реальное.
                // Это время фиксируется в очереди и станет started_at паузы.
                now() {
                    const el = document.getElementById('demo-sim-clock');
                    if (el && el.dataset.simClock) {
                        try {
                            const c = JSON.parse(el.dataset.simClock);
                            if (c && c.run_started_at && c.shift_start && c.shift_end) {
                                const sStart = new Date(c.shift_start).getTime();
                                const sEnd = new Date(c.shift_end).getTime();
                                let s = sStart + (Date.now() - new Date(c.run_started_at).getTime()) * (c.compression || 60);
                                s = Math.max(sStart, Math.min(s, sEnd));
                                return new Date(s).toISOString();
                            }
                        } catch (e) { /* fallback на реальное время */ }
                    }
                    return new Date().toISOString();
                },

                items() {
                    try { return JSON.parse(localStorage.getItem(this.key) || '[]'); }
                    catch (e) { return []; }
                },
                save(items) { localStorage.setItem(this.key, JSON.stringify(items)); },

                enqueue(item) {
                    // item: {component, method, args, label}
                    item.id = 'offq-' + Date.now() + '-' + Math.random().toString(36).slice(2, 8);
                    item.created_at = new Date().toISOString();
                    const items = this.items();
                    items.push(item);
                    this.save(items);
                    Livewire.dispatch('notify', {
                        type: 'info',
                        message: 'Нет связи: «' + item.label + '» — в очередь. Применится при восстановлении связи (' + items.length + ' в очереди).',
                    });
                },

                async flush() {
                    if (!navigator.onLine) return;
                    const items = this.items();
                    if (!items.length) return;
                    const remaining = [];
                    for (const item of items) {
                        const comp = Livewire.all().find(c => c.name === item.component);
                        if (!comp) { remaining.push(item); continue; } // панель не открыта — ждём
                        try {
                            await comp.call(item.method, ...item.args);
                            Livewire.dispatch('notify', {
                                type: 'success',
                                message: 'Из офлайн-очереди применено: «' + item.label + '».',
                            });
                        } catch (e) {
                            // Сеть снова отвалилась — оставим до следующего online
                            remaining.push(item);
                        }
                    }
                    this.save(remaining);
                },
            };

            // Остались действия с прошлой сессии (страницу открыли уже онлайн)?
            setTimeout(() => { if (navigator.onLine) window.OfflineActionQueue.flush(); }, 1500);

            window.addEventListener('offline', () => {
                Livewire.dispatch('notify', {
                    type: 'info',
                    message: 'Нет связи с сервером. Оборудование продолжает работать — статусы сохраняются на сервере.',
                });
            });
            window.addEventListener('online', () => {
                Livewire.dispatch('notify', {
                    type: 'success',
                    message: 'Связь восстановлена — данные обновляются.',
                });
                // Replay офлайн-очереди: статусы, назначенные без связи,
                // применяются с фиксацией времени клика
                window.OfflineActionQueue.flush();
                // Пропущенные realtime-события Echo не ретранслируются —
                // тянем свежие данные сами (слушатель есть у панели диспетчера).
                Livewire.dispatch('refresh-dispatcher-data');
            });

            Livewire.on('notify', (data) => {
                const event = Array.isArray(data) ? data[0] : data;
                if (!event || !event.message) return;

                // Сначала пробуем локальный контейнер компонента, потом глобальный
                let container = document.getElementById('excavator-toast-container');
                if (!container) container = document.getElementById('driver-toast-container');
                if (!container) container = document.getElementById('global-toast-container');
                if (!container) return;

                const toast = document.createElement('div');

                const bgClass = event.type === 'success' ? 'bg-emerald-500' :
                               event.type === 'error'   ? 'bg-red-600'     :
                               event.type === 'warning' ? 'bg-amber-500'   :
                               'bg-blue-500';

                const icon = event.type === 'success' ? 'fa-check-circle'       :
                             event.type === 'error'   ? 'fa-exclamation-circle' :
                             event.type === 'warning' ? 'fa-exclamation-triangle' :
                             'fa-info-circle';

                // PERSISTENT: для error/warning — НЕ исчезает автоматически.
                // Только ручное закрытие по кнопке ×.
                // Эти типы = критические алерты (зона переполнена, поломка, etc.)
                // — пользователь должен явно закрыть или подтвердить.
                // Для info/success — авто-закрытие через 5 секунд (мягкие уведомления).
                const isSticky = event.type === 'error' || event.type === 'warning';

                // Если sticky — добавляем тонкую полоску-индикатор слева, чтобы
                // визуально отличать от исчезающих toast'ов
                toast.className = `${bgClass} text-white px-4 py-3 rounded-md shadow-lg flex items-center gap-2 text-sm ${isSticky ? 'max-w-md border-l-4 border-white/30' : 'max-w-xs'} pointer-events-auto`;
                toast.style.opacity = '0';
                toast.style.transform = 'translateX(100%)';
                toast.style.transition = 'opacity 0.3s, transform 0.3s';

                // Кнопка закрытия с разными стилями для sticky vs обычных
                const closeBtnHtml = isSticky
                    ? `<button onclick="this.parentElement.remove()" class="ml-2 px-2 py-0.5 text-xs bg-white/20 hover:bg-white/30 rounded font-semibold uppercase">Закрыть</button>`
                    : `<button onclick="this.parentElement.remove()" class="ml-2 text-xl leading-none hover:opacity-70">&times;</button>`;

                toast.innerHTML = `
                    <i class="fas ${icon} text-lg flex-shrink-0"></i>
                    <span class="flex-1">${event.message}</span>
                    ${closeBtnHtml}
                `;
                container.appendChild(toast);

                // Анимация появления
                requestAnimationFrame(() => {
                    toast.style.opacity = '1';
                    toast.style.transform = 'translateX(0)';
                });

                // Авто-удаление ТОЛЬКО для не-sticky (info/success) — 5 секунд
                if (!isSticky) {
                    setTimeout(() => {
                        toast.style.opacity = '0';
                        toast.style.transform = 'translateX(100%)';
                        setTimeout(() => toast.remove(), 300);
                    }, 5000);
                }
                // Sticky toast — НЕ удаляем автоматически.
                // Пользователь закроет вручную через кнопку «Закрыть».
                // AiAlert в БД остаётся в статусе 'new' до явного acknowledge
                // (через выпадающий список алертов у диспетчера).
            });
        });

        // ==========================================
        // Alpine-компонент: офлайн-индикатор
        // ==========================================
        // Отслеживает navigator.onLine и Livewire responses.
        // При offline — показывает красный баннер вверху страницы.
        // При возврате online — переподключает Echo + dispatch refresh-* в Livewire.
        //
        // ВАЖНО: нельзя использовать x-init с операторами (if, setInterval, etc.)
        // — Alpine падает с "Unexpected token". Поэтому логика в Alpine.data().
        document.addEventListener('alpine:init', () => {
            Alpine.data('offlineIndicator', () => ({
                show: false,
                online: navigator.onLine,
                livewireConnected: true,
                lastSeen: navigator.onLine ? new Date() : null,
                pendingCount: 0, // счётчик действий в OfflineQueue
                heartbeatInterval: null,

                init() {
                    // Слушаем window online — связь восстановлена
                    window.addEventListener('online', () => {
                        this.online = true;
                        this.lastSeen = new Date();
                        // Скрываем баннер с задержкой 500мс — Livewire должен успеть переподключиться
                        setTimeout(() => {
                            this.show = false;
                            this.onReconnect();
                        }, 500);
                    });

                    // Слушаем window offline — связь пропала
                    window.addEventListener('offline', () => {
                        this.online = false;
                        this.show = true;
                    });

                    // Слушаем Livewire responses — если идёт трафик, значит онлайн
                    Livewire.on('response', () => {
                        this.livewireConnected = true;
                        if (this.online) this.show = false;
                    });

                    // Heartbeat каждые 10 секунд: если Livewire не отвечает, считаем offline
                    this.heartbeatInterval = setInterval(() => {
                        if (!navigator.onLine || !this.livewireConnected) {
                            this.show = !navigator.onLine;
                        }
                        this.livewireConnected = false;
                        this.refreshPendingCount();
                    }, 5000);

                    // Слушаем изменения очереди офлайн-действий
                    window.addEventListener('offline-queue-changed', () => {
                        this.refreshPendingCount();
                    });

                    // Стартовая инициализация счётчика
                    this.refreshPendingCount();
                },

                // Обновить счётчик pending действий из OfflineQueue
                async refreshPendingCount() {
                    if (window.OfflineQueue) {
                        try {
                            this.pendingCount = await window.OfflineQueue.count();
                        } catch (e) {
                            console.warn('Failed to get offline queue count:', e);
                        }
                    }
                },

                // Действия при восстановлении связи
                onReconnect() {
                    // 1. Триггерим обновление данных в открытых панелях
                    Livewire.dispatch('refresh-master-data');
                    Livewire.dispatch('refresh-miner-data');
                    Livewire.dispatch('reload-truck-data');

                    // 2. Toast для пользователя
                    Livewire.dispatch('notify', [{
                        type: 'success',
                        message: 'Связь восстановлена — данные обновлены',
                    }]);

                    // 3. Переподключаем Echo (WebSocket), если он отвалился
                    if (window.Echo && window.Echo.connector) {
                        try {
                            window.Echo.connector.connect();
                        } catch (e) {
                            console.warn('Echo reconnect failed:', e);
                        }
                    }

                    // 4. Отправляем очередь офлайн-действий.
                    //    НЕ вызываем напрямую — OfflineQueue сам слушает window.online
                    //    и вызывает flush(). Если тут тоже вызвать — будет дублирование
                    //    flush'ей (видно по "[OfflineQueue] Already flushing, skip").
                    //    Просто ждём — OfflineQueue.flush() сам запустится.
                },
            }));

            // ==========================================
            // Alpine-компонент: индикатор очереди офлайн-действий
            // ==========================================
            // Синий кружок внизу справа — показывает сколько действий
            // накопилось в очереди. Клик — отправить вручную.
            Alpine.data('offlineQueueIndicator', () => ({
                count: 0,
                flushing: false,

                async init() {
                    await this.refresh();
                    // Слушаем изменения очереди
                    window.addEventListener('offline-queue-changed', () => this.refresh());
                    // Обновляем каждые 5 секунд
                    setInterval(() => this.refresh(), 5000);
                },

                async refresh() {
                    if (window.OfflineQueue) {
                        try {
                            this.count = await window.OfflineQueue.count();
                            this.flushing = window.OfflineQueue.isFlushing;
                        } catch (e) {
                            console.warn('Failed to refresh offline queue:', e);
                        }
                    }
                },

                async flush() {
                    if (window.OfflineQueue && navigator.onLine) {
                        this.flushing = true;
                        await window.OfflineQueue.flush();
                        this.flushing = false;
                        await this.refresh();
                    } else if (!navigator.onLine) {
                        Livewire.dispatch('notify', [{
                            type: 'warning',
                            message: 'Нет связи — действия останутся в очереди',
                        }]);
                    }
                },
            }));
        });

        // ==========================================
        // Echo-подписка экскаваторщика — ВЫНЕСЕНА в excavator-panel.blade.php
        // ==========================================
        // Раньше подписка была здесь в layout, но не работала из-за того что
        // window.subscribeToMinerChannel вызывалась ДО того как Livewire инициализировал
        // событие 'miner-selected'. Теперь код полностью внутри excavator-panel.blade.php,
        // внутри одного <script> + document.addEventListener('livewire:init', ...).
        // Это работает так же как DriverPanel (driver-panel.blade.php — у которого всё работает).
    </script>

    {{-- Livewire + bundled Alpine: ПОСЛЕ кастомного <script>, чтобы слушатели
         alpine:init (offlineIndicator, offlineQueueIndicator, analyticsCharts
         из слота) регистрировались ДО старта Alpine — иначе x-data="offlineIndicator"
         бросает undefined и Alpine прерывает обход DOM (вкладки/x-show не работают,
         тело панели обслуживания скрыто за x-cloak). --}}
    @livewireScripts

    @livewireScriptConfig
</body>
</html>