<?php

namespace App\Livewire\Traits\Dispatcher;

use App\Models\Truck;
use App\Models\Miner;
use App\Models\TruckTrip;
use App\Models\MiningOrder;
use App\Models\TripPause;
use App\Models\TruckPlannedTask;
use App\Models\Dump;
use App\Models\Zone;
use App\Enums\Truck\TruckPlannedTaskType;
use App\Services\Demo\DemoScenario;
use App\Support\VolumeConverter;

trait WithAnalytics
{
    // =========================================
    // СТАТИСТИКА
    // =========================================

    public function getPlannedDistanceStatsProperty(): array
    {
        // Получаем активные маршруты с расстоянием
        $activeOrders = MiningOrder::where('active', true)
            ->whereNotNull('distance_km')
            ->get();

        $avgDistance = $activeOrders->avg('distance_km');

        return [
            'avg_distance' => $avgDistance ? round($avgDistance, 1) : '—',
            'total_orders' => $activeOrders->count(),
        ];
    }

    /**
     * Статистика холостого пробега по парку за смену.
     *
     * Считает:
     *   - total_empty_run — суммарный холостой пробег всех самосвалов (км)
     *   - total_loaded — суммарный гружёный пробег (км)
     *   - efficiency — коэффициент эффективности (% гружёного от общего)
     *   - trips_count — количество завершённых рейсов
     */
    public function getEmptyRunStatsProperty(): array
    {
        $shiftService = app(\App\Services\ShiftService::class);
        $shift = $shiftService->getCurrentShift();

        if (!is_array($shift)) {
            return [
                'total_empty_run' => 0,
                'total_loaded'    => 0,
                'efficiency'      => 0,
                'trips_count'     => 0,
            ];
        }

        $trips = \App\Models\TruckTrip::whereBetween('created_at', [$shift['start_time'], $shift['end_time']])
            ->whereNotNull('completed_at')
            ->get();

        $totalEmpty = $trips->sum('empty_run_km');
        $totalLoaded = $trips->sum('distance_km');
        $totalAll = $totalEmpty + $totalLoaded;

        return [
            'total_empty_run' => round($totalEmpty, 1),
            'total_loaded'    => round($totalLoaded, 1),
            'efficiency'      => $totalAll > 0 ? round(($totalLoaded / $totalAll) * 100, 1) : 0,
            'trips_count'     => $trips->count(),
        ];
    }

    // =========================================
    // ПРОСТОИ И ЗАДЕРЖКИ
    // =========================================

    public function getPauseStatsProperty(): array
    {
        $query = TripPause::with(['truck', 'trip'])
            ->orderBy('started_at', 'desc');

        // Период
        $periodLabel = 'За смену';
        switch ($this->pausePeriod) {
            case 'today':
                $query->whereDate('started_at', today());
                $periodLabel = 'За сегодня';
                break;
            case 'week':
                $query->where('started_at', '>=', now()->subWeek());
                $periodLabel = 'За неделю';
                break;
            case 'month':
                $query->where('started_at', '>=', now()->subMonth());
                $periodLabel = 'За месяц';
                break;
            default: // shift
                // Для смены берём последние 12 часов (покрывает ночную смену)
                $shiftStart = now()->subHours(12);
                if ($shiftStart->isYesterday()) {
                    $query->where('started_at', '>=', $shiftStart);
                } else {
                    $query->where('started_at', '>=', now()->startOfDay());
                }
                $periodLabel = 'За смену';
        }

        // Фильтр по типам
        if (!empty($this->pauseTypes)) {
            $query->whereIn('type', $this->pauseTypes);
        }

        $pauses = $query->get();

        // Группировка по типам
        $byType = $pauses->groupBy('type')->map(function ($group, $type) {
            $totalSeconds = $group->sum(function ($p) {
                return $p->getCurrentDuration();
            });
            return [
                'type' => $type,
                'label' => TripPause::typeLabel($type),
                'count' => $group->count(),
                'total_seconds' => $totalSeconds,
                'total_formatted' => $this->formatSeconds($totalSeconds),
            ];
        })->values();

        $totalSeconds = $pauses->sum(function ($p) {
            return $p->getCurrentDuration();
        });

        return [
            'pauses' => $pauses,
            'total_count' => $pauses->count(),
            'total_seconds' => $totalSeconds,
            'total_formatted' => $this->formatSeconds($totalSeconds),
            'active_count' => $pauses->whereNull('ended_at')->count(),
            'by_type' => $byType,
            'period_label' => $periodLabel,
        ];
    }

    private function formatSeconds(int $seconds): string
    {
        $hours = floor($seconds / 3600);
        $minutes = floor(($seconds % 3600) / 60);

        if ($hours > 0) {
            return "{$hours}ч {$minutes}м";
        }
        return "{$minutes}м";
    }

    private function formatMinutes(int $minutes): string
    {
        $hours = floor($minutes / 60);
        $mins = $minutes % 60;

        if ($hours > 0) {
            return "{$hours}ч {$mins}м";
        }
        return "{$mins}м";
    }

    // =========================================
    // АНАЛИТИКА СКОРОСТЕЙ ПО МАРШРУТАМ
    // =========================================

    /**
     * Получить среднюю скорость по маршрутам за текущую смену
     */
    public function getRouteSpeedsProperty(): array
    {
        // Sim-окно смены (today 07:30) — симулятор ставит completed_at в сим-времени,
        // не в реальном now(). См. getShiftStartForAnalytics().
        $shiftStart = $this->getShiftStartForAnalytics();

        // Получаем завершённые рейсы за смену с данными о времени перевозки
        $trips = TruckTrip::with(['miner', 'dump', 'miningOrder'])
            ->whereNotNull('completed_at')
            ->where('completed_at', '>=', $shiftStart)
            ->whereNotNull('loaded_at')
            ->whereNotNull('unloading_started_at')
            ->get();

        if ($trips->isEmpty()) {
            return [];
        }

        // Группируем по маршруту (забой → перегрузка)
        $routeStats = $trips->groupBy(function ($trip) {
            $minerName = $trip->miner?->name_miner ?? 'Неизвестный забой';
            $dumpName = $trip->dump?->name_dump ?? 'Неизвестная перегрузка';
            return "{$minerName} → {$dumpName}";
        })->map(function ($routeTrips, $routeName) {
            $totalDistance = 0;
            $totalTransportingSeconds = 0;

            foreach ($routeTrips as $trip) {
                // trip->distance_km → miningOrder → MinerDumpDistance → 0.
                // ВАЖНО: проверка <= 0, а не ?? — колонка NOT NULL default 0,
                // при записанном нуле ?? фолбэк не сработает и все маршруты
                // покажут 0 км (см. tripDistanceKm).
                $totalDistance += $this->tripDistanceKm($trip);
                $totalTransportingSeconds += $trip->getTransportingSeconds();
            }

            $avgSpeed = $totalTransportingSeconds > 0
                ? round($totalDistance / ($totalTransportingSeconds / 3600), 1)
                : 0;

            return [
                'route' => $routeName,
                'avg_speed' => $avgSpeed,
                'trips_count' => $routeTrips->count(),
                'total_distance' => round($totalDistance, 1),
            ];
        })->sortBy('avg_speed')->values()->toArray(); // Сортируем по скорости (проблемные вверху)

        return $routeStats;
    }

    /**
     * Дистанция рейса (км) с полным фолбэком:
     * trip->distance_km → miningOrder->distance_km → MinerDumpDistance (miner+dump) → 0.
     *
     * Проверка <= 0, а НЕ ?? — колонка distance_km NOT NULL с default 0: при
     * записанном нуле `??` не сработает и вернёт 0, хотя у заявки/в справочнике
     * расстояние есть. Та же цепочка, что в KPI-блоке ниже и getStatsByPeriod —
     * теперь единая для таблицы скоростей и почасовых графиков пробега.
     */
    protected function tripDistanceKm(\App\Models\TruckTrip $trip): float
    {
        $km = (float) ($trip->distance_km ?? 0);
        if ($km <= 0 && $trip->miningOrder?->distance_km) {
            $km = (float) $trip->miningOrder->distance_km;
        }
        if ($km <= 0 && $trip->miner_id && $trip->dump_id) {
            $dist = \App\Models\MinerDumpDistance::where('miner_id', $trip->miner_id)
                ->where('dump_id', $trip->dump_id)
                ->value('distance_km');
            if ($dist !== null) {
                $km = (float) $dist;
            }
        }
        return $km;
    }

    /**
     * Тренды для вкладки Аналитика:
     *   - Добыча по часам (объём + количество рейсов)
     *   - Простои по типам (для pie chart)
     *   - Эффективность по часам (гружёный vs холостой пробег)
     *   - KPI: общий объём, рейсов, ср. скорость, эффективность, общее время простоев
     *
     * Используется в main-dispatcher-panel.blade.php → tab='analyticsTab'
     */
    public function getAnalyticsTrendsProperty(): array
    {
        // Sim-окно смены (today 07:30) — симулятор ставит completed_at в сим-времени,
        // не в реальном now(). См. getShiftStartForAnalytics().
        $shiftStart = $this->getShiftStartForAnalytics();

        // Все завершённые рейсы за смену
        $trips = TruckTrip::with(['miner', 'dump', 'miningOrder', 'rock'])
            ->whereNotNull('completed_at')
            ->where('completed_at', '>=', $shiftStart)
            ->get();

        // === 1. ДОБЫЧА ПО ЧАСАМ ===
        // Группируем по часу завершения рейса
        $hours = [];
        $currentHour = (int) $shiftStart->format('H');
        for ($i = 0; $i < 12; $i++) {
            $h = ($currentHour + $i) % 24;
            $hours[] = $h;
        }

        $volumeByHour = array_fill_keys($hours, 0);
        $tripsByHour   = array_fill_keys($hours, 0);

        foreach ($trips as $trip) {
            $tripHour = (int) $trip->completed_at->format('H');
            if (array_key_exists($tripHour, $volumeByHour)) {
                $volumeByHour[$tripHour] += $trip->volumeM3();
                $tripsByHour[$tripHour]++;
            }
        }

        // Округляем объёмы
        $volumeByHour = array_map(fn($v) => round($v, 1), $volumeByHour);

        // === 2. ПРОСТОИ ПО ТИПАМ (за смену): САМОСВАЛЫ + ЗАБОИ ===
        // Окно — с начала суток, а не с 07:30: ловит и сим-паузы текущего
        // прогона (07:30–19:30), и REAL-паузы старых прогонов до unified-патча.
        // В простой попадает ВСЁ кроме рабочего состояния: у самосвалов —
        // очереди/поломки/задержки/заправка/ТО (trip_pauses), у забоев — всё
        // кроме «в работе» (miner_pauses: поломка/обслуживание/разбор/подъезд).
        $dayStart = $shiftStart->copy()->startOfDay();
        $pauses = TripPause::where('started_at', '>=', $dayStart)->get();
        $pauseByType = [];
        foreach ($pauses as $pause) {
            $type = $pause->type; // TripPauseType enum (после cast)
            $seconds = $pause->getCurrentDuration();
            // ВАЖНО: enum нельзя как array key — используем ->value; префикс
            // 'truck|' не даёт склеиться с одноимённым типом забоя (Поломка ТС
            // и Поломка экскаватора — разные сегменты диаграммы).
            $typeKey = 'truck|' . ($type?->value ?? 'unknown');
            if (!isset($pauseByType[$typeKey])) {
                $pauseByType[$typeKey] = [
                    'type'   => $type?->value,
                    'label'  => TripPause::typeLabel($type) . ' (самосвал)',
                    'count'  => 0,
                    'seconds' => 0,
                ];
            }
            $pauseByType[$typeKey]['count']++;
            $pauseByType[$typeKey]['seconds'] += $seconds;
        }

        // Простои забоев: MinerStatusService пишет их при уходе из статуса
        // «в работе» (поломка/обслуживание/разбор/подъезд/переезд) и закрывает
        // при возврате в работу.
        $minerPauses = \App\Models\MinerPause::with('miner')->where('started_at', '>=', $dayStart)->get();
        foreach ($minerPauses as $minerPause) {
            $typeKey = 'miner|' . $minerPause->type;
            if (!isset($pauseByType[$typeKey])) {
                $pauseByType[$typeKey] = [
                    'type'   => $minerPause->type,
                    'label'  => \App\Models\MinerPause::typeLabel($minerPause->type) . ' (экскаватор)',
                    'count'  => 0,
                    'seconds' => 0,
                ];
            }
            $pauseByType[$typeKey]['count']++;
            $pauseByType[$typeKey]['seconds'] += $minerPause->getCurrentDuration();
        }

        // Сортируем по убыванию секунд
        usort($pauseByType, fn($a, $b) => $b['seconds'] <=> $a['seconds']);

        $totalPauseSeconds = array_sum(array_column($pauseByType, 'seconds'));

        // === 3. ЭФФЕКТИВНОСТЬ ПО ЧАСАМ ===
        // ВАЖНО: гружёный и холостой пробег — это ФИЗИЧЕСКИ ОДНО И ТО ЖЕ РАССТОЯНИЕ
        // (по одной дороге туда и обратно). Источник правды — mining_orders.distance_km,
        // который = miner_dump_distances.distance_km (синхронизированы при создании/редактировании).
        //
        // Поэтому:
        //   loaded_km = mining_orders.distance_km (от забоя до отвала)
        //   empty_km = mining_orders.distance_km (от отвала до забоя — та же дорога)
        // Они всегда равны — это правильно для физики.
        //
        // Если бы расстояние было разным — это означало бы что самосвал едет по разным
        // дорогам туда и обратно, что не наш случай.
        //
        // Эффективность (loaded / (loaded + empty)) всегда будет ~50% — это нормально
        // для симметричных маршрутов. Используется для проверки: если сильно отличается
        // от 50% — значит данные в miner_dump_distances расходятся с mining_orders.distance_km.
        $loadedKmByHour = array_fill_keys($hours, 0);
        $emptyKmByHour  = array_fill_keys($hours, 0);
        $inconsistentTrips = 0; // trips где mining_orders.distance_km ≠ empty_run_km (расхождение данных)

        foreach ($trips as $trip) {
            $tripHour = (int) $trip->completed_at->format('H');
            if (array_key_exists($tripHour, $loadedKmByHour)) {
                // Источник правды — trip->distance_km (зафиксирован при создании рейса),
                // фолбэки — tripDistanceKm(): miningOrder → MinerDumpDistance.
                $tripDistance = $this->tripDistanceKm($trip);
                $loadedKmByHour[$tripHour] += $tripDistance;
                // empty_run_km в БД должен быть = tripDistance (синхронизировано).
                // Если не равно — расхождение данных в БД (был ручной ввод расстояния).
                $tripEmptyRun = $trip->empty_run_km !== null ? (float) $trip->empty_run_km : $tripDistance;
                if (abs($tripEmptyRun - $tripDistance) > 0.01) {
                    $inconsistentTrips++;
                }
                $emptyKmByHour[$tripHour] += $tripEmptyRun;
            }
        }

        $loadedKmByHour = array_map(fn($v) => round($v, 1), $loadedKmByHour);
        $emptyKmByHour  = array_map(fn($v) => round($v, 1), $emptyKmByHour);

        // === 4. KPI ===
        $totalVolume    = round($trips->sum(fn ($trip) => $trip->volumeM3()), 1);
        $totalTrips     = $trips->count();
        // loaded: trip->distance_km → MiningOrder->distance_km → MinerDumpDistance
        // (по miner_id+dump_id) → 0. Цепочка фолбэков идентична блоку «Рейсы парка
        // за смену» (getStatsByPeriod): проверка <= 0, а не ?? — иначе при
        // distance_km=0 (не null) фолбэк не сработает и KPI покажет 0, хотя в блоке
        // рейсов расстояние есть.
        $totalLoadedKm  = round($trips->sum(function ($t) {
            $km = (float) ($t->distance_km ?? 0);
            if ($km <= 0 && $t->miningOrder?->distance_km) {
                $km = (float) $t->miningOrder->distance_km;
            }
            if ($km <= 0 && $t->miner_id && $t->dump_id) {
                $dist = \App\Models\MinerDumpDistance::where('miner_id', $t->miner_id)
                    ->where('dump_id', $t->dump_id)->value('distance_km');
                $km = $dist !== null ? (float) $dist : 0;
            }
            return $km;
        }), 1);
        // empty = loaded (та же физическая дорога) — если в БД empty_run_km ≠ distance_km,
        // это расхождение, считаем его как индикатор качества данных
        $totalEmptyKm   = $totalLoadedKm; // по физике — одинаковое расстояние
        $totalAllKm     = $totalLoadedKm + $totalEmptyKm;
        $efficiency     = $totalAllKm > 0
            ? round(($totalLoadedKm / $totalAllKm) * 100, 1)
            : 0;

        // Средняя скорость = расстояние / время порожнего хода (между «получить
        // маршрут» и «прибыл на погрузку»): load_start − started_at.
        // Логика MVP: такты кликает водитель; в симуляторе таймстампы ставятся
        // в сим-времени по целевой скорости 30 км/ч (ShiftSimulator::stampTripTimes).
        // Раньше считалось по getTransportingHours (фаза перевозки, loaded_at) —
        // но loaded_at в симуляции не ставился → avg_speed = 0.
        $speedSum = 0;
        $speedCount = 0;
        foreach ($trips as $t) {
            $distance = (float) ($t->distance_km ?? 0);
            if ($distance <= 0 && $t->miningOrder?->distance_km) {
                $distance = (float) $t->miningOrder->distance_km;
            }
            if ($distance > 0 && $t->started_at && $t->load_start) {
                $travelHours = $t->started_at->diffInMinutes($t->load_start) / 60;
                if ($travelHours > 0) {
                    $speedSum += $distance / $travelHours;
                    $speedCount++;
                }
            }
        }
        $avgSpeed = $speedCount > 0 ? round($speedSum / $speedCount, 1) : 0;

        // === 5. СРЕДНЕЕ РАССТОЯНИЕ: плановое vs фактическое ===
        // Плановое: среднее по активным MiningOrder (как система настроила маршруты)
        // Фактическое: среднее по завершённым рейсам за смену (с fallback на MiningOrder
        // и MinerDumpDistance, как в analyzeAvgTransportDistance)
        $plannedDistances = MiningOrder::where('active', true)
            ->whereNotNull('distance_km')
            ->pluck('distance_km')
            ->map(fn($d) => (float) $d)
            ->filter(fn($d) => $d > 0)
            ->values();
        $avgPlannedDistance = $plannedDistances->isNotEmpty()
            ? round($plannedDistances->avg(), 2)
            : 0;

        // Фактическое — с тем же fallback, что и в AnomalyDetectionService
        $actualDistances = [];
        foreach ($trips as $trip) {
            $dist = (float) ($trip->distance_km ?? 0);
            if ($dist <= 0 && $trip->miningOrder?->distance_km) {
                $dist = (float) $trip->miningOrder->distance_km;
            }
            if ($dist <= 0 && $trip->miner_id && $trip->dump_id) {
                $distFromTable = \App\Models\MinerDumpDistance::where('miner_id', $trip->miner_id)
                    ->where('dump_id', $trip->dump_id)
                    ->value('distance_km');
                if ($distFromTable !== null) {
                    $dist = (float) $distFromTable;
                }
            }
            if ($dist > 0) {
                $actualDistances[] = $dist;
            }
        }
        $avgActualDistance = count($actualDistances) > 0
            ? round(array_sum($actualDistances) / count($actualDistances), 2)
            : 0;

        // Метрики для графиков
        return [
            'kpi' => [
                'total_volume'        => $totalVolume,
                'total_trips'         => $totalTrips,
                'avg_speed'           => $avgSpeed,
                'efficiency_pct'      => $efficiency,
                'total_loaded_km'     => $totalLoadedKm,
                'total_empty_km'      => $totalEmptyKm,
                'avg_distance_planned' => $avgPlannedDistance,
                'avg_distance_actual'  => $avgActualDistance,
                'total_pause_seconds' => $totalPauseSeconds,
                'total_pause_formatted' => $this->formatSeconds($totalPauseSeconds),
                'pauses_count'        => $pauses->count() + $minerPauses->count(),
                // Индикатор качества данных — сколько trip'ов с расхождением между
                // mining_orders.distance_km и truck_trips.empty_run_km.
                // Должно быть 0 — они физически одно и то же расстояние.
                'inconsistent_trips'  => $inconsistentTrips,
            ],
            'hourly' => [
                'labels'         => array_map(fn($h) => sprintf('%02d:00', $h), $hours),
                'volume'         => array_values($volumeByHour),
                'trips_count'    => array_values($tripsByHour),
                'loaded_km'      => array_values($loadedKmByHour),
                'empty_km'       => array_values($emptyKmByHour),
            ],
            'pauses' => [
                'data' => $pauseByType,
                'total_seconds' => $totalPauseSeconds,
                'total_formatted' => $this->formatSeconds($totalPauseSeconds),
            ],
            'shift' => [
                'start' => $shiftStart->format('H:i'),
                'end'   => $shiftStart->copy()->addHours(12)->format('H:i'),
                'label' => $shiftStart->format('H:i') . '–' . $shiftStart->copy()->addHours(12)->format('H:i'),
            ],
        ];
    }

    // =========================================
    // АНАЛИТИКА: ФИЛЬТРЫ + ТАБЛИЦА РЕЙСОВ
    // =========================================

    /**
     * Начало периода для статистики (по фильтру $statsPeriod).
     */
    protected function getStatsPeriodStart(): \Carbon\Carbon
    {
        $now = now();

        return match($this->statsPeriod) {
            'today'  => $now->copy()->startOfDay(),
            'week'   => $now->copy()->startOfWeek(),
            'month'  => $now->copy()->startOfMonth(),
            'year'   => $now->copy()->startOfYear(),
            default  => $this->getShiftStartForAnalytics(),
        };
    }

    /**
     * Начало sim-окна смены для аналитики: today + DemoScenario::SHIFT_START (07:30).
     *
     * Симулятор ставит рейсам completed_at в СИМ-времени (today 07:30–19:30, см.
     * ShiftSimulator::simTime()/stampTripTimes), а НЕ в реальном now(). Поэтому
     * окно смены в аналитике тоже sim-выровнено — иначе вечером (реал ≥ 19:30)
     * shiftStart уезжал на today 19:30 и все сим-рейсы (07:30–19:30) отфильтровывались
     * `where('completed_at','>=',$shiftStart)` → аналитика была пустой «как будто
     * прогона не было». Совпадает с ShiftSimulator::shiftBounds().
     */
    protected function getShiftStartForAnalytics(): \Carbon\Carbon
    {
        return \Carbon\Carbon::today()->setTimeFromTimeString(DemoScenario::SHIFT_START);
    }

    /**
     * Метка периода для отображения в UI.
     */
    public function getStatsPeriodLabelProperty(): string
    {
        return match($this->statsPeriod) {
            'shift' => 'за смену',
            'today' => 'за сегодня',
            'week'  => 'за неделю',
            'month' => 'за месяц',
            'year'  => 'за год',
            default => '',
        };
    }

    /**
     * Сгруппированные рейсы парка по фильтрам.
     *
     * Группировка зависит от $statsGrouping:
     *   - by_miner: экскаватор → отвал → порода
     *   - by_truck: грузовик → экскаватор → порода
     *   - by_rock:  порода → отвал (с агрегацией по экскаваторам/грузовикам)
     */
    public function getStatsByPeriodProperty(): array
    {
        $periodStart = $this->getStatsPeriodStart();

        $query = TruckTrip::whereNotNull('completed_at')
            ->where('completed_at', '>=', $periodStart)
            ->with(['truck', 'miner', 'dump', 'rock', 'miningOrder.dump']);

        // Фильтр по смене
        if ($this->statsShift === 'day') {
            $query->whereTime('completed_at', '>=', '07:30:00')
                  ->whereTime('completed_at', '<', '19:30:00');
        } elseif ($this->statsShift === 'night') {
            $query->where(function ($q) {
                $q->whereTime('completed_at', '>=', '19:30:00')
                  ->orWhereTime('completed_at', '<', '07:30:00');
            });
        }

        // Фильтр по экскаватору
        if ($this->statsMinerId) {
            $query->where('miner_id', $this->statsMinerId);
        }

        $trips = $query->get(['id', 'truck_id', 'miner_id', 'dump_id', 'rock_id',
            'load_volume', 'completed_at', 'mining_order_id', 'distance_km', 'empty_run_km']);

        if ($trips->isEmpty()) {
            return [];
        }

        $grouped = [];

        foreach ($trips as $trip) {
            $minerName = $trip->miner?->name_miner ?? '—';
            $truckNumber = $trip->truck?->number ?? '—';
            $dumpName = $trip->dump?->name_dump ?? $trip->miningOrder?->dump?->name_dump ?? '—';
            $rockName = $trip->rock?->name_rock ?? '—';
            $volume = $trip->volumeM3();

            // Загружённый пробег: trip->distance_km → MiningOrder->distance_km → 0
            // (fallback нужен, т.к. в старых рейсах distance_km мог быть null)
            $loadedKm = (float) ($trip->distance_km ?? 0);
            if ($loadedKm <= 0 && $trip->miningOrder?->distance_km) {
                $loadedKm = (float) $trip->miningOrder->distance_km;
            }

            // Холостой пробег: trip->empty_run_km → MinerDumpDistance (по miner+dump) → loadedKm
            // (fallback нужен, т.к. empty_run_km=null если не было данных при создании trip)
            $emptyKm = $trip->empty_run_km !== null ? (float) $trip->empty_run_km : null;
            if ($emptyKm === null && $trip->miner_id && $trip->dump_id) {
                $distFromTable = \App\Models\MinerDumpDistance::where('miner_id', $trip->miner_id)
                    ->where('dump_id', $trip->dump_id)
                    ->value('distance_km');
                $emptyKm = $distFromTable !== null ? (float) $distFromTable : $loadedKm;
            } elseif ($emptyKm === null) {
                $emptyKm = $loadedKm;
            }

            // Ключ группировки
            $key = match($this->statsGrouping) {
                'by_truck' => "{$truckNumber}|{$minerName}|{$rockName}",
                'by_rock'  => "{$rockName}|{$dumpName}",
                default     => "{$minerName}|{$dumpName}|{$rockName}",
            };

            if (!isset($grouped[$key])) {
                $grouped[$key] = match($this->statsGrouping) {
                    'by_truck' => [
                        'col1_label' => 'Грузовик', 'col1' => $truckNumber,
                        'col2_label' => 'Экскаватор', 'col2' => $minerName,
                        'col3_label' => 'Порода', 'col3' => $rockName,
                    ],
                    'by_rock' => [
                        'col1_label' => 'Порода', 'col1' => $rockName,
                        'col2_label' => 'Отвал', 'col2' => $dumpName,
                        'col3_label' => null, 'col3' => null,
                    ],
                    default => [
                        'col1_label' => 'Экскаватор', 'col1' => $minerName,
                        'col2_label' => 'Отвал', 'col2' => $dumpName,
                        'col3_label' => 'Порода', 'col3' => $rockName,
                    ],
                };
                $grouped[$key]['trips'] = 0;
                $grouped[$key]['volume'] = 0;
                $grouped[$key]['tons'] = 0;
                $grouped[$key]['loaded_km'] = 0;
                $grouped[$key]['empty_km'] = 0;
            }

            $grouped[$key]['trips']++;
            $grouped[$key]['volume'] += $volume;
            // load_volume хранится в ТОННАХ — отдельная колонка «Объём (т)»
            // рядом с м³ (volume = load_volume / density). Двойная величина.
            $grouped[$key]['tons'] += (float) ($trip->load_volume ?? 0);
            $grouped[$key]['loaded_km'] += $loadedKm;
            $grouped[$key]['empty_km'] += $emptyKm;
        }

        $result = array_values($grouped);

        // Округляем
        foreach ($result as &$row) {
            $row['volume'] = round($row['volume'], 1);
            $row['tons'] = round($row['tons'], 1);
            $row['loaded_km'] = round($row['loaded_km'], 1);
            $row['empty_km'] = round($row['empty_km'], 1);
        }

        // Сортировка по col1, потом col3
        usort($result, function ($a, $b) {
            $cmp = strcmp($a['col1'], $b['col1']);
            if ($cmp !== 0) return $cmp;
            return strcmp($a['col3'] ?? '', $b['col3'] ?? '');
        });

        return $result;
    }

    /**
     * Итоги (сумма по всем строкам).
     */
    public function getStatsTotalsProperty(): array
    {
        $rows = $this->stats_by_period;

        return [
            'trips'     => array_sum(array_column($rows, 'trips')),
            'volume'    => round(array_sum(array_column($rows, 'volume')), 1),
            'tons'      => round(array_sum(array_column($rows, 'tons')), 1),
            'loaded_km' => round(array_sum(array_column($rows, 'loaded_km')), 1),
            'empty_km'  => round(array_sum(array_column($rows, 'empty_km')), 1),
        ];
    }

    /**
     * Сверка объёмов: завезено (Σ завершённых рейсов) vs в базе (dumps.delivered_volume).
     *
     * Все-время (не за смену) — проверка, что накопленный аккумулятор в БД
     * соответствует фактической сумме рейсов. Δ ≠ 0 → рассинхрон (дрейф):
     * например, после ручной правки dumps.delivered_volume или сбоев инкремента.
     *
     * Кешируется (Livewire getter); НЕ инвалидится в loadData() — обновляется
     * только кнопкой refreshVolumesReconciliation() (по запросу), чтобы не
     * дёргать тяжёлый Σ-запрос на каждое Echo-событие статуса грузовика.
     *
     * Структура 2D: строки = породы (rocks), колонки = зоны (zones).
     *               Ячейка = Σ load_volume / density (м³). Правая часть —
     *               Итого м³ / Итого т по породе. Сверка с БД — по колонке
     *               (зоне): Σ завезено в зону vs zones.volume.
     *               Завезено (м³) = Σ load_volume / density; Завезено (т) = Σ load_volume;
     *               В БД (м³) = zones.volume (аккумулятор по зоне).
     */
    public function getVolumesReconciliationProperty(): array
    {
        // 2D-агрегация завершённых рейсов: порода × зона.
        // Ячейка — м³ (load_volume / density); дополнительно tons (Σ load_volume).
        // join rocks — для density + name_rock; имя зоны — из Zone::.
        $cells = TruckTrip::whereNotNull('completed_at')
            ->whereNotNull('zone_id')
            ->whereNotNull('rock_id')
            ->leftJoin('rocks', 'rocks.id', '=', 'truck_trips.rock_id')
            ->selectRaw(
                'truck_trips.rock_id as rock_id, truck_trips.zone_id as zone_id, '
                . 'MAX(rocks.name_rock) as rock_name, '
                . 'COUNT(*) as trips, '
                . 'SUM(truck_trips.load_volume) as tons, '
                . 'SUM(truck_trips.load_volume / NULLIF(COALESCE(rocks.density, ?), 0)) as volume_m3',
                [VolumeConverter::defaultDensity()]
            )
            ->groupBy('rock_id', 'zone_id')
            ->get();

        // Все зоны (упорядочены по name_zone) — даже те, куда пока не возили,
        // чтобы сверка по всем zones.volume была полной.
        $allZones = Zone::orderBy('name_zone')->get(['id', 'name_zone', 'volume']);
        $zones = [];
        foreach ($allZones as $zone) {
            $zones[$zone->id] = [
                'id'     => $zone->id,
                'name'   => $zone->name_zone,
                'volume' => (float) $zone->volume,
                'trips'  => 0,
                'm3'     => 0.0,
                'tons'   => 0.0,
            ];
        }

        $rocks   = []; // rock_id => meta
        $cellMap = []; // rock_id => zone_id => [trips, m3, tons]
        foreach ($cells as $c) {
            $rid = $c->rock_id;
            $zid = $c->zone_id;
            if (!isset($rocks[$rid])) {
                $rocks[$rid] = [
                    'id'    => $rid,
                    'name'  => $c->rock_name ?? ('rock #' . $rid),
                    'trips' => 0,
                    'm3'    => 0.0,
                    'tons'  => 0.0,
                ];
            }
            $cellMap[$rid][$zid] = [
                'trips' => (int) $c->trips,
                'm3'    => (float) $c->volume_m3,
                'tons'  => (float) $c->tons,
            ];
            $rocks[$rid]['trips'] += (int) $c->trips;
            $rocks[$rid]['m3']    += (float) $c->volume_m3;
            $rocks[$rid]['tons']  += (float) $c->tons;
            if (isset($zones[$zid])) {
                $zones[$zid]['trips'] += (int) $c->trips;
                $zones[$zid]['m3']    += (float) $c->volume_m3;
                $zones[$zid]['tons']  += (float) $c->tons;
            }
        }

        // Породы — по имени; зоны — уже по name_zone.
        $rocks = collect($rocks)->sortBy('name')->values()->all();
        $zones = collect($zones)->sortBy('name')->values()->all();

        $totTrips = 0;
        $totM3    = 0.0;
        $totT     = 0.0;
        $totDb    = 0.0;
        foreach ($zones as &$z) {
            $z['delta_m3'] = round($z['m3'] - $z['volume'], 1);
            $z['m3']       = round($z['m3'], 1);
            $z['tons']     = round($z['tons'], 1);
            $totTrips += $z['trips'];
            $totM3    += $z['m3'];
            $totT     += $z['tons'];
            $totDb    += $z['volume'];
        }
        unset($z);
        foreach ($rocks as &$r) {
            $r['m3']   = round($r['m3'], 1);
            $r['tons'] = round($r['tons'], 1);
        }
        unset($r);

        return [
            'rocks' => $rocks,
            'zones' => $zones,
            'cells' => $cellMap,
            'totals' => [
                'trips'        => $totTrips,
                'delivered_m3' => round($totM3, 1),
                'delivered_t'  => round($totT, 1),
                'in_db_m3'     => round($totDb, 1),
                'delta_m3'     => round($totM3 - $totDb, 1),
            ],
        ];
    }

    /**
     * Кнопка «Обновить» в карточке сверки объёмов — сбрасывает кеш свойства
     * volumes_reconciliation, чтобы оно пересчиталось на следующем рендере.
     * Не вызывает loadData() → остальные данные (KPI, рейсы, ТО) не трогаются.
     */
    public function refreshVolumesReconciliation(): void
    {
        unset($this->volumes_reconciliation);
    }

    /**
     * Список экскаваторов для фильтра.
     */
    public function getStatsMinersListProperty()
    {
        return Miner::where('status', Miner::STATUS_ACTIVE)
            ->orderBy('name_miner')
            ->pluck('name_miner', 'id');
    }

    // =========================================
    // АНАЛИТИКА: ПРОВЕДЁННЫЕ ТО (по образцу «Рейсов парка»)
    // =========================================

    /**
     * Начало периода для аналитики ТО (по фильтру $maintenanceStatsPeriod).
     */
    protected function getMaintenanceStatsPeriodStart(): \Carbon\Carbon
    {
        $now = now();

        return match($this->maintenanceStatsPeriod) {
            'today'  => $now->copy()->startOfDay(),
            'week'   => $now->copy()->startOfWeek(),
            'month'  => $now->copy()->startOfMonth(),
            'year'   => $now->copy()->startOfYear(),
            default  => $this->getShiftStartForAnalytics(),
        };
    }

    /**
     * Метка периода ТО для отображения в UI.
     */
    public function getMaintenanceStatsPeriodLabelProperty(): string
    {
        return match($this->maintenanceStatsPeriod) {
            'shift' => 'за смену',
            'today' => 'за сегодня',
            'week'  => 'за неделю',
            'month' => 'за месяц',
            'year'  => 'за год',
            default => '',
        };
    }

    /**
     * Список грузовиков для фильтра аналитики ТО.
     */
    public function getMaintenanceStatsTrucksListProperty()
    {
        return Truck::orderBy('number')->pluck('number', 'id');
    }

    /**
     * Карта типов задач → читабельная метка.
     */
    protected function getMaintenanceTaskTypeLabel(TruckPlannedTaskType $type): string
    {
        return match($type) {
            TruckPlannedTaskType::Fueling         => 'Заправка',
            TruckPlannedTaskType::Maintenance     => 'ТО',
            TruckPlannedTaskType::TireInflation   => 'Подкачка шин',
            TruckPlannedTaskType::WheelTightening => 'Обтяжка колёс',
            TruckPlannedTaskType::Inspection      => 'Инспекция',
            default                               => $type->value,
        };
    }

    /**
     * Сгруппированные проведённые ТО по фильтрам.
     *
     * Группировка зависит от $maintenanceStatsGrouping:
     *   - by_truck:   грузовик → тип задачи → пост
     *   - by_type:    тип задачи → грузовик → пост
     *   - by_post:    пост → грузовик → тип задачи
     *   - by_to_type: тип ТО (ТО-1 / ТО-2) → грузовик
     */
    public function getMaintenanceStatsByPeriodProperty(): array
    {
        $periodStart = $this->getMaintenanceStatsPeriodStart();

        $query = TruckPlannedTask::where('completed', true)
            ->whereNotNull('completed_at')
            ->where('completed_at', '>=', $periodStart)
            ->with(['truck', 'servicePost']);

        // Фильтр по смене (по времени завершения)
        if ($this->maintenanceStatsShift === 'day') {
            $query->whereTime('completed_at', '>=', '07:30:00')
                  ->whereTime('completed_at', '<', '19:30:00');
        } elseif ($this->maintenanceStatsShift === 'night') {
            $query->where(function ($q) {
                $q->whereTime('completed_at', '>=', '19:30:00')
                  ->orWhereTime('completed_at', '<', '07:30:00');
            });
        }

        // Фильтр по грузовику
        if ($this->maintenanceStatsTruckId) {
            $query->where('truck_id', $this->maintenanceStatsTruckId);
        }

        // Фильтр по типу задачи
        if ($this->maintenanceStatsTaskType !== 'all') {
            $query->where('task_type', $this->maintenanceStatsTaskType);
        }

        $tasks = $query->get([
            'id', 'truck_id', 'task_type', 'to_type', 'duration_minutes',
            'started_at', 'completed_at', 'service_post_id', 'notes',
        ]);

        if ($tasks->isEmpty()) {
            return [];
        }

        $grouped = [];

        foreach ($tasks as $task) {
            $truckNumber = $task->truck?->number ?? '—';
            $postName    = $task->servicePost?->name ?? '—';
            $typeLabel   = $this->getMaintenanceTaskTypeLabel($task->task_type);
            $toType      = $task->to_type ?: '';
            $plannedDur  = (int) ($task->duration_minutes ?: $task->getDuration());

            // Фактическая длительность
            $actualDur = 0;
            if ($task->started_at && $task->completed_at) {
                $actualDur = (int) \Illuminate\Support\Carbon::parse($task->started_at)
                    ->diffInMinutes($task->completed_at);
            }

            // Ключ и метки колонок зависят от группировки
            $key = match($this->maintenanceStatsGrouping) {
                'by_type'    => "{$typeLabel}|{$truckNumber}|{$postName}",
                'by_post'    => "{$postName}|{$truckNumber}|{$typeLabel}",
                'by_to_type' => trim("{$toType}|{$truckNumber}"),
                default      => "{$truckNumber}|{$typeLabel}|{$postName}",
            };

            if (!isset($grouped[$key])) {
                $grouped[$key] = match($this->maintenanceStatsGrouping) {
                    'by_type' => [
                        'col1_label' => 'Тип',       'col1' => $typeLabel,
                        'col2_label' => 'Грузовик', 'col2' => $truckNumber,
                        'col3_label' => 'Пост',     'col3' => $postName,
                    ],
                    'by_post' => [
                        'col1_label' => 'Пост',       'col1' => $postName,
                        'col2_label' => 'Грузовик',   'col2' => $truckNumber,
                        'col3_label' => 'Тип',        'col3' => $typeLabel,
                    ],
                    'by_to_type' => [
                        'col1_label' => 'Тип ТО',     'col1' => $toType ?: '—',
                        'col2_label' => 'Грузовик',   'col2' => $truckNumber,
                        'col3_label' => null,         'col3' => null,
                    ],
                    default => [
                        'col1_label' => 'Грузовик', 'col1' => $truckNumber,
                        'col2_label' => 'Тип',       'col2' => $typeLabel,
                        'col3_label' => 'Пост',      'col3' => $postName,
                    ],
                };
                $grouped[$key]['count']            = 0;
                $grouped[$key]['planned_minutes']  = 0;
                $grouped[$key]['actual_minutes']   = 0;
                $grouped[$key]['to_types']         = [];
            }

            $grouped[$key]['count']++;
            $grouped[$key]['planned_minutes'] += $plannedDur;
            $grouped[$key]['actual_minutes']  += $actualDur;
            if ($toType && !in_array($toType, $grouped[$key]['to_types'], true)) {
                $grouped[$key]['to_types'][] = $toType;
            }
        }

        $result = array_values($grouped);

        // Округляем и считаем среднее
        foreach ($result as &$row) {
            $row['planned_minutes'] = (int) $row['planned_minutes'];
            $row['actual_minutes']  = (int) $row['actual_minutes'];
            $row['avg_minutes']     = $row['count'] > 0
                ? (int) round($row['actual_minutes'] / $row['count'])
                : 0;
            $row['to_types_label'] = implode(', ', $row['to_types']) ?: '—';
        }
        unset($row);

        // Сортировка по col1, потом col3
        usort($result, function ($a, $b) {
            $cmp = strcmp($a['col1'], $b['col1']);
            if ($cmp !== 0) {
                return $cmp;
            }
            return strcmp($a['col3'] ?? '', $b['col3'] ?? '');
        });

        return $result;
    }

    /**
     * Итоги проведённых ТО.
     */
    public function getMaintenanceStatsTotalsProperty(): array
    {
        $rows = $this->maintenance_stats_by_period;

        return [
            'count'           => array_sum(array_column($rows, 'count')),
            'planned_minutes' => (int) array_sum(array_column($rows, 'planned_minutes')),
            'actual_minutes'  => (int) array_sum(array_column($rows, 'actual_minutes')),
        ];
    }
}