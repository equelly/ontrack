        <div x-show="tab === 'trucksTab'" x-cloak class="mt-4" id="trucksTab">
            {{-- sim-часы для JS-таймера (WithDemoControl::getDemoSimClockProperty +
                 _scripts.blade.php::updateTripTimers). Скрытый JSON-узел: run_started_at /
                 shift_start / shift_end / compression. --}}
            <span id="demo-sim-clock" hidden
                  data-sim-clock="{{ json_encode($this->demo_sim_clock, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) }}"></span>
            {{-- Статусы для офлайн-модалки смены статуса: JS рисует select сам,
                 без сервера — открытие модалки это UI, а не действие системы --}}
            <span id="dispatcher-statuses-json" hidden
                  data-statuses='{{ json_encode($this->available_statuses, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) }}'></span>
            <div class="bg-white rounded-xl border shadow-sm overflow-hidden">
                <div class="overflow-x-auto">
                    {{-- table-fixed + colgroup: ширины колонок фиксируются по <col>, а не по
                        содержимому → при обновлении статусов/таймеров колонки НЕ пересчитываются
                        и ряды не «прыгают» по горизонту. nowrap — текст не переносится (высота
                        ряда стабильна); tabular-nums — цифры таймеров одной ширины. Статус-ячейка
                        с overflow:visible — иначе тултип причины обрезался бы снизу. --}}
                    <style>
                        #trucksTab thead th,
                        #trucksTab tbody td { white-space: nowrap; vertical-align: top; }
                        #trucksTab tbody td { overflow: hidden; }
                        #trucksTab tbody td.status-cell { overflow: visible; }
                        #trucksTab .trip-timer,
                        #trucksTab .pause-timer { font-variant-numeric: tabular-nums; }
                    </style>
                    <table class="w-full text-sm table-fixed">
                        <colgroup>
                            <col style="width:88px"><!-- Номер -->
                            <col style="width:72px"><!-- Груз. -->
                            <col style="width:176px"><!-- Статус -->
                            <col style="width:104px"><!-- Порода -->
                            <col><!-- Маршрут — остаток -->
                            <col style="width:76px"><!-- Время -->
                            <col style="width:120px"><!-- Задержка -->
                        </colgroup>
                        <thead class="bg-slate-50 border-b">
                            <tr>
                                <th class="text-left p-3 font-semibold text-gray-600">Номер</th>
                                <th class="text-left p-3 font-semibold text-gray-600">Груз.</th>
                                <th class="text-left p-3 font-semibold text-gray-600">Статус</th>
                                <th class="text-left p-3 font-semibold text-gray-600">Порода</th>
                                <th class="text-left p-3 font-semibold text-gray-600">Маршрут</th>
                                <th class="text-left p-3 font-semibold text-gray-600">Время</th>
                                <th class="text-left p-3 font-semibold text-gray-600">Задержка</th>
                            </tr>
                        </thead>
                        <tbody>
                            @php
                                $statusLabels = [
                                    'free' => ['label' => 'В отстое', 'color' => 'slate', 'icon' => 'fa-parking'],
                                    'completed' => ['label' => 'Ожидает назначения', 'color' => 'emerald', 'icon' => 'fa-check-circle'],
                                    'to_miner' => ['label' => 'К забою', 'color' => 'cyan', 'icon' => 'fa-arrow-right'],
                                    'loading' => ['label' => 'Погрузка', 'color' => 'amber', 'icon' => 'fa-truck-loading'],
                                    'transporting' => ['label' => 'Перевозка', 'color' => 'blue', 'icon' => 'fa-truck'],
                                    'unloading' => ['label' => 'Разгрузка', 'color' => 'slate', 'icon' => 'fa-truck-unload'],
                                    'breakdown' => ['label' => 'Поломка', 'color' => 'red', 'icon' => 'fa-wrench'],
                                    'delayed' => ['label' => 'Задержка', 'color' => 'amber', 'icon' => 'fa-clock'],
                                    'waiting_loading' => ['label' => 'Ожидает погрузки', 'color' => 'amber', 'icon' => 'fa-hourglass-half'],
                                    'waiting_unloading' => ['label' => 'Ожидает разгрузки', 'color' => 'red', 'icon' => 'fa-exclamation-triangle'],
                                ];
                            @endphp
                            @foreach($trucks as $truck)
                                @php
                                    // Конвертируем enum → string value для array key
                                    $statusValue = $truck->status instanceof \App\Enums\Truck\TruckStatus ? $truck->status->value : $truck->status;
                                    $status = $statusLabels[$statusValue] ?? ['label' => $statusValue, 'color' => 'slate', 'icon' => 'fa-question'];
                                    $trip = $truck->trips->first();
                                    
                                    $truckRock = null;
                                    $truckRockLabel = '';
                                    if ($trip) {
                                        if (in_array($statusValue, ['transporting', 'unloading', 'waiting_unloading']) && $trip->rock) {
                                            $truckRock = $trip->rock;
                                            $truckRockLabel = 'Загружена';
                                        } elseif ($trip->rock_id) {
                                            $truckRock = $trip->rock;
                                            $truckRockLabel = 'В рейсе';
                                        } elseif ($trip->miningOrder && $trip->miningOrder->rock) {
                                            $truckRock = $trip->miningOrder->rock;
                                            $truckRockLabel = 'По маршруту';
                                        } elseif ($trip->miner && $trip->miner->currentRock) {
                                            $truckRock = $trip->miner->currentRock;
                                            $truckRockLabel = 'В забое';
                                        }
                                    }
                                    
                                    $activePause = null;
                                    if (in_array($statusValue, ['delayed', 'breakdown']) && $trip) {
                                        // Паузы грузятся ВСЕ (в т.ч. завершённые — для вычета
                                        // из времени рейса), активную ищем явно, а не first()
                                        $activePause = $trip->pauses->first(fn ($p) => $p->ended_at === null);
                                    }
                                @endphp
                                <tr class="border-b hover:bg-slate-50 cursor-pointer {{ $truck->status === TruckStatusEnum::Breakdown ? 'bg-red-50' : ($truck->status === TruckStatusEnum::Delayed ? 'bg-amber-50' : ($truck->status === TruckStatusEnum::WaitingUnloading ? 'bg-red-50' : '')) }}" data-truck-id="{{ $truck->id }}" data-truck-number="{{ $truck->number }}" data-status="{{ $statusValue }}" data-status-label="{{ $status['label'] }}" data-before-breakdown="{{ $truck->before_breakdown ?? '' }}" data-before-breakdown-label="{{ $truck->before_breakdown ? ($statusLabels[$truck->before_breakdown]['label'] ?? $truck->before_breakdown) : '' }}" wire:click="openForceStatusModal({{ $truck->id }})" wire:key="truck-row-{{ $truck->id }}" title="Изменить статус">
                                    <td class="p-3 font-bold text-gray-800">{{ $truck->number }}</td>
                                    <td class="p-3 text-gray-500">{{ $truck->load_capacity }}т</td>
                                    <td class="p-3 status-cell">
                                        <span class="px-2 py-0.5 text-xs font-medium rounded-md bg-{{ $status['color'] }}-100 text-{{ $status['color'] }}-700">
                                            <i class="fas {{ $status['icon'] }} mr-1"></i>{{ $status['label'] }}
                                        </span>
                                        {{-- Для свободных самосвалов без маршрута показываем точную причину.
                                            Контейнер 2-й линии Статуса рендерим ВСЕГДА (min-height — зазор):
                                            высота ряда не прыгает при появлении/исчезновении причины.
                                            «Готов к назначению» НЕ выводим ВООБЩЕ (ни для free, ни для completed) —
                                            он удлинял ячейку и вызывал скачки; контент ячейки примерно одинаков.
                                            Бейдж «Обваловка» перенесён в колонку «Маршрут» (символ fa-mountain). --}}
                                        @if(in_array($statusValue, ['free', 'completed']))
                                            @php
                                                $truckDiag = $this->truckDiagnostics[$truck->id] ?? null;
                                            @endphp
                                            <div class="mt-1" style="min-height:20px">
                                                @if($truckDiag && $truckDiag['primary_reason'])
                                                    @php
                                                        $reasonCode = $truckDiag['primary_reason'];
                                                        $reasonLabel = \App\Domain\RouteBlockReason::shortLabel($reasonCode);
                                                        $reasonColor = \App\Domain\RouteBlockReason::color($reasonCode);
                                                        $reasonIcon = \App\Domain\RouteBlockReason::icon($reasonCode);
                                                        $reasonAction = \App\Domain\RouteBlockReason::action($reasonCode);
                                                        $reasonCount = $truckDiag['summary'][$reasonCode] ?? 0;
                                                    @endphp
                                                    <span class="group relative inline-block">
                                                        <span class="px-2 py-0.5 text-[10px] font-medium rounded-md bg-{{ $reasonColor }}-100 text-{{ $reasonColor }}-700 cursor-help"
                                                              title="{{ \App\Domain\RouteBlockReason::label($reasonCode) }}. {{ $reasonAction }}">
                                                            <i class="fas {{ $reasonIcon }} mr-0.5"></i>{{ $reasonLabel }}@if($reasonCount > 1) ×{{ $reasonCount }}@endif
                                                        </span>
                                                        {{-- Тултип с детальным описанием --}}
                                                        <div class="hidden group-hover:block absolute z-50 left-0 top-full mt-1 w-64 bg-slate-800 text-white text-xs rounded-lg shadow-xl p-3">
                                                            <div class="font-semibold mb-1">{{ \App\Domain\RouteBlockReason::label($reasonCode) }}</div>
                                                            <div class="text-slate-300 mb-2">{{ $reasonAction }}</div>
                                                            @if(!empty($truckDiag['orders']))
                                                                <div class="border-t border-slate-600 pt-2 mt-2">
                                                                    <div class="text-slate-400 mb-1">По маршрутам:</div>
                                                                    @foreach(collect($truckDiag['orders'])->take(5) as $orderDiag)
                                                                        <div class="text-slate-200 text-[10px]">
                                                                            <span class="font-mono">#{{ $orderDiag['order_id'] }}</span>
                                                                            {{ $orderDiag['miner_name'] }}
                                                                            @if($orderDiag['rock_name'])
                                                                                <span class="text-slate-400">({{ $orderDiag['rock_name'] }})</span>
                                                                            @endif
                                                                            — {{ $orderDiag['reason_label'] }}
                                                                        </div>
                                                                    @endforeach
                                                                    @if(count($truckDiag['orders']) > 5)
                                                                        <div class="text-slate-400 text-[10px] mt-1">…и ещё {{ count($truckDiag['orders']) - 5 }}</div>
                                                                    @endif
                                                                </div>
                                                            @endif
                                                        </div>
                                                    </span>
                                                @endif
                                            </div>
                                        @endif
                                    </td>
                                    <td class="p-3">
                                        @if($truckRock)
                                            <span class="px-2 py-0.5 text-xs font-medium rounded-md bg-cyan-100 text-cyan-700">{{ $truckRock->name_rock }}</span>
                                        @else
                                            <span class="text-gray-400">—</span>
                                        @endif
                                    </td>
                                    <td class="p-3 text-gray-600">
                                        @if($trip)
                                            <small>
                                                <i class="fas fa-route text-gray-400 mr-1"></i>
                                                {{ $trip->miner?->name_miner ?? '-' }} → {{ $trip->dump?->name_dump ?? '-' }}
                                                @if($trip->zone)
                                                    <span class="ml-1 px-2 py-0.5 text-xs bg-slate-200 rounded">{{ $trip->zone->name_zone }}</span>
                                                    @if(in_array($trip->zone_id, $bermZoneIds))
                                                        <span class="ml-1 px-1.5 py-0.5 text-[10px] font-bold rounded bg-amber-500 text-white" title="Обваловка зоны {{ $trip->zone->name_zone }}"><i class="fas fa-mountain"></i></span>
                                                    @endif
                                                @endif
                                            </small>
                                        @else
                                            <span class="text-gray-400">—</span>
                                        @endif
                                    </td>
                                    <td class="p-3">
                                        @if($trip && $trip->started_at)
                                            @php
                                                $completedPauseSeconds = 0;
                                                $activePauseStart = null;
                                                foreach ($trip->pauses as $pause) {
                                                    if ($pause->ended_at) {
                                                        // duration_seconds может быть null у старых пауз —
                                                        // считаем по ended_at (сим-время, как в end())
                                                        $completedPauseSeconds += $pause->duration_seconds
                                                            ?? (int) $pause->ended_at->diffInSeconds($pause->started_at);
                                                    } else {
                                                        $activePauseStart = $pause->started_at;
                                                    }
                                                }
                                            @endphp
                                            <small class="font-monospace trip-timer {{ $activePause ? 'text-amber-600' : 'text-gray-800' }}"
                                                   data-started-at="{{ $trip->started_at->toISOString() }}"
                                                   data-pause-seconds="{{ $completedPauseSeconds }}"
                                                   @if($activePauseStart)
                                                   data-active-pause-start="{{ $activePauseStart->toISOString() }}"
                                                   @endif
                                                   data-truck-id="{{ $truck->id }}">
                                                {{ $trip->getFormattedTripDuration() }}
                                            </small>
                                        @else
                                            <span class="text-gray-400">—</span>
                                        @endif
                                    </td>
                                    <td class="p-3">
                                        @if($activePause)
                                            <span class="px-2 py-0.5 text-xs font-medium rounded-md {{ $truck->status === TruckStatusEnum::Breakdown ? 'bg-red-100 text-red-700' : 'bg-amber-100 text-amber-700' }}">
                                                {{ \App\Models\TripPause::typeLabel($activePause->type) }}
                                            </span>
                                            {{-- Тикающий таймер паузы (как таймер рейса): JS в _scripts,
                                                 data-pause-start — момент инициализации паузы --}}
                                            <small class="font-monospace pause-timer ml-1 {{ $truck->status === TruckStatusEnum::Breakdown ? 'text-red-600' : 'text-amber-600' }}"
                                                   data-pause-start="{{ $activePause->started_at->toISOString() }}">00:00</small>
                                        @else
                                            <span class="text-gray-400">—</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>