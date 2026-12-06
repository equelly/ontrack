@php
    // Карточка одного AiAlert — выносится в отдельный компонент для читаемости.
    // Принимает $alert (App\Models\AiAlert).

    // Иконка и цвет акцента по типу алерта
    $typeMeta = [
        'truck_anomaly'         => ['icon' => 'fa-truck',                'color' => 'text-red-600',   'bg' => 'bg-red-50'],
        'productivity_drop'    => ['icon' => 'fa-chart-line',           'color' => 'text-amber-600', 'bg' => 'bg-amber-50'],
        'empty_run_high'       => ['icon' => 'fa-route',                'color' => 'text-purple-600','bg' => 'bg-purple-50'],
        'zone_overflow'        => ['icon' => 'fa-layer-group',         'color' => 'text-blue-600',  'bg' => 'bg-blue-50'],
        'zone_volume_action'   => ['icon' => 'fa-triangle-exclamation','color' => 'text-amber-600', 'bg' => 'bg-amber-50'],
        'avg_distance_high'    => ['icon' => 'fa-arrows-left-right-to-line', 'color' => 'text-cyan-600', 'bg' => 'bg-cyan-50'],
        'balance_suggestion'   => ['icon' => 'fa-scale-balanced',      'color' => 'text-indigo-600','bg' => 'bg-indigo-50'],
        'maintenance_predict'  => ['icon' => 'fa-wrench',               'color' => 'text-orange-600','bg' => 'bg-orange-50'],
    ];
    $meta = $typeMeta[$alert->type] ?? ['icon' => 'fa-bell', 'color' => 'text-slate-600', 'bg' => 'bg-slate-50'];

    // Цвет severity для бейджа
    $severityMeta = [
        'critical' => ['label' => 'КРИТИЧНО',  'class' => 'bg-red-600 text-white'],
        'warning'   => ['label' => 'ВНИМАНИЕ', 'class' => 'bg-amber-500 text-white'],
        'info'      => ['label' => 'ИНФО',     'class' => 'bg-blue-500 text-white'],
    ];
    $sev = $severityMeta[$alert->severity] ?? $severityMeta['info'];

    // Метрики из data — выводим как мини-карточки
    // Для каждого типа — свои человекочитаемые подписи
    $metrics = [];
    $data = $alert->data ?? [];
    // Для некоторых типов алертов заголовок/сообщение пересчитываются по ЖИВЫМ
    // данным из БД (см. case 'zone_volume_action'). Иначе null → fallback на $alert->title/message.
    $liveTitle = null;
    $liveMessage = null;
    switch ($alert->type) {
        case 'truck_anomaly':
            if (isset($data['current_minutes']))  $metrics[] = ['label' => 'Текущее',  'value' => $data['current_minutes'] . ' мин', 'highlight' => true];
            if (isset($data['average_minutes'])) $metrics[] = ['label' => 'Норма',     'value' => $data['average_minutes'] . ' мин'];
            if (isset($data['deviation_pct']))   $metrics[] = ['label' => 'Отклонение','value' => '+' . $data['deviation_pct'] . '%', 'danger' => true];
            if (isset($data['z_score']))         $metrics[] = ['label' => 'z-score',  'value' => $data['z_score']];
            break;
        case 'productivity_drop':
            if (isset($data['current_minutes']))  $metrics[] = ['label' => 'Текущее',  'value' => $data['current_minutes'] . ' мин', 'highlight' => true];
            if (isset($data['average_minutes'])) $metrics[] = ['label' => 'Норма',     'value' => $data['average_minutes'] . ' мин'];
            if (isset($data['deviation_pct']))   $metrics[] = ['label' => 'Отклонение','value' => '+' . $data['deviation_pct'] . '%', 'danger' => true];
            break;
        case 'empty_run_high':
            if (isset($data['total_empty_km']))  $metrics[] = ['label' => 'Холостой',  'value' => $data['total_empty_km'] . ' км', 'danger' => true];
            if (isset($data['total_loaded_km'])) $metrics[] = ['label' => 'Гружёный',  'value' => $data['total_loaded_km'] . ' км'];
            if (isset($data['empty_pct']))        $metrics[] = ['label' => '% холостого','value' => $data['empty_pct'] . '%', 'highlight' => true];
            if (isset($data['trips_count']))      $metrics[] = ['label' => 'Рейсов',    'value' => $data['trips_count']];
            break;
        case 'zone_overflow':
            if (isset($data['fill_pct']))           $metrics[] = ['label' => 'Заполнено',   'value' => $data['fill_pct'] . '%', 'danger' => $data['fill_pct'] > 90];
            if (isset($data['volume']))             $metrics[] = ['label' => 'Объём',       'value' => round($data['volume'], 1) . ' м³'];
            if (isset($data['capacity']))           $metrics[] = ['label' => 'Вместимость', 'value' => round($data['capacity'], 1) . ' м³'];
            if (isset($data['hours_to_overflow']))  $metrics[] = ['label' => 'До переполнения', 'value' => $data['hours_to_overflow'] . ' ч', 'highlight' => $data['hours_to_overflow'] < 3];
            break;
        case 'zone_volume_action':
            // Мало материала в зоне — берём ЖИВЫЕ данные из БД (а не снапшот $alert->data):
            // zone.volume обновляется в реальном времени при каждой разгрузке
            // (TruckStatusService::onCompleted → $zone->increment('volume', ...)),
            // а алерт обновляется часовым cron ai:analyze-fleet → снапшот успевает
            // устареть и расходится с панелью диспетчера, которая читает live $zone->volume.
            $liveZone = ($alert->entity_type === 'zone' && $alert->entity_id)
                ? \App\Models\Zone::with('rocks')->find($alert->entity_id)
                : null;
            if ($liveZone) {
                $liveVolume   = (float) ($liveZone->volume ?? 0);
                $liveDelivery = (bool) $liveZone->delivery;
            } else {
                // Зона удалена — fallback на снапшот
                $liveVolume   = (float) ($data['volume'] ?? 0);
                $liveDelivery = (bool) ($data['delivery'] ?? false);
            }
            $liveThreshold = (float) ($data['threshold'] ?? 760);
            $liveVertushki = $liveVolume > 0
                ? (int) \App\Support\VolumeConverter::toVertushki($liveVolume, 0)
                : 0;

            $metrics[] = ['label' => 'Объём',      'value' => round($liveVolume, 0) . ' м³', 'danger' => true];
            $metrics[] = ['label' => 'Порог',      'value' => round($liveThreshold, 0) . ' м³'];
            $metrics[] = ['label' => 'Вертушек',   'value' => max(0, $liveVertushki)];
            $metrics[] = ['label' => 'Готовность', 'value' => $liveDelivery ? '✅ Активна' : '⚠ Не активна', 'highlight' => $liveDelivery, 'danger' => !$liveDelivery];

            // Живой заголовок + сообщение с актуальным объёмом + материалом (если зона жива).
            // Иначе — остаётся null → карточка покажет $alert->title/message (снапшот).
            if ($liveZone) {
                $rockNames = $liveZone->rocks->pluck('name_rock')->filter()->unique()->implode(', ');
                $material  = $rockNames !== '' ? $rockNames : 'материал';
                $liveTitle = "Мало материала ({$material}) в зоне: {$liveZone->name_zone} — "
                    . round($liveVolume) . " м³ (< порога " . round($liveThreshold) . ")";
                $deliveryNote = $liveDelivery
                    ? '→ Зона подготовлена — нужно подвозить больше'
                    : '→ Зону нужно подготовить для завозки горной массы';
                $liveMessage = "В зоне " . round($liveVolume, 0) . " м³ (порог " . round($liveThreshold, 0)
                    . " м³, ≈ " . max(0, $liveVertushki) . " вертушек). " . $deliveryNote;
            }
            break;
        case 'avg_distance_high':
            // Среднее расстояние > порога — выводим факт/порог/рейсов/суммарно
            if (isset($data['avg_distance']))   $metrics[] = ['label' => 'Фактическое', 'value' => $data['avg_distance'] . ' км', 'danger' => true];
            if (isset($data['threshold']))      $metrics[] = ['label' => 'Порог',      'value' => $data['threshold'] . ' км'];
            if (isset($data['trips_count']))    $metrics[] = ['label' => 'Рейсов в смене', 'value' => $data['trips_count']];
            if (isset($data['total_distance'])) $metrics[] = ['label' => 'Общий пробег',   'value' => $data['total_distance'] . ' км'];
            break;
        case 'balance_suggestion':
            // Балансировка парка — выводим самосвалы (факт vs треб), заявки, посты
            $minersData = $data['miners_analysis'] ?? [];
            $ordersData = $data['orders_analysis'] ?? [];
            $postsData = $data['posts_analysis'] ?? [];
            if (isset($minersData['total_current']))     $metrics[] = ['label' => 'Самосвалов факт', 'value' => $minersData['total_current']];
            if (isset($minersData['total_recommended']))  $metrics[] = ['label' => 'Требуется',     'value' => $minersData['total_recommended']];
            if (isset($minersData['total_diff']))          $metrics[] = ['label' => 'Перекос',       'value' => ($minersData['total_diff'] > 0 ? '+' : '') . $minersData['total_diff'], 'danger' => abs($minersData['total_diff']) >= 2];
            if (isset($ordersData['active_with_estimate'])) $metrics[] = ['label' => 'Заявок с оценкой', 'value' => $ordersData['active_with_estimate']];
            if (isset($ordersData['total_estimated_hours'])) $metrics[] = ['label' => 'Объём работ', 'value' => $ordersData['total_estimated_hours'] . ' ч'];
            if (isset($postsData['free']))                  $metrics[] = ['label' => 'Свободно постов', 'value' => $postsData['free'] . ' / ' . ($postsData['total'] ?? 0), 'highlight' => $postsData['free'] > 0];
            break;
        case 'maintenance_predict':
            if (isset($data['trend_pct']))             $metrics[] = ['label' => 'Рост времени', 'value' => '+' . $data['trend_pct'] . '%', 'danger' => true];
            if (isset($data['last5_avg_minutes']))     $metrics[] = ['label' => 'Текущее',     'value' => $data['last5_avg_minutes'] . ' мин', 'highlight' => true];
            if (isset($data['prev5_avg_minutes']))    $metrics[] = ['label' => 'Прошлое',      'value' => $data['prev5_avg_minutes'] . ' мин'];
            if (isset($data['moto_hours_since_to']))   $metrics[] = ['label' => 'Мото-часы',    'value' => $data['moto_hours_since_to'] . ' ч'];
            break;
    }

    // Ссылка на связанную сущность.
    // «К самосвалу #N» убрано: truck-алерты (Аномалия рейса, Риск поломки)
    // направляются напрямую водителю самосвала (AiAlert::DRIVER_ONLY_TYPES) и
    // видны только в его панели — ссылка на «свой» самосвал там избыточна
    // (номер уже в заголовке: «Риск поломки: самосвал X (#N)» / «Аномалия
    // времени рейса: самосвал X»). У диспетчера/мастера truck-алертов нет вовсе.
    // Miner/zone-ссылки оставлены — эти алерты fleet-level, видны диспетчеру/
    // мастеру, и переход к забою/зоне полезен.
    $entityLink = null;
    if ($alert->entity_type === 'miner' && $alert->entity_id) {
        $entityLink = ['label' => 'К забою #' . $alert->entity_id, 'icon' => 'fa-hard-hat'];
    } elseif ($alert->entity_type === 'zone' && $alert->entity_id) {
        $entityLink = ['label' => 'К зоне', 'icon' => 'fa-map-marker-alt'];
    }
@endphp

<div wire:key="alert-{{ $alert->id }}" class="p-4 {{ $alert->status === 'new' ? $meta['bg'] . ' border-l-4 ' . 'border-' . ($alert->severity === 'critical' ? 'red-500' : 'amber-500') : 'bg-white' }} hover:bg-slate-50 transition">
    {{-- Header: иконка + бейдж severity + время --}}
    <div class="flex items-center gap-2 mb-2">
        <i class="fas {{ $meta['icon'] }} {{ $meta['color'] }} text-base"></i>
        <span class="px-2 py-0.5 text-[10px] font-bold rounded {{ $sev['class'] }}">
            {{ $sev['label'] }}
        </span>
        @if($alert->status === 'new')
            <span class="w-2 h-2 bg-red-500 rounded-full animate-pulse" title="Новый"></span>
        @endif
        <small class="text-gray-400 ml-auto" title="создан: {{ $alert->created_at->format('d.m.Y H:i') }}">
            {{ $alert->data['sim_time'] ?? $alert->created_at->format('d.m H:i') }}
        </small>
    </div>

    {{-- Заголовок --}}
    <p class="text-sm font-bold text-gray-800 leading-snug mb-2">{{ $liveTitle ?? $alert->title }}</p>

    {{-- Метрики из data — выводим как мини-карточки, только если есть --}}
    @if(!empty($metrics))
    <div class="grid grid-cols-2 gap-1.5 mb-2.5">
        @foreach($metrics as $m)
            <div class="px-2 py-1 bg-white border {{ $m['danger'] ?? false ? 'border-red-300 bg-red-50' : ($m['highlight'] ?? false ? 'border-emerald-300 bg-emerald-50' : 'border-slate-200 bg-slate-50') }} rounded text-center">
                <p class="text-[10px] text-gray-500 uppercase font-semibold leading-none mb-0.5">{{ $m['label'] }}</p>
                <p class="text-sm font-bold {{ $m['danger'] ?? false ? 'text-red-700' : ($m['highlight'] ?? false ? 'text-emerald-700' : 'text-gray-800') }}">{{ $m['value'] }}</p>
            </div>
        @endforeach
    </div>
    @endif

    {{-- Сообщение с переносами (whitespace-pre-line сохраняет \n из PHP) --}}
    <p class="text-xs text-gray-600 leading-relaxed mb-2 whitespace-pre-line">{{ $liveMessage ?? $alert->message }}</p>

    {{-- Footer: кнопки действий --}}
    <div class="flex items-center justify-between gap-2 pt-1">
        @if($alert->status === 'new')
            <button wire:click="acknowledgeAlert({{ $alert->id }})"
                    wire:target="acknowledgeAlert({{ $alert->id }})" wire:loading.attr="disabled"
                    class="px-2.5 py-1 bg-emerald-100 text-emerald-700 hover:bg-emerald-200 rounded-md text-xs font-semibold transition whitespace-nowrap flex items-center gap-1">
                <i class="fas fa-check"></i>
                <span wire:target="acknowledgeAlert({{ $alert->id }})" wire:loading.remove>Подтвердить</span>
                <span wire:target="acknowledgeAlert({{ $alert->id }})" wire:loading>...</span>
            </button>
        @else
            <span class="text-xs text-emerald-600 flex items-center gap-1">
                <i class="fas fa-check-circle"></i> Подтверждено
            </span>
        @endif

        @if($entityLink)
            <span class="text-xs text-slate-400 flex items-center gap-1">
                <i class="fas {{ $entityLink['icon'] }}"></i>{{ $entityLink['label'] }}
            </span>
        @endif
    </div>
</div>