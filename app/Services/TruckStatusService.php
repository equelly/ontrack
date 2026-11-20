<?php

namespace App\Services;

use App\Models\Truck;
use App\Models\TruckTrip;
use App\Models\TripPause;
use App\Models\MiningOrder;
use App\Models\Zone;
use App\Enums\Trip\TripPauseType;
use App\Events\DispatcherNotification;
use App\Events\DriverRouteUpdated;
use App\Events\TruckStartedLoading;
use App\Events\ZoneChanged;
use App\Events\NoZoneAvailable;
use App\Domain\TruckStatus;
use App\Enums\Truck\TruckStatus as TruckStatusEnum;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class TruckStatusService
{
    const TRAIN_CAPACITY = 380; // куб.м в одном ж.д. составе

    protected RouteAssignmentService $assignmentService;

    public function __construct(RouteAssignmentService $assignmentService)
    {
        $this->assignmentService = $assignmentService;
    }

    /* =========================
       ОСНОВНОЙ МЕТОД: Смена статуса
       ========================= */
    public function changeStatus(Truck $truck, string|\App\Enums\Truck\TruckStatus $to, array $context = []): void
    {
        // Конвертация enum → string value (для backwards compat)
        $toValue   = $to instanceof \App\Enums\Truck\TruckStatus ? $to->value : $to;
        $from      = $truck->status;  // enum (после cast) или string
        $fromValue = $from instanceof \App\Enums\Truck\TruckStatus ? $from->value : $from;

        if (!$this->canTransition($from, $to)) {
            throw new DomainException("Переход {$fromValue} → {$toValue} запрещён");
        }

        // Сохраняем предыдущий статус при поломке/задержке
        if ($toValue === 'breakdown' || $toValue === 'delayed') {
            $truck->update([
                'status' => $to,
                'before_breakdown' => $fromValue,
                'pause_started_at' => now(),
            ]);
        } else {
            $truck->update(['status' => $to]);
        }

        $this->notifyDispatcher($truck, $fromValue, $toValue);

        switch ($toValue) {
            case 'breakdown':
                $this->onBreakdown($truck);
                break;

            case 'completed':
                $this->onCompleted($truck);
                break;

            case 'free':
                $this->onFree($truck);
                break;

            case 'maintenance':
            case 'fueling':
                $this->onPlannedStop($truck, $toValue);
                break;

            case 'waiting_loading':
                $this->onWaitingLoading($truck, $context);
                break;

            case 'waiting_unloading':
                $this->onWaitingUnloading($truck, $context);
                break;

            case 'delayed':
                $this->onDelayed($truck, $context);
                break;

            case 'loading':
                $this->onLoading($truck, $context);
                break;

            case 'to_miner':
                $this->onToMiner($truck, $context);
                break;

            case 'unloading':
                $this->onUnloading($truck, $context);
                break;
        }
    }

    protected function canTransition(string|\App\Enums\Truck\TruckStatus $from, string|\App\Enums\Truck\TruckStatus $to): bool
    {
        // Конвертация enum → string value
        $fromValue = $from instanceof \App\Enums\Truck\TruckStatus ? $from->value : $from;
        $toValue   = $to instanceof \App\Enums\Truck\TruckStatus ? $to->value : $to;

        $map = [
            'free'              => ['to_miner', 'maintenance', 'fueling', 'service'],
            'completed'         => ['to_miner', 'free'], // Получить маршрут или в отстой
            'to_miner'          => ['loading', 'waiting_loading', 'delayed', 'breakdown'],
            'loading'           => ['transporting', 'waiting_loading', 'waiting_unloading', 'breakdown'],
            'transporting'      => ['unloading', 'delayed', 'breakdown'],
            'unloading'         => ['completed', 'waiting_unloading', 'breakdown'],
            'waiting_loading'   => ['loading', 'breakdown'],
            'waiting_unloading' => ['unloading', 'breakdown'],
            'delayed'           => ['transporting', 'to_miner', 'breakdown'],
            'breakdown'         => ['free'],
            'maintenance'       => ['free'],
            'fueling'           => ['free'],
            'service'           => ['free'],
        ];

        if ($toValue === 'breakdown') {
            return true;
        }

        return in_array($toValue, $map[$fromValue] ?? [], true);
    }

    /* =========================
       НОВЫЕ МЕТОДЫ: Управление паузами
       ========================= */

    /**
     * Начать паузу рейса
     */
    protected function startPause(TruckTrip $trip, TripPauseType $type, ?string $reason = null): TripPause
    {
        // Проверяем, нет ли уже активной паузы
        $existingPause = $trip->pauses()->whereNull('ended_at')->first();
        if ($existingPause) {
            Log::warning("Trip {$trip->id} already has active pause", ['pause_id' => $existingPause->id]);
            return $existingPause;
        }

        $pause = TripPause::create([
            'truck_trip_id' => $trip->id,
            'truck_id'      => $trip->truck_id,
            'type'          => $type,
            'reason'        => $reason,
            'started_at'    => now(),
        ]);

        Log::info("Pause started for trip {$trip->id}", [
            'pause_id' => $pause->id,
            'type'     => $type,
            'reason'   => $reason,
        ]);

        return $pause;
    }

    /**
     * Завершить активную паузу
     */
    protected function endActivePause(TruckTrip $trip): ?TripPause
    {
        $activePause = $trip->pauses()->whereNull('ended_at')->first();

        if (!$activePause) {
            return null;
        }

        $activePause->end();

        Log::info("Pause ended for trip {$trip->id}", [
            'pause_id' => $activePause->id,
            'type' => $activePause->type,
            'duration' => $activePause->duration_seconds,
        ]);

        return $activePause;
    }

    /**
     * Восстановление после поломки
     * @param bool $continueTrip true = продолжить рейс, false = отменить
     */
    public function resolveBreakdown(Truck $truck, bool $continueTrip = true): void
    {
        if ($truck->status !== TruckStatusEnum::Breakdown) {
            throw new DomainException("Восстановление возможно только из статуса breakdown");
        }

        $trip = $this->getActiveTrip($truck);
        $beforeBreakdown = $truck->before_breakdown;

        Log::info('resolveBreakdown CALLED', [
            'truck_id' => $truck->id,
            'continue_trip' => $continueTrip,
            'before_breakdown' => $beforeBreakdown,
            'trip_id' => $trip?->id,
        ]);

        // Завершаем паузу
        if ($trip) {
            $this->endActivePause($trip);
        }

        if ($continueTrip && $trip && $beforeBreakdown) {
            // Продолжаем рейс - восстанавливаем статус
            $truck->update([
                'status' => $beforeBreakdown,
                'before_breakdown' => null,
                'pause_started_at' => null,
            ]);

            Log::info("Truck {$truck->id} resumed from breakdown - continuing trip as {$beforeBreakdown}");
            $this->notifyDispatcher($truck, 'breakdown', $beforeBreakdown);

        } else {
            // Отменяем рейс
            if ($trip) {
                // Завершаем все активные паузы
                foreach ($trip->pauses()->whereNull('ended_at')->get() as $pause) {
                    $pause->end();
                }

                // Просто завершаем рейс с нулевым объёмом
                $trip->update([
                    'completed_at' => now(),
                    'load_volume' => 0,
                ]);
            }

            // Освобождаем mining_order
            $order = MiningOrder::where('truck_id', $truck->id)->first();
            if ($order) {
                $order->update(['truck_id' => null, 'zone_id' => null]);
            }

            $truck->update([
                'status' => 'free',
                'before_breakdown' => null,
                'pause_started_at' => null,
            ]);

            Log::info("Truck {$truck->id} resolved from breakdown - trip cancelled, going to free");
            $this->notifyDispatcher($truck, 'breakdown', 'free');

            // Назначаем новый маршрут
            $this->assignmentService->assignForTruck($truck);
        }
    }

    /**
     * Возобновление после задержки
     */
    public function resumeFromDelay(Truck $truck): void
    {
        if ($truck->status !== TruckStatusEnum::Delayed) {
            throw new DomainException("Возобновление возможно только из статуса delayed");
        }

        $trip = $this->getActiveTrip($truck);
        $previousStatus = $truck->before_breakdown ?? 'transporting';

        Log::info('resumeFromDelay CALLED', [
            'truck_id' => $truck->id,
            'previous_status' => $previousStatus,
            'trip_id' => $trip?->id,
        ]);

        // Завершаем паузу
        if ($trip) {
            $this->endActivePause($trip);
        }

        $truck->update([
            'status' => $previousStatus,
            'before_breakdown' => null,
            'pause_started_at' => null,
        ]);

        Log::info("Truck {$truck->id} resumed from delay - restored to {$previousStatus}");
        $this->notifyDispatcher($truck, 'delayed', $previousStatus);
    }

    /* =========================
       ОБРАБОТЧИКИ СТАТУСОВ
       ========================= */

    protected function onBreakdown(Truck $truck): void
    {
        $trip = $this->getActiveTrip($truck);

        Log::info("Truck {$truck->id} breakdown", [
            'trip_id' => $trip?->id,
            'before_breakdown' => $truck->before_breakdown,
        ]);

        // Начинаем паузу
        if ($trip) {
            $this->startPause($trip, TripPauseType::Breakdown);
        }

        // Уведомляем водителя
        if ($truck->driver_id) {
            $this->notifyDriver($truck, [
                'action'   => 'breakdown',
                'message'  => 'Поломка зарегистрирована. Маршрут сохранён.',
                'truck_id' => $truck->id,
            ]);
        }
    }

    protected function onLoading(Truck $truck, array $context = []): void
    {
        $trip = $this->getActiveTrip($truck);

        if (!$trip) {
            Log::warning("Truck {$truck->id} has no active trip on loading start");
            return;
        }

        $miner = $trip->miner;
        $currentZone = $trip->zone;
        $minerRock = $miner?->currentRock; // Используем ТЕКУЩУЮ породу забоя

        // Обновляем породу в trip на текущую породу забоя
        if ($minerRock) {
            $trip->update(['rock_id' => $minerRock->id]);
            Log::info("Trip {$trip->id} rock updated", [
                'rock_id' => $minerRock->id,
                'rock_name' => $minerRock->name_rock,
            ]);
        }

        // Назначаем/проверяем зону для породы
        if ($minerRock) {
            if ($currentZone) {
                // Зона уже есть - проверяем соответствие породе
                $zoneAcceptsRock = $currentZone->rocks->contains($minerRock->id);

                if (!$zoneAcceptsRock) {
                    Log::info("Zone mismatch for truck {$truck->id}", [
                        'rock' => $minerRock->name_rock,
                        'zone' => $currentZone->name_zone,
                    ]);

                    // Ищем новую зону
                    $newZone = $this->findAvailableZone($trip->dump_id, $minerRock->id);

                    if (!$newZone) {
                        $newZone = $this->findAvailableZoneOnAnyDump($minerRock->id);

                        if ($newZone) {
                            $trip->update(['dump_id' => $newZone->dump_id, 'zone_id' => $newZone->id]);
                            $trip->miningOrder?->update(['zone_id' => $newZone->id]);
                        }
                    } else {
                        $trip->update(['zone_id' => $newZone->id]);
                        $trip->miningOrder?->update(['zone_id' => $newZone->id]);
                    }

                    if ($newZone) {
                        Log::info("Zone reassigned for truck {$truck->id}", [
                            'old_zone' => $currentZone->name_zone,
                            'new_zone' => $newZone->name_zone,
                            'new_dump' => $newZone->dump->name_dump,
                        ]);

                        event(new ZoneChanged($truck, $currentZone, $newZone));
                    } else {
                        Log::warning("No available zone for truck {$truck->id}", [
                            'rock' => $minerRock->name_rock,
                        ]);

                        event(new NoZoneAvailable($truck, $minerRock->name_rock));
                    }
                }
            } else {
                // Зоны нет - назначаем по породе
                $newZone = $this->findAvailableZone($trip->dump_id, $minerRock->id);

                if (!$newZone) {
                    $newZone = $this->findAvailableZoneOnAnyDump($minerRock->id);

                    if ($newZone) {
                        $trip->update(['dump_id' => $newZone->dump_id, 'zone_id' => $newZone->id]);
                        $trip->miningOrder?->update(['zone_id' => $newZone->id]);
                    }
                } else {
                    $trip->update(['zone_id' => $newZone->id]);
                    $trip->miningOrder?->update(['zone_id' => $newZone->id]);
                }

                if ($newZone) {
                    Log::info("Zone assigned for truck {$truck->id} on loading", [
                        'zone' => $newZone->name_zone,
                        'dump' => $newZone->dump->name_dump,
                        'rock' => $minerRock->name_rock,
                    ]);
                } else {
                    Log::warning("No available zone for truck {$truck->id}", [
                        'rock' => $minerRock->name_rock,
                    ]);

                    event(new NoZoneAvailable($truck, $minerRock->name_rock));
                }
            }
        }

        $trip->update([
            'load_time' => now(),
            'load_start' => now(),  // ← нужно для getAvgLoadTime ( Miner::getAvgLoadTime проверяет load_start && loaded_at)
        ]);

        // Уведомляем диспетчера об изменениях при загрузке
        $this->notifyDispatcher($truck, 'loading', 'loading');

        if ($miner) {
            event(new TruckStartedLoading($truck, $miner->id));
        }
    }

    /**
     * Найти доступную зону на любой перегрузке
     */
    public function findAvailableZoneOnAnyDump(int $rockId): ?Zone
    {
        return Zone::where('delivery', true)
            ->whereHas('rocks', fn($q) => $q->where('rocks.id', $rockId))
            ->whereRaw('volume < capacity')
            ->orderBy('volume', 'asc')
            ->first();
    }

    public function findAvailableZone(int $dumpId, int $rockId): ?Zone
    {
        return Zone::where('dump_id', $dumpId)
            ->where('delivery', true)
            ->whereHas('rocks', fn($q) => $q->where('rocks.id', $rockId))
            ->whereRaw('volume < capacity')
            ->orderBy('volume', 'asc')
            ->first();
    }

    protected function getActiveTrip(Truck $truck): ?TruckTrip
    {
        return $truck->trips()
            ->whereNull('completed_at')
            ->latest()
            ->first();
    }

    /* =========================
       УВЕДОМЛЕНИЯ
       ========================= */
    protected function notifyDispatcher(Truck $truck, string $old, string $new): void
    {
        event(new DispatcherNotification(
            $truck->id,
            $new,
            [
                'from' => $old,
                'to'   => $new,
                'label'=> TruckStatus::label($new),
            ]
        ));
    }

    protected function notifyDriver(Truck $truck, array $payload): void
    {
        $payload['truck_id'] = $truck->id;
        $payload['driver_id'] = $truck->driver_id;

        event(new DriverRouteUpdated($truck->driver_id, $payload));
    }

    /* =========================
       ДРУГИЕ ОБРАБОТЧИКИ
       ========================= */

    protected function onCompleted(Truck $truck): void
    {
        $trip = TruckTrip::where('truck_id', $truck->id)
            ->whereNull('completed_at')
            ->latest()
            ->first();

        if ($trip) {
            // Завершаем все активные паузы
            foreach ($trip->pauses()->whereNull('ended_at')->get() as $pause) {
                $pause->end();
            }

            // Безопасное получение planned_volume
            $loadVolume = $trip->load_volume
                ?? $trip->miningOrder?->planned_volume
                ?? $truck->load_capacity
                ?? 0;

            $trip->update([
                'completed_at' => now(),
                'load_volume'  => $loadVolume,
            ]);

            // === Списание топлива за рейс ===
            // Раньше жило в DriverPanel::completeTrip — перенесено сюда, чтобы
            // и ручной (водитель), и симулируемый (demo:run-shift) рейс списывали
            // топливо одинаково через единую точку смены статуса.
            $this->deductFuelForTrip($truck, $trip);

            // === ПЕРЕСЧИТЫВАЕМ empty_run_km при завершении trip ===
            // empty_run_km сохраняется при создании trip (см. createTripAndAssign),
            // но если в тот момент не было данных (сервисная точка ещё не назначена,
            // или не было записи в miner_dump_distances), то значение = null.
            // При завершении trip мы можем пересчитать — у нас есть dump_id предыдущего
            // завершённого trip (это и есть стартовая точка для текущего trip).
            //
            // Логика:
            // 1. Берём dump_id предыдущего завершённого trip (того, что был ДО текущего)
            // 2. Ищем расстояние от этого dump_id до miner_id текущего trip
            // 3. Если есть запись — сохраняем, иначе оставляем null с логом
            if ($trip->empty_run_km === null) {
                $this->recalculateEmptyRunForTrip($trip);
            }

            // Записываем пробег и мото-часы
            $this->recordTripMetrics($truck, $trip);

            // Логируем статистику пауз
            $pauseStats = DB::table('trip_pauses')
                ->where('truck_trip_id', $trip->id)
                ->selectRaw('type, SUM(duration_seconds) as total_seconds')
                ->groupBy('type')
                ->pluck('total_seconds', 'type')   // plain string → OK
                ->toArray();

            Log::info("Trip {$trip->id} completed", [
                'load_volume' => $loadVolume,
                'pause_stats' => $pauseStats,
                'total_pause_seconds' => $trip->getTotalPauseSeconds(),
            ]);

            $dump = $trip->dump;
            if ($dump) {
                $dump->increment('trips_count');
                $dump->increment('delivered_volume', $loadVolume);

                Log::info("Dump {$dump->id} updated", [
                    'trips_count' => $dump->trips_count,
                    'delivered_volume' => $dump->delivered_volume,
                ]);
            }

            $zone = $trip->zone;
            if ($zone) {
                $volumeInTrains = $loadVolume / self::TRAIN_CAPACITY;
                $zone->increment('volume', $volumeInTrains);

                // Обновляем зону, чтобы видеть актуальный volume
                $zone = $zone->fresh();

                Log::info("Zone {$zone->id} volume updated", [
                    'volume_trains' => $zone->volume,
                    'capacity_trains' => $zone->capacity,
                    'added_m3' => $loadVolume,
                    'added_trains' => round($volumeInTrains, 4),
                    'fill_percent' => $zone->capacity > 0
                        ? round(($zone->volume / $zone->capacity) * 100, 1)
                        : 100.0,
                ]);

                // === Усреднение качества руды в зоне (A_c) ===
                // m_рейс = load_volume (уже в тоннах в этой базе).
                // F_c = trip.quality_snapshot (per-rock снапшот качества забоя на погрузке).
                // Пересчёт: A_c_new = (M_нак × A_c + m_рейс × F_c) / (M_нак + m_рейс).
                // Обёрнуто в try/catch — баг качества не должен ломать завершение рейса.
                try {
                    $calc = app(\App\Services\QualityCalculator::class);
                    $newAccumulated = $calc->updateAccumulated(
                        $zone->current_accumulated ? (array) $zone->current_accumulated : null,
                        $trip->quality_snapshot ? (array) $trip->quality_snapshot : null,
                        (float) $loadVolume
                    );
                    $zone->update([
                        'current_accumulated' => $newAccumulated,
                        'accumulated_mass_t'  => ($zone->accumulated_mass_t ?? 0) + (float) $loadVolume,
                    ]);
                    Log::info("Zone {$zone->id} quality accumulated", [
                        'added_tons'   => $loadVolume,
                        'total_mass_t' => round((float) ($zone->fresh()->accumulated_mass_t ?? 0), 2),
                        'components'   => array_keys($newAccumulated),
                    ]);
                } catch (\Throwable $e) {
                    Log::error('Quality accumulation failed for trip ' . $trip->id . ': ' . $e->getMessage());
                }

                // ===== Проверка переполнения =====
                if ($zone->volume >= $zone->capacity) {
                    Log::warning("Zone {$zone->id} is FULL — needs berm!", [
                        'zone_name' => $zone->name_zone,
                        'dump_name' => $zone->dump?->name_dump,
                        'volume'    => $zone->volume,
                        'capacity'  => $zone->capacity,
                    ]);

                    try {
                        event(new \App\Events\ZoneNeedsBerm($zone));
                    } catch (\Exception $e) {
                        Log::error('Failed to broadcast ZoneNeedsBerm: ' . $e->getMessage());
                    }

                    // Закрываем зону — новые самосвалы не едут на переполненную
                    $zone->update(['delivery' => false]);

                    try {
                        app(\App\Services\MiningOrderSyncService::class)->syncAllOrders();
                    } catch (\Exception $e) {
                        Log::error('syncAllOrders after zone full failed: ' . $e->getMessage());
                    }

                    try {
                        app(\App\Services\RouteAssignmentService::class)->assignRoutesToAllFree();
                    } catch (\Exception $e) {
                        Log::error('assignRoutesToAllFree after zone full failed: ' . $e->getMessage());
                    }

                    try {
                        event(new \App\Events\RoutesUpdated());
                    } catch (\Exception $e) {
                        Log::error('RoutesUpdated after zone full failed: ' . $e->getMessage());
                    }
                }

                // ===== Проверка обваловки =====
                // Если эта зона под активным запросом обваловки — увеличиваем счётчик
                // завершённых рейсов. Когда trucks_completed достиг trucks_needed,
                // запрос автоматически закроется.
                Log::info('onCompleted: проверка обваловки', [
                    'truck_id' => $truck->id,
                    'zone_id'  => $zone->id,
                    'trip_id'  => $trip->id,
                ]);
                try {
                    app(\App\Services\BermService::class)->onTruckUnloaded($truck->id, $zone->id);
                } catch (\Exception $e) {
                    Log::error('BermService::onTruckUnloaded failed: ' . $e->getMessage(), [
                        'truck_id' => $truck->id,
                        'zone_id'  => $zone->id,
                        'trace'    => $e->getTraceAsString(),
                    ]);
                }

                // === AI: Анализ аномалий после завершения рейса ===
                try {
                    app(\App\Services\AnomalyDetectionService::class)
                        ->analyzeCompletedTrip($trip->fresh());

                    // Анализ заполнения зоны
                    if ($zone) {
                        app(\App\Services\AnomalyDetectionService::class)
                            ->analyzeZoneFill($zone->fresh());
                    }
                } catch (\Exception $e) {
                    Log::error('AnomalyDetection failed: ' . $e->getMessage());
                }
            } else {
                Log::warning("Trip {$trip->id} completed without zone - volume not added to any zone");
            }
        }

        $order = MiningOrder::where('truck_id', $truck->id)->first();

        if ($order) {
            $order->update([
                'truck_id' => null,
                'zone_id' => null,
            ]);
        }

        if ($truck->driver_id) {
            $this->notifyDriver($truck, [
                'action' => 'route_completed',
            ]);
        }

        // НЕ назначаем маршрут автоматически - ждём решения диспетчера
        // Грузовик остаётся в статусе 'completed' (Ожидает назначения)
        Log::info("Truck {$truck->id} completed trip, waiting for dispatcher decision");
    }

    /**
     * Списать топливо за завершённый рейс.
     *
     * Формула (как в прежнем DriverPanel::completeTrip):
     *   totalDistance = distance_km × 1.5  (коэф 0.5 — холостой пробег)
     *   fuelUsed      = (totalDistance / 100) × fuel_consumption
     * Уровень не опускается ниже 0. Пробег/мото-часы учитывает recordTripMetrics()
     * отдельно (через ServiceSchedulingService), поэтому тут только топливо.
     */
    protected function deductFuelForTrip(Truck $truck, TruckTrip $trip): void
    {
        $model = $truck->truckModel;
        if (!$model) {
            return;
        }
        $distance = (float) ($trip->miningOrder?->distance_km ?? 0);
        $totalDistance = $distance * 1.5;
        $fuelConsumption = (float) ($model->fuel_consumption ?? 0);
        if ($totalDistance > 0 && $fuelConsumption > 0) {
            $fuelUsed = ($totalDistance / 100) * $fuelConsumption;
            $truck->fuel_level = max(0, (float) $truck->fuel_level - $fuelUsed);
            $truck->save();
        }
    }

    /**
     * Пересчитать empty_run_km для завершённого trip.
     *
     * Используется когда при создании trip не было данных (empty_run_km = null),
     * но к моменту завершения — данные появились (например, только что назначили
     * сервисную точку, или добавили запись в miner_dump_distances).
     *
     * Берём dump_id ПРЕДЫДУЩЕГО завершённого trip (того, что был ДО текущего)
     * — это и есть стартовая точка для текущего trip. Ищем расстояние от неё
     * до miner_id текущего trip.
     */
    protected function recalculateEmptyRunForTrip(TruckTrip $trip): void
    {
        try {
            // Ищем предыдущий завершённый trip ЭТОГО самосвала
            // (завершённый ДО текущего trip)
            $previousTrip = TruckTrip::where('truck_id', $trip->truck_id)
                ->where('id', '!=', $trip->id)
                ->whereNotNull('completed_at')
                ->where('completed_at', '<', $trip->completed_at ?? now())
                ->orderBy('completed_at', 'desc')
                ->first();

            $startDumpId = null;

            if ($previousTrip && $previousTrip->dump_id) {
                // Самосвал перед этим trip был на previousTrip.dump_id
                $startDumpId = $previousTrip->dump_id;
            } else {
                // Нет предыдущего trip — берём сервисную точку (если есть)
                $startDumpId = \App\Models\Dump::getServicePointId();
            }

            if (!$startDumpId) {
                // Всё ещё нет стартовой точки — не можем рассчитать
                Log::info("recalculateEmptyRunForTrip: нет стартовой точки для trip {$trip->id}", [
                    'truck_id' => $trip->truck_id,
                    'has_previous' => $previousTrip ? 'yes' : 'no',
                ]);
                return;
            }

            // Ищем расстояние от startDumpId до miner_id текущего trip
            $distance = \App\Models\MinerDumpDistance::where('miner_id', $trip->miner_id)
                ->where('dump_id', $startDumpId)
                ->value('distance_km');

            if ($distance === null) {
                Log::warning("recalculateEmptyRunForTrip: нет записи в miner_dump_distances", [
                    'trip_id'     => $trip->id,
                    'miner_id'    => $trip->miner_id,
                    'start_dump_id' => $startDumpId,
                ]);
                return; // Оставляем null
            }

            // Сохраняем пересчитанное значение
            $trip->update(['empty_run_km' => (float) $distance]);

            Log::info("recalculateEmptyRunForTrip: обновлён empty_run_km", [
                'trip_id'        => $trip->id,
                'truck_id'       => $trip->truck_id,
                'miner_id'       => $trip->miner_id,
                'start_dump_id'  => $startDumpId,
                'previous_trip_id' => $previousTrip?->id,
                'empty_run_km'   => (float) $distance,
            ]);
        } catch (\Exception $e) {
            Log::error('recalculateEmptyRunForTrip failed: ' . $e->getMessage(), [
                'trip_id' => $trip->id,
            ]);
        }
    }

    /**
     * Записать метрики рейса (пробег и мото-часы)
     */
    protected function recordTripMetrics(Truck $truck, TruckTrip $trip): void
    {
        $service = app(ServiceSchedulingService::class);

        // Рассчитываем пробег: расстояние туда и обратно
        $distance = $trip->miningOrder?->distance_km ?? 0;

        // Гружёный пробег
        if ($distance > 0) {
            $service->addMileage($truck, $distance, false); // Гружёный
            $service->addMileage($truck, $distance, true);  // Порожний (с коэффициентом)
        }

        // Рассчитываем мото-часы: время от начала до конца рейса минус паузы
        if ($trip->started_at) {
            $tripDurationMinutes = now()->diffInMinutes($trip->started_at);
            $pauseMinutes = (int) ($trip->getTotalPauseSeconds() / 60);
            $workMinutes = max(0, $tripDurationMinutes - $pauseMinutes);

            if ($workMinutes > 0) {
                $service->addMotoMinutes($truck, $workMinutes);
            }

            Log::info("Trip metrics recorded", [
                'truck_id' => $truck->id,
                'distance_km' => $distance * 2, // Туда и обратно
                'work_minutes' => $workMinutes,
                'new_mileage' => $truck->fresh()->mileage,
                'new_moto_hours' => $truck->fresh()->moto_hours,
                'moto_hours_since_to' => round($truck->fresh()->moto_minutes_since_to / 60, 1),
            ]);
        }
    }

    protected function onFree(Truck $truck): void
    {
        // Грузовик в отстое - не назначаем маршрут автоматически
        Log::info("Truck {$truck->id} is now in standby (free)");
    }

    /**
     * Обработчик перехода в статус to_miner - назначение маршрута
     */
    protected function onToMiner(Truck $truck, array $context = []): void
    {
        Log::info("Truck {$truck->id} getting route assignment", $context);

        // Назначаем маршрут
        $this->assignmentService->assignForTruck($truck);

        if ($truck->driver_id) {
            $this->notifyDriver($truck, [
                'action' => 'route_assigned',
            ]);
        }
    }

    protected function onPlannedStop(Truck $truck, string $type): void
    {
        $this->assignmentService->cancelCurrentTrip($truck);

        $order = MiningOrder::where('truck_id', $truck->id)->first();

        if ($order) {
            $order->update([
                'truck_id' => null,
                'zone_id' => null,
            ]);
        }

        if ($truck->driver_id) {
            $this->notifyDriver($truck, [
                'action' => 'planned_stop',
                'type'   => $type,
            ]);
        }
    }

    protected function onWaitingLoading(Truck $truck, array $context = []): void
    {
        Log::info("Truck {$truck->id} waiting for loading", $context);
    }

    protected function onWaitingUnloading(Truck $truck, array $context = []): void
    {
        Log::info("Truck {$truck->id} waiting for unloading", $context);
    }

    protected function onUnloading(Truck $truck, array $context = []): void
    {
        $trip = $this->getActiveTrip($truck);

        if ($trip) {
            // Записываем время начала разгрузки для расчёта времени перевозки
            $trip->update(['unloading_started_at' => now()]);

            Log::info("Truck {$truck->id} started unloading", [
                'trip_id' => $trip->id,
                'transporting_seconds' => $trip->getTransportingSeconds(),
            ]);
        }
    }

    protected function onDelayed(Truck $truck, array $context = []): void
    {
        $trip = $this->getActiveTrip($truck);

        // Маппинг причины из UI на тип паузы
        $reasonMap = [
            'traffic'           => TripPauseType::Traffic,
            'road_works'        => TripPauseType::RoadWorks,
            'weather'           => TripPauseType::Weather,
            'waiting_loading'   => TripPauseType::WaitingLoading,
            'waiting_unloading' => TripPauseType::WaitingUnloading,
            'technical'         => TripPauseType::Other,
            'other'             => TripPauseType::Other,
        ];

        $pauseType = $reasonMap[$context['reason'] ?? 'other'] ?? TripPauseType::Other;

        Log::info("Truck {$truck->id} delayed in transit", [
            'context' => $context,
            'pause_type' => $pauseType,
        ]);

        // Начинаем паузу
        if ($trip) {
            $this->startPause($trip, $pauseType, $context['reason'] ?? null);
        }
    }
}