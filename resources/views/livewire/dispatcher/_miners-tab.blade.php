                    <div x-show="tab === 'minersTab'" x-cloak class="mt-4" id="minersTab">
                        @php
                            // ID забоёв с хотя бы одной записью расстояния до отвала
                            // (miner_dump_distances). Компонент (WithMiners::getMinersWithDistancesProperty)
                            // передаёт их для красного бейджа «нет расстояний»; при standalone-рендере
                            // партиала (тесты/мастер-панель) вычисляем сами — один дешёвый DISTINCT.
                            $minersWithDistances = $minersWithDistances ?? \App\Models\MinerDumpDistance::distinct()->pluck('miner_id');
                        @endphp
            <div class="bg-white rounded-xl border shadow-sm overflow-hidden">
                <div class="overflow-x-auto">
                    {{-- table-fixed + colgroup: ширины колонок фиксируются по <col>, а не по
                        содержимому → при обновлении чисел/таймеров колонки НЕ пересчитываются
                        и ряды не «прыгают». nowrap — текст не переносится (высота ряда стабильна);
                        tabular-nums — цифры таймера статуса забоя одной ширины. --}}
                    <style>
                        #minersTab thead th,
                        #minersTab tbody td { white-space: nowrap; vertical-align: top; }
                        #minersTab tbody td { overflow: hidden; }
                        #minersTab .miner-status-timer { font-variant-numeric: tabular-nums; }
                    </style>
                    <table class="w-full text-sm table-fixed">
                        <colgroup>
                            <col style="width:128px"><!-- Забой -->
                            <col style="width:104px"><!-- Порода -->
                            <col style="width:128px"><!-- Цель/Факт -->
                            <col style="width:100px"><!-- Ожидание -->
                            <col><!-- В работе — остаток (увеличен) -->
                            <col style="width:170px"><!-- Рекомендация (уже) -->
                            <col style="width:196px"><!-- Статус -->
                        </colgroup>
                        <thead class="bg-slate-50 border-b">
                            <tr>
                                <th class="text-left p-3 font-semibold text-gray-600">Забой</th>
                                <th class="text-left p-3 font-semibold text-gray-600">Порода</th>
                                <th class="text-left p-3 font-semibold text-gray-600">Цель / Факт</th>
                                <th class="text-left p-3 font-semibold text-gray-600">Ожидание</th>
                                <th class="text-left p-3 font-semibold text-gray-600">В работе</th>
                                <th class="text-left p-3 font-semibold text-gray-600">Рекомендация</th>
                                <th class="text-left p-3 font-semibold text-gray-600">Статус</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($miners as $miner)
                                @php
                                    // Считаем грузовики в работе у этого забоя
                                    $trucksAtMiner = $trucks->filter(function($truck) use ($miner) {
                                        $trip = $truck->trips->first();
                                        $statusValue = $truck->status instanceof \App\Enums\Truck\TruckStatus ? $truck->status->value : $truck->status;
                                        return $trip && $trip->miner_id === $miner->id && 
                                               in_array($statusValue, ['to_miner', 'loading', 'waiting_loading']);
                                    });
                                    
                                    // Грузовики в ожидании назначения для разгрузки (нет зоны для породы)
                                    $trucksWaitingUnloading = $trucks->filter(function($truck) use ($miner) {
                                        $trip = $truck->trips->first();
                                        return $trip && $trip->miner_id === $miner->id && 
                                               $truck->status === TruckStatusEnum::WaitingUnloading;
                                    });
                                    
                                    // Рекомендации по производительности
                                    $recommendations = $miner->getRecommendedTruckCount();

                                    // Готовность зон под текущую породу забоя:
                                    // no_zones — породу не принимает ни одна зона,
                                    // unprepared — зоны есть, но не подготовлены (delivery=false).
                                    // См. WithMiners::getMinerZoneReadinessProperty()
                                    $zoneReadiness = $minerZoneReadiness[$miner->id]
                                        ?? ['status' => 'no_rock', 'rock' => null, 'names' => []];

                                    // Маппинг цветов Bootstrap на Tailwind
                                    $bsToTailwind = [
                                        'success' => 'emerald',
                                        'danger' => 'red',
                                        'warning' => 'amber',
                                        'secondary' => 'slate',
                                        'info' => 'cyan',
                                        'primary' => 'blue',
                                        'dark' => 'gray'
                                    ];
                                    $statusColor = $bsToTailwind[$miner->getStatusClass()] ?? 'slate';
                                @endphp
                                <tr class="border-b hover:bg-slate-50 cursor-pointer" data-miner-id="{{ $miner->id }}" data-miner-name="{{ $miner->name_miner }}" wire:click="openMinerStatusModal({{ $miner->id }})" wire:key="miner-row-{{ $miner->id }}" title="Изменить статус">
                                    <td class="p-3">
                                        <span class="font-bold text-gray-800">{{ $miner->name_miner }}</span>
                                    @if($miner->status !== 'active' && $miner->status_changed_at)
                                        @php
                                            $statusLabel = \App\Domain\MinerStatus::label($miner->status);
                                        @endphp
                                        <br><small class="text-gray-500">
                                            {{ $statusLabel }}: <span class="miner-status-timer" data-status-changed-at="{{ $miner->status_changed_at->toIso8601String() }}">{{ $miner->status_changed_at->locale('ru')->diffForHumans(null, true) }}</span>
                                        </small>
                                    @endif
                                    @if(!$minersWithDistances->contains($miner->id))
                                        <br><span class="px-2 py-0.5 text-xs font-medium rounded-md bg-red-100 text-red-700 inline-block"
                                                  title="Нет записи расстояний ни до одного отвала (miner_dump_distances) — маршрут «забой→отвал» не рассчитать. Забой исключён из системы распределения: задайте расстояния на вкладке «Маршруты».">
                                            <i class="fas fa-exclamation-triangle mr-1"></i>нет расстояний
                                        </span>
                                    @endif
                                    </td>
                                    <td class="p-3">
                                        @if($miner->currentRock)
                                            <span class="px-2 py-0.5 text-xs font-medium rounded-md bg-cyan-100 text-cyan-700">{{ $miner->currentRock->name_rock }}</span>
                                        @elseif($miner->rocks->first())
                                            <span class="px-2 py-0.5 text-xs font-medium rounded-md bg-slate-200 text-slate-700">{{ $miner->rocks->first()->name_rock }}</span>
                                            <small class="text-gray-400">(истор.)</small>
                                        @else
                                            <span class="text-gray-400">—</span>
                                        @endif
                                    </td>
                                    <td class="p-3">
                                        @php $avgLoadTime = $miner->getAvgLoadTime(5); @endphp
                                        @if($avgLoadTime && $miner->target_load_time)
                                            @php
                                                // target_load_time и avg — сводим к секундам: «цель/факт»
                                                $avgLoadSec = (int) round($avgLoadTime * 60);
                                                $diffSec = $avgLoadSec - (int) $miner->target_load_time;
                                                $onTarget = $diffSec <= 0;
                                            @endphp
                                            <span class="px-2 py-0.5 text-xs font-medium rounded-md {{ $onTarget ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-700' }}"
                                                  title="Цель {{ $miner->target_load_time }}с, факт {{ $avgLoadSec }}с — {{ $onTarget ? ('ниже на ' . abs($diffSec)) : ('превышение на ' . $diffSec) }}с">
                                                {{ $miner->target_load_time }}с/{{ $avgLoadSec }}с
                                            </span>
                                        @elseif($miner->target_load_time)
                                            <span class="px-2 py-0.5 text-xs font-medium rounded-md bg-blue-100 text-blue-700" title="Цель {{ $miner->target_load_time }}с, факта ещё нет">{{ $miner->target_load_time }}с/—</span>
                                        @elseif($avgLoadTime)
                                            @php $avgLoadSec = (int) round($avgLoadTime * 60); @endphp
                                            <span class="px-2 py-0.5 text-xs font-medium rounded-md bg-slate-200 text-slate-700" title="Цель не задана">{{ $avgLoadSec }}с</span>
                                        @else
                                            <span class="text-gray-400">—</span>
                                        @endif
                                    </td>
                                    <td class="p-3">
                                        @php $avgWaitTime = $miner->getAvgWaitTime(5); @endphp
                                        @if($avgWaitTime && $avgWaitTime > 0)
                                            <span class="px-2 py-0.5 text-xs font-medium rounded-md {{ $avgWaitTime > 3 ? 'bg-amber-100 text-amber-700' : 'bg-slate-200 text-slate-700' }}">
                                                {{ $avgWaitTime }} мин
                                            </span>
                                        @else
                                            <span class="text-gray-400">—</span>
                                        @endif
                                    </td>
                                    <td class="p-3">
                                        @if($trucksAtMiner->count() > 0)
                                            <span class="px-2 py-0.5 text-xs font-medium rounded-md bg-blue-100 text-blue-700">{{ $trucksAtMiner->count() }}</span>
                                            <small class="text-gray-500 ml-1">
                                                {{ $trucksAtMiner->map(fn($t) => $t->number)->join(', ') }}
                                            </small>
                                        @else
                                            <span class="text-gray-400">—</span>
                                        @endif
                                        {{-- 2-я линия «В работе» (ожидание разгрузки / нет зоны под
                                            породу) — резервируем место ПОСТОЯННО (min-height), чтобы
                                            высота ряда не прыгала при появлении/исчезновении бейджей. --}}
                                        <div class="mt-1" style="min-height:20px">
                                            @if($trucksWaitingUnloading->count() > 0)
                                                <span class="px-2 py-0.5 text-xs font-medium rounded-md bg-red-100 text-red-700 inline-block">
                                                    <i class="fas fa-exclamation-triangle mr-1"></i>
                                                    {{ $trucksWaitingUnloading->count() }} ожидает!
                                                </span>
                                                <small class="text-gray-500 ml-1">
                                                    {{ $trucksWaitingUnloading->map(fn($t) => $t->number)->join(', ') }}
                                                </small>
                                            @endif
                                            @if($zoneReadiness['status'] === 'no_zones')
                                                <span class="px-2 py-0.5 text-xs font-medium rounded-md bg-red-100 text-red-700 inline-block"
                                                      title="Порода «{{ $zoneReadiness['rock'] }}» не принимается ни одной зоной — разгружать некуда">
                                                    <i class="fas fa-exclamation-circle mr-1"></i>нет зоны
                                                </span>
                                            @endif
                                        </div>
                                    </td>
                                    <td class="p-3">
                                        @if($recommendations)
                                            <div class="flex items-center gap-2">
                                                <span class="font-bold text-gray-800">{{ $recommendations['current'] }}</span>
                                                <span class="text-gray-400">/</span>
                                                <span class="text-cyan-600">{{ $recommendations['recommended'] }}</span>
                                                @php
                                                    $balanceLabels = [
                                                        'underloaded' => ['label' => 'Недогружен', 'class' => 'amber'],
                                                        'balanced' => ['label' => 'ОК', 'class' => 'emerald'],
                                                        'overloaded' => ['label' => 'Перегруз', 'class' => 'red'],
                                                    ];
                                                    $balanceInfo = $balanceLabels[$recommendations['balance']] ?? $balanceLabels['balanced'];
                                                @endphp
                                                <span class="px-2 py-0.5 text-xs font-medium rounded-md bg-{{ $balanceInfo['class'] }}-100 text-{{ $balanceInfo['class'] }}-700">
                                                    {{ $balanceInfo['label'] }}
                                                </span>
                                            </div>
                                            <small class="text-gray-400 block mt-1">
                                                нужно: {{ $recommendations['recommended'] }} ТС
                                            </small>
                                        @else
                                            <span class="text-gray-400 text-xs">Данных нет</span>
                                        @endif
                                        {{-- Готовность зон под породу забоя: нет зон вовсе или
                                             зоны есть, но не подготовлены (delivery=false). --}}
                                        @if(in_array($zoneReadiness['status'], ['no_zones', 'unprepared']))
                                            @php $isNoZone = $zoneReadiness['status'] === 'no_zones'; @endphp
                                            <span class="px-2 py-0.5 text-xs font-medium rounded-md inline-block mt-1 {{ $isNoZone ? 'bg-red-100 text-red-700' : 'bg-amber-100 text-amber-700' }}"
                                                  style="white-space:normal"
                                                  title="{{ $isNoZone
                                                      ? 'Порода «' . $zoneReadiness['rock'] . '» не соответствует породе ни одной зоны — нужна подготовленная зона под неё'
                                                      : 'Зоны с породой «' . $zoneReadiness['rock'] . '» есть, но не подготовлены (delivery=false)' }}">
                                                <i class="fas fa-tools mr-1"></i>{{ $isNoZone
                                                    ? 'подготовить зону'
                                                    : 'подготовить: ' . implode(', ', $zoneReadiness['names']) }}
                                            </span>
                                        @endif
                                    </td>
                                    <td class="p-3">
                                        <span class="px-2 py-0.5 text-xs font-medium rounded-md bg-{{ $statusColor }}-100 text-{{ $statusColor }}-700">
                                            {{ $miner->getStatusLabel() }}
                                        </span>
                                        @if($miner->isDelayed())
                                            <small class="text-gray-400 block mt-1">
                                                <span class="miner-status-timer" data-status-changed-at="{{ $miner->status_changed_at?->toIso8601String() }}">{{ $miner->getStatusDurationMinutes() }} мин</span>
                                            </small>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>