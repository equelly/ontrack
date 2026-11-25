{{--
    Демо-блок панели диспетчера.
    Всегда виден ПОД <header> (раньше был внутри таба «Аналитика» — приходилось
    переключаться на него, чтобы запустить прогон). Теперь всегда под рукой.

    Содержит:
      • «Запустить демо-смену» — сброс + прогон симуляции (~12 мин, live через WebSocket).
      • «Отчёт по смене» — итоговый отчёт. Перенесён сюда из правого блока <header>:
        логически принадлежит демо-смене (её результаты показывает).

    В production (APP_DEMO_MODE=false) блок скрыт целиком — обе кнопки недоступны.
--}}
@if(config('app.demo_mode'))
    @php $demoRunning = $this->demoShiftRunning(); @endphp
    <div class="bg-gradient-to-r from-indigo-50 to-blue-50 rounded-lg border border-indigo-200 p-3 mb-2 flex items-center gap-3 flex-wrap">
        <i class="fas fa-flask text-indigo-500 text-lg"></i>
        <div class="text-sm">
            <div class="font-semibold text-indigo-900">Демо-режим</div>
            <div class="text-xs text-indigo-700">
                @if($demoRunning)
                    <span class="inline-flex items-center gap-1">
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

        {{-- Отчёт по смене — внутри демо-блока (принадлежит демо-смене).
             Недоступен, пока смену не прогнали: нет завершённого ShiftReport
             (ShiftSimulator создаёт его в конце demo:run-shift). --}}
        @php $hasShiftReport = $this->latest_shift_report !== null; @endphp
        <button type="button"
                wire:click="openShiftReportModal"
                {{ $hasShiftReport ? '' : 'disabled' }}
                class="px-4 py-2 rounded-lg bg-sky-600 text-white text-sm font-semibold hover:bg-sky-700 disabled:bg-slate-300 disabled:text-slate-500 disabled:cursor-not-allowed transition flex items-center gap-2 whitespace-nowrap"
                title="{{ $hasShiftReport ? 'Итоговый отчёт по смене' : 'Отчёт доступен после прогона демо-смены' }}">
            <i class="fas fa-clipboard-list"></i> Отчёт по смене
        </button>
    </div>
@endif
