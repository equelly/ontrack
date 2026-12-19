{{--
    Демо-блок панели диспетчера.
    Всегда виден ПОД  (раньше был внутри таба «Аналитика» — приходилось
    переключаться на него, чтобы запустить прогон). Теперь всегда под рукой.

    Содержит:
      • «Запустить демо-смену» — сброс + прогон симуляции (~12 мин, live через WebSocket).
      • «Отчёт по смене» — итоговый отчёт. Перенесён сюда из правого блока :
        логически принадлежит демо-смене (её результаты показывает).
      • «Сравнить с фактом» — режим сравнения: фоновый simulation:compare
        по датасету смены (database/seeders/data/shifts/*.json, формат v1:
        synthetic/historical, факт в «чёрном ящике» actual_results).
        «Результат сравнения» открывает модалку с таблицей факт vs система.
      • Fallback-опрос: пока идёт прогон, панель каждые 5с делает onRefreshData
        (wire:poll) — страховка от недоступного Reverb/очереди (инцидент
        2026-12-18: тики шли в БД, панели замирали до ручного клика). Primary
        канал live-обновлений остаётся WebSocket (.truck-updated).

    В production (APP_DEMO_MODE=false) блок скрыт целиком — обе кнопки недоступны.
--}}
@if(config('app.demo_mode'))
    @php
        $demoRunning = $this->demoShiftRunning();
        $compareRunning = $this->comparisonRunning();
        $datasets = $this->comparison_datasets;
    @endphp
    <div class="bg-gradient-to-r from-indigo-50 to-blue-50 rounded-lg border border-indigo-200 p-3 mb-2 flex items-center gap-3 flex-wrap">
        <i class="fas fa-flask text-indigo-500 text-lg"></i>
        <div class="text-sm">
            <div class="font-semibold text-indigo-900">Демо-режим</div>
            <div class="text-xs text-indigo-700">
                @if($demoRunning)
                    {{-- Fallback-опрос на время прогона: onRefreshData — тот же
                         обработчик, что у Echo-.truck-updated (см. MainDispatcherPanel).
                         Элемент существует только пока $demoRunning → опрос сам
                         останавливается по завершении прогона. --}}
                    <span class="inline-flex items-center gap-1" wire:poll.5s="onRefreshData">
                        <span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span>
                        Прогон идёт {{ $this->demoShiftStartedMinutesAgo() }} мин / ~12 мин
                    </span>
                @else
                    Сброс + запуск симуляции смены (~12 мин, live через WebSocket)
                @endif
            </div>
        </div>

        {{-- Запуск демо-смены --}}
        <button type="button"
                wire:click="runDemoShift"
                wire:confirm="Запустить демо-смену? Текущие данные смены будут сброшены, прогон займёт ~12 минут (realtime)."
                wire:loading.attr="disabled"
                wire:target="runDemoShift"
                {{ $demoRunning ? 'disabled' : '' }}
                class="ml-auto px-4 py-2 rounded-lg bg-indigo-600 text-white text-sm font-semibold hover:bg-indigo-700 disabled:bg-slate-300 disabled:text-slate-500 disabled:cursor-not-allowed transition flex items-center gap-2 whitespace-nowrap">
            <i class="fas {{ $demoRunning ? 'fa-circle-notch fa-spin' : 'fa-play' }}"></i>
            {{ $demoRunning ? 'Прогон идёт…' : 'Запустить демо-смену' }}
        </button>

        {{-- Остановить + сбросить демо-смену (экстренно): убивает фон demo:run-shift,
             чистит PID/cache, запускает demo:reset. Когда прогон идёт — стоп; когда
             не идёт — просто сброс данных (чистый слейт). Всегда кликабельна. --}}
        <button type="button"
                wire:click="stopDemoShift"
                wire:confirm="Остановить демо-смену и сбросить данные? Фоновый прогон будет убит, рейсы/паузы/отчёт очищены."
                wire:loading.attr="disabled"
                wire:target="stopDemoShift"
                class="px-4 py-2 rounded-lg bg-rose-600 text-white text-sm font-semibold hover:bg-rose-700 disabled:bg-slate-300 disabled:text-slate-500 disabled:cursor-not-allowed transition flex items-center gap-2 whitespace-nowrap"
                title="Остановить прогон и сбросить данные смены">
            <i class="fas {{ $demoRunning ? 'fa-stop' : 'fa-rotate-left' }}"></i>
            {{ $demoRunning ? 'Остановить' : 'Сброс' }}
        </button>

        {{-- Отчёт по смене — внутри демо-блока (принадлежит демо-смене).
             Кнопка ВСЕГДА кликабельна: openShiftReportModal() на каждом AJAX
             делает fresh-проверку latest_shift_report и либо открывает модалку,
             либо показывает warning-toast. Раньше был render-time disabled-gate
             на $hasShiftReport — но ShiftReport создаётся в buildReport() в самом
             конце demo:run-shift, ПОСЛЕ последнего Echo-события → панель не
             ре-рендерилась → кнопка оставалась залоченной после прогона. --}}
        <button type="button"
                wire:click="openShiftReportModal"
                class="px-4 py-2 rounded-lg bg-sky-600 text-white text-sm font-semibold hover:bg-sky-700 transition flex items-center gap-2 whitespace-nowrap"
                title="Итоговый отчёт по смене">
            <i class="fas fa-clipboard-list"></i> Отчёт по смене
        </button>
    </div>

    {{-- Режим сравнения: факт (чёрный ящик датасета) vs наша система.
         Вторая строка демо-блока: select датасета + запуск (фон, ~10 с) +
         открытие результата. Скрыта, если датасетов нет (папка shifts/ пуста). --}}
    @if(count($datasets) > 0)
        <div class="bg-gradient-to-r from-emerald-50 to-teal-50 rounded-lg border border-emerald-200 p-3 mb-2 flex items-center gap-3 flex-wrap">
            <i class="fas fa-scale-balanced text-emerald-500 text-lg"></i>
            <div class="text-sm">
                <div class="font-semibold text-emerald-900">Режим сравнения</div>
                <div class="text-xs text-emerald-700">
                    @if($compareRunning)
                        <span class="inline-flex items-center gap-1">
                            <span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span>
                            Сравнение идёт (~10 секунд)…
                        </span>
                    @else
                        Датасет смены + прогон нашей системы — таблица «факт vs система»
                    @endif
                </div>
            </div>

            {{-- Датасет: synthetic / историческая смена (ключ = имя файла) --}}
            <select wire:model.live="comparisonDataset"
                    class="text-sm border-emerald-300 rounded-lg px-2 py-2 bg-white focus:ring-emerald-500 focus:border-emerald-500"
                    title="Датасет смены (database/seeders/data/shifts)">
                @foreach($datasets as $name => $meta)
                    <option value="{{ $name }}">{{ $meta['label'] }}</option>
                @endforeach
            </select>

            {{-- Запуск сравнения (фон): simulation:compare {dataset} --}}
            <button type="button"
                    wire:click="runComparison"
                    wire:loading.attr="disabled"
                    wire:target="runComparison"
                    {{ $compareRunning ? 'disabled' : '' }}
                    class="px-4 py-2 rounded-lg bg-emerald-600 text-white text-sm font-semibold hover:bg-emerald-700 disabled:bg-slate-300 disabled:text-slate-500 disabled:cursor-not-allowed transition flex items-center gap-2 whitespace-nowrap">
                <i class="fas {{ $compareRunning ? 'fa-circle-notch fa-spin' : 'fa-play' }}"></i>
                {{ $compareRunning ? 'Идёт…' : 'Сравнить с фактом' }}
            </button>

            {{-- Результат: модалка с таблицей факт vs система.
                 Кнопка ВСЕГДА кликабельна: openComparisonModal() fresh-проверяет
                 результат при клике (render-time gate лочил бы кнопку до
                 ре-рендера после фонового artisan — как с отчётом по смене). --}}
            <button type="button"
                    wire:click="openComparisonModal"
                    class="px-4 py-2 rounded-lg bg-teal-600 text-white text-sm font-semibold hover:bg-teal-700 transition flex items-center gap-2 whitespace-nowrap"
                    title="Таблица «факт vs система» последнего сравнения">
                <i class="fas fa-table-columns"></i> Результат сравнения
            </button>
        </div>
    @endif
@endif
