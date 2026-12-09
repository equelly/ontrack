<?php

namespace App\Services;

use App\Models\Truck;
use App\Services\Demo\SimClock;
use App\Models\MiningOrder;
use App\Models\TruckTrip;
use App\Models\Zone;
use App\Models\Miner;
use App\Models\MinerDumpDistance;
use App\Models\SystemSetting;
use App\Enums\Truck\TruckStatus;
use App\Events\DriverRouteUpdated;
use App\Events\DispatcherNotification;
use App\Events\ExcavatorNotification;
use App\Exceptions\NoRouteAvailableException;
use App\Domain\RouteBlockReason;
use App\Domain\QualityMetrics;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;


/**
 * RouteAssignmentService - назначение маршрутов грузовикам
 * 
 * Использует ТОЛЬКО активные маршруты (mining_orders.active = 1)
 * Score рассчитывается динамически
 */
class RouteAssignmentService
{
    const DEFAULT_LOADING_TIME_MINUTES = 5;
    const BUFFER_COEFFICIENT = 1.5;

    /**
     * Бизнес-правила совместимости пород при выгрузке.
     *
     * Каждая зона принимает только ОДНУ породу (смешивание запрещено).
     *
     * Правило «в худшее можно добавить лучшее»:
     *   - Зона, принимающая худшее качество, примет и лучшее.
     *   - Обратное НЕВЕРНО: в зону под лучшее нельзя выгружать худшее.
     *
     * Цепочки по убыванию качества (пример дефолта):
     *   руда_ЦПТ (лучшее) → руда → руда_S (худшее)
     *
     * Цепочки хранятся в БД (таблица rock_fallback_chains) и управляются
     * в админ-панели. Чтение в рантайме — через App\Domain\RockFallbackChain
     * (кеш на запрос). Дефолтные цепочки — в
     * App\Models\RockFallbackChain::defaultRows().
     *
     * ВАЖНО: используются НАЗВАНИЯ пород (name_rock), а не ID —
     * это устойчиво к изменению ID при пересоздании таблицы rocks.
     */

    /**
     * Возвращает приоритетный список НАЗВАНИЙ пород, которые могут быть
     * выгружены на ту же зону, что и запрошенная порода.
     *
     * Делегирует к App\Domain\RockFallbackChain (БД + кеш на запрос).
     *
     * @param string $rockName Название породы (name_rock)
     * @return array Список названий пород в порядке убывания приоритета
     */
    public static function getAcceptableRockNames(string $rockName): array
    {
        return \App\Domain\RockFallbackChain::acceptableRocks($rockName);
    }

    /**
     * Полная карта fallback-цепочек (порода => список допустимых пород
     * по убыванию приоритета). Используется админ-панелью и диагностикой.
     *
     * Делегирует к App\Domain\RockFallbackChain (БД + кеш на запрос).
     *
     * @return array<string, array<int, string>>
     */
    public static function getRockFallbackChainMap(): array
    {
        return \App\Domain\RockFallbackChain::chainMap();
    }

    protected RouteOptimizerService $optimizer;

    public function __construct(RouteOptimizerService $optimizer)
    {
        $this->optimizer = $optimizer;
    }

    /**
     * Получить время погрузки для конкретного забоя
     * Приоритет: фактическое среднее > целевое > дефолт 5 минут
     */
    protected function getLoadingTimeForMiner(Miner $miner): float
    {
        // Сначала пробуем фактическое среднее время
        $avgLoadTime = $miner->getAvgLoadTime(5);
        if ($avgLoadTime && $avgLoadTime > 0) {
            return $avgLoadTime;
        }

        // Затем целевое время (установленное оператором) - в секундах, конвертируем в минуты
        if ($miner->target_load_time && $miner->target_load_time > 0) {
            return (float) $miner->target_load_time / 60;
        }

        // Дефолт
        return self::DEFAULT_LOADING_TIME_MINUTES;
    }

    /**
     * Назначить маршрут грузовику.
     *
     * Вызывается из TruckStatusService::onToMiner() после смены статуса на 'to_miner'
     * Также может вызываться для грузовиков в статусе 'free' или 'completed'.
     *
     * @throws \App\Exceptions\NoRouteAvailableException если нет доступных маршрутов
     *         (содержит диагностику причин в getDiagnostics())
     * @throws \RuntimeException если грузовик занят или другая системная ошибка
     */
    public function assignForTruck(Truck $truck): void
    {
        Log::info('assignForTruck START', ['truck_id' => $truck->id, 'status' => $truck->status?->value]);

        // Разрешаем назначение для статусов: free, completed, to_miner.
        // ВАЖНО: $truck->status — это TruckStatus enum (cast на модели). Сравнивать
        // enum со строковыми литералами через in_array() НЕЛЬЗЯ — PHP 8.1 не
        // анбоксит backed-enum при ==, поэтому in_array(enum, ['free',...]) всегда
        // FALSE → guard ложно срабатывал («Грузовик занят») для ВСЕХ free-самосвалов
        // → 0 рейсов (симптом «free=8 весь день»). Сравниваем с enum-кейсами.
        if (!in_array($truck->status, [TruckStatus::Free, TruckStatus::Completed, TruckStatus::ToMiner])) {
            throw new \RuntimeException("Грузовик занят (статус: {$truck->status?->value})");
        }

        // ===== ПРИОРИТЕТ ОБВАЛОВКИ =====
        // Если есть активные запросы обваловки — сначала пытаемся направить
        // самосвал на обваловку. Обваловка имеет приоритет над обычными маршрутами.
        try {
            $bermService = app(\App\Services\BermService::class);
            $assigned = $bermService->assignTrucks();

            if ($assigned > 0) {
                // Грузовик могли назначить на обваловку — проверим статус
                $truck->refresh();
                if (in_array($truck->status, [TruckStatus::ToMiner, TruckStatus::Loading])) {
                    Log::info('assignForTruck: truck assigned to berm', ['truck_id' => $truck->id]);
                    return;
                }
            }
        } catch (\Exception $e) {
            Log::error('assignForTruck: berm assignment failed', ['error' => $e->getMessage()]);
        }

        DB::transaction(function () use ($truck) {
            // Блокируем самосвал от параллельного назначения.
            // Два вызова assignForTruck() для одного самосвала — второй будет ждать.
            $lockedTruck = Truck::where('id', $truck->id)->lockForUpdate()->first();

            if (!$lockedTruck) {
                throw new \RuntimeException("Грузовик {$truck->id} не найден");
            }

            // Проверяем статус ПОСЛЕ блокировки — мог измениться параллельным вызовом
            if (!in_array($lockedTruck->status, [TruckStatus::Free, TruckStatus::Completed, TruckStatus::ToMiner])) {
                Log::info('assignForTruck: грузовик уже назначен параллельным вызовом', [
                    'truck_id' => $truck->id,
                    'status' => $lockedTruck->status?->value,
                ]);
                throw new \RuntimeException("Грузовик занят (статус: {$lockedTruck->status?->value})");
            }

            // Проверяем, нет ли уже активного trip (защита от дублей)
            $existingTrip = TruckTrip::where('truck_id', $truck->id)
                ->whereNull('completed_at')
                ->lockForUpdate()
                ->exists();

            if ($existingTrip) {
                Log::info('assignForTruck: у грузовика уже есть активный trip', ['truck_id' => $truck->id]);
                throw new \RuntimeException("У грузовика {$truck->id} уже есть активный trip");
            }

            // Обновляем самосвал в памяти, чтобы использовать заблокированную версию
            $truck = $lockedTruck;

            // Получаем только АКТИВНЫЕ маршруты
            $activeOrders = MiningOrder::where('active', true)
                ->with(['miner.currentRock', 'dump.zones.rocks', 'zone'])
                ->get();

            Log::info('Route search before filtering', ['active_orders' => $activeOrders->count()]);

            if ($activeOrders->isEmpty()) {
                $diagnostics = [
                    'primary_reason' => RouteBlockReason::NO_ACTIVE_ORDERS,
                    'summary' => [RouteBlockReason::NO_ACTIVE_ORDERS => 1],
                    'orders' => [],
                ];
                throw new NoRouteAvailableException('Нет активных маршрутов', $diagnostics);
            }

            // Фильтруем маршруты с диагностикой причин отказа
            $filterResult = $this->filterRoutesWithAvailableZones($activeOrders, $truck);
            $availableRoutes = $filterResult['available'];
            $diagnostics = $filterResult['diagnostics'];

            Log::info('Route search after filtering', [
                'filtered' => count($availableRoutes),
                'blocked' => count($diagnostics['orders']),
            ]);

            if (empty($availableRoutes)) {
                throw new NoRouteAvailableException('Нет доступных маршрутов', $diagnostics);
            }

            // Выбираем маршрут по WRR с учётом весов, холостого пробега и состояния забоя
            $selectedRoute = $this->selectByWeightedWRR($availableRoutes, $truck);

            Log::info('Выбран маршрут', [
                'order_id' => $selectedRoute['order']->id,
                'miner_id' => $selectedRoute['order']->miner_id,
                'dump_id' => $selectedRoute['order']->dump_id,
                'zone_id' => $selectedRoute['zone']->id,
                'weight' => $selectedRoute['order']->weight,
                'empty_run_km' => $selectedRoute['empty_run_km'] ?? 0,
                'miner_priority' => $selectedRoute['miner_priority'] ?? 0,
            ]);

            $this->createTripAndAssign(
                $truck,
                $selectedRoute['order'],
                $selectedRoute['zone'],
                $selectedRoute['rock_id']
            );

            $this->notifyDriver($truck, $selectedRoute['order'], 'route_assigned');
            $this->notifyDispatcher($truck, $selectedRoute['order'], 'route_assigned');
            $this->notifyExcavator($truck, $selectedRoute['order'], 'route_assigned');

            Log::info('assignForTruck END');
        });
    }

    /**
     * Диагностика причин, по которым грузовику не может быть назначен маршрут.
     *
     * НЕ делает назначение — только возвращает массив причин.
     * Используется в DriverPanel (для показа водителю) и MainDispatcherPanel
     * (для показа во вкладке «Самосвалы» для свободных машин без маршрута).
     *
     * @return array Формат как в NoRouteAvailableException::diagnostics:
     *     [
     *         'can_assign' => bool,
     *         'primary_reason' => string|null,        // RouteBlockReason::*
     *         'summary' => [reason_code => count],    // сводка
     *         'orders' => [                          // детали по каждому маршруту
     *             ['order_id', 'miner_id', 'miner_name', 'dump_id', 'rock_id', 'reason'],
     *         ],
     *     ]
     */
    public function diagnoseForTruck(Truck $truck): array
    {
        // Если грузовик занят — это и есть причина.
        // enum-кейсы, не строки (см. комментарий в assignForTruck).
        if (!in_array($truck->status, [TruckStatus::Free, TruckStatus::Completed, TruckStatus::ToMiner])) {
            return [
                'can_assign' => false,
                'primary_reason' => RouteBlockReason::TRUCK_BUSY,
                'summary' => [RouteBlockReason::TRUCK_BUSY => 1],
                'orders' => [],
            ];
        }

        $activeOrders = MiningOrder::where('active', true)
            ->with(['miner.currentRock', 'dump.zones.rocks', 'zone'])
            ->get();

        if ($activeOrders->isEmpty()) {
            return [
                'can_assign' => false,
                'primary_reason' => RouteBlockReason::NO_ACTIVE_ORDERS,
                'summary' => [RouteBlockReason::NO_ACTIVE_ORDERS => 1],
                'orders' => [],
            ];
        }

        $filterResult = $this->filterRoutesWithAvailableZones($activeOrders, $truck);

        return [
            'can_assign' => !empty($filterResult['available']),
            'primary_reason' => $filterResult['diagnostics']['primary_reason'],
            'summary' => $filterResult['diagnostics']['summary'],
            'orders' => $filterResult['diagnostics']['orders'],
        ];
    }

    /**
     * Проверяет, запрещена ли порода для грузовика
     */
    protected function isRockRestricted(int $truckId, int $rockId): bool
    {
        return \App\Models\TruckRestriction::where('truck_id', $truckId)
            ->where('rock_id', $rockId)
            ->exists();
    }

    /**
     * Фильтруем маршруты с доступными зонами + собираем диагностику причин отказа.
     *
     * Возвращает и доступные маршруты, и детали по каждому заблокированному.
     * Эта информация показывается водителю (точная причина «маршрутов нет»)
     * и диспетчеру (вкладка «Самосвалы» → для свободных машин без маршрута).
     *
     * @return array{available: array, diagnostics: array}
     */
    protected function filterRoutesWithAvailableZones($orders, Truck $truck): array
    {
        $available = [];
        $diagnosticsOrders = [];
        $summary = [];

        foreach ($orders as $order) {
            $miner = $order->miner;
            $reason = null;

            // ===== 1. ПРОВЕРКА ЗАБОЯ =====
            // Раньше было две проверки: !$miner->active (булево, наследие) + !isWorking().
            // Поле active убрано — теперь только проверка статуса через isWorking()
            // (которая внутри проверяет status === STATUS_ACTIVE).
            if (!$miner) {
                $reason = RouteBlockReason::MINER_NOT_FOUND;
            } elseif (!$miner->isWorking()) {
                $reason = RouteBlockReason::MINER_NOT_WORKING;
            }

            // ===== 1.5. ПРОВЕРКА НАЛИЧИЯ РАССТОЯНИЯ (mining_orders ←→ miner_dump_distances)
            // MiningOrder должен иметь запись в miner_dump_distances для пары
            // (miner_id, dump_id). Без этого невозможно рассчитать холостой пробег
            // и валидировать общее расстояние. Блокируем как NO_DISTANCE_DATA.
            if (!$reason) {
                $hasDistance = MinerDumpDistance::where('miner_id', $order->miner_id)
                    ->where('dump_id', $order->dump_id)
                    ->exists();
                if (!$hasDistance) {
                    $reason = RouteBlockReason::NO_DISTANCE_DATA;
                    Log::warning('filterRoutesWithAvailableZones: нет записи в miner_dump_distances', [
                        'order_id' => $order->id,
                        'miner_id' => $order->miner_id,
                        'dump_id'  => $order->dump_id,
                    ]);
                }
            }

            // ===== 2. ПРОВЕРКА ПОРОДЫ =====
            if (!$reason) {
                $currentRock = $miner->currentRock;
                if (!$currentRock) {
                    $reason = RouteBlockReason::NO_CURRENT_ROCK;
                }
            } else {
                $currentRock = $miner?->currentRock;
            }

            // ===== 3. ПРОВЕРКА ЗАГРУЗКИ ЗАБОЯ =====
            if (!$reason && !$this->canAssignToMiner($order)) {
                $reason = RouteBlockReason::MINER_OVERLOADED;
            }

            // ===== 4. ПРОВЕРКА ОГРАНИЧЕНИЙ ГРУЗОВИКА =====
            if (!$reason && $currentRock && $this->isRockRestricted($truck->id, $currentRock->id)) {
                $reason = RouteBlockReason::ROCK_RESTRICTED;
            }

            // ===== 5. ПОИСК ЗОНЫ =====
            $zone = null;
            if (!$reason) {
                // Если у MiningOrder задана zone_id — проверяем её
                if ($order->zone_id && $order->zone) {
                    if ($order->zone->delivery && $order->zone->volume < $order->zone->capacity) {
                        $zone = $order->zone;
                    }
                }

                // Если зона недоступна — ищем автоматически с учётом fallback-пород
                if (!$zone) {
                    $zone = $this->selectZoneForRock($order->dump_id, $currentRock->id);
                    if ($zone) {
                        // Сохраняем найденную зону для диспетчера и следующих грузовиков
                        $order->update(['zone_id' => $zone->id]);
                        $order->refresh();
                    } else {
                        $reason = RouteBlockReason::NO_AVAILABLE_ZONES;
                    }
                }

                // ===== ПРОВЕРКА ОБВАЛОВКИ =====
                // Если зона под обваловкой — обычные маршруты на неё не назначаются.
                // Самосвалы на обваловку направляются через BermService (приоритет).
                if ($zone && !$reason) {
                    try {
                        $bermService = app(\App\Services\BermService::class);
                        if ($bermService->isZoneUnderBerm($zone->id)) {
                            $reason = RouteBlockReason::ZONE_UNDER_BERM;
                            Log::info("Маршрут {$order->id}: зона {$zone->id} под обваловкой — обычный маршрут заблокирован");
                            $zone = null;
                        }
                    } catch (\Exception $e) {
                        Log::error('Проверка обваловки в filterRoutesWithAvailableZones: ' . $e->getMessage());
                    }
                }
            }

            // ===== 6. РЕЗУЛЬТАТ =====
            if ($reason) {
                // Маршрут заблокирован — добавляем в диагностику
                $diagnosticsOrders[] = [
                    'order_id' => $order->id,
                    'miner_id' => $order->miner_id,
                    'miner_name' => $miner?->name_miner ?? "Забой #{$order->miner_id}",
                    'miner_status' => $miner?->status,
                    'dump_id' => $order->dump_id,
                    'rock_id' => $currentRock?->id,
                    'rock_name' => $currentRock?->name_rock,
                    'reason' => $reason,
                    'reason_label' => RouteBlockReason::label($reason),
                    'action' => RouteBlockReason::action($reason),
                ];
                $summary[$reason] = ($summary[$reason] ?? 0) + 1;

                Log::debug("Маршрут {$order->id} пропущен: {$reason}", [
                    'miner_id' => $order->miner_id,
                    'miner_status' => $miner?->status,
                    'rock_id' => $currentRock?->id,
                ]);
            } else {
                // Маршрут доступен
                $loadingTime = $this->getLoadingTimeForMiner($miner);
                $available[] = [
                    'order' => $order,
                    'zone' => $zone,
                    'rock_id' => $currentRock->id,
                    'weight' => $order->weight ?? 100,
                    'loading_time' => $loadingTime,
                ];
            }
        }

        // Определяем «основную» причину (по частоте встречаемости)
        $primaryReason = null;
        if (empty($available) && !empty($summary)) {
            arsort($summary);
            $primaryReason = array_key_first($summary);
        }

        $diagnostics = [
            'primary_reason' => $primaryReason,
            'summary' => $summary,
            'orders' => $diagnosticsOrders,
        ];

        return [
            'available' => $available,
            'diagnostics' => $diagnostics,
        ];
    }

    /**
     * Эффективный вес маршрута для WRR с поправкой на качество (K_q).
     *
     * effective_weight = max(1, base_weight × K_q)
     *
     * K_q рассчитывается из пары (забой → зона) по показателям ПОРОДЫ РЕЙСА
     * (per-rock): насколько забой двигает накопленное качество зоны к цели
     * (см. QualityCalculator::computeKq). Это и есть «динамическое усреднение
     * грузопотоков с колёс»: пока накопленное качество зоны ниже цели —
     * забой с лучшим содержанием полезного компонента получает вес выше,
     * как только цель достигнута/примеси растут — вес снижается.
     *
     * Мастер-переключатель rocks.quality_controlled: если порода рейса не
     * контролируется по качеству (вскрыша, или флаг выключен) → K_q = 1,
     * маршрутится как сегодня (только базовый WRR). Если у зоны нет target_quality
     * или у забоя нет quality_params — тоже 1. Любая ошибка — fallback на базовый
     * вес, чтобы качество никогда не ломало маршрутизацию.
     *
     * Глобальный регулятор диспетчера (SystemSetting):
     *   quality_averaging_enabled=false → усреднение грузопотоков по качеству
     *   выключено ЦЕЛИКОМ: K_q не считается, возвращается базовый вес. Это
     *   главный выключатель поверх per-rock флагов — для контрольных прогонов
     *   «без усреднения» и для ручного режима диспетчера.
     *   kq_deadzone_fraction — глобальный буфер (мёртвая зона): передаётся в
     *   computeKq() и перекрывает per-metric dead_zone_pct, пока зона в буфере —
     *   вес не дёргается.
     *
     * ВАЖНО: опорным служит base_weight (100 или значение диспетчера), а НЕ
     * текущий weight — последний хранит системную корректировку предыдущего
     * цикла, и умножение поправки на саму себя накапливало бы сдвиг.
     * Ручное закрепление (weight_source=manual, красный бейдж) диспетчером
     * не корректируется вовсе: вес возвращается как есть.
     */
    protected function effectiveWeight(array $route): float
    {
        $order = $route['order'];

        // Ручное закрепление веса диспетчером — алгоритм не вмешивается.
        if (($order->weight_source ?? 'default') === 'manual') {
            return max(1, (float) ($order->weight ?? 100));
        }

        $baseWeight = $order->base_weight ?? ($route['weight'] ?? ($order->weight ?? 100));
        $baseWeight = max(1, (float) $baseWeight);

        // Регулятор диспетчера №1: усреднение выключено — K_q не считается.
        // Вызов до try — чтобы выключение не зависело от состояния БД метрик.
        if (!SystemSetting::isQualityAveragingEnabled()) {
            return $baseWeight;
        }

        try {
            // rock_id рейса — определяет набор показателей (per-rock).
            // Приоритет: явный rock_id маршрута → current_rock_id забоя.
            $rockId = $route['rock_id']
                ?? $order->miner?->current_rock_id
                ?? null;

            if ($rockId === null || !QualityMetrics::isControlled((int) $rockId)) {
                return $baseWeight;
            }

            $miner = $order->miner ?? null;
            $zone = $route['zone'] ?? null;
            if (!$miner || !$zone) {
                return $baseWeight;
            }

            // Селективная выемка: F_c берётся per-rock — для породы рейса,
            // а не плоско из miners.quality_params (кэша текущей породы).
            $minerParams = $miner->getQualityParamsForRock((int) $rockId);

            // Регулятор диспетчера №2: глобальный буфер (мёртвая зона) —
            // доля коридора, внутри которой вес не корректируется.
            // null → per-metric dead_zone_pct (настройка метрик в админке).
            $kq = $this->qualityCalculator()->computeKq(
                is_array($minerParams) ? $minerParams : null,
                $zone->target_quality ? (array) $zone->target_quality : null,
                $zone->current_accumulated ? (array) $zone->current_accumulated : null,
                (int) $rockId,
                SystemSetting::getKqDeadzoneFraction()
            );

            return max(1, $baseWeight * $kq);
        } catch (\Throwable $e) {
            Log::warning('effectiveWeight: K_q calc failed, using base weight', [
                'error' => $e->getMessage(),
            ]);
            return $baseWeight;
        }
    }

    /**
     * Персистенс + хронометраж системной корректировки веса (зелёный бейдж).
     *
     * effectiveWeight() чистая — вызывается повторно в usort, поэтому запись
     * вынесена сюда и выполняется один раз на маршрут в цикле выбора.
     * Пишем только ИЗМЕНЕНИЕ округлённого значения: журнал не заливается
     * на каждом назначении, а фиксирует фактический дрейф K_q. Ручное
     * закрепление (weight_source=manual) не трогаем — красный бейдж
     * держится, пока диспетчер не снимет его сам.
     *
     * EventLogger безопасен внутри бизнес-транзакций (afterCommit), ошибки
     * записи не роняют назначение маршрута.
     */
    protected function syncSystemWeight(MiningOrder $order, float $effectiveWeight): void
    {
        if (($order->weight_source ?? 'default') === 'manual') {
            return;
        }

        $newWeight = max(1, (int) round($effectiveWeight));
        $oldWeight = (int) ($order->weight ?? 100);
        if ($newWeight === $oldWeight) {
            return;
        }

        $order->weight = $newWeight;
        $order->weight_source = 'system';
        $order->save();

        $baseWeight = max(1, (int) ($order->base_weight ?? 100));

        // Хронометраж: система пересчитала вес маршрута под качество породы.
        EventLogger::log(
            entityType: 'mining_order',
            entityId: $order->id,
            action: 'route_weight_system',
            oldValue: (string) $oldWeight,
            newValue: (string) $newWeight,
            context: [
                'base_weight' => $baseWeight,
                'kq'          => round($effectiveWeight / $baseWeight, 3),
                'miner'       => $order->miner?->name_miner,
                'dump'        => $order->dump?->name_dump,
            ],
            entityLabel: 'Маршрут ' . ($order->miner?->name_miner ?? '#' . $order->miner_id)
                . ' → ' . ($order->dump?->name_dump ?? '#' . $order->dump_id),
        );
    }

    protected function qualityCalculator(): QualityCalculator
    {
        return app(QualityCalculator::class);
    }

    /**
     * Выбор маршрута по Weighted WRR.
     *
     * Учитывает:
     *   1. last_assigned_at — если прошло меньше времени погрузки, повышаем score
     *   2. wrr_cursor / weight — базовый WRR
     *   3. Динамическое время погрузки для каждого забоя
     *   4. Холостой пробег от текущего места самосвала до забоя × 0.7
     *   5. Состояние забоя (active / underloaded / overloaded)
     *
     * @param array $routes Доступные маршруты (с ключами order, zone, rock_id, weight, loading_time)
     * @param Truck $truck Самосвал, которому назначается маршрут
     * @return array Выбранный маршрут с доп. полями: empty_run_km, miner_priority
     */
    protected function selectByWeightedWRR(array $routes, Truck $truck): ?array
    {
        if (count($routes) === 0) {
            return null;
        }

        if (count($routes) === 1) {
            // Дополняем единственный маршрут информацией для логирования
            $routes[0]['empty_run_km'] = $this->calculateEmptyRun($truck, $routes[0]['order']->miner_id);
            $routes[0]['miner_priority'] = $this->calculateMinerPriority($routes[0]['order']->miner_id);
            // Конкурентов нет, но системную корректировку веса обновляем —
            // вкладка «Маршруты» показывает актуальный расчёт K_q.
            $this->syncSystemWeight($routes[0]['order'], $this->effectiveWeight($routes[0]));
            Log::info('WRR: только один маршрут, выбор без сравнения', [
                'truck_id'  => $truck->id,
                'order_id'  => $routes[0]['order']->id,
                'miner_id'  => $routes[0]['order']->miner_id,
                'miner_name'=> $routes[0]['order']->miner?->name_miner,
            ]);
            return $routes[0];
        }

        // Считаем score для каждого маршрута (до сортировки) — нужно для логирования
        $scoredRoutes = array_map(function($route) use ($truck) {
            $order = $route['order'];

            $effectiveWeight = $this->effectiveWeight($route);
            // Системная корректировка веса: персистим и пишем в хронометраж
            // только при изменении (см. syncSystemWeight).
            $this->syncSystemWeight($order, $effectiveWeight);
            $baseScore = ($order->wrr_cursor ?? 0) / $effectiveWeight;
            $loadingTimeSeconds = ($route['loading_time'] ?? 0) * 60;

            $lastAssigned = $order->last_assigned_at;
            $secondsSince = $lastAssigned ? now()->diffInSeconds($lastAssigned) : $loadingTimeSeconds;
            $recentPenalty = ($secondsSince < $loadingTimeSeconds)
                ? ($loadingTimeSeconds - $secondsSince) * 10
                : 0;

            $emptyRunKm = $this->calculateEmptyRun($truck, $order->miner_id);
            $emptyRunPenalty = $emptyRunKm * self::EMPTY_RUN_COEFFICIENT;

            $minerPriority = $this->calculateMinerPriority($order->miner_id);

            // ВАЖНО: +minerPriority (не -!). Подробности в selectByWeightedWRR ниже.
            $totalScore = $baseScore + $recentPenalty + $emptyRunPenalty + $minerPriority;

            return [
                'route'             => $route,
                'order_id'          => $order->id,
                'miner_id'          => $order->miner_id,
                'miner_name'        => $order->miner?->name_miner,
                'wrr_cursor'        => $order->wrr_cursor ?? 0,
                'weight'            => $order->weight ?? 1,
                'effective_weight'  => round($effectiveWeight, 2),
                'base_score'        => round($baseScore, 2),
                'recent_penalty'    => round($recentPenalty, 2),
                'empty_run_km'      => round($emptyRunKm, 2),
                'empty_run_penalty' => round($emptyRunPenalty, 2),
                'miner_priority'    => round($minerPriority, 2),
                'total_score'       => round($totalScore, 2),
            ];
        }, $routes);

        // Логируем ВСЕ маршруты с их scores — до сортировки
        Log::info('WRR: список всех доступных маршрутов с scores', [
            'truck_id'         => $truck->id,
            'truck_location'   => $truck->getCurrentLocationDumpId(),
            'routes_count'     => count($scoredRoutes),
            'routes'           => array_map(fn($r) => [
                'order_id'          => $r['order_id'],
                'miner'             => $r['miner_name'] ?? ('#'.$r['miner_id']),
                'cursor'            => $r['wrr_cursor'],
                'weight'            => $r['weight'],
                'eff_weight'        => $r['effective_weight'],
                'base'              => $r['base_score'],
                'recent_penalty'    => $r['recent_penalty'],
                'empty_run_km'      => $r['empty_run_km'],
                'empty_run_penalty' => $r['empty_run_penalty'],
                'miner_priority'   => $r['miner_priority'],
                'TOTAL'             => $r['total_score'],
            ], $scoredRoutes),
        ]);

        // Сортируем по общей сумме score
        usort($routes, function($a, $b) use ($truck) {
            $baseScoreA = ($a['order']->wrr_cursor ?? 0) / $this->effectiveWeight($a);
            $baseScoreB = ($b['order']->wrr_cursor ?? 0) / $this->effectiveWeight($b);

            // Динамическое время погрузки в секундах для каждого маршрута
            $loadingTimeSecondsA = $a['loading_time'] * 60;
            $loadingTimeSecondsB = $b['loading_time'] * 60;

            // Штраф за недавнее назначение (чтобы не отправлять один за другим)
            $lastAssignedA = $a['order']->last_assigned_at;
            $lastAssignedB = $b['order']->last_assigned_at;

            $secondsSinceA = $lastAssignedA ? now()->diffInSeconds($lastAssignedA) : $loadingTimeSecondsA;
            $secondsSinceB = $lastAssignedB ? now()->diffInSeconds($lastAssignedB) : $loadingTimeSecondsB;

            $recentPenaltyA = ($secondsSinceA < $loadingTimeSecondsA) ? ($loadingTimeSecondsA - $secondsSinceA) * 10 : 0;
            $recentPenaltyB = ($secondsSinceB < $loadingTimeSecondsB) ? ($loadingTimeSecondsB - $secondsSinceB) * 10 : 0;

            // Холостой пробег: от текущего места самосвала до забоя × 0.7
            $emptyRunA = $this->calculateEmptyRunPenalty($truck, $a['order']->miner_id);
            $emptyRunB = $this->calculateEmptyRunPenalty($truck, $b['order']->miner_id);

            // Приоритет забоя (отрицательный = лучше): недозагруженный забой имеет преимущество
            $minerPriorityA = $this->calculateMinerPriority($a['order']->miner_id);
            $minerPriorityB = $this->calculateMinerPriority($b['order']->miner_id);

            // Общий score = base + recent_penalty + empty_run_penalty + miner_priority
            // ПЛЮС miner_priority, потому что недозагруженный забой имеет ОТРИЦАТЕЛЬНЫЙ приоритет
            // (например -20), и +(-20) = -20 УМЕНЬШАЕТ score → забой выбирается раньше.
            // Перегруженный забой имеет ПОЛОЖИТЕЛЬНЫЙ приоритет (+50), и +50 УВЕЛИЧИВАЕТ score.
            // WRR выбирает минимальный score → недозагруженные забои выигрывают.
            //
            // РАНЬШЕ ТУТ БЫЛ МИНУС (- miner_priority) — это инвертировало логику:
            // недозагруженные забои получали БОЛЬШИЙ score и никогда не выбирались.
            // Баг проявлялся так: всегда выбирался забой с miner_priority=0 (как ЭКГ-9).
            $scoreA = $baseScoreA + $recentPenaltyA + $emptyRunA + $minerPriorityA;
            $scoreB = $baseScoreB + $recentPenaltyB + $emptyRunB + $minerPriorityB;

            return $scoreA <=> $scoreB;
        });

        // Дополняем выбранный маршрут информацией для логирования
        $routes[0]['empty_run_km'] = $this->calculateEmptyRun($truck, $routes[0]['order']->miner_id);
        $routes[0]['miner_priority'] = $this->calculateMinerPriority($routes[0]['order']->miner_id);

        // Находим score выбранного (после сортировки — это минимальный)
        $chosen = collect($scoredRoutes)->firstWhere('order_id', $routes[0]['order']->id);

        Log::info('WRR: выбран маршрут', [
            'truck_id'         => $truck->id,
            'truck_location'   => $truck->getCurrentLocationDumpId(),
            'order_id'         => $routes[0]['order']->id,
            'miner_id'         => $routes[0]['order']->miner_id,
            'miner_name'       => $routes[0]['order']->miner?->name_miner,
            'empty_run_km'     => $routes[0]['empty_run_km'],
            'empty_run_penalty'=> $routes[0]['empty_run_km'] * self::EMPTY_RUN_COEFFICIENT,
            'miner_priority'   => $routes[0]['miner_priority'],
            'chosen_score'     => $chosen['total_score'] ?? null,
            'all_scores'       => array_map(fn($r) => [
                'miner' => $r['miner_name'] ?? ('#'.$r['miner_id']),
                'TOTAL' => $r['total_score'],
            ], $scoredRoutes),
        ]);

        return $routes[0];
    }

    /**
     * Рассчитать приоритет забоя для учёта в score WRR.
     *
     * Логика:
     *   - Забой active → базовый приоритет 0
     *   - Забой недозагруженный (current < recommended - 1) → -20 (хочется направить туда самосвалы)
     *   - Забой перегруженный (current >= recommended) → +50 (не направлять)
     *   - Забой в non-active статусе → +999 (исключается, но уже отфильтровано в filterRoutes)
     *
     * ВАЖНО: отрицательный приоритет = лучше (хочется выбрать)
     *        положительный приоритет = хуже (не хочется выбирать)
     *
     * @param int $minerId
     * @return float Приоритет (отрицательный = лучше)
     */
    protected function calculateMinerPriority(int $minerId): float
    {
        $miner = Miner::find($minerId);
        if (!$miner) {
            return 999.0; // Не существует — большой штраф
        }

        // Если забой не active — не должно сюда попасть (отфильтровано в filterRoutes)
        if (!$miner->isWorking()) {
            return 999.0;
        }

        // Получаем рекомендации по количеству самосвалов
        $recommendations = $miner->getRecommendedTruckCount();
        if (!$recommendations) {
            return 0.0; // Нет данных — нейтральный приоритет
        }

        $recommended = $recommendations['recommended'] ?? 2;
        $current = $recommendations['current'] ?? 0;

        // Недозагруженный — направить туда самосвалы (отрицательный приоритет)
        if ($current < $recommended - 1) {
            return -20.0;
        }

        // Перегруженный — не направлять (положительный приоритет)
        if ($current >= $recommended) {
            return 50.0;
        }

        // В норме — нейтрально
        return 0.0;
    }

    /**
     * Рассчитать холостой пробег самосвала от его текущего местоположения до забоя.
     *
     * Логика:
     *   - Получаем dump_id текущего местоположения самосвала (последний отвал
     *     разгрузки, либо сервисная точка если истории нет —
     *     см. Truck::getCurrentLocationDumpId)
     *   - Ищем расстояние отвал_текущий → забой в miner_dump_distances
     *     (используем симметричную запись: расстояние miner→dump = dump→miner)
     *   - Если currentDumpId = null (нет истории И нет сервисной точки) → null
     *   - Если записи в miner_dump_distances нет → null + log error (баг:
     *     такой MiningOrder должен блокироваться в filterRoutesWithAvailableZones)
     *
     * @param Truck $truck Самосвал, которому назначается маршрут
     * @param int $minerId ID забоя, куда направляется самосвал
     * @return float|null Расстояние холостого пробега (км), либо null если нет данных
     */
    public function calculateEmptyRun(Truck $truck, int $minerId): ?float
    {
        // Текущее местоположение самосвала (отвал, где он находится)
        // Может вернуть null только если нет ни истории, ни сервисной точки
        $currentDumpId = $truck->getCurrentLocationDumpId();

        if (!$currentDumpId) {
            Log::warning('calculateEmptyRun: нет текущего местоположения и нет сервисной точки', [
                'truck_id' => $truck->id,
                'miner_id' => $minerId,
            ]);
            return null;
        }

        // Ищем расстояние от текущего отвала до забоя.
        // Таблица miner_dump_distances хранит пары (miner_id, dump_id, distance_km).
        // Симметрия: расстояние отвал→забой = забой→отвал (одна запись на пару).
        $distance = MinerDumpDistance::where('miner_id', $minerId)
            ->where('dump_id', $currentDumpId)
            ->value('distance_km');

        if ($distance === null) {
            // Этого быть не должно — MiningOrder без записи в distances блокируется
            // на этапе filterRoutesWithAvailableZones (RouteBlockReason::NO_DISTANCE_DATA).
            // Если сюда попали — это баг, логируем как ошибку.
            Log::error('calculateEmptyRun: нет записи в miner_dump_distances', [
                'truck_id'        => $truck->id,
                'miner_id'        => $minerId,
                'current_dump_id' => $currentDumpId,
            ]);
            return null;
        }

        return (float) $distance;
    }

    /**
     * Коэффициент для холостого пробега (типичный для карьеров).
     * Холостой пробег "дешевле" гружёного, потому что самосвал без груза
     * расходует меньше топлива и быстрее едет.
     */
    const EMPTY_RUN_COEFFICIENT = 0.7;

    /**
     * Рассчитать штраф за холостой пробег для использования в score WRR.
     *
     * Если calculateEmptyRun вернул null (нет данных) — возвращаем 0 (нейтрально
     * для WRR). Иначе — empty_run × 0.7 (холостой дешевле гружёного).
     */
    public function calculateEmptyRunPenalty(Truck $truck, int $minerId): float
    {
        $emptyRun = $this->calculateEmptyRun($truck, $minerId);
        return $emptyRun !== null ? $emptyRun * self::EMPTY_RUN_COEFFICIENT : 0;
    }

    /**
     * Выбрать доступную зону для конкретной породы на отвалe.
     * Использует приоритетный список пород через getAcceptableRockNames().
     *
     * ВАЖНО: ищет по НАЗВАНИЮ породы (name_rock), а не по ID —
     * устойчив к изменению ID при пересоздании таблицы rocks.
     *
     * @param int $dumpId ID отвалa
     * @param int $rockId ID породы (берём из него name_rock через модель Rock)
     * @return Zone|null Первая наименее заполненная зона, или null
     */
    public function selectZoneForRock(int $dumpId, int $rockId): ?Zone
    {
        // Получаем название породы по ID
        $rock = \App\Models\Rock::find($rockId);
        if (!$rock) {
            return null;
        }

        $acceptableRockNames = self::getAcceptableRockNames($rock->name_rock);

        foreach ($acceptableRockNames as $acceptableRockName) {
            $zone = Zone::where('dump_id', $dumpId)
                ->where('delivery', true)
                ->whereRaw('volume < capacity')
                ->whereHas('rocks', fn($q) => $q->where('rocks.name_rock', $acceptableRockName))
                ->orderBy('volume', 'asc')
                ->first();

            if ($zone) {
                if ($acceptableRockName !== $rock->name_rock) {
                    Log::info("selectZoneForRock: fallback породы", [
                        'dump_id' => $dumpId,
                        'requested_rock' => $rock->name_rock,
                        'used_rock' => $acceptableRockName,
                        'zone_id' => $zone->id,
                        'zone_name' => $zone->name_zone,
                    ]);
                }
                return $zone;
            }
        }

        Log::info("selectZoneForRock: нет зон для всех fallback-пород", [
            'dump_id' => $dumpId,
            'checked_rock_names' => $acceptableRockNames,
        ]);

        return null;
    }

    /**
     * Назначить маршруты всем свободным грузовикам (free или completed).
     *
     * Использует lockForUpdate() для списка самосвалов — два параллельных вызова
     * assignRoutesToAllFree() не выберут один и тот же самосвал дважды.
     */
    public function assignRoutesToAllFree(): int
    {
        $count = 0;

        DB::transaction(function () use (&$count) {
            // Блокируем свободные самосвалы от параллельного назначения
            $freeTrucks = Truck::whereIn('status', ['free', 'completed'])
                ->orderBy('updated_at', 'asc')
                ->lockForUpdate()
                ->get();

            foreach ($freeTrucks as $truck) {
                try {
                    $this->assignForTruck($truck);
                    if ($truck->fresh()->status !== TruckStatus::Free) {
                        $count++;
                    }
                } catch (\Throwable $e) {
                    // Ловим \Throwable (не только \Exception): если assignForTruck
                    // бросает \Error (TypeError/property-on-null и т.п.), он НЕ должен
                    // откатывать назначения ДРУГИХ самосвалов этого тика. Раньше catch
                    // \Exception пропускал \Error → транзакция откатывалась целиком →
                    // все 8 самосвалов оставались free (симптом «free=8 весь день»).
                    if ($e instanceof NoRouteAvailableException) {
                        Log::debug("assignRoutesToAllFree: нет маршрута для грузовика {$truck->id}", [
                            'reason' => $e->getPrimaryReason(),
                        ]);
                    } else {
                        Log::error("Ошибка назначения для грузовика {$truck->id}", [
                            'class'   => get_class($e),
                            'message' => $e->getMessage(),
                            'file'    => $e->getFile() . ':' . $e->getLine(),
                        ]);
                    }
                }
            }
        });

        return $count;
    }

    /**
     * Переназначить грузовик
     */
    public function reassignTruck(Truck $truck, MiningOrder $newOrder): bool
    {
        if (in_array($truck->status, [TruckStatus::Loading, TruckStatus::Unloading])) {
            Log::warning("Нельзя переназначить грузовик {$truck->id} в статусе {$truck->status?->value}");
            return false;
        }

        return DB::transaction(function () use ($truck, $newOrder) {
            $this->cancelCurrentTrip($truck);

            if (!$newOrder->active) {
                Log::warning("Маршрут {$newOrder->id} не активен");
                return false;
            }

            $miner = $newOrder->miner;
            $currentRock = $miner?->currentRock;

            if (!$currentRock) {
                Log::warning("Нет породы в забое {$newOrder->miner_id}");
                return false;
            }

            $zone = $this->selectZoneForRock($newOrder->dump_id, $currentRock->id);
            
            if (!$zone) {
                Log::warning("Нет доступной зоны для маршрута {$newOrder->id}");
                return false;
            }

            $this->createTripAndAssign($truck, $newOrder, $zone, $currentRock->id);

            $this->notifyDriver($truck, $newOrder, 'route_reassigned');
            $this->notifyDispatcher($truck, $newOrder, 'route_reassigned');
            $this->notifyExcavator($truck, $newOrder, 'route_reassigned');

            return true;
        });
    }

    /**
     * Отменить текущее назначение
     */
    public function cancelCurrentTrip(Truck $truck): void
    {
        $trip = TruckTrip::where('truck_id', $truck->id)
            ->whereNull('completed_at')
            ->latest()
            ->first();

        if ($trip) {
            $trip->delete();
            Log::info("Trip {$trip->id} удалён для грузовика {$truck->id}");
        }
    }

    /**
     * Создать trip и назначить маршрут.
     *
     * ВАЖНО: этот метод должен вызываться ТОЛЬКО внутри транзакции,
     * потому что использует lockForUpdate() для MiningOrder. Если вызвать
     * без транзакции — lockForUpdate() сработает в auto-commit режиме и
     * блокировка сразу снимется (не будет защиты от race condition).
     *
     * @throws \RuntimeException если метод вызван без активной транзакции
     */
    protected function createTripAndAssign(Truck $truck, MiningOrder $order, Zone $zone, ?int $rockId = null): void
    {
        // Защита от вызова без транзакции — lockForUpdate() без транзакции бесполезен
        if (DB::transactionLevel() === 0) {
            throw new \RuntimeException(
                'createTripAndAssign должен вызываться внутри DB::transaction() — ' .
                'иначе lockForUpdate() не обеспечивает защиту от race condition'
            );
        }

        Log::info('createTripAndAssign START', [
            'truck_id' => $truck->id,
            'order_id' => $order->id,
            'zone_id' => $zone->id,
        ]);

        try {
            // Завершаем старые незавершённые trip
            TruckTrip::where('truck_id', $truck->id)
                ->whereNull('completed_at')
                ->update([
                    'completed_at' => SimClock::now(),
                    'load_volume' => 0,
                ]);

            // Создаём новый trip
            // Сохраняем холостой пробег и гружёное расстояние для статистики
            // empty_run_km теперь nullable: null = "нет данных" (отстой, нет записи в distances),
            // число = реальное расстояние
            $emptyRunKm = $this->calculateEmptyRun($truck, $order->miner_id);
            $loadedDistance = (float) ($order->distance_km ?? 0);
            // Фолбэк: если у order distance_km пуст (рассинхронная/устаревшая запись),
            // берём из miner_dump_distances — иначе KPI «расстояние перевозки» = 0.
            if ($loadedDistance <= 0) {
                $loadedDistance = (float) MinerDumpDistance::where('miner_id', $order->miner_id)
                    ->where('dump_id', $order->dump_id)
                    ->value('distance_km');
            }

            $trip = TruckTrip::create([
                'truck_id' => $truck->id,
                'driver_id' => $truck->driver_id,
                'miner_id' => $order->miner_id,
                'dump_id' => $order->dump_id,
                'zone_id' => $zone->id,
                'rock_id' => $rockId,
                'mining_order_id' => $order->id,
                'distance_km' => $loadedDistance,
                // SimClock::now(): в демо рейс стартует в СИМ-времени — real-now
                // держался до первого stampTripTimes('to_miner') и таймер рейса
                // показывал часы вместо минут (формат прыгал 00:00 ↔ 00:00:00).
                // Вне демо SimClock::now() = now().
                'started_at' => SimClock::now(),
                'empty_run_km' => $emptyRunKm,  // может быть null — это ок
            ]);

            Log::info('TruckTrip created', [
                'trip_id'        => $trip->id,
                'distance_km'    => $loadedDistance,
                'empty_run_km'   => $emptyRunKm,
                'empty_run_note' => $emptyRunKm === null ? 'нет данных (отстой или нет записи в distances)' : 'OK',
            ]);

            // Обновляем породу в miningOrder (чтобы водитель видел правильную породу)
            if ($rockId) {
                $order->update(['rock_id' => $rockId]);
            }

            // Блокируем MiningOrder для безопасного обновления wrr_cursor
            $lockedOrder = MiningOrder::where('id', $order->id)->lockForUpdate()->first();
            if ($lockedOrder) {
                $newCursor = ($lockedOrder->wrr_cursor ?? 0) + 1;
                $lockedOrder->update([
                    'wrr_cursor' => $newCursor,
                    'last_assigned_at' => now(),
                ]);
                // Обновляем в памяти для последующих вызовов
                $order->wrr_cursor = $newCursor;
                $order->last_assigned_at = now();
            } else {
                // Если не удалось заблокировать — всё равно обновляем (fallback)
                $newCursor = ($order->wrr_cursor ?? 0) + 1;
                $order->update([
                    'wrr_cursor' => $newCursor,
                    'last_assigned_at' => now(),
                ]);
            }

            // Обновляем статус грузовика
            $truck->update(['status' => TruckStatus::ToMiner]);

            Log::info("Маршрут назначен: грузовик {$truck->id} → забой {$order->miner_id} → зона {$zone->id}");

            // Хронометраж: назначение маршрута (водитель «Получить маршрут» /
            // авто-назначение / переназначение). Актёра подставит EventLogger
            // из auth(). Событие пишется ВНУТРИ транзакции назначения: при
            // откате строка журнала откатывается вместе с рейсом — сиротских
            // событий не остаётся. Детали рейса (фазы, объём) — в truck_trips.
            EventLogger::log(
                entityType: 'truck',
                entityId: $truck->id,
                action: 'route_assigned',
                newValue: 'Забой ' . ($order->miner?->name_miner ?? '#' . $order->miner_id)
                    . ' → отвал ' . ($order->dump?->name_dump ?? '#' . $order->dump_id)
                    . ', зона ' . ($zone->name_zone ?? '#' . $zone->id)
                    . ', порода ' . ($order->rock?->name_rock ?? '—'),
                context: [
                    'trip_id'    => $trip->id,
                    'driver_id'  => $truck->driver_id,
                    'order_id'   => $order->id,
                    'rock'       => $order->rock?->name_rock,
                    'distance_km' => $trip->distance_km,
                    'empty_run_km' => $trip->empty_run_km,
                ],
                entityLabel: 'Самосвал ' . ($truck->number ?: '#' . $truck->id),
                occurredAt: $trip->started_at,
            );

        } catch (\Throwable $e) {
            // НЕ глотать! Раньше здесь было только Log::error + return — это скрывало
            // ошибку и оставляло самосвал в 'free' (статус ToMiner не успевал
            // выставиться), а если TruckTrip::create уже отработал —Partial-commit
            // (активный trip + status=free). Теперь пробрасываем дальше: транзакция
            // assignForTruck откатывается целиком, assignRoutesToAllFree ловит per-truck.
            Log::error('createTripAndAssign ERROR', [
                'class'   => get_class($e),
                'message' => $e->getMessage(),
                'file'    => $e->getFile() . ':' . $e->getLine(),
                'truck_id' => $truck->id ?? null,
                'order_id' => $order->id ?? null,
            ]);
            throw $e;
        }
    }

    /**
     * Переназначить зону
     */
    public function reassignZone(Truck $truck, int $newZoneId): bool
    {
        if (!in_array($truck->status, [TruckStatus::Transporting, TruckStatus::WaitingUnloading])) {
            Log::warning("Нельзя переназначить зону в статусе {$truck->status?->value}");
            return false;
        }

        $zone = Zone::findOrFail($newZoneId);

        if (!$zone->delivery || $zone->volume >= $zone->capacity) {
            Log::warning("Зона {$newZoneId} недоступна");
            return false;
        }

        return DB::transaction(function () use ($truck, $zone) {
            $trip = TruckTrip::where('truck_id', $truck->id)
                ->whereNull('completed_at')
                ->latest()
                ->first();

            if ($trip) {
                // Старая зона — до update, иначе label уже новый.
                $oldZoneLabel = 'Зона ' . ($trip->zone?->name_zone ?? '#' . $trip->zone_id);

                $trip->update(['zone_id' => $zone->id]);

                if ($trip->miningOrder) {
                    $trip->miningOrder->update(['zone_id' => $zone->id]);
                }

                Log::info("Грузовик {$truck->id} переназначен в зону {$zone->id}");

                // Хронометраж: переназначение зоны едущему самосвалу (диспетчер).
                EventLogger::log(
                    entityType: 'truck',
                    entityId: $truck->id,
                    action: 'zone_reassigned',
                    oldValue: $oldZoneLabel,
                    newValue: 'Зона ' . $zone->name_zone,
                    context: ['trip_id' => $trip->id],
                    entityLabel: 'Самосвал ' . ($truck->number ?: '#' . $truck->id),
                );

                $this->notifyDriver($truck, $trip->miningOrder, 'zone_reassigned');
                $this->notifyDispatcher($truck, $trip->miningOrder, 'zone_reassigned');
            }

            return true;
        });
    }

    /**
     * Переназначить грузовики при закрытии зоны
     */
    public function reassignOnZoneClose(Zone $zone): int
    {
        Log::info("reassignOnZoneClose START for zone {$zone->id}");

        $trucks = Truck::whereIn('status', ['to_miner', 'transporting'])
            ->whereHas('trips', function ($q) use ($zone) {
                $q->where('zone_id', $zone->id)
                  ->whereNull('completed_at');
            })
            ->with(['trips' => function ($q) use ($zone) {
                $q->where('zone_id', $zone->id)
                  ->whereNull('completed_at')
                  ->with('rock');
            }])
            ->get();

        $reassignedCount = 0;

        foreach ($trucks as $truck) {
            $trip = $truck->trips->first();
            if (!$trip || !$trip->rock_id) {
                continue;
            }

            $newZone = $this->selectZoneForRock($zone->dump_id, $trip->rock_id);

            if ($newZone && $newZone->id !== $zone->id) {
                $trip->update(['zone_id' => $newZone->id]);
                
                if ($trip->miningOrder) {
                    $trip->miningOrder->update(['zone_id' => $newZone->id]);
                }

                $this->notifyDriver($truck, $trip->miningOrder, 'zone_reassigned');
                
                Log::info("Грузовик {$truck->id} переназначен из зоны {$zone->id} в зону {$newZone->id}");
                $reassignedCount++;
            }
        }

        Log::info("reassignOnZoneClose END, reassigned: {$reassignedCount}");

        return $reassignedCount;
    }

    /**
     * Проверка: можно ли назначить на miner
     * Использует динамический расчёт на основе целевого/фактического времени погрузки
     */
    protected function canAssignToMiner(MiningOrder $order): bool
    {
        $miner = $order->miner;

        if (!$miner) {
            return false;
        }

        // Порог ожидания на забое (из настроек диспетчера — вкладка «Настройки»,
        // по умолчанию 3). waiting_loading — это задержка водителя: он уже получил
        // маршрут, приехал к забою, а экскаватор пока не может грузить (занят).
        // Если в waiting_loading у забоя уже >= threshold самосвалов — забой
        // перегружен, НЕ назначаем новых, пока очередь не разойдётся (< threshold).
        // Назначение возобновляется автоматически, как только экскаватор грузит
        // ожидающих и waiting_loading опускается ниже порога.
        //
        // Это единственный фильтр перегрузки забоя (прежний расчёт через
        // getRecommendedTruckCount давал recommended=2 в начале смены и гнал
        // самосвалы в отстой/free — это нарушало цель приложения по снижению
        // простоев и росту KPI оборудования).
        $threshold = SystemSetting::getMinerOverloadThreshold();
        $waitingCount = $this->getWaitingLoadingCount($miner->id);

        Log::debug('canAssignToMiner: waiting threshold gate', [
            'miner_id' => $miner->id,
            'waiting' => $waitingCount,
            'threshold' => $threshold,
            'blocked' => $waitingCount >= $threshold,
        ]);

        return $waitingCount < $threshold;
    }

    /**
     * Количество грузовиков на miner (включая ожидающих)
     */
    protected function getCountOnMiner(int $minerId): int
    {
        return TruckTrip::where('miner_id', $minerId)
            ->whereNull('completed_at')
            ->whereIn('truck_id', function ($query) {
                $query->select('id')
                    ->from('trucks')
                    ->whereIn('status', ['to_miner', 'loading', 'waiting_loading']);
            })
            ->count();
    }

    /**
     * Количество самосвалов в статусе waiting_loading у забоя (активные trip'ы).
     * Источник для фильтра canAssignToMiner по порогу SystemSetting::getMinerOverloadThreshold():
     * waiting_loading — это задержка водителя (приехал к забою, экскаватор занят).
     */
    protected function getWaitingLoadingCount(int $minerId): int
    {
        $truckIds = TruckTrip::where('miner_id', $minerId)
            ->whereNull('completed_at')
            ->pluck('truck_id')
            ->unique();

        if ($truckIds->isEmpty()) {
            return 0;
        }

        return Truck::whereIn('id', $truckIds)
            ->where('status', 'waiting_loading')
            ->count();
    }

    /**
     * Максимальное количество грузовиков на miner
     * Теперь учитывает динамическое время погрузки
     */
    protected function getMaxCountForMiner(float $travelTimeHours, Miner $miner): int
    {
        $travelTimeMinutes = $travelTimeHours * 60;
        $loadingTime = $this->getLoadingTimeForMiner($miner);
        
        // Формула: T_рейса / T_погрузки * буфер
        $maxCount = ($travelTimeMinutes / $loadingTime) * self::BUFFER_COEFFICIENT;
        
        return (int) round($maxCount);
    }

    /**
     * Уведомление водителя
     */
    protected function notifyDriver(Truck $truck, MiningOrder $order, string $action = 'route_assigned'): void
    {
        if (!$truck->driver_id) {
            return;
        }

        event(new DriverRouteUpdated(
            (int) $truck->driver_id,
            [
                'truck_id' => $truck->id,
                'action' => $action,
                'order_id' => $order->id,
                'miner_id' => $order->miner_id,
                'dump_id' => $order->dump_id,
                'zone_id' => $order->zone_id,
            ]
        ));

        Log::info("DriverRouteUpdated ({$action}) sent for truck {$truck->id}");
    }

    /**
     * Уведомление диспетчера
     */
    protected function notifyDispatcher(Truck $truck, MiningOrder $order, string $action = 'route_assigned'): void
    {
        event(new DispatcherNotification(
            $truck->id,
            $action,
            [
                'order_id' => $order->id,
                'driver_id' => $truck->driver_id,
                'zone_id' => $order->zone_id,
            ]
        ));

        Log::info("DispatcherNotification ({$action}) sent for truck {$truck->id}");
    }

    /**
     * Уведомление экскаваторщика
     */
    protected function notifyExcavator(Truck $truck, MiningOrder $order, string $action = 'route_assigned'): void
    {
        if (!$order->miner_id) {
            return;
        }

        event(new ExcavatorNotification(
            $order->miner_id,
            $action,
            [
                'truck_id' => $truck->id,
                'truck_number' => $truck->number,
                'driver_name' => $truck->driver?->name,
                'status' => 'to_miner',
                'message' => $action === 'route_assigned'
                    ? "Самосвал {$truck->number} направляется к забою"
                    : "Самосвал {$truck->number} переназначен",
            ]
        ));

        Log::info("ExcavatorNotification ({$action}) sent for truck {$truck->id} to miner {$order->miner_id}");
    }
}