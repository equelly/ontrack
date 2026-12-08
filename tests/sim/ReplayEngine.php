<?php
/**
 * ReplayEngine — replay исторической смены через РЕАЛЬНУЮ логику выбора
 * маршрутов живой системы (Гэп 2 закрыт).
 *
 * Отличия от Simulations/SimulationEngine (упрощённый):
 *   1. Выбор маршрута = RouteAssignmentService::selectByWeightedWRR
 *      (RealWrrScore): wrr_cursor / effective_weight + recent_penalty
 *      + empty_run×0.7 + miner_priority. Качество — K_q (QualityCalculator).
 *   2. Зона выбирается по score, а не «первая подходящая» (как в живой
 *      системе: filterRoutesWithAvailableZones готовит все зоны, WRR выбирает).
 *   3. Холостой пробег считается от фактического места самосвала
 *      (последний отвал разгрузки), а не симметрично.
 *   4. wrr_cursor инкрементится при каждом назначении (WRR-курсор живой системы).
 *   5. Приоритет забоя — recommended trucks: -20 недогруз / +50 перегруз.
 *
 * Standalone (без Laravel): вход — массив-конфиг, выход — метрики в формате
 * CompareSimulation. БД-клей (simulation:import) подготавливает этот массив.
 *
 * Совместимость формата сохранена с SimulationConfig::calculateTripTime:
 *   trip_time = load + transport + unload + empty_run (мин).
 */

namespace App\Sim;

require_once __DIR__ . '/RealWrrScore.php';

final class ReplayEngine
{
    /**
     * Занятость экскаватора = погрузка + подача транспорта под погрузку +
     * подготовка забоя и т.п. — принятый коэффициент 1.5 × времени погрузки.
     * КИО экскаваторов и их простои считаются от этой занятости.
     */
    public const MINER_BUSY_FACTOR = 1.5;

    private array $trucks = [];    // id => состояние
    private array $miners = [];
    private array $zones = [];
    private array $orders = [];     // активные маршруты (справочник пар забой→отвал)
    private array $metrics = [];
    private int $tickMin;

    public function __construct(private array $cfg)
    {
        // cfg:
        //   shift_start_min, shift_minutes, time_step_min
        //   avg_speed, avg_load_time, avg_unload_time
        //   trucks:  [{id, number, capacity_m3}]
        //   miners:  [{id, name, rock_name, load_volume_m3, loading_time_min, recommended_trucks}]
        //   zones:   [{id, dump_id, name, volume, capacity, delivery, accept_rocks[], target_quality, current_accumulated}]
        //   orders:  [{id, miner_id, dump_id, base_weight}]
        //   distances: {miner_id: {dump_id: km}}
        //   events:  [{time_min, entity, entity_id, duration_min}]
        //   zone_buffer: {mode: static|dynamic, default_m3, override_m3{},
        //                 zone_hold_hours (v2), outflow_ema_window (v2)}
        //                 — коридор зоны [B_i, C_i], M1/M2 (нет → реплика)
        $this->tickMin = (int) ($cfg['time_step_min'] ?? 5);
        $this->initState();
    }

    private function initState(): void
    {
        foreach ($this->cfg['trucks'] as $t) {
            $this->trucks[$t['id']] = [
                'id' => $t['id'], 'number' => $t['number'] ?? ('#' . $t['id']),
                'status' => 'free', 'available' => true,
                'available_at' => 0, 'at_dump' => null, // место (отвал) последней разгрузки
                'current_trip' => null,
            ];
        }
        foreach ($this->cfg['miners'] as $m) {
            $this->miners[$m['id']] = [
                'id' => $m['id'], 'name' => $m['name'],
                'rock_name' => $m['rock_name'],
                'load_volume' => (float) ($m['load_volume_m3'] ?? 50),
                'loading_time' => (float) ($m['loading_time_min'] ?? $this->cfg['avg_load_time']),
                'recommended' => (int) ($m['recommended_trucks'] ?? 2),
                'available' => true, 'available_at' => 0,
                'quality_params' => $m['quality_params'] ?? null, // per-rock {"fe":38.5}
            ];
        }
        $this->zoneLastDeliveryAt = [];
        foreach ($this->cfg['zones'] as $z) {
            $this->zones[$z['id']] = [
                'id' => $z['id'], 'dump_id' => $z['dump_id'], 'name' => $z['name'],
                'volume' => (float) ($z['volume'] ?? 0), 'capacity' => (float) ($z['capacity'] ?? 0),
                'delivery' => (bool) ($z['delivery'] ?? true),
                'accept_rocks' => $z['accept_rocks'] ?? [],
                'target_quality' => $z['target_quality'] ?? null,
                'current_accumulated' => $z['current_accumulated'] ?? null,
            ];
            // Голод зоны = минуты с последней доставки; 0 = «с начала смены
            // доставок не было» (голод растёт от старта, а не «null → 0 штрафа»)
            $this->zoneLastDeliveryAt[$z['id']] = 0;
        }
        $this->orders = [];
        foreach ($this->cfg['orders'] as $o) {
            $this->orders[$o['id']] = $o + ['wrr_cursor' => 0, 'last_assigned_at' => null];
        }

        $this->metrics = [
            'total_distance' => 0.0, 'total_empty' => 0.0, 'trips_count' => 0, 'total_volume' => 0.0,
            'truck_busy_time' => array_fill_keys(array_column($this->cfg['trucks'], 'id'), 0),
            'truck_wait_time' => array_fill_keys(array_column($this->cfg['trucks'], 'id'), 0),
            'miner_busy_time' => array_fill_keys(array_column($this->cfg['miners'], 'id'), 0),
            'miner_idle_time' => array_fill_keys(array_column($this->cfg['miners'], 'id'), 0),
        ];
        $this->minerBreakdownMin = array_fill_keys(array_column($this->cfg['miners'], 'id'), 0.0);
        $this->truckBreakdownMin = array_fill_keys(array_column($this->cfg['trucks'], 'id'), 0.0);
    }

    /** @var array<int,float> минуты поломок/ТО/оргпростоев самосвалов (академически — потери) */
    private array $truckBreakdownMin = [];

    /** @var array<int,float> минуты поломок/ТО экскаваторов (для честного простоя) */
    private array $minerBreakdownMin = [];

    /** @var array<int|string,int|null> время последней доставки в зону (для голодания) */
    private array $zoneLastDeliveryAt = [];

    public function run(): array
    {
        $totalTicks = intdiv((int) $this->cfg['shift_minutes'], $this->tickMin);
        for ($tick = 1; $tick <= $totalTicks; $tick++) {
            $now = $tick * $this->tickMin; // минуты от начала смены
            $this->processEvents($now);
            $this->completeTrips($now);
            $this->assignRoutes($now);
            $this->updateIdleMetrics($now);
        }
        return $this->buildResult();
    }

    /** События: недоступность entity на duration (поломка/ТО/простой). */
    private function processEvents(int $now): void
    {
        foreach ($this->trucks as &$tr) {
            if (!$tr['available'] && $now >= $tr['available_at']) {
                $tr['available'] = true;
            }
        }
        foreach ($this->miners as &$mn) {
            if (!$mn['available'] && $now >= $mn['available_at']) {
                $mn['available'] = true;
            }
        }
        unset($tr, $mn);

        foreach ($this->cfg['events'] as $ev) {
            $t = (int) $ev['time_min'];
            if ($t < $now - $this->tickMin || $t >= $now) {
                continue;
            }
            $id = (int) $ev['entity_id'];
            $until = $now + (int) ($ev['duration_min'] ?? 0);
            if ($ev['entity'] === 'truck' && isset($this->trucks[$id])) {
                $this->trucks[$id]['available'] = false;
                $this->trucks[$id]['available_at'] = $until;
                // Академическая формула КИО: поломки/ТО/заправка/оргпростой —
                // ПОТЕРИ, вычитаются из фонда (не прибавляются к занятости).
                $this->truckBreakdownMin[$id] += (int) ($ev['duration_min'] ?? 0);
                if ($this->trucks[$id]['current_trip'] !== null) {
                    // поломка в пути: рейс досрочно завершён (как в живом движке)
                    $this->trucks[$id]['current_trip'] = null;
                    $this->trucks[$id]['status'] = 'free';
                }
            } elseif ($ev['entity'] === 'miner' && isset($this->miners[$id])) {
                $this->miners[$id]['available'] = false;
                $this->miners[$id]['available_at'] = $until;
                // Поломка экскаватора: не «простой ковша», отдельный счёт —
                // иначе простой = фонд − занятость − поломка не сойдётся.
                $this->minerBreakdownMin[$id] += (int) ($ev['duration_min'] ?? 0);
            }
        }
    }

    /** Завершение рейсов + накопление качества зоны (K_q-контур). */
    private function completeTrips(int $now): void
    {
        foreach ($this->trucks as $truckId => &$tr) {
            if ($tr['current_trip'] === null) {
                continue;
            }
            $trip = &$tr['current_trip'];
            if ($now < $trip['will_complete_at']) {
                continue;
            }
            // Рейс завершён
            $this->metrics['total_distance'] += $trip['distance_km'];
            $this->metrics['total_empty'] += $trip['empty_run_km'];
            $this->metrics['total_volume'] += $trip['load_volume'];
            $this->metrics['trips_count']++;
            $this->metrics['truck_busy_time'][$truckId] += $trip['trip_minutes'];
            $this->metrics['miner_busy_time'][$trip['miner_id']] ??= 0;
            $this->metrics['miner_busy_time'][$trip['miner_id']] += $trip['loading_time'];

            $z = &$this->zones[$trip['zone_id']];
            $z['volume'] += $trip['load_volume'];
            // накопленное средневзвешенное качество (QualityCalculator::updateAccumulated)
            if ($z['target_quality'] !== null && $trip['quality_snapshot'] !== null) {
                $z['current_accumulated'] = $this->updateAccumulated(
                    $z['current_accumulated'], $trip['quality_snapshot'], $trip['load_volume']);
            }
            unset($z);

            $tr['status'] = 'free';
            $tr['at_dump'] = $trip['dump_id']; // самосвал теперь на этом отвале
            $tr['current_trip'] = null;
        }
        unset($tr, $trip);
    }

    /**
     * Назначение: РЕАЛЬНЫЙ WRR. Для каждого свободного самосвала — собрать
     * кандидатов (все активные order × доступные зоны) и выбрать минимальный score.
     */
    /** V_ref: эталон масштаба сцены — max L_eff (volume + incoming) по зонам. */
    private float $fleetRefVolumeM3 = 0.0;

    private function assignRoutes(int $now): void
    {
        $freeTrucks = array_filter($this->trucks, fn($t) =>
            $t['status'] === 'free' && $t['available'] === true);
        if ($freeTrucks === []) {
            return;
        }

        // Эталон масштаба сцены для M2-ремапа (max L_eff по зонам): зона у
        // потолка «тяжелеет» на величину самой тяжёлой зоны сцены → на
        // линейке ядра она сравнима с «полной», поток уходит в свободные.
        $ref = 0.0;
        foreach ($this->zones as $zone) {
            $lEff = (float) $zone['volume'] + $this->zoneIncomingM3($zone['id']);
            if ($lEff > $ref) {
                $ref = $lEff;
            }
        }
        $this->fleetRefVolumeM3 = $ref;

        // policy: 'system' — реальный WRR + K_q (живая система);
        //         'dispatcher' — «как без системы»: ближайший отвал,
        //         первая подходящая зона (решения человека-диспетчера).
        $dispatcher = ($this->cfg['policy'] ?? 'system') === 'dispatcher';

        foreach ($freeTrucks as $truckId => $tr) {
            $candidates = $this->buildCandidates($tr, $now);
            if ($candidates === []) {
                continue;
            }
            if ($dispatcher) {
                // «Без системы»: минимум distance_km, зона — первая подходящая
                // ПЛЮС живой лог «человек думает как система»: не гасить
                // голодную зону — диспетчер тоже видит переполнение.
                // Упрощение (полные зоны при сытых ближних — «в демо проще»).
                $best = null;
                foreach ($candidates as $c) {
                    if ($best === null || $c->distanceKm < $best->distanceKm) {
                        $best = $c;
                    }
                }
                $this->assignTrip($truckId, $best, $now);
            } else {
                $choice = RealWrrScore::choose($candidates);
                if ($choice === null) {
                    continue;
                }
                $this->assignTrip($truckId, $candidates[$choice['index']], $now);
            }
        }
    }

    /**
     * Кандидаты = маршруты (order) × зоны. Зона учитывается в score своим K_q —
     * выбор зоны интегрирован в выбор маршрута, как в живой системе.
     */
    private function buildCandidates(array $truck, int $now): array
    {
        $out = [];
        foreach ($this->orders as $ord) {
            $miner = $this->miners[$ord['miner_id']] ?? null;
            if ($miner === null || !$miner['available']) {
                continue;
            }
            $distance = $this->cfg['distances'][$ord['miner_id']][$ord['dump_id']] ?? null;
            if ($distance === null || $distance <= 0) {
                continue;
            }

            // Холостой пробег: отвал последней разгрузки самосвала → забой.
            // Симметрия пар (как miner_dump_distances живой системы).
            $emptyRun = 0.0;
            if ($truck['at_dump'] !== null) {
                foreach ($this->cfg['distances'] as $mId => $dumps) {
                    if ($mId === $ord['miner_id'] && isset($dumps[$truck['at_dump']])) {
                        $emptyRun = (float) $dumps[$truck['at_dump']];
                        break;
                    }
                }
            }

            // Текущее число самосвалов на забое (для miner_priority)
            $current = $this->minersAt($ord['miner_id']);
            $underloaded = $current < $miner['recommended'] - 1;
            $overloaded = $current >= $miner['recommended'];

            foreach ($this->zones as $zone) {
                if ($zone['dump_id'] !== $ord['dump_id'] || !$zone['delivery']) {
                    continue;
                }
                if ($zone['volume'] >= $zone['capacity']) {
                    continue;
                }
                if (!\in_array($miner['rock_name'], $zone['accept_rocks'], true)) {
                    continue;
                }

                // «В пути» в зону: рейсы, которым назначена эта зона, ещё
                // не завершены (L_eff = volume + incoming — «в пути» часть
                // уровня, иначе контроллер перебарщивает пачкой).
                $incoming = $this->zoneIncomingM3($zone['id']);

                // recent_penalty: секунды с последнего назначения маршрута
                $lastAgo = null;
                if ($ord['last_assigned_at'] !== null) {
                    $lastAgo = ($now - $ord['last_assigned_at']) * 60;
                }

                $out[] = new RouteCandidate(
                    orderId: $ord['id'],
                    minerId: $ord['miner_id'],
                    dumpId: $ord['dump_id'],
                    zoneId: $zone['id'],
                    distanceKm: (float) $distance,
                    emptyRunKm: $emptyRun,
                    baseWeight: (float) ($ord['base_weight'] ?? 100),
                    wrrCursor: (int) $ord['wrr_cursor'],
                    lastAssignedAtAgo: $lastAgo,
                    loadingTimeMin: $miner['loading_time'],
                    minerOverloaded: $overloaded,
                    minerUnderloaded: $underloaded,
                    minerParams: $miner['quality_params'],
                    zoneTarget: $zone['target_quality'],
                    zoneCurrent: $zone['current_accumulated'],
                    zoneVolumeM3: (float) $zone['volume'],
                    debugLabel: $miner['name'] . ' → ' . $zone['name'],
                    metrics: null, // метрики по умолчанию (α=0.5, вес 1.0)
                    zoneCapacityM3: (float) $zone['capacity'],
                    zoneIncomingM3: $incoming,
                    zoneBufferM3: $this->zoneBufferM3($zone),
                    fleetRefVolumeM3: $this->fleetRefVolumeM3,
                );
            }
        }
        return $out;
    }

    /** Сколько самосвалов сейчас едут/грузятся на забое. */
    private function minersAt(int $minerId): int
    {
        $n = 0;
        foreach ($this->trucks as $t) {
            if ($t['current_trip'] !== null && $t['current_trip']['miner_id'] === $minerId) {
                $n++;
            }
        }
        return $n;
    }

    /** «В пути» в зону: м³ незавершённых рейсов, назначенных в эту зону. */
    private function zoneIncomingM3(int|string $zoneId): float
    {
        $vol = 0.0;
        foreach ($this->trucks as $t) {
            $trip = $t['current_trip'];
            if ($trip !== null && $trip['zone_id'] === $zoneId) {
                $vol += $trip['load_volume'];
            }
        }
        return $vol;
    }

    /**
     * Пол буфера зоны B_i (M1): v1 — статический из практического опыта
     * карьера (1000 м³ ≈ 3 ч при типовой отгрузке ~333 м³/ч); v2 — будет
     * динамическим B_i = D_i × zone_hold_hours (второй контур отгрузки).
     *
     * Приоритет: override по зоне → default. Блока нет → null → слагаемое
     * коридора в score выключено (точная реплика живой формулы).
     */
    private function zoneBufferM3(array $zone): ?float
    {
        $b = $this->cfg['zone_buffer'] ?? null;
        if (!\is_array($b)) {
            return null; // коридорное управление не настроено
        }
        $mode = $b['mode'] ?? 'static';
        $overrides = $b['override_m3'] ?? [];
        $perZone = $overrides[$zone['id']] ?? null;
        if ($perZone !== null) {
            return (float) $perZone;
        }
        if ($mode === 'dynamic') {
            // v2 (заготовка): динамический пол по скорости отгрузки зоны.
            // Пока скорость не измеряем — v2 выключен, ошибка конфига.
            return null;
        }
        $default = $b['default_m3'] ?? null;
        return $default !== null ? (float) $default : null;
    }

    /** Минуты с последней доставки в зону (голод зоны). */
    private function zoneStarvationMin(int|string $zoneId, int $now): ?float
    {
        $last = $this->zoneLastDeliveryAt[$zoneId] ?? null;
        // null → зона неизвестна движку (вне конфига): голода нет, не учитываем
        return $last === null ? null : (float) ($now - $last);
    }

    private function assignTrip(int $truckId, RouteCandidate $route, int $now): void
    {
        $miner = $this->miners[$route->minerId];
        $transport = ($route->distanceKm / $this->cfg['avg_speed']) * 60;
        $emptyMin = ($route->emptyRunKm / $this->cfg['avg_speed']) * 60;
        $tripMinutes = $this->cfg['avg_load_time'] + $transport
            + $this->cfg['avg_unload_time'] + $emptyMin;

        $this->trucks[$truckId]['status'] = 'transporting';
        $this->trucks[$truckId]['current_trip'] = [
            'miner_id' => $route->minerId,
            'dump_id' => $route->dumpId,
            'zone_id' => $route->zoneId,
            'distance_km' => $route->distanceKm,
            'empty_run_km' => $route->emptyRunKm,
            'started_at' => $now,
            'will_complete_at' => $now + (int) \ceil($tripMinutes),
            'trip_minutes' => (int) \ceil($tripMinutes),
            'loading_time' => $miner['loading_time'],
            'load_volume' => $miner['load_volume'],
            'quality_snapshot' => $miner['quality_params'],
        ];

        // WRR-курсор и время последнего назначения — как в живой системе
        $this->orders[$route->orderId]['wrr_cursor']++;
        $this->orders[$route->orderId]['last_assigned_at'] = $now;

        // Доставка в зону назначена: с этого момента зона «сыта» —
        // голод гасится решением, а не физическим приездом самосвала.
        $this->zoneLastDeliveryAt[$route->zoneId] = $now;
    }

    private function updateIdleMetrics(int $now): void
    {
        // Простои самосвалов: только свободные+доступные. Сломанный самосвал
        // исключён (поломка — не орг. простой, а отдельная строка отчёта);
        // раньше он считался дважды (free + unavailable) — двойной счёт убран.
        foreach ($this->trucks as $id => $t) {
            if ($t['status'] === 'free' && $t['available'] && $t['current_trip'] === null) {
                $this->metrics['truck_wait_time'][$id] += $this->tickMin;
            }
        }

        // Простои экскаваторов: занятость = погрузка + подача транспорта под
        // погрузку + подготовка забоя и т.п. — коэффициент MINER_BUSY_FACTOR
        // (1.5 × времени погрузки), как принято в живой системе.
        // Простой = фонд − Σ (loading_time × 1.5) − поломки (в минутах).
        foreach ($this->miners as $id => $m) {
            $busy = ($this->metrics['miner_busy_time'][$id] ?? 0.0) * self::MINER_BUSY_FACTOR;
            $breakdown = $this->minerBreakdownMin[$id] ?? 0.0;
            $fond = min($now, (int) $this->cfg['shift_minutes']);
            $idle = max(0.0, $fond - $busy - $breakdown);
            $this->metrics['miner_idle_time'][$id] = (int) round($idle);
        }

        // Голодание зон: максимум минут без доставки за смену (по зонам).
        // Зоны вне маршрутов (нет order с её отвалом) не считаются.
        $servableZoneIds = [];
        foreach ($this->orders as $ord) {
            foreach ($this->zones as $zid => $z) {
                if ($z['dump_id'] === $ord['dump_id']) {
                    $servableZoneIds[$zid] = true;
                }
            }
        }
        foreach ($this->zones as $zid => $z) {
            if (!isset($servableZoneIds[$zid])) {
                continue;
            }
            $starve = $this->zoneStarvationMin($zid, $now) ?? 0.0;
            $prev = $this->metrics['zone_starvation'][$zid] ?? 0.0;
            if ($starve > $prev) {
                $this->metrics['zone_starvation'][$zid] = $starve;
            }
        }
    }

    /** Средневзвешенное накопленное качество (QualityCalculator::updateAccumulated). */
    private function updateAccumulated(?array $current, ?array $tripParams, float $tripTons): array
    {
        if ($tripTons <= 0 || $tripParams === null || $tripParams === []) {
            return $current ?? [];
        }
        $result = $current ?? [];
        foreach ($tripParams as $key => $value) {
            if ($value === null || !\is_numeric($value)) {
                continue;
            }
            $value = (float) $value;
            $prevValue = $result[$key]['value'] ?? null;
            $prevTons = $result[$key]['tons'] ?? 0.0;
            if ($prevValue === null || $prevTons <= 0) {
                $result[$key] = ['value' => \round($value, 4), 'tons' => \round($tripTons, 2)];
            } else {
                $newTons = $prevTons + $tripTons;
                $newValue = ($prevTons * $prevValue + $tripTons * $value) / $newTons;
                $result[$key] = ['value' => \round($newValue, 4), 'tons' => \round($newTons, 2)];
            }
        }
        return $result;
    }

    private function buildResult(): array
    {
        $shiftMinutes = (int) $this->cfg['shift_minutes'];
        $truckCount = \count($this->trucks);
        $minerCount = \count($this->miners);

        $totalTruckBusy = \array_sum($this->metrics['truck_busy_time']);
        // Занятость экскаваторов с фактором 1.5: погрузка + подача +
        // подготовка забоя (MINER_BUSY_FACTOR).
        $totalMinerBusy = \array_sum($this->metrics['miner_busy_time']) * self::MINER_BUSY_FACTOR;
        $totalWait = \array_sum($this->metrics['truck_wait_time']);
        $totalMinerIdle = \array_sum($this->metrics['miner_idle_time']);

        // АКАДЕМИЧЕСКАЯ формула КИО (Кэ = фактическое время работы /
        // режимный фонд; Ржевский «Открытые горные работы», kВ при погрузке
        // в автосамосвалы 0.8-0.9): поломки, ТО, заправка и оргпростои —
        // ПОТЕРИ, вычитаются из режимного фонда. Эффективный фонд:
        //   Фэф = Фрежим − Σполомок/ТО/оргпростоев
        $totalTruckBreakdown = \array_sum($this->truckBreakdownMin);
        $totalMinerBreakdown = \array_sum($this->minerBreakdownMin);

        $avgDistance = $this->metrics['trips_count'] > 0
            ? \round($this->metrics['total_distance'] / $this->metrics['trips_count'], 2) : 0.0;
        $totalAll = $this->metrics['total_distance'] + $this->metrics['total_empty'];
        $emptyPct = $totalAll > 0
            ? \round($this->metrics['total_empty'] / $totalAll * 100, 1) : 0.0;

        $label = ($this->cfg['policy'] ?? 'system') === 'dispatcher'
            ? 'Факт (без системы)'
            : 'Replay (наша система)';

        return [
            'label' => $label,
            'avg_distance' => $avgDistance,
            'total_empty_km' => \round($this->metrics['total_empty'], 1),
            'empty_pct' => $emptyPct,
            // КИО = занятость / эффективный фонд (поломки/ТО вычтены)
            'truck_kio' => ($truckCount * $shiftMinutes - $totalTruckBreakdown) > 0
                ? \round($totalTruckBusy / ($truckCount * $shiftMinutes - $totalTruckBreakdown) * 100, 1) : 0.0,
            'miner_kio' => ($minerCount * $shiftMinutes - $totalMinerBreakdown) > 0
                ? \round($totalMinerBusy / ($minerCount * $shiftMinutes - $totalMinerBreakdown) * 100, 1) : 0.0,
            'truck_pause_min' => (int) \round($totalWait),
            'avg_truck_pause' => $truckCount > 0 ? (int) \round($totalWait / $truckCount) : 0,
            'miner_idle_min' => (int) \round($totalMinerIdle),
            'avg_miner_idle' => $minerCount > 0 ? (int) \round($totalMinerIdle / $minerCount) : 0,
            'trips_count' => $this->metrics['trips_count'],
            'total_volume' => \round($this->metrics['total_volume'], 1),
            'truck_count' => $truckCount,
            'miner_count' => $minerCount,
            'truck_breakdown_min' => (int) $totalTruckBreakdown,
            'miner_breakdown_min' => (int) $totalMinerBreakdown,
            // Голодание зон: худший максимум минут без доставки за смену.
            'max_zone_starvation_min' => $this->metrics['zone_starvation'] === []
                ? 0.0 : (float) \round(max($this->metrics['zone_starvation']), 1),
        ];
    }
}
