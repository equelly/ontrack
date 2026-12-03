<?php

namespace App\Services;

use App\Enums\Berm\BermRequestStatus;
use App\Enums\Truck\TruckStatus;
use App\Models\BermRequest;
use App\Models\Zone;
use App\Models\Truck;
use App\Services\Demo\SimClock;
use App\Models\TruckTrip;
use App\Models\MiningOrder;
use App\Events\BermProgress;
use App\Events\RoutesUpdated;
use App\Models\Miner;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * BermService — управление запросами на обваловку зоны.
 *
 * Обваловка — это отсыпка предохранительного вала для безопасности
 * ведения горных работ.
 */
class BermService
{
    public function __construct(
        protected RouteAssignmentService $routeService
    ) {}

    /**
     * Создать запрос на обваловку зоны.
     */
    public function createRequest(int $zoneId, int $trucksNeeded, ?int $rockId = null, ?int $createdBy = null): BermRequest
    {
        $zone = Zone::with('dump')->findOrFail($zoneId);

        if ($trucksNeeded < 1 || $trucksNeeded > 50) {
            throw new \RuntimeException('Количество самосвалов должно быть от 1 до 50');
        }

        // Защищаем зону от создания дубликатов запросов через блокировку
        return DB::transaction(function () use ($zone, $zoneId, $trucksNeeded, $rockId, $createdBy) {
            
            // Проверяем и блокируем запись активного запроса для этой зоны
            $existing = BermRequest::activeForZone($zoneId)->lockForUpdate()->first();
            if ($existing) {
                throw new \RuntimeException("На зону «{$zone->name_zone}» уже есть активный запрос обваловки");
            }

            $request = BermRequest::create([
                'zone_id'        => $zoneId,
                'dump_id'        => $zone->dump_id,
                'trucks_needed'  => $trucksNeeded,
                'rock_id'        => $rockId,
                'status'         => BermRequestStatus::Pending,
                'created_by'     => $createdBy,
            ]);

            Log::info('BermRequest created', [
                'request_id'    => $request->id,
                'zone_id'       => $zoneId,
                'zone_name'     => $zone->name_zone,
                'trucks_needed' => $trucksNeeded,
                'rock_id'        => $rockId,
            ]);

            // Хронометраж: создана заявка на обваловку зоны (мастер/диспетчер).
            // created_by уже пишется в саму заявку — здесь фиксируем в ленту.
            EventLogger::log(
                entityType: 'berm_request',
                entityId: $request->id,
                action: 'created',
                newValue: "Зона {$zone->name_zone}, самосвалов: {$trucksNeeded}",
                context: ['zone_id' => $zoneId, 'rock_id' => $rockId],
                entityLabel: 'Обваловка · ' . $zone->name_zone,
                actorId: $createdBy,
            );

            // Пытаемся сразу назначить самосвалы внутри текущей транзакции
            $this->assignTrucks($request);

            return $request;
        });
    }

    /**
     * Отменить запрос на обваловку (мастер вручную).
     */
    public function cancelRequest(int $requestId, ?int $cancelledBy = null): BermRequest
    {
        $request = DB::transaction(function () use ($requestId, $cancelledBy) {
            // Блокируем строку от параллельных изменений счетчиков разгрузки
            $req = BermRequest::where('id', $requestId)->lockForUpdate()->firstOrFail();

            if (!$req->isActive()) {
                throw new \RuntimeException('Запрос уже неактивен');
            }

            $req->update([
                'status'       => BermRequestStatus::Cancelled,
                'completed_at' => now(),
                'completed_by' => $cancelledBy,
            ]);

            // Хронометраж: заявка обваловки отменена (мастер вручную).
            EventLogger::log(
                entityType: 'berm_request',
                entityId: $req->id,
                action: 'cancelled',
                oldValue: $req->zone?->name_zone,
                context: ['zone_id' => $req->zone_id],
                entityLabel: 'Обваловка · ' . ($req->zone?->name_zone ?? '#' . $req->zone_id),
                actorId: $cancelledBy,
            );

            return $req;
        });

        Log::info('BermRequest cancelled', [
            'request_id' => $request->id,
            'zone_id'    => $request->zone_id,
            'by'         => $cancelledBy,
        ]);

        try {
            $this->routeService->assignRoutesToAllFree();
            event(new RoutesUpdated());
        } catch (\Exception $e) {
            Log::error('BermService cancelRequest: post-cancel sync failed', ['error' => $e->getMessage()]);
        }

        return $request;
    }

    /**
     * Назначить самосвалы на активный запрос обваловки.
     */
    public function assignTrucks(?BermRequest $request = null): int
    {
        if ($request && !$request->isActive()) {
            return 0;
        }

        return DB::transaction(function () use ($request) {
            // Блокируем строки запросов для точного расчета remainingToAssign()
            if ($request) {
                $reqModel = BermRequest::where('id', $request->id)->lockForUpdate()->first();
                if (!$reqModel || !$reqModel->isActive()) {
                    return 0;
                }
                $requests = collect([$reqModel]);
            } else {
                $requests = BermRequest::active()->orderBy('created_at')->lockForUpdate()->get();
            }

            if ($requests->isEmpty()) {
                return 0;
            }

            $assigned = 0;

            foreach ($requests as $req) {
                $remaining = $req->remainingToAssign();
                if ($remaining <= 0) {
                    continue;
                }

                // ВАЖНО: Блокируем выбранные самосвалы от параллельного обычного распределения
                $freeTrucks = Truck::whereIn('status', ['free', 'completed'])
                    ->orderBy('updated_at', 'asc')
                    ->limit($remaining)
                    ->lockForUpdate()
                    ->get();

                if ($freeTrucks->isEmpty()) {
                    continue;
                }

                foreach ($freeTrucks as $truck) {
                    if ($req->remainingToAssign() <= 0) {
                        break;
                    }

                    try {
                        $this->assignTruckToBerm($truck, $req);
                        $assigned++;
                    } catch (\Exception $e) {
                        Log::debug("BermService: не удалось назначить грузовик {$truck->id} на обваловку: " . $e->getMessage());
                    }
                }
            }

            return $assigned;
        });
    }
 /**
     * Назначить конкретный самосвал на запрос обваловки.
     *
     * Использует тот же механизм, что и обычный маршрут:
     *   - Находит MiningOrder: забой → отвал зоны обваловки
     *   - Создаёт TruckTrip с zone_id зоны обваловки
     *   - Меняет статус самосвала на 'to_miner'
     *
     * ВАЖНО: для обваловки зона может быть delivery=false (она закрыта для
     * обычных маршрутов, но принимает самосвалы обваловки).
     *
     * ВАЖНО: этот метод должен вызываться ТОЛЬКО внутри транзакции,
     * потому что использует lockForUpdate() для MiningOrder. Если вызвать
     * без транзакции — lockForUpdate() сработает в auto-commit режиме и
     * блокировка сразу снимется (не будет защиты от race condition).
     *
     * @throws \RuntimeException если метод вызван без активной транзакции
     */
    protected function assignTruckToBerm(Truck $truck, BermRequest $request): void
    {
        // Защита от вызова без транзакции — lockForUpdate() без транзакции бесполезен
        if (DB::transactionLevel() === 0) {
            throw new \RuntimeException(
                'assignTruckToBerm должен вызываться внутри DB::transaction() — ' .
                'иначе lockForUpdate() не обеспечивает защиту от race condition'
            );
        }

        Log::info('assignTruckToBerm START', [
            'truck_id'    => $truck->id,
            'request_id'  => $request->id,
            'zone_id'     => $request->zone_id,
        ]);

        // ==========================================
        // ПОИСК ЗАБОЯ ДЛЯ ОБВАЛОВКИ
        // ==========================================
        // Обваловка — это БЕЗОПАСНОСТЬ, а не обычная логистика.
        // Она НЕ зависит от активных MiningOrder:
        //   - Если есть активный маршрут → используем его (проще)
        //   - Если нет → ищем любой работающий забой с подходящей породой
        //     и создаём trip напрямую (без MiningOrder)
        //
        // Зона обваловки может быть delivery=false (закрыта для обычных
        // маршрутов) или переполнена — для обваловки это нормально.

        $zone = $request->zone;
        $order = null;
        $miner = null;
        $currentRock = null;
        $loadedDistance = 0;
        $miningOrderId = null;

        // 1. Пытаемся найти активный MiningOrder (быстрый путь)
        $query = MiningOrder::where('active', true)
            ->where('dump_id', $request->dump_id)
            ->with(['miner.currentRock', 'dump.zones.rocks']);

        if ($request->rock_id) {
            $query->whereHas('miner', function ($q) use ($request) {
                $q->where('current_rock_id', $request->rock_id);
            });
        }

        $order = $query->lockForUpdate()->first();

        if ($order) {
            // Есть активный маршрут — используем его
            $miner = $order->miner;
            $currentRock = $miner?->currentRock;
            $miningOrderId = $order->id;

            // ВАЖНО: distance_km берём из miner_dump_distances (надёжный источник),
            // НЕ из mining_orders.distance_km (может быть 0 или null).
            // mining_orders.distance_km — кэшированное значение, может устареть.
            $loadedDistance = (float) \App\Models\MinerDumpDistance::where('miner_id', $miner->id)
                ->where('dump_id', $request->dump_id)
                ->value('distance_km');

            // Fallback на mining_orders если в miner_dump_distances нет записи
            if ($loadedDistance <= 0) {
                $loadedDistance = (float) ($order->distance_km ?? 0);
            }

            Log::info('assignTruckToBerm: найден активный маршрут', [
                'order_id'     => $order->id,
                'miner_id'      => $order->miner_id,
                'distance_km'   => $loadedDistance,
                'source'        => $loadedDistance > 0 ? 'miner_dump_distances' : 'mining_orders',
            ]);
        }

        // 2. Если нет активного маршрута — ищем забой напрямую
        if (!$order) {
            Log::info('assignTruckToBerm: нет активного маршрута, ищем забой напрямую');

            // Получаем породы, которые зона принимает (rock_zone)
            $zoneRockIds = $zone->rocks->pluck('id')->toArray();

            if (empty($zoneRockIds)) {
                throw new \RuntimeException('У зоны обваловки не заданы породы — нельзя смешивать');
            }

            // Если в BermRequest задан rock_id — проверяем что он есть в зоне
            if ($request->rock_id && !in_array($request->rock_id, $zoneRockIds, true)) {
                throw new \RuntimeException('Указанная порода не соответствует породе зоны — смешивание запрещено');
            }

            // Определяем список подходящих rock_ids для поиска забоя:
            // - Если rock_id задан в BermRequest → только он (проверен выше)
            // - Если не задан → все породы зоны (забой с любой из них подойдёт)
            $targetRockIds = $request->rock_id ? [$request->rock_id] : $zoneRockIds;

            Log::info('assignTruckToBerm: поиск забоя по породам зоны', [
                'zone_id'      => $zone->id,
                'zone_rocks'   => $zone->rocks->pluck('name_rock')->toArray(),
                'target_rocks' => $targetRockIds,
            ]);

            // Ищем работающий забой, у которого current_rock_id совпадает с породой зоны.
            // Сортировка по расстоянию до отвала обваловки — ближайший первый.
            // Если расстояние не задано (нет записи в miner_dump_distances) —
            // ставим в конец (COALESCE → 999999).
            //
            // ВАЖНО: miners.active колонка УДАЛЕНА (миграция 2026_10_30_064751).
            // Используем miners.status = 'active' вместо active = true.
            $miner = Miner::select('miners.*', 'mdd.distance_km as route_distance')
                ->leftJoin('miner_dump_distances as mdd', function ($join) use ($request) {
                    $join->on('mdd.miner_id', '=', 'miners.id')
                         ->where('mdd.dump_id', '=', $request->dump_id);
                })
                ->where('miners.status', Miner::STATUS_ACTIVE)
                ->whereIn('miners.current_rock_id', $targetRockIds)
                ->orderByRaw('COALESCE(mdd.distance_km, 999999) ASC')
                ->first();

            if (!$miner) {
                $rockNames = $zone->rocks->pluck('name_rock')->implode(', ');
                throw new \RuntimeException("Нет работающего забоя с породой зоны ({$rockNames}) для обваловки");
            }

            $currentRock = $miner->currentRock;
            if (!$currentRock) {
                throw new \RuntimeException('У забоя не задана порода');
            }

            // Расстояние от забоя до отвала обваловки (из JOIN, может быть null)
            $loadedDistance = (float) ($miner->route_distance ?? 0);

            Log::info('assignTruckToBerm: забой найден напрямую (ближайший, порода совпадает)', [
                'miner_id'     => $miner->id,
                'miner_name'   => $miner->name_miner,
                'rock_name'    => $currentRock->name_rock,
                'distance_km'  => $loadedDistance,
            ]);
        }

        // Проверки
        if (!$miner || !$miner->isWorking()) {
            throw new \RuntimeException('Забой не работает');
        }
        if (!$currentRock) {
            throw new \RuntimeException('У забоя не задана порода');
        }

        DB::transaction(function () use ($truck, $order, $zone, $currentRock, $request, $miner, $loadedDistance, $miningOrderId) {
            // Завершаем старые незавершённые trip самосвала
            TruckTrip::where('truck_id', $truck->id)
                ->whereNull('completed_at')
                ->update([
                    'completed_at' => SimClock::now(),
                    'load_volume' => 0,
                ]);

            // Создаём новый trip с zone_id = зоне обваловки
            $routeService = app(\App\Services\RouteAssignmentService::class);
            $emptyRunKm = $routeService->calculateEmptyRun($truck, $miner->id);

            $trip = TruckTrip::create([
                'truck_id'        => $truck->id,
                'driver_id'       => $truck->driver_id,
                'miner_id'        => $miner->id,
                'dump_id'         => $request->dump_id,
                'zone_id'         => $zone->id,
                'rock_id'         => $currentRock->id,
                'mining_order_id' => $miningOrderId,
                'distance_km'     => $loadedDistance,
                // SimClock::now(): в демо — сим-время (как у всех таймстампов
                // рейсов), вне демо — обычный now().
                'started_at'      => SimClock::now(),
                'empty_run_km'    => $emptyRunKm,
            ]);

            // Обновляем mining_order (если есть) — привязываем к зоне обваловки
            if ($order) {
                $order->update([
                    'zone_id'           => $zone->id,
                    'rock_id'           => $currentRock->id,
                    'wrr_cursor'        => ($order->wrr_cursor ?? 0) + 1,
                    'last_assigned_at'  => now(),
                ]);
            }

            // Меняем статус самосвала
            $truck->update(['status' => TruckStatus::ToMiner]);

            // Увеличиваем счётчик назначенных самосвалов
            $request->increment('trucks_assigned');
            if ($request->status === BermRequestStatus::Pending) {
                $request->update(['status' => BermRequestStatus::InProgress]);
            }
            $request->refresh();

            Log::info('assignTruckToBerm: trip created', [
                'trip_id'         => $trip->id,
                'truck_id'        => $truck->id,
                'zone_id'         => $zone->id,
                'zone_name'       => $zone->name_zone,
                'berm_zone_id'    => $request->zone_id,
                'dump_id'         => $request->dump_id,
                'miner_id'        => $miner->id,
                'mining_order_id' => $miningOrderId,
                'assigned_total'  => $request->trucks_assigned,
                'remaining'       => $request->remainingToAssign(),
            ]);

            // Хронометраж: самосвал направлен на обваловку (приоритетное
            // назначение вместо обычного маршрута).
            EventLogger::log(
                entityType: 'truck',
                entityId: $truck->id,
                action: 'route_assigned',
                newValue: 'Обваловка: зона ' . $zone->name_zone
                    . ' (назначено ' . $request->trucks_assigned . '/' . $request->trucks_needed . ')',
                context: [
                    'trip_id'        => $trip->id,
                    'driver_id'      => $truck->driver_id,
                    'berm_request_id' => $request->id,
                    'berm'           => true,
                ],
                entityLabel: 'Самосвал ' . ($truck->number ?: '#' . $truck->id),
                occurredAt: $trip->started_at,
            );

            // Уведомления
            $this->notifyDriver($truck, $order ?? $request, $zone, 'berm_assigned');
            $this->broadcastProgress($request);
        });
    }

    /**
     * Вызывается после завершения рейса самосвала (выгрузки на зоне).
     *
     * Проверяет, была ли эта зона под обваловкой, и увеличивает счётчик.
     * Если trucks_completed достиг trucks_needed — закрывает запрос.
     */
    public function onTruckUnloaded(int $truckId, int $zoneId): void
    {
        // Используем транзакцию и блокировку, чтобы инкремент выполненных рейсов 
        // при одновременной выгрузке двух машин не привел к потере данных счетчика
        DB::transaction(function () use ($zoneId) {
            $request = BermRequest::activeForZone($zoneId)->lockForUpdate()->first();
            if (!$request) {
                return;
            }

            $request->increment('trucks_completed');
            $request->refresh();

            Log::info('BermRequest progress', [
                'request_id'        => $request->id,
                'zone_id'           => $zoneId,
                'trucks_completed'  => $request->trucks_completed,
                'trucks_needed'     => $request->trucks_needed,
                'remaining'         => $request->remainingToComplete(),
            ]);

            // Если достаточно самосвалов отсыпали — завершаем
            if ($request->trucks_completed >= $request->trucks_needed) {
                $this->completeRequest($request);
            } else {
                // Иначе пытаемся назначить ещё самосвалов (если ещё нужно)
                $this->assignTrucks($request);
            }

            $this->broadcastProgress($request);
        });
    }

    /**
     * Завершить запрос обваловки автоматически (когда N самосвалов отсыпали).
     */
    protected function completeRequest(BermRequest $request): void
    {
        $request->update([
            'status'       => BermRequestStatus::Completed,
            'completed_at' => now(),
        ]);

        Log::info('BermRequest COMPLETED', [
            'request_id' => $request->id,
            'zone_id'    => $request->zone_id,
            'trucks'     => $request->trucks_completed,
        ]);

        // Хронометраж: обваловка завершена (все N самосвалов отсыпали).
        // Актёр — система (авто-завершение по счётчику).
        EventLogger::log(
            entityType: 'berm_request',
            entityId: $request->id,
            action: 'completed',
            newValue: 'Отсыпали самосвалов: ' . $request->trucks_completed,
            context: ['zone_id' => $request->zone_id],
            entityLabel: 'Обваловка · ' . ($request->zone?->name_zone ?? '#' . $request->zone_id),
        );

        // После завершения — обычные маршруты на эту зону снова работают.
        // Пересинхронизируем и назначаем свободные самосвалы.
        try {
            $this->routeService->assignRoutesToAllFree();
            event(new RoutesUpdated());
        } catch (\Exception $e) {
            Log::error('BermService completeRequest: post-complete sync failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Проверить, находится ли зона под обваловкой.
     */
    public function isZoneUnderBerm(int $zoneId): bool
    {
        return BermRequest::activeForZone($zoneId)->exists();
    }

    /**
     * Получить активный запрос обваловки для зоны (если есть).
     */
    public function getActiveRequestForZone(int $zoneId): ?BermRequest
    {
        return BermRequest::activeForZone($zoneId)->first();
    }

    /**
     * Получить все активные запросы обваловки.
     */
    public function getActiveRequests()
    {
        return BermRequest::active()
            ->with(['zone', 'dump', 'rock', 'creator'])
            ->orderBy('created_at')
            ->get();
    }

    /**
     * Отправить событие прогресса обваловки (вебсокеты).
     */
    protected function broadcastProgress(BermRequest $request): void
    {
        try {
            event(new BermProgress($request));
        } catch (\Exception $e) {
            Log::error('BermService broadcastProgress failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Уведомить водителя о назначении на обваловку.
     * $order может быть null (если обваловка без активного маршрута).
     */
    protected function notifyDriver(Truck $truck, $order, Zone $zone, string $action): void
    {
        if (!$truck->driver_id) {
            return;
        }

        try {
            event(new \App\Events\DriverRouteUpdated(
                (int) $truck->driver_id,
                [
                    'truck_id' => $truck->id,
                    'action'   => $action,
                    'order_id' => $order?->id,
                    'miner_id' => $order?->miner_id,
                    'dump_id'  => $order?->dump_id ?? $zone->dump_id,
                    'zone_id'  => $zone->id,
                    'message'  => 'Назначен на обваловку зоны ' . $zone->name_zone,
                ]
            ));

            Log::info("BermService notifyDriver ({$action}) sent for truck {$truck->id}");
        } catch (\Exception $e) {
            Log::error('BermService notifyDriver failed', ['error' => $e->getMessage()]);
        }
    }
}
