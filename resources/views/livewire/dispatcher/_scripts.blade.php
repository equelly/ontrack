{{-- Leaflet 1.9.4 (локально, plugins/leaflet) — для интерактивной карты во вкладке «Маршруты».
     Перенесено из Панели Мастера (master/_scripts.blade.php). --}}
<link rel="stylesheet" href="{{ asset('plugins/leaflet/leaflet.css') }}" />
<script src="{{ asset('plugins/leaflet/leaflet.js') }}"></script>

    <script>
        function updateTripTimers() {
            // sim-часы демо-смены: симулятор идёт 5 сим-мин / 5 реал-сек (compression 60),
            // shiftStart..shiftEnd (today 07:30..19:30). JS считает simNow из run-start + compression,
            // clamp к shiftEnd. Рейсы ставят started_at в сим-времени — без simNow таймер считал
            // real-now - sim-start: для sim-future started_at totalSeconds<0 -> skip -> «стояли»,
            // для sim-past — часы вместо минут. С simNow: simNow - started_at = корректный sim-elapsed.
            const clockEl = document.getElementById('demo-sim-clock');
            const realNow = new Date();
            let simNow = realNow;
            if (clockEl && clockEl.dataset.simClock) {
                try {
                    const c = JSON.parse(clockEl.dataset.simClock);
                    if (c && c.run_started_at && c.shift_start && c.shift_end) {
                        const runStart = new Date(c.run_started_at).getTime();
                        const sStart   = new Date(c.shift_start).getTime();
                        const sEnd     = new Date(c.shift_end).getTime();
                        const compression = c.compression || 60;
                        let s = sStart + (realNow.getTime() - runStart) * compression;
                        if (s > sEnd) s = sEnd;
                        if (s < sStart) s = sStart;
                        simNow = new Date(s);
                    }
                } catch (e) { /* fallback на realNow для не-демо контекста */ }
            }
            document.querySelectorAll('.trip-timer').forEach(el => {
                const startedAtStr = el.dataset.startedAt;
                if (!startedAtStr) return;
                const startedAt = new Date(startedAtStr);
                const totalSeconds = Math.floor((simNow - startedAt) / 1000);
                if (totalSeconds < 0) return;
                const completedPauseSeconds = parseInt(el.dataset.pauseSeconds) || 0;
                let activePauseSeconds = 0;
                const activePauseStartStr = el.dataset.activePauseStart;
                if (activePauseStartStr) {
                    const activePauseStart = new Date(activePauseStartStr);
                    activePauseSeconds = Math.max(0, Math.floor((simNow - activePauseStart) / 1000));
                }
                const pauseSeconds = completedPauseSeconds + activePauseSeconds;
                const netSeconds = Math.max(0, totalSeconds - pauseSeconds);
                const hours = Math.floor(netSeconds / 3600);
                const minutes = Math.floor((netSeconds % 3600) / 60);
                const seconds = netSeconds % 60;
                let timeStr;
                if (hours > 0) { timeStr = `${hours}:${String(minutes).padStart(2, '0')}:${String(seconds).padStart(2, '0')}`; }
                else { timeStr = `${String(minutes).padStart(2, '0')}:${String(seconds).padStart(2, '0')}`; }
                el.textContent = timeStr;
            });

            // Таймер активной паузы в колонке «Задержка»: тикает с момента
            // инициализации паузы (simNow — сим-часы, как у таймера рейса).
            document.querySelectorAll('.pause-timer').forEach(el => {
                const pauseStartStr = el.dataset.pauseStart;
                if (!pauseStartStr) return;
                const pauseStart = new Date(pauseStartStr);
                const seconds = Math.max(0, Math.floor((simNow - pauseStart) / 1000));
                const h = Math.floor(seconds / 3600);
                const m = Math.floor((seconds % 3600) / 60);
                const s = seconds % 60;
                el.textContent = h > 0
                    ? `${h}:${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`
                    : `${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`;
            });

            // Тикающий таймер статуса забоя (поломка/задержка): realNow − status_changed_at.
            // Статус забоя ставится в РЕАЛЬНОМ времени (now(), не SimClock) — поэтому
            // считаем по realNow, а не по simNow (как таймеры рейсов/пауз в сим-смене).
            document.querySelectorAll('.miner-status-timer').forEach(el => {
                const changedStr = el.dataset.statusChangedAt;
                if (!changedStr) return;
                const changedAt = new Date(changedStr);
                const seconds = Math.max(0, Math.floor((realNow - changedAt) / 1000));
                const h = Math.floor(seconds / 3600);
                const m = Math.floor((seconds % 3600) / 60);
                const s = seconds % 60;
                el.textContent = h > 0
                    ? `${h}:${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`
                    : `${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`;
            });
        }
        setInterval(updateTripTimers, 1000);

        document.addEventListener('livewire:init', () => {
            updateTripTimers();

            Livewire.hook('morphed', () => {
                updateTripTimers();
            });

            if (window.Echo) {
                window.Echo.channel('dispatcher')
                    .listen('.truck-updated', (data) => { Livewire.dispatch('refresh-dispatcher-data'); })
                    .listen('.miner-productivity-updated', (eventData) => { Livewire.dispatch('miner-productivity-updated', { data: eventData }); })
                    // demo:reset завершился — данные смены очищены. Без этого графики
                    // аналитики/KPI остаются со старыми данными прошлой смены (Chart.js
                    // под wire:ignore не морфится, а .truck-updated новой смены придёт
                    // только при первом рейсе — до этого графики стейлые). refresh →
                    // loadData() → analytics_trends пересчитается пустым → morph-хук
                    // переинитит графики по пустому #analytics-data.
                    .listen('.shift-reset', () => { Livewire.dispatch('refresh-dispatcher-data'); });
            }

            // === Офлайн: локальная модалка смены статуса ===
            // Клик по строке (openForceStatusModal) — серверный вызов и без
            // сети умирает. Открытие модалки — чистый UI: офлайн рисуем её
            // локально из data-атрибутов строки; в очередь (с фиксацией
            // времени) идёт только «Изменить статус».
            window.DispatcherForceStatus = {
                local: null,

                labels() {
                    const el = document.getElementById('dispatcher-statuses-json');
                    try { return JSON.parse(el.dataset.statuses) || {}; }
                    catch (e) { return {}; }
                },

                component() {
                    // v3: $wire-прокси НЕ имеет свойства .name (как в v2) —
                    // find(c => c.name === 'main-dispatcher-panel') ненадёжен и
                    // мог возвращать null → submitServerModal молча выходил на
                    // `if (!comp) return`. Надёжный путь: по wire:id ближайшего
                    // предка модалки (Livewire.find), затем фоллбэки по имени/first.
                    const sel = document.getElementById('force-status-select');
                    const wireEl = sel?.closest('[wire\\:id]');
                    if (wireEl) {
                        const byId = Livewire.find(wireEl.getAttribute('wire:id'));
                        if (byId) return byId;
                    }
                    return Livewire.all().find(c => c.name === 'main-dispatcher-panel')
                        || Livewire.first()
                        || null;
                },

                openLocal(row) {
                    this.closeLocal();
                    const labels = this.labels();
                    const currentLabel = row.dataset.statusLabel || row.dataset.status;
                    const prevKey = row.dataset.beforeBreakdown || '';
                    const prevLabel = row.dataset.beforeBreakdownLabel || '';
                    this.local = { truckId: row.dataset.truckId, number: row.dataset.truckNumber };

                    const modal = document.createElement('div');
                    modal.id = 'force-status-modal-local';
                    modal.className = 'fixed inset-0 z-[9999] flex items-center justify-center bg-black/70 p-4';
                    modal.style.display = 'flex';
                    // Закрывающие теги экранированы как <\/div>: Livewire при
                    // проверке единственного корня компонента парсит его HTML
                    // через DOMDocument (libxml), и закрывающий тег внутри
                    // JS-строки ломает дерево («Multiple root elements»)
                    modal.innerHTML = `
                        <div class="bg-white rounded-xl shadow-2xl w-full max-w-md">
                            <div class="p-4 border-b flex justify-between items-center">
                                <h5 class="font-bold text-gray-800 uppercase"><i class="fas fa-exclamation-triangle text-amber-500 mr-2"><\/i> Изменить статус: ${row.dataset.truckNumber}<\/h5>
                                <button data-close="1" class="text-gray-500 hover:text-gray-700 text-2xl leading-none">&times;<\/button>
                            <\/div>
                            <div class="p-4">
                                <select id="force-status-select" class="w-full border-gray-300 rounded-md py-2 text-sm">
                                    ${prevKey ? `<option value="${prevKey}">Вернуться к "${prevLabel}"<\/option>` : ''}
                                    <option value="" selected>Оставить "${currentLabel}"<\/option>
                                    ${Object.entries(labels).map(([k, v]) => `<option value="${k}">${v}<\/option>`).join('')}
                                <\/select>
                            <\/div>
                            <div class="p-4 border-t flex justify-end gap-2 items-center">
                                <span class="mr-auto text-xs text-amber-600"><i class="fas fa-ban mr-1"><\/i>нет связи — уйдёт в очередь<\/span>
                                <button data-close="1" class="px-4 py-2 bg-slate-200 text-slate-700 rounded-md uppercase text-sm">Отмена<\/button>
                                <button data-submit="1" disabled class="px-4 py-2 bg-amber-500 text-white rounded-md uppercase text-sm hover:bg-amber-600">Изменить<\/button>
                            <\/div>
                        <\/div>`;

                    const select = modal.querySelector('select');
                    const submitBtn = modal.querySelector('[data-submit]');
                    select.addEventListener('change', () => { submitBtn.disabled = !select.value; });
                    modal.addEventListener('click', (ev) => {
                        if (ev.target.closest('[data-close]')) { this.closeLocal(); return; }
                        if (ev.target.closest('[data-submit]') && select.value) { this.submit(select.value, modal); }
                    });
                    document.body.appendChild(modal);
                },

                closeLocal() {
                    document.getElementById('force-status-modal-local')?.remove();
                    this.local = null;
                },

                // Сабмит локальной модалки: онлайн — сразу на сервер,
                // офлайн — в очередь с фиксацией времени клика
                submit(status, modalEl) {
                    if (!this.local || !status) return;
                    const truckId = Number(this.local.truckId);
                    const label = 'Статус ' + this.local.number + ' → ' + (this.labels()[status] || status);
                    if (navigator.onLine) {
                        const comp = this.component();
                        if (comp) { comp.call('forceChangeStatus', truckId, status, window.OfflineActionQueue.now()); }
                        if (modalEl) modalEl.remove();
                        this.local = null;
                        return;
                    }
                    window.OfflineActionQueue.enqueue({
                        component: 'main-dispatcher-panel',
                        method: 'forceChangeStatus',
                        args: [truckId, status, window.OfflineActionQueue.now()],
                        label: label,
                    });
                    if (modalEl) modalEl.remove();
                    this.local = null;
                },

                // Сабмит СЕРВЕРНОЙ модалки (кнопка «Изменить» в _modals):
                // онлайн — прямой вызов метода; связь пропала между открытием
                // и сабмитом — в очередь, модалку прячем локально (сервер
                // закроет её сам при replay)
                submitServerModal() {
                    const select = document.getElementById('force-status-select');
                    if (!select) { console.error('[forceStatus] #force-status-select не найден — модалка не открыта?'); return; }
                    const status = select.value;
                    if (!status) { console.warn('[forceStatus] статус не выбран (select.value пуст) — кнопка должна быть disabled'); return; }
                    // truckId из DOM (data-truck-id на <select>), а НЕ из comp.get('forceStatusTruckId'):
                    // .get() — v2-API, в v3 $wire это Proxy (свойства — напрямую comp.X), вызов .get()
                    // бросает TypeError → submitServerModal молча падал, forceChangeStatus не вызывался
                    // (в storage/logs нет записей DISPATCHER FORCE STATUS CHANGE — ни success, ни failed).
                    const truckId = Number(select.dataset.truckId);
                    if (!truckId) { console.error('[forceStatus] truckId не задан в data-truck-id', select); return; }
                    const comp = this.component();
                    if (!comp) { console.error('[forceStatus] Livewire-компонент main-dispatcher-panel не найден (Livewire.find/Livewire.all)'); return; }
                    if (!navigator.onLine) {
                        window.OfflineActionQueue.enqueue({
                            component: 'main-dispatcher-panel',
                            method: 'forceChangeStatus',
                            args: [truckId, status, window.OfflineActionQueue.now()],
                            label: 'Смена статуса на «' + (this.labels()[status] || status) + '»',
                        });
                        const modalEl = select.closest('.fixed');
                        if (modalEl) modalEl.style.display = 'none';
                        return;
                    }
                    comp.call('forceChangeStatus', truckId, status, window.OfflineActionQueue.now());
                },
            };

        });

        // Перехват клика по строке самосвала/забоя при офлайне (capture —
        // раньше wire:click): локальная модалка вместо упавшего вызова.
        //
        // ВАЖНО: регистрация на верхнем уровне script-блока, синхронно при
        // парсинге HTML — это РАНЬШЕ отложенных модулей (Vite-бандл с
        // легаси-перехватчиком offline-queue.js грузится в <head> как
        // module и ждёт конца парсинга). Зарегистрированный первым
        // capture-обработчик + stopImmediatePropagation не пускают клик по
        // строке в легаси-очередь («Действие "А004АЕ" сохранено в очередь»)
        // даже со старым бандлом. Ссылки на DispatcherForceStatus/Livewire
        // разрешаются в момент клика (к тому моменту всё загружено).
        // Флаг-замок: script-блок исполняется заново при морфинге Livewire.
        if (!window.DispatcherForceStatusGuard) {
            window.DispatcherForceStatusGuard = true;
            document.addEventListener('click', (e) => {
                if (navigator.onLine) return;
                // Клик по контролу внутри строки — не наш (пусть работает)
                if (e.target.closest('button, a, select, input')) return;
                const row = e.target.closest('tr[data-truck-id], tr[data-miner-id]');
                if (!row) return;
                e.preventDefault();
                e.stopPropagation();
                e.stopImmediatePropagation();
                if (row.dataset.truckId !== undefined) {
                    window.DispatcherForceStatus?.openLocal(row);
                } else if (window.Livewire) {
                    // Смена статуса забоя требует серверной проверки
                    // canSafelyStop (переназначение самосвалов) — офлайн
                    // честно говорим, что действие невозможно до связи.
                    Livewire.dispatch('notify', {
                        type: 'info',
                        message: 'Нет связи: смена статуса забоя будет доступна после восстановления связи.',
                    });
                }
            }, true);
        }
    </script>