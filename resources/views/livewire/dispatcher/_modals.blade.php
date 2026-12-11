  <!-- Модальное окно принудительной смены статуса -->
    @if($forceStatusTruckId)
        @php
            $truckToEdit = \App\Models\Truck::find($forceStatusTruckId);
            $statusLabels = [
                'free' => ['label' => 'Свободен', 'color' => 'emerald'],
                'to_miner' => ['label' => 'К забою', 'color' => 'cyan'],
                'loading' => ['label' => 'Погрузка', 'color' => 'amber'],
                'transporting' => ['label' => 'Перевозка', 'color' => 'blue'],
                'unloading' => ['label' => 'Разгрузка', 'color' => 'slate'],
                'breakdown' => ['label' => 'Поломка', 'color' => 'red'],
                'delayed' => ['label' => 'Задержка', 'color' => 'amber'],
            ];
            $currentStatusValue = $truckToEdit?->status;
            $currentStatusValue = $currentStatusValue instanceof \App\Enums\Truck\TruckStatus ? $currentStatusValue->value : $currentStatusValue;
            $currentStatus = $truckToEdit ? ($statusLabels[$currentStatusValue] ?? ['label' => $currentStatusValue ?? '', 'color' => 'slate']) : null;
            $previousStatusKey = $truckToEdit?->before_breakdown;
            $previousStatus = $previousStatusKey ? ($statusLabels[$previousStatusKey] ?? null) : null;
        @endphp
        <div wire:key="force-modal" class="fixed inset-0 z-[9999] flex items-center justify-center bg-black/70 p-4" style="display: flex;">
            <div class="bg-white rounded-xl shadow-2xl w-full max-w-md">
                <div class="p-4 border-b flex justify-between items-center">
                    <h5 class="font-bold text-gray-800 uppercase"><i class="fas fa-exclamation-triangle text-amber-500 mr-2"></i> Изменить статус: {{ $truckToEdit?->number }}</h5>
                    <button wire:click="closeForceStatusModal" class="text-gray-500 hover:text-gray-700 text-2xl leading-none">&times;</button>
                </div>
                <div class="p-4">
                    <select id="force-status-select" data-truck-id="{{ $forceStatusTruckId }}" wire:model.live="forceStatusNew" class="w-full border-gray-300 rounded-md py-2 text-sm">
                        @if($previousStatus)<option value="{{ $previousStatusKey }}">Вернуться к "{{ $previousStatus['label'] }}"</option>@endif
                        <option value="">Оставить "{{ $currentStatus['label'] ?? '' }}"</option>
                        @foreach($this->available_statuses as $statusKey => $statusLabel)<option value="{{ $statusKey }}">{{ $statusLabel }}</option>@endforeach
                    </select>
                </div>
                <div class="p-4 border-t flex justify-end gap-2">
                    <button wire:click="closeForceStatusModal" class="px-4 py-2 bg-slate-200 text-slate-700 rounded-md uppercase text-sm">Отмена</button>
                    {{-- wire:target по имени метода: submitServerModal дёргает comp.call('forceChangeStatus', …)
                         — без таргета кнопка блокировалась на ЛЮБОМ запросе панели --}}
                    <button onclick="window.DispatcherForceStatus?.submitServerModal()" wire:target="forceChangeStatus" wire:loading.attr="disabled" class="px-4 py-2 bg-amber-500 text-white rounded-md uppercase text-sm hover:bg-amber-600" @if(!$forceStatusNew) disabled @endif>Изменить</button>
                </div>
            </div>
        </div>
    @endif

    <!-- Модальное окно редактирования маршрута -->
    @if($editOrderId)
        @php $orderToEdit = \App\Models\MiningOrder::with(['miner.rocks', 'dump'])->find($editOrderId); $currentDistance = $editDistances[$editDumpId] ?? $orderToEdit?->distance_km; @endphp
        <div wire:key="edit-order-modal" class="fixed inset-0 z-[9999] flex items-center justify-center bg-black/70 p-4" style="display: flex;">
            <div class="bg-white rounded-xl shadow-2xl w-full max-w-md">
                <div class="p-4 border-b flex justify-between items-center">
                    <h5 class="font-bold text-gray-800 uppercase">Редактирование #{{ $editOrderId }}</h5>
                    <button wire:click="closeEditOrder" class="text-gray-500 hover:text-gray-700 text-2xl leading-none">&times;</button>
                </div>
                <div class="p-4 space-y-3">
                    <div><label class="block text-xs uppercase text-gray-500 mb-1">Перегрузка</label><select wire:model.live="editDumpId" class="w-full border-gray-300 rounded-md py-2 text-sm">@foreach($dumps as $dump)<option value="{{ $dump->id }}">{{ $dump->name_dump }} ({{ $editDistances[$dump->id] ?? '—' }} км)</option>@endforeach</select></div>
                    <div><label class="block text-xs uppercase text-gray-500 mb-1">Статус</label><label class="flex items-center gap-2"><input type="checkbox" wire:model.live="editActive" class="rounded text-emerald-600"> <span class="text-sm">{{ $editActive ? 'Активен' : 'Неактивен' }}</span></label></div>
                </div>
                <div class="p-4 border-t flex justify-end gap-2"><button wire:click="closeEditOrder" class="px-4 py-2 bg-slate-200 text-slate-700 rounded-md uppercase text-sm">Отмена</button><button wire:click="saveOrder" class="px-4 py-2 bg-emerald-600 text-white rounded-md uppercase text-sm hover:bg-emerald-700">Сохранить</button></div>
            </div>
        </div>
    @endif

    <!-- Модальное окно смены статуса забоя -->
    @if($editMinerStatusId)
        @php $currentMiner = \App\Models\Miner::find($editMinerStatusId); @endphp
        <div wire:key="miner-status-modal" class="fixed inset-0 z-[9999] flex items-center justify-center bg-black/70 p-4" style="display: flex;">
            <div class="bg-white rounded-xl shadow-2xl w-full {{ $showMinerWarning ? 'max-w-3xl' : 'max-w-md' }}">
                <div class="p-4 border-b flex justify-between items-center {{ $showMinerWarning ? 'bg-red-50' : '' }}"><h5 class="font-bold text-gray-800 uppercase">Статус забоя: {{ $currentMiner?->name_miner }}</h5><button wire:click="closeMinerStatusModal" class="text-gray-500 hover:text-gray-700 text-2xl leading-none">&times;</button></div>
                <div class="p-4">
                    @if($showMinerWarning)
                        <div class="p-4 bg-red-50 border-l-4 border-red-500 text-red-700 rounded mb-4">{{ $minerStatusWarning }}</div>
                        @if($minerSafetyCheck && !empty($minerSafetyCheck['alternatives']))
                            <div class="overflow-x-auto"><table class="w-full text-sm border"><thead class="bg-slate-50"><tr><th class="p-2 text-left">Забой</th><th class="p-2 text-left">Оптим.</th><th class="p-2 text-left">Текущ.</th><th class="p-2 text-left">Вмест.</th></tr></thead><tbody>@foreach($minerSafetyCheck['alternatives'] as $alt)<tr class="border-b"><td class="p-2">{{ $alt['name'] }}</td><td class="p-2">{{ $alt['recommended'] }}</td><td class="p-2">{{ $alt['current'] }}</td><td class="p-2 {{ $alt['capacity'] > 0 ? 'text-emerald-600' : 'text-red-600' }}">{{ $alt['capacity'] }}</td></tr>@endforeach</tbody></table></div>
                        @endif
                        <div class="flex justify-end gap-2 mt-4"><button wire:click="cancelMinerStatusChange" class="px-4 py-2 bg-slate-200 text-slate-700 rounded-md uppercase text-sm">Отменить</button><button wire:click="forceMinerStatus" class="px-4 py-2 bg-red-600 text-white rounded-md uppercase text-sm hover:bg-red-700">Всё равно остановить</button></div>
                    @else
                        <div class="mb-4"><label class="block text-xs uppercase text-gray-500 mb-1">Новый статус</label><select wire:model.live="editMinerStatusNew" class="w-full border-gray-300 rounded-md py-2 text-sm">@foreach($this->miner_statuses as $status => $label)<option value="{{ $status }}">{{ $label }}</option>@endforeach</select></div>
                        <div class="flex justify-end gap-2"><button wire:click="closeMinerStatusModal" class="px-4 py-2 bg-slate-200 text-slate-700 rounded-md uppercase text-sm">Отмена</button><button wire:click="setMinerStatus" class="px-4 py-2 bg-emerald-600 text-white rounded-md uppercase text-sm hover:bg-emerald-700">Подтвердить</button></div>
                    @endif
                </div>
            </div>
        </div>
    @endif

    <!-- Модальное окно «Отчёт по смене» -->
    @if($showShiftReportModal)
        @php $report = $this->latest_shift_report; @endphp
        <div wire:key="shift-report-modal" class="fixed inset-0 z-[9999] flex items-center justify-center bg-black/70 p-4" style="display: flex;">
            <div class="bg-white rounded-xl shadow-2xl w-full max-w-4xl max-h-[90vh] overflow-y-auto">
                <div class="p-4 border-b flex justify-between items-center sticky top-0 bg-white z-10">
                    <h5 class="font-bold text-gray-800 uppercase"><i class="fas fa-clipboard-list text-sky-600 mr-2"></i> Отчёт по смене</h5>
                    <button wire:click="closeShiftReportModal" class="text-gray-500 hover:text-gray-700 text-2xl leading-none">&times;</button>
                </div>
                <div class="p-4 space-y-5">
                    @if($report)
                        @php
                            $t = $report->totals ?? [];
                            $cards = [
                                ['Рейсов',         $t['trips'] ?? 0,              'fa-route',       'text-blue-600'],
                                ['Объём, т',       round((float)($t['volume'] ?? 0), 1), 'fa-weight-hanging','text-emerald-600'],
                                ['Поломок ТС',     $t['breakdowns_truck'] ?? 0,   'fa-wrench',      'text-red-600'],
                                ['Поломок забоев', $t['breakdowns_miner'] ?? 0,   'fa-mountain',    'text-red-600'],
                                ['Задержек ТС',    $t['delays'] ?? 0,             'fa-clock',       'text-amber-600'],
                                ['Ожид. погрузки', $t['waiting_loading'] ?? 0,    'fa-hourglass-half','text-amber-600'],
                                ['Ожид. разгрузки',$t['waiting_unloading'] ?? 0,  'fa-hourglass-end', 'text-red-600'],
                                ['Заправок',       $t['fuelings'] ?? 0,           'fa-gas-pump',    'text-amber-600'],
                                ['Плановых ост.',  $t['planned_stops_miner'] ?? 0,'fa-pause-circle','text-amber-600'],
                                ['Обваловок',      $t['berm_requests'] ?? 0,      'fa-mountain',    'text-orange-600'],
                                ['AI-оповещений',  $t['ai_alerts'] ?? 0,          'fa-bell',        'text-sky-600'],
                            ];
                            $byRock  = $report->by_rock  ?? [];
                            $byMiner = $report->by_miner ?? [];
                            $byTruck = $report->by_truck ?? [];
                            $events  = $report->events_log ?? [];
                            $timeLosses  = $t['time_losses'] ?? [];
                            $tlTotalMin  = $t['time_loss_total_min'] ?? 0;
                            $tlTypeLabel = [
                                'waiting_loading'   => 'Ожидание погрузки',
                                'waiting_unloading' => 'Ожидание разгрузки',
                                'delayed'           => 'Задержка',
                                'breakdown_truck'   => 'Ремонт',
                                'breakdown_miner'   => 'Поломка забоя',
                            ];
                        @endphp

                        <div class="flex flex-wrap gap-x-6 gap-y-1 text-sm text-gray-600">
                            <span><i class="far fa-calendar mr-1 text-gray-400"></i> {{ $report->shift_date?->format('d.m.Y') }}</span>
                            <span><i class="far fa-clock mr-1 text-gray-400"></i> {{ $report->started_at?->format('H:i') }}–{{ $report->ended_at?->format('H:i') }}</span>
                        </div>

                        <div>
                            <h6 class="text-xs font-bold text-gray-500 uppercase mb-2">Сводка</h6>
                            <div class="grid grid-cols-2 sm:grid-cols-3 gap-2">
                                @foreach($cards as $c)
                                    <div class="border rounded-lg p-2.5 flex items-center gap-2.5">
                                        <i class="fas {{ $c[2] }} {{ $c[3] }} text-lg w-5 text-center"></i>
                                        <div>
                                            <div class="text-[10px] uppercase text-gray-400">{{ $c[0] }}</div>
                                            <div class="font-bold text-gray-800">{{ is_numeric($c[1]) ? $c[1] : '—' }}</div>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        </div>

                        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <div>
                                <h6 class="text-xs font-bold text-gray-500 uppercase mb-2">По породам</h6>
                                <div class="overflow-x-auto">
                                    <table class="w-full text-sm border">
                                        <thead class="bg-slate-50"><tr><th class="p-2 text-left">Порода</th><th class="p-2 text-right">Рейсов</th><th class="p-2 text-right">Объём, т</th></tr></thead>
                                        <tbody>
                                            @foreach($byRock as $row)
                                                <tr class="border-b"><td class="p-2">{{ $row['name'] ?? '—' }}</td><td class="p-2 text-right">{{ $row['trips'] ?? 0 }}</td><td class="p-2 text-right">{{ round((float)($row['volume'] ?? 0), 1) }}</td></tr>
                                            @endforeach
                                            @if(empty($byRock))<tr><td class="p-2 text-gray-400" colspan="3">нет данных</td></tr>@endif
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                            <div>
                                <h6 class="text-xs font-bold text-gray-500 uppercase mb-2">По забоям</h6>
                                <div class="overflow-x-auto">
                                    <table class="w-full text-sm border">
                                        <thead class="bg-slate-50"><tr><th class="p-2 text-left">Забой</th><th class="p-2 text-right">Циклов</th><th class="p-2 text-right">Объём, т</th></tr></thead>
                                        <tbody>
                                            @foreach($byMiner as $row)
                                                <tr class="border-b"><td class="p-2">{{ $row['name'] ?? '—' }}</td><td class="p-2 text-right">{{ $row['cycles'] ?? 0 }}</td><td class="p-2 text-right">{{ round((float)($row['volume'] ?? 0), 1) }}</td></tr>
                                            @endforeach
                                            @if(empty($byMiner))<tr><td class="p-2 text-gray-400" colspan="3">нет данных</td></tr>@endif
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>

                        <div>
                            <h6 class="text-xs font-bold text-gray-500 uppercase mb-2 flex items-center gap-2">
                                Потери времени (ожидание/задержки/поломки)
                                <span class="text-[10px] font-normal text-gray-400 normal-case">суммарно: {{ $tlTotalMin }} мин</span>
                            </h6>
                            <div class="overflow-x-auto">
                                <table class="w-full text-sm border">
                                    <thead class="bg-slate-50"><tr>
                                        <th class="p-2 text-left">Время</th>
                                        <th class="p-2 text-left">Объект</th>
                                        <th class="p-2 text-left">Тип</th>
                                        <th class="p-2 text-left">Место</th>
                                        <th class="p-2 text-right">Длительность, мин</th>
                                    </tr></thead>
                                    <tbody>
                                        @foreach($timeLosses as $l)
                                            @php
                                                $tlColor = in_array($l['type'], ['breakdown_truck', 'breakdown_miner', 'waiting_unloading']) ? 'text-red-700' : 'text-amber-700';
                                            @endphp
                                            <tr class="border-b">
                                                <td class="p-2 font-mono text-gray-600">{{ $l['time'] ?? '—' }}</td>
                                                <td class="p-2 font-bold text-gray-800">{{ $l['truck'] ?? '—' }}</td>
                                                <td class="p-2 {{ $tlColor }}">{{ $tlTypeLabel[$l['type']] ?? $l['type'] ?? '—' }}</td>
                                                <td class="p-2 text-gray-600">{{ $l['location'] ?? '—' }}</td>
                                                <td class="p-2 text-right font-bold">{{ $l['duration_min'] ?? 0 }}</td>
                                            </tr>
                                        @endforeach
                                        @if(empty($timeLosses))
                                            <tr><td class="p-2 text-gray-400" colspan="5">потерь не зафиксировано</td></tr>
                                        @else
                                            <tr class="border-t-2 border-slate-300 bg-slate-50 font-bold">
                                                <td class="p-2" colspan="4">Суммарные потери</td>
                                                <td class="p-2 text-right">{{ $tlTotalMin }} мин</td>
                                            </tr>
                                        @endif
                                    </tbody>
                                </table>
                            </div>
                            @if(!empty($timeLosses) && ($t['volume'] ?? 0) > 0)
                                <p class="text-xs text-gray-500 mt-1">
                                    В противовес: произведено <strong class="text-emerald-600">{{ round((float)$t['volume'], 1) }} т</strong>
                                    при потерях <strong class="text-amber-600">{{ $tlTotalMin }} мин</strong> простоя.
                                </p>
                            @endif
                        </div>

                        <div>
                            <h6 class="text-xs font-bold text-gray-500 uppercase mb-2">Журнал событий смены</h6>
                            <div class="border rounded-lg max-h-64 overflow-y-auto divide-y divide-gray-100">
                                @foreach($events as $ev)
                                    <div class="p-2 flex items-start gap-3 text-sm">
                                        <span class="font-mono text-xs text-gray-500 w-12 shrink-0">{{ $ev['time'] ?? '' }}</span>
                                        <span class="font-semibold text-gray-700 w-44 shrink-0">{{ $ev['type'] ?? '' }}</span>
                                        <span class="text-gray-600">{{ $ev['detail'] ?? '' }}</span>
                                    </div>
                                @endforeach
                                @if(empty($events))
                                    <div class="p-4 text-center text-gray-400 text-sm">событий не зафиксировано</div>
                                @endif
                            </div>
                        </div>
                    @else
                        <div class="p-8 text-center text-gray-400">
                            <i class="fas fa-clipboard-list text-3xl text-gray-300 mb-2"></i>
                            <p>Отчёта по смене пока нет.</p>
                            <p class="text-xs mt-1">Запустите <code class="bg-gray-100 px-1 rounded">php artisan demo:run-shift</code> для прогона смены.</p>
                        </div>
                    @endif
                </div>
                <div class="p-4 border-t flex justify-end sticky bottom-0 bg-white">
                    <button wire:click="closeShiftReportModal" class="px-4 py-2 bg-slate-200 text-slate-700 rounded-md uppercase text-sm">Закрыть</button>
                </div>
            </div>
        </div>
    @endif

    <!-- Модальное окно «Сравнение с фактом»: факт (чёрный ящик датасета) vs наша система.
         Данные — JSON, который пишет simulation:compare в
         storage/app/simulation/result_*.json (actual + simulated + параметры). -->
    @if($showComparisonModal)
        @php
            $cmp = $this->comparison_result;
            $actual = $cmp['actual'] ?? [];
            $sim    = $cmp['simulated'] ?? [];
            $rockA  = $actual['volume_by_rock_m3'] ?? [];
            $rockS  = $sim['volume_by_rock_m3'] ?? [];
            // Строки таблицы: [метрика, факт, система, единица, better]
            // better: 'up' — система должна быть БОЛЬШЕ факта (объём/KIO/рейсы),
            // 'down' — МЕНЬШЕ (расстояние/холостой/простои), null — нейтрально.
            $rows = [
                ['Рейсов',                $actual['trips_count'] ?? null,      $sim['trips_count'] ?? null,      'шт', 'up'],
                ['Объём за смену',        $actual['total_volume_m3'] ?? null,  $sim['total_volume_m3'] ?? null, 'м³', 'up'],
                ['Ср. расстояние',        $actual['avg_distance_km'] ?? null, $sim['avg_distance'] ?? null,     'км', 'down'],
                ['Холостой пробег',       $actual['total_empty_km'] ?? null,  $sim['total_empty_km'] ?? null,  'км', 'down'],
                ['КИО самосвалов',        $actual['truck_kio_pct'] ?? null,   $sim['truck_kio'] ?? null,       '%',  'up'],
                ['КИО экскаваторов',      $actual['miner_kio_pct'] ?? null,   $sim['miner_kio'] ?? null,       '%',  'up'],
                ['Ожидание погрузки',     $actual['wait_loading_min'] ?? null, $sim['wait_loading_min'] ?? null, 'мин', 'down'],
                ['Ожидание разгрузки',    $actual['wait_unloading_min'] ?? null, $sim['wait_unloading_min'] ?? null, 'мин', 'down'],
            ];
            // Объёмы по породам — дополнительные строки.
            foreach (array_unique([...array_keys($rockA), ...array_keys($rockS)]) as $rock) {
                $rows[] = ["Объём: {$rock}", $rockA[$rock] ?? 0, $rockS[$rock] ?? 0, 'м³', 'up'];
            }
            $fmt = fn ($v) => $v === null || $v === '' ? '—' : rtrim(rtrim(number_format((float) $v, 1, '.', ' '), '0'), '.');
            $delta = function ($a, $s) {
                if ($a === null || $s === null || (float) $a == 0) return [null, ''];
                $pct = ((float) $s - (float) $a) / (float) $a * 100;
                $sign = $pct > 0 ? '+' : '';
                // тональность: зелёный — отклонение <10% (система близка к факту)
                $cls = abs($pct) < 10 ? 'text-emerald-600' : (abs($pct) < 30 ? 'text-amber-600' : 'text-rose-600');
                return [round($pct, 1), "{$sign}" . round($pct, 1) . '%'];
            };
        @endphp
        <div wire:key="comparison-modal" class="fixed inset-0 z-[9999] flex items-center justify-center bg-black/70 p-4" style="display: flex;">
            <div class="bg-white rounded-xl shadow-2xl w-full max-w-3xl max-h-[90vh] overflow-y-auto">
                <div class="p-4 border-b flex justify-between items-center sticky top-0 bg-white z-10">
                    <h5 class="font-bold text-gray-800 uppercase">
                        <i class="fas fa-scale-balanced text-emerald-600 mr-2"></i> Сравнение с фактом
                    </h5>
                    <button wire:click="closeComparisonModal" class="text-gray-500 hover:text-gray-700 text-2xl leading-none">&times;</button>
                </div>
                <div class="p-4 space-y-4">
                    @if($cmp)
                        {{-- Шапка: источник датасета + момент прогона --}}
                        <div class="flex flex-wrap gap-x-6 gap-y-1 text-sm text-gray-600">
                            <span>
                                <i class="far fa-file-lines mr-1 text-gray-400"></i>
                                {{ $cmp['_file'] ?? '—' }}
                                @if(($cmp['origin'] ?? '') === 'synthetic')
                                    <span class="ml-1 px-1.5 py-0.5 rounded bg-amber-100 text-amber-700 text-[10px] font-semibold uppercase">синтетический</span>
                                @endif
                            </span>
                            <span><i class="far fa-clock mr-1 text-gray-400"></i> прогон {{ $cmp['_at'] ?? '—' }}</span>
                            <span><i class="fas fa-tachometer-alt mr-1 text-gray-400"></i> {{ ($cmp['parameters']['avg_speed'] ?? '—') }} км/ч</span>
                        </div>

                        @if(($cmp['origin'] ?? '') === 'synthetic')
                            <div class="bg-amber-50 border border-amber-200 rounded-lg p-2.5 text-xs text-amber-800">
                                <i class="fas fa-info-circle mr-1"></i>
                                Синтетический датасет: цифры факта — модель «как работала система без WRR»,
                                не исторические данные карьера.
                            </div>
                        @endif

                        {{-- Таблица факт vs система --}}
                        <div class="overflow-x-auto">
                            <table class="w-full text-sm border-collapse">
                                <thead>
                                    <tr class="bg-slate-100 text-slate-600 text-xs uppercase">
                                        <th class="text-left px-3 py-2">Метрика</th>
                                        <th class="text-right px-3 py-2">Факт</th>
                                        <th class="text-right px-3 py-2">Система (наша)</th>
                                        <th class="text-right px-3 py-2">Δ (система к факту)</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($rows as $r)
                                        @php [$pct, $pctStr] = $delta($r[1], $r[2]); @endphp
                                        <tr class="border-b border-slate-100 {{ $loop->even ? 'bg-slate-50/50' : '' }}">
                                            <td class="px-3 py-2 text-slate-700">
                                                {{ $r[0] }}
                                                <span class="text-[10px] text-slate-400 ml-0.5">{{ $r[3] }}</span>
                                            </td>
                                            <td class="px-3 py-2 text-right font-medium text-slate-600">{{ $fmt($r[1]) }}</td>
                                            <td class="px-3 py-2 text-right font-bold text-slate-800">{{ $fmt($r[2]) }}</td>
                                            <td class="px-3 py-2 text-right {{ $pct === null ? 'text-slate-400' : ($pct !== null && (
                                                    ($r[4] === 'up' && $pct >= 0) || ($r[4] === 'down' && $pct <= 0)
                                                ) ? 'text-emerald-600' : 'text-rose-600') }}">
                                                {{ $pctStr ?: '—' }}
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        <div class="text-xs text-slate-500">
                            Факт хранился в «чёрном ящике» датасета (actual_results) и вскрыт после прогона
                            системы — система не подгонялась под факт. Параметры прогона: скорость
                            {{ ($cmp['parameters']['avg_speed'] ?? '—') }} км/ч, погрузка
                            {{ ($cmp['parameters']['avg_load_time'] ?? '—') }} мин, разгрузка
                            {{ ($cmp['parameters']['avg_unload_time'] ?? '—') }} мин.
                        </div>
                    @else
                        <div class="text-center text-gray-500 py-8">
                            <i class="fas fa-scale-balanced text-3xl text-gray-300 mb-2"></i>
                            <p>Результата сравнения нет.</p>
                            <p class="text-xs mt-1">Нажмите «Сравнить с фактом» в демо-блоке.</p>
                        </div>
                    @endif
                </div>
                <div class="p-4 border-t flex justify-end sticky bottom-0 bg-white">
                    <button wire:click="closeComparisonModal" class="px-4 py-2 bg-slate-200 text-slate-700 rounded-md uppercase text-sm">Закрыть</button>
                </div>
            </div>
        </div>
    @endif

{{-- Модалки «Заявки» (создать + детали) — общий partial с панелью мастера (одно содержание) --}}
@include('livewire.shared._order-modals')