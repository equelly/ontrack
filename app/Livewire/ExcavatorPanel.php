<?php

namespace App\Livewire;

use App\Models\Miner;
use App\Services\Demo\SimClock;
use App\Models\Rock;
use App\Models\Truck;
use App\Models\TruckTrip;
use App\Enums\Truck\TruckStatus;
use App\Events\LoadingCompleted;
use App\Events\MinerProductivityUpdated;
use App\Services\TruckStatusService;
use App\Services\MinerStatusService;
use App\Services\EventLogger;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;

#[Layout('components.layouts.app')]
#[Title('Панель экскаватора')]

class ExcavatorPanel extends Component
{
    public ?Miner $miner = null;
    public $miners;
    public $rocks;
    public $trucks;
    public array $stats = [];
    public array $productivityStats = [];
    // для заявок
    public $contentSearch;
    // 'current' — сентинел категории «текущие» (дефолтный фильтр вкладки заявок)
    public $categoryId = 'current';
    public $userId;
    public $createdAt;

    // === Заявки (Order) ===
    public bool $showCreateOrderModal = false;
    public bool $showOrderDetailsModal = false;
    public ?int $viewingOrderId = null;
    public string $newOrderContent = '';
    public $newOrderImage = null;
    public array $newOrderSets = [];
    public $viewingOrder = null;
    public ?int $editOrderCategoryId = null;
    public ?string $minerMashineNumber = null;
    public ?int $editingOrderId = null; // ID заявки при редактировании (null = создание)

    // Выбор экскаватора
    public ?int $selectedMinerId = null;

    // Выбор породы
    public ?int $selectedRockId = null;

    // Объёмы для грузовиков
    public array $volumes = [];

    // Целевое время погрузки (в минутах)
    public ?int $targetLoadTime = null;

    protected function rules(): array
    {
        return [
            'selectedMinerId' => 'nullable|exists:miners,id',
            'selectedRockId' => 'nullable|exists:rocks,id',
        ];
    }

    public function mount()
    {
        $this->miners = Miner::orderBy('name_miner')->get();
        // Все породы - экскаваторщик выбирает любую
        $this->rocks = Rock::orderBy('name_rock')->get();

        // Инициализируем значения по умолчанию
        $this->trucks = collect();
        $this->stats = [];
        $this->productivityStats = [];

        // Восстанавливаем выбранный экскаватор из сессии или пользователя
        $minerId = session('selected_miner') ?? Auth::user()?->miner_id;

        if ($minerId) {
            $this->selectedMinerId = (int) $minerId;

            // Автоматически сохраняем привязку к экскаватору для авторизации канала
            $user = Auth::user();
            if ($user && (int)$user->miner_id !== (int)$minerId) {
                $user->miner_id = $minerId;
                $user->save();
                Log::info("Auto-updated user miner_id", [
                    'user_id' => $user->id,
                    'new_miner_id' => $minerId
                ]);
            }

            $this->loadMinerData();
        }
    }

    /**
     * УВЕДОМЛЕНИЕ ДРАЙВЕРОВ В РЕЖИМЕ ОЖИДАНИЯ — УСТАРЕВШИЙ МЕТОД.
     *
     * Раньше этот метод напрямую отправлял событие RouteAvailable каждому
     * драйверу через Echo. DriverPanel в браузере ловил его и сам вызывал
     * assignRoute через HTTP round-trip.
     *
     * Это была "частичная" event-driven архитектура — решения принимались
     * в браузере, что ненадёжно (если браузер закрыт, водитель не получит
     * маршрут; если связь плохая, HTTP-запрос упадёт).
     *
     * ТЕПЕРЬ: Используется triggerRoutesAvailable() в RouteAssignmentService
     * → событие RouteAssignmentOpportunity → RouteAssignmentListener (Process Manager)
     * на сервере через queue worker сам вызывает assignForTruck для всех
     * ждущих драйверов. Браузер получает только DriverRouteUpdated (broadcast)
     * когда маршрут уже назначен — UI просто обновляется.
     *
     * Метод оставлен для обратной совместимости, но не вызывается нигде.
     * Удалить можно позже, после уверенности что Process Manager работает.
     */
    protected function notifySearchingDrivers(?int $minerId, string $reason = 'loading_completed'): void
    {
        // DEPRECATED — см. комментарий выше.
        // Используйте: app(RouteAssignmentService::class)->triggerRoutesAvailable(...)
        Log::warning('notifySearchingDrivers: DEPRECATED method called. Use RouteAssignmentService::triggerRoutesAvailable() instead.', [
            'reason' => $reason,
            'miner_id' => $minerId,
        ]);
    }

    public function loadMinerData(): void
    {
        // Сбрасываем данные по умолчанию
        $this->miner = null;
        $this->trucks = collect();
        $this->stats = [];
        $this->productivityStats = [];
        $this->targetLoadTime = null;

        if (!$this->selectedMinerId) {
            return;
        }

        $this->miner = Miner::with(['rocks', 'currentRock', 'mashine'])->find($this->selectedMinerId);

        if (!$this->miner) {
            return;
        }

        // Сохраняем номер оборудования как строку (надёжно в Livewire, не теряется при сериализации)
        $this->minerMashineNumber = $this->miner->mashine?->number ?? $this->miner->name_miner;

        // Если есть текущая порода — устанавливаем в селект
        if ($this->miner->currentRock) {
            $this->selectedRockId = $this->miner->current_rock_id;
        }

        // Загружаем целевое время погрузки
        $this->targetLoadTime = $this->miner->target_load_time;

        // Грузим грузовики
        $this->trucks = Truck::with(['trips' => function ($q) {
            $q->where('miner_id', $this->miner->id)
                ->whereNull('completed_at')
                ->with(['miningOrder.dump', 'miningOrder.zone', 'miningOrder.rock'])
                ->latest();
        }])
            ->whereIn('status', ['to_miner', 'loading', 'waiting_loading'])
            ->whereHas('trips', function ($q) {
                $q->where('miner_id', $this->miner->id)->whereNull('completed_at');
            })
            ->get();

        // Инициализируем объёмы для грузовиков на погрузке
        foreach ($this->trucks as $truck) {
            if (!isset($this->volumes[$truck->id])) {
                $this->volumes[$truck->id] = $truck->load_capacity ?? 30;
            }
        }

        // Статистика
        $this->stats = $this->getShiftStats();

        // Статистика производительности
        $this->productivityStats = $this->getProductivityStats();
    }

    // =========================================
    // ДЕЙСТВИЯ
    // =========================================

    public function selectMiner(): void
    {
        if (!$this->selectedMinerId) {
            $this->dispatch('notify', [
                'type' => 'warning',
                'message' => 'Выберите экскаватор',
            ]);
            return;
        }

        $miner = Miner::find($this->selectedMinerId);

        if (!$miner) {
            $this->dispatch('notify', [
                'type' => 'error',
                'message' => 'Экскаватор не найден',
            ]);
            return;
        }

        // Сохраняем привязку оператора к экскаватору
        $user = Auth::user();
        if ($user) {
            $user->miner_id = $miner->id;
            $user->save();
        }

        $this->loadMinerData();

        $this->dispatch('notify', [
            'type' => 'success',
            'message' => 'Экскаватор выбран: ' . $miner->name_miner,
        ]);

        // Сохраняем в сессию
        session()->put('selected_miner', $miner->id);

        // Отправляем событие для повторной инициализации Echo
        $this->dispatch('miner-selected', [
            'miner_id' => $miner->id,
        ]);
    }

    public function setRock(): void
    {
        Log::info('setRock START', [
            'selectedRockId' => $this->selectedRockId,
            'miner_id' => $this->miner?->id,
            'old_current_rock_id' => $this->miner?->current_rock_id,
        ]);

        if (!$this->selectedRockId) {
            $this->dispatch('notify', [
                'type' => 'warning',
                'message' => 'Выберите породу',
            ]);
            return;
        }

        if (!$this->miner) {
            $this->dispatch('notify', [
                'type' => 'warning',
                'message' => 'Сначала выберите экскаватор',
            ]);
            return;
        }

        // Получаем старую породу
        $oldRock = $this->miner->currentRock;

        // Записываем текущую породу
        $this->miner->update([
            'current_rock_id' => $this->selectedRockId,
            'last_updated_at' => now(),
            'last_updated_by' => Auth::id(),
        ]);

        // ВАЖНО: обновляем модель в памяти
        $this->miner->refresh();

        Log::info('setRock AFTER UPDATE', [
            'miner_current_rock_id' => $this->miner->current_rock_id,
            'selectedRockId' => $this->selectedRockId,
        ]);

        // Добавляем породу в список добытых пород забоя (для статистики)
        $this->miner->rocks()->syncWithoutDetaching([$this->selectedRockId]);

        $rock = Rock::find($this->selectedRockId);

        // === Event-driven цепочка при смене породы ===
        // 1. Пересинхронизируем маршруты — текущая порода забоя изменилась,
        //    значит для MiningOrder с этим забоем может потребоваться другая зона.
        $reassignedCount = 0;
        $assignedCount = 0;
        try {
            $syncService = app(\App\Services\MiningOrderSyncService::class);
            $syncService->syncAllOrders();
        } catch (\Exception $e) {
            Log::error('ExcavatorPanel syncAllOrders: ' . $e->getMessage());
        }

        // 2. Назначаем маршруты свободным самосвалам — вдруг теперь
        //    они могут поехать в этот забой (если порода совпала с их ограничениями)
        try {
            $routeService = app(\App\Services\RouteAssignmentService::class);
            $assignedCount = $routeService->assignRoutesToAllFree();
        } catch (\Exception $e) {
            Log::error('ExcavatorPanel assignRoutesToAllFree: ' . $e->getMessage());
        }

        // 3. Сигнал водителям
        try {
            event(new \App\Events\RoutesUpdated());
        } catch (\Exception $e) {
            Log::error('ExcavatorPanel RoutesUpdated: ' . $e->getMessage());
        }

        // 4. === EVENT-DRIVEN (Подход B): диспатчим RockChanged ===
        // Process Manager (RouteAssignmentListener) поймает через queue worker
        // и попытается назначить маршрут ждущим драйверам (если ограничение по
        // породе раньше мешало, теперь может быть доступно).
        try {
            event(new \App\Events\RockChanged(
                miner: $this->miner,
                oldRock: $oldRock ?? null,
                newRock: $rock,
                userId: Auth::id(),
            ));
        } catch (\Exception $e) {
            Log::error('ExcavatorPanel RockChanged dispatch: ' . $e->getMessage());
        }

        // Хронометраж: машинист сменил породу забоя (кто, с какой на какую,
        // сколько маршрутов пересинхронизировалось). Актёр — экскаваторщик
        // из auth(); в поиске ленты находится по имени породы и «Экскаватор».
        EventLogger::log(
            entityType: 'miner',
            entityId: $this->miner->id,
            action: 'rock_changed',
            oldValue: $oldRock?->name_rock,
            newValue: $rock?->name_rock,
            context: [
                'assigned_routes' => $assignedCount,
            ],
            entityLabel: 'Экскаватор ' . $this->miner->name_miner,
        );

        $message = 'Текущая порода: ' . ($rock?->name_rock ?? '');
        if ($assignedCount > 0) {
            $message .= " (назначено маршрутов: {$assignedCount})";
        }
        $this->dispatch('notify', [
            'type' => 'success',
            'message' => $message,
        ]);
    }

    /**
     * Установить статус забоя (задержка/в работе)
     */
    public function setStatus(string $status): void
    {
        Log::info('setStatus START', [
            'miner_id' => $this->miner?->id,
            'new_status' => $status,
        ]);

        if (!$this->miner) {
            $this->dispatch('notify', [
                'type' => 'warning',
                'message' => 'Сначала выберите экскаватор',
            ]);
            return;
        }

        try {
            $statusService = app(MinerStatusService::class);
            $result = $statusService->changeStatus($this->miner, $status, Auth::id());

            if ($result['success']) {
                $this->miner->refresh();
                $this->loadMinerData();

                $this->dispatch('notify', [
                    'type' => in_array($status, \App\Domain\MinerStatus::delayedStatuses()) ? 'warning' : 'success',
                    'message' => $result['message'],
                ]);
            } else {
                $this->dispatch('notify', [
                    'type' => 'error',
                    'message' => $result['message'],
                ]);
            }
        } catch (\Exception $e) {
            Log::error('setStatus failed', ['error' => $e->getMessage()]);
            $this->dispatch('notify', [
                'type' => 'error',
                'message' => 'Ошибка: ' . $e->getMessage(),
            ]);
        }
    }

    public function confirmArrival(int $truckId): void
    {
        $truck = Truck::find($truckId);

        if (!$truck) {
            $this->dispatch('notify', [
                'type' => 'error',
                'message' => 'Самосвал не найден',
            ]);
            return;
        }

        // Идемпотентность: уже в статусе loading — не вызываем changeStatus повторно
        // (переход loading → loading запрещён сервисом статусов). Просто обновляем
        // UI и информируем — повторный клик по уже принятому самосвалу безопасен.
        if ($truck->status === TruckStatus::Loading) {
            $this->loadMinerData();
            $this->dispatch('notify', [
                'type' => 'info',
                'message' => 'Самосвал ' . $truck->number . ' уже на погрузке',
            ]);
            return;
        }

        if (!in_array($truck->status, [TruckStatus::ToMiner, TruckStatus::WaitingLoading])) {
            $this->dispatch('notify', [
                'type' => 'error',
                'message' => 'Самосвал не ожидает погрузки',
            ]);
            return;
        }

        // Страховка: на одном забое может грузиться только один самосвал (один
        // ковш/стрела). Если по этому забою уже кто-то в статусе loading — не
        // пускаем: оператор должен завершить текущую погрузку (completeLoading)
        // прежде чем принимать следующий. Аналогичная проверка в DriverPanel::startLoading.
        $minerId = $this->miner?->id;
        if ($minerId) {
            $busyLoader = Truck::where('id', '!=', $truck->id)
                ->where('status', TruckStatus::Loading)
                ->whereHas('trips', fn ($q) => $q
                    ->where('miner_id', $minerId)
                    ->whereNull('completed_at'))
                ->exists();
            if ($busyLoader) {
                $this->dispatch('notify', [
                    'type' => 'error',
                    'message' => 'На этом забое уже грузится другой самосвал — завершите текущую погрузку прежде чем принимать следующий.',
                ]);
                return;
            }
        }

        try {
            $statusService = app(TruckStatusService::class);
            $statusService->changeStatus($truck, 'loading');

            $this->loadMinerData();

            $this->dispatch('notify', [
                'type' => 'success',
                'message' => 'Самосвал ' . $truck->number . ' прибыл на погрузку',
            ]);

        } catch (\Exception $e) {
            Log::error('Confirm arrival failed', ['error' => $e->getMessage()]);
            $this->dispatch('notify', [
                'type' => 'error',
                'message' => $e->getMessage(),
            ]);
        }
    }

    public function completeLoading(int $truckId): void
    {
        $truck = Truck::find($truckId);

        if (!$truck || $truck->status !== TruckStatus::Loading) {
            $this->dispatch('notify', [
                'type' => 'error',
                'message' => 'Самосвал не на погрузке',
            ]);
            return;
        }

        $volume = $this->volumes[$truckId] ?? $truck->load_capacity ?? 30;

        try {
            // Получаем активный рейс
            $trip = TruckTrip::where('truck_id', $truck->id)
                ->whereNull('completed_at')
                ->latest()
                ->first();

            if (!$trip) {
                $this->dispatch('notify', [
                    'type' => 'error',
                    'message' => 'Нет активного рейса',
                ]);
                return;
            }

            // Получаем текущую породу из забоя (выбранную экскаваторщиком)
            $actualRock = $this->miner?->currentRock;

            Log::info('completeLoading START', [
                'truck_id' => $truck->id,
                'truck_number' => $truck->number,
                'trip_id' => $trip->id,
                'trip_dump_id' => $trip->dump_id,
                'trip_zone_id' => $trip->zone_id,
                'trip_mining_order_id' => $trip->mining_order_id,
                'miner_id' => $this->miner?->id,
                'miner_name' => $this->miner?->name_miner,
                'actual_rock_id' => $actualRock?->id,
                'actual_rock_name' => $actualRock?->name_rock,
                'mining_order_dump_id' => $trip->miningOrder?->dump_id,
                'mining_order_zone_id' => $trip->miningOrder?->zone_id,
                'mining_order_rock_id' => $trip->miningOrder?->rock_id,
            ]);

            // Обновляем рейс с породой
            $trip->update([
                'load_volume' => $volume,
                'loaded_at' => SimClock::now(),
                'rock_id' => $actualRock?->id,
                // Снапшот F_c на момент погрузки — per-rock: для фактической
                // загруженной породы (селективная выёмка), не для кэша текущей.
                'quality_snapshot' => $actualRock
                    ? $this->miner?->getQualityParamsForRock((int) $actualRock->id)
                    : null,
            ]);

            // Хронометраж «погрузка завершена» — НЕ здесь: событие пишет
            // централизованный хук TruckStatusService::onTransporting в момент
            // changeStatus('transporting') ниже (объём/порода/loaded_at уже
            // в рейсе) — тогда и машинист, и симулятор демо дают одно событие.

            // Проверяем: соответствует ли зона загруженной породе?
            $zone = $trip->zone;
            $zoneReassigned = false;
            $newZoneName = $zone?->name_zone;
            $newDumpName = $trip->miningOrder?->dump?->name_dump;
            $oldZoneName = $zone?->name_zone;
            $oldDumpName = $trip->miningOrder?->dump?->name_dump;

            if ($actualRock && $zone) {
                // Получаем породы зоны
                $zoneRockIds = $zone->rocks()->pluck('rocks.id')->toArray();

                Log::info('Zone rock check', [
                    'zone_id' => $zone->id,
                    'zone_name' => $zone->name_zone,
                    'zone_rock_ids' => $zoneRockIds,
                    'actual_rock_id' => $actualRock->id,
                    'zone_has_rock' => in_array($actualRock->id, $zoneRockIds),
                    'zone_delivery' => $zone->delivery,
                    'zone_volume' => $zone->volume,
                    'zone_capacity' => $zone->capacity,
                    'zone_is_available' => $zone->delivery && $zone->volume < $zone->capacity,
                ]);

                // Проверяем, есть ли эта порода в текущей зоне
                if (!in_array($actualRock->id, $zoneRockIds)) {
                    Log::info("Zone {$zone->id} doesn't have rock {$actualRock->id}, looking for new zone");

                    $routeService = app(\App\Services\RouteAssignmentService::class);

                    // Ищем новую зону на текущей перегрузке
                    $newZone = $routeService->selectZoneForRock($trip->dump_id, $actualRock->id);

                    Log::info('selectZoneForRock result (same dump)', [
                        'dump_id' => $trip->dump_id,
                        'rock_id' => $actualRock->id,
                        'found' => $newZone ? $newZone->id : null,
                        'zone_name' => $newZone?->name_zone,
                    ]);

                    // Если не нашли на текущей перегрузке - ищем на всех
                    if (!$newZone) {
                        Log::info('No zone on current dump, searching all dumps');

                        $allZonesForRock = \App\Models\Zone::where('delivery', true)
                            ->whereHas('rocks', fn($q) => $q->where('rocks.id', $actualRock->id))
                            ->whereRaw('volume < capacity')
                            ->get(['id', 'name_zone', 'dump_id', 'delivery', 'volume', 'capacity']);

                        Log::info('All available zones for this rock', [
                            'rock_id' => $actualRock->id,
                            'count' => $allZonesForRock->count(),
                            'zones' => $allZonesForRock->map(fn($z) => [
                                'id' => $z->id,
                                'name' => $z->name_zone,
                                'dump_id' => $z->dump_id,
                                'delivery' => $z->delivery,
                                'volume' => $z->volume,
                                'capacity' => $z->capacity,
                            ])->toArray(),
                        ]);

                        $newZone = $allZonesForRock->first();

                        if ($newZone) {
                            // Меняем перегрузку в trip и mining_order
                            $trip->update([
                                'dump_id' => $newZone->dump_id,
                                'zone_id' => $newZone->id,
                                'rock_id' => $actualRock->id,
                            ]);
                            if ($trip->miningOrder) {
                                $trip->miningOrder->update([
                                    'dump_id' => $newZone->dump_id,
                                    'zone_id' => $newZone->id,
                                    'rock_id' => $actualRock->id,
                                ]);
                            }
                        }
                    } else {
                        // Меняем только зону
                        $trip->update(['zone_id' => $newZone->id]);
                        if ($trip->miningOrder) {
                            $trip->miningOrder->update([
                                'zone_id' => $newZone->id,
                                'rock_id' => $actualRock->id,
                            ]);
                        }
                    }

                    Log::info('New zone search result', [
                        'dump_id' => $trip->dump_id,
                        'rock_id' => $actualRock->id,
                        'new_zone_found' => $newZone ? $newZone->id : null,
                        'new_zone_name' => $newZone?->name_zone,
                        'new_dump_id' => $newZone?->dump_id,
                    ]);

                    if ($newZone) {
                        $zoneReassigned = true;
                        $newZoneName = $newZone->name_zone;
                        $newDumpName = $newZone->dump->name_dump;

                        Log::info("Zone reassigned for truck {$truck->id}", [
                            'old_zone' => $oldZoneName,
                            'old_dump' => $oldDumpName,
                            'new_zone' => $newZoneName,
                            'new_dump' => $newDumpName,
                            'rock' => $actualRock->name_rock,
                        ]);
                    } else {
                        // Нет зоны для этой породы - БЛОКИРУЕМ отправку!
                        Log::warning("No zone for rock {$actualRock->id} - BLOCKING truck departure");

                        // Сбрасываем зону в trip
                        $trip->update([
                            'load_volume' => $volume,
                            'loaded_at' => SimClock::now(),
                            'rock_id' => $actualRock?->id,
                            'zone_id' => null,
                            // Снапшот F_c per-rock (фактическая загруженная порода).
                            'quality_snapshot' => $actualRock
                                ? $this->miner?->getQualityParamsForRock((int) $actualRock->id)
                                : null,
                        ]);

                        // Хронометраж: погрузка завершена, но зоны под породу нет.
                        // Центральный onTransporting сюда не попадает (уход не в
                        // transporting, а в waiting_unloading) — фиксируем здесь.
                        EventLogger::log(
                            entityType: 'miner',
                            entityId: $this->miner?->id,
                            action: 'loading_completed',
                            newValue: $volume . ' м³' . ($actualRock?->name_rock ? ' · ' . $actualRock->name_rock : ''),
                            context: [
                                'truck_id' => $truck->id,
                                'trip_id'  => $trip->id,
                            ],
                            entityLabel: 'Экскаватор ' . ($this->miner?->name_miner ?? '—'),
                            occurredAt: $trip->loaded_at,
                        );

                        // Хронометраж: под породу зоны не найдено — самосвал
                        // уйдет в ожидание решения диспетчера.
                        EventLogger::log(
                            entityType: 'trip',
                            entityId: $trip->id,
                            action: 'zone_cleared',
                            oldValue: $zone?->name_zone,
                            newValue: 'зоны под породу нет',
                            context: [
                                'truck_id'  => $truck->id,
                                'rock_id'   => $actualRock?->id,
                                'no_zone'   => true,
                            ],
                            entityLabel: 'Рейс #' . $trip->id . ' · Самосвал ' . $truck->number,
                        );

                        if ($trip->miningOrder) {
                            $trip->miningOrder->update(['zone_id' => null]);
                        }

                        $truck->update(['current_load' => $volume]);

                        // Переводим в статус ожидания
                        $statusService = app(TruckStatusService::class);
                        $statusService->changeStatus($truck, 'waiting_unloading', [
                            'reason' => 'no_zone_available',
                            'rock_id' => $actualRock->id,
                        ]);

                        // Уведомляем диспетчера
                        event(new \App\Events\DispatcherNotification(
                            $truck->id,
                            'waiting_for_zone_decision',
                            [
                                'trip_id' => $trip->id,
                                'rock_id' => $actualRock->id,
                                'rock_name' => $actualRock->name_rock,
                                'dump_id' => $trip->dump_id,
                                'miner_id' => $this->miner?->id,
                                'miner_name' => $this->miner?->name_miner,
                                'volume' => $volume,
                                'message' => "Требуется решение: нет зоны для породы {$actualRock->name_rock} (самосвал {$truck->number})",
                                'requires_action' => true,
                            ]
                        ));

                        $this->loadMinerData();

                        $this->dispatch('notify', [
                            'type' => 'warning',
                            'message' => "Погрузка завершена. Нет зоны для породы {$actualRock->name_rock}. Водитель ожидает решения диспетчера.",
                        ]);

                        Log::info("Truck {$truck->id} BLOCKED - waiting for dispatcher decision");
                        return; // ВАЖНО: выходим, не отправляем грузовик!
                    }
                }
            }

            // Меняем статус грузовика через сервис (отправит уведомление диспетчеру)
            $truck->update(['current_load' => $volume]);
            $statusService = app(TruckStatusService::class);
            $statusService->changeStatus($truck, 'transporting');

            // === EVENT-DRIVEN (Подход B): погрузка завершена ===
            // Используем LoadingCompleted — он ДВОЙНОЙ:
            //   1. Broadcasting на truck.{truckId} → водитель получает toast
            //   2. Domain event → RouteAssignmentListener (Process Manager) через
            //      queue worker находит всех ждущих драйверов и пытается им назначить
            //      маршрут (т.к. забой освободился после завершения погрузки).
            // Никаких отдельных triggerRoutesAvailable — универсальное событие убрано.

            // Получаем актуальную информацию
            $trip->refresh();
            $trip->miningOrder?->refresh();
            $finalZone = $trip->zone;
            $finalDump = $trip->miningOrder?->dump ?? $trip->dump;

            // Отправляем событие — broadcast для водителя + domain для Process Manager
            event(new LoadingCompleted(
                $truck,
                $zoneReassigned ? $finalZone?->name_zone : null,
                $zoneReassigned ? $finalDump?->name_dump : null,
                // Доменные данные для Process Manager (не идут в broadcast):
                minerId: $trip->miner_id,
                miningOrderId: $trip->mining_order_id,
                zoneId: $finalZone?->id,
                dumpId: $finalDump?->id,
            ));

            Log::info("Loading completed for truck {$truck->id}", [
                'trip_id' => $trip->id,
                'volume' => $volume,
                'rock' => $actualRock?->name_rock,
                'zone' => $finalZone?->name_zone,
                'dump' => $finalDump?->name_dump,
                'zone_reassigned' => $zoneReassigned,
            ]);

            $this->loadMinerData();

            $message = "Погрузка завершена. Объём: {$volume} т, порода: {$actualRock?->name_rock}";
            if ($zoneReassigned) {
                $message .= ". Место разгрузки изменено: {$newDumpName} - {$newZoneName}";
            }

            $this->dispatch('notify', [
                'type' => 'success',
                'message' => $message,
            ]);

        } catch (\Exception $e) {
            Log::error('Complete loading failed', ['error' => $e->getMessage()]);
            $this->dispatch('notify', [
                'type' => 'error',
                'message' => $e->getMessage(),
            ]);
        }
    }

    // =========================================
    // СТАТИСТИКА
    // =========================================

    protected function getShiftStats(): array
    {
        if (!$this->miner) {
            return [];
        }

        $shiftStart = $this->getShiftStart();

        // Логируем для отладки
        Log::debug('getShiftStats', [
            'miner_id' => $this->miner->id,
            'miner_name' => $this->miner->name_miner,
            'shift_start' => $shiftStart->toDateTimeString(),
        ]);

        // Все рейсы за смену с completed_at (любой miner_id)
        $allCompletedTrips = TruckTrip::whereNotNull('completed_at')
            ->where('completed_at', '>=', $shiftStart)
            ->get(['id', 'miner_id', 'completed_at', 'load_volume']);

        Log::debug('ALL completed trips this shift', [
            'count' => $allCompletedTrips->count(),
            'by_miner' => $allCompletedTrips->groupBy('miner_id')->map(fn($g) => $g->count())->toArray(),
        ]);

        $trips = TruckTrip::where('miner_id', $this->miner->id)
            ->whereNotNull('completed_at')
            ->where('completed_at', '>=', $shiftStart)
            ->with(['truck', 'rock'])
            ->get();

        Log::debug('getShiftStats trips for this miner', [
            'count' => $trips->count(),
            'trips' => $trips->pluck('id', 'miner_id')->toArray(),
        ]);

        $tripsCount = $trips->count();
        $totalVolume = $trips->sum(fn ($trip) => $trip->volumeM3());

        $avgLoadingTime = $trips->whereNotNull('started_at')->whereNotNull('completed_at')->avg(function ($trip) {
            return $trip->started_at->diffInSeconds($trip->completed_at) / 60;
        });

        return [
            'trips_count' => $tripsCount,
            'total_volume' => round($totalVolume, 1),
            'avg_loading_time' => round($avgLoadingTime ?? 0, 1),
            'shift_start' => $shiftStart->format('H:i'),
            'shift_name' => $this->getShiftName(),
            // Отчёт по грузовикам: truck → dump → rock → trips + volume
            'trips_by_truck' => $this->getTripsByTruck($trips),
        ];
    }

    /**
     * Отчёт: рейсы по грузовикам за смену (для этого экскаватора).
     * Группировка: грузовик → отвал → порода → количество рейсов + объём.
     */
    protected function getTripsByTruck($trips): array
    {
        if ($trips->isEmpty()) {
            return [];
        }

        // Загружаем связи если ещё не загружены
        $trips->loadMissing(['truck', 'dump', 'rock', 'miningOrder.dump']);

        $grouped = [];
        foreach ($trips as $trip) {
            $truckNumber = $trip->truck?->number ?? '—';
            $dumpName = $trip->dump?->name_dump ?? $trip->miningOrder?->dump?->name_dump ?? '—';
            $rockName = $trip->rock?->name_rock ?? '—';

            $key = "{$truckNumber}|{$dumpName}|{$rockName}";

            if (!isset($grouped[$key])) {
                $grouped[$key] = [
                    'truck' => $truckNumber,
                    'dump' => $dumpName,
                    'rock' => $rockName,
                    'trips' => 0,
                    'volume' => 0,
                ];
            }

            $grouped[$key]['trips']++;
            $grouped[$key]['volume'] += $trip->volumeM3();
        }

        // Сортировка по грузовику, потом по породе
        $result = array_values($grouped);
        usort($result, function ($a, $b) {
            return strcmp($a['truck'], $b['truck']) ?: strcmp($a['rock'], $b['rock']);
        });

        foreach ($result as &$row) {
            $row['volume'] = round($row['volume'], 1);
        }

        return $result;
    }

    protected function getShiftStart(): \Carbon\Carbon
    {
        $now = now();
        $hour = $now->hour;
        $minute = $now->minute;

        if ($hour >= 7 && $hour < 19) {
            if ($hour === 7 && $minute < 30) {
                return $now->copy()->subDay()->setTime(19, 30);
            }
            return $now->copy()->setTime(7, 30);
        } elseif ($hour >= 19) {
            if ($hour === 19 && $minute < 30) {
                return $now->copy()->setTime(7, 30);
            }
            return $now->copy()->setTime(19, 30);
        } else {
            return $now->copy()->subDay()->setTime(19, 30);
        }
    }

    protected function getShiftName(): string
    {
        $hour = now()->hour;
        $minute = now()->minute;

        if (($hour >= 7 && $hour < 19) || ($hour === 19 && $minute < 30)) {
            return '1-я смена';
        } else {
            return '2-я смена';
        }
    }

    // =========================================
    // ПРОИЗВОДИТЕЛЬНОСТЬ
    // =========================================

    /**
     * Установить целевое время погрузки
     */
    public function setTargetLoadTime(): void
    {
        if (!$this->miner) {
            $this->dispatch('notify', [
                'type' => 'warning',
                'message' => 'Сначала выберите экскаватор',
            ]);
            return;
        }

        // Очищаем и проверяем значение
        $value = trim($this->targetLoadTime ?? '');
        
        if ($value === '' || !is_numeric($value) || (int)$value < 25) {
            $this->dispatch('notify', [
                'type' => 'error',
                'message' => 'Минимальное время погрузки: 25 секунд (один ковш)',
            ]);
            return;
        }

        $this->targetLoadTime = (int)$value;

        $this->miner->update([
            'target_load_time' => $this->targetLoadTime,
        ]);

        // Обновляем статистику
        $this->productivityStats = $this->getProductivityStats();

        // Отправляем real-time уведомление диспетчеру
        event(new MinerProductivityUpdated(
            $this->miner->id,
            $this->productivityStats
        ));

        Log::info('MinerProductivityUpdated event sent', [
            'miner_id' => $this->miner->id,
            'target_load_time' => $this->targetLoadTime,
        ]);

        $this->dispatch('notify', [
            'type' => 'success',
            'message' => "Целевое время погрузки: {$this->targetLoadTime} сек",
        ]);
    }

    /**
     * Получить статистику производительности
     */
    protected function getProductivityStats(): array
    {
        if (!$this->miner) {
            return [];
        }

        // Получаем рекомендации из модели
        $recommendations = $this->miner->getRecommendedTruckCount();

        // Статистика по последним 5 рейсам
        $recentTrips = $this->miner->getRecentTrips(5);

        // avg_load_time: динамическое → установленное → null
        $avgLoadTimeDynamic = $this->miner->getAvgLoadTime(5);
        $targetLoadTimeMin = $this->miner->target_load_time ? round($this->miner->target_load_time / 60, 1) : null;
        $avgLoadTime = $avgLoadTimeDynamic ?? $targetLoadTimeMin;
        $avgLoadTimeSource = $avgLoadTimeDynamic ? 'dynamic' : ($targetLoadTimeMin ? 'target' : null);

        return [
            'miner_name' => $this->miner->name_miner,
            'target_load_time' => $this->miner->target_load_time,
            'avg_load_time' => $avgLoadTime,
            'avg_load_time_source' => $avgLoadTimeSource,
            'avg_wait_time' => $this->miner->getAvgWaitTime(5),
            'current_trucks' => $recommendations['current'] ?? 0,
            'waiting_trucks' => $recommendations['waiting'] ?? 0,
            'loading_trucks' => $recommendations['loading'] ?? 0,
            'recommended_trucks' => $recommendations['recommended'] ?? null,
            'balance' => $recommendations['balance'] ?? null,
            'avg_trip_time' => $recommendations['avg_trip_time'] ?? null,
            'recent_trips_count' => $recentTrips->count(),
        ];
    }

    // =========================================
    // REAL-TIME EVENTS
    // =========================================

    #[On('truck-arrived')]
    public function onTruckArrived(array $data): void
    {
        Log::info('TruckArrived event received', $data);
        $this->loadMinerData();

        $this->dispatch('notify', [
            'type' => 'info',
            'message' => $data['message'] ?? 'Новый самосвал в пути к забою',
        ]);
    }

    /**
     * Слушаем событие начала погрузки от водителя через Echo
     * TruckStartedLoading отправляется на private-miner.{minerId} с broadcastAs '.loading.started'
     */
    //#[On('echo-private:miner.{miner.id},.loading.started')]
    public function onLoadingStarted(array $data): void
    {
        Log::info('LoadingStarted event received via Echo', $data);
        $this->loadMinerData();

        $this->dispatch('notify', [
            'type' => 'info',
            'message' => "Самосвал {$data['truck_number']} начал погрузку",
        ]);
    }

    /**
     * Слушаем уведомления для экскаваторщика (новый грузовик назначен и т.д.)
     */
    //#[On('echo-private:miner.{miner.id},.excavator.notification')]
    public function onExcavatorNotification(array $data): void
    {
        Log::info('ExcavatorNotification received', $data);

        // Обновляем данные
        $this->loadMinerData();

        // Показываем уведомление
        $type = $data['type'] ?? 'info';
        $message = $data['payload']['message'] ?? 'Новое уведомление';

        $this->dispatch('notify', [
            'type' => $type === 'truck_assigned' ? 'success' : 'info',
            'message' => $message,
        ]);
    }

    /**
     * Обновление данных по запросу от JS (через Echo)
     */
    #[On('refresh-miner-data')]
    public function refreshMinerData(): void
    {
        Log::info('refresh-miner-data triggered', [
            'selectedMinerId' => $this->selectedMinerId,
            'miner_set' => $this->miner ? 'yes' : 'no',
        ]);
        $this->loadMinerData();
    }

    protected function getListeners()
    {
        $minerId = $this->miner?->id ?? 0;

        return [
            // Echo-каналы НЕ регистрируем через Livewire-native listener —
            // это создаёт дубль с JS-подпиской в excavator-panel.blade.php
            // (window.Echo.private(`miner.${minerId}`).listen(...)).
            //
            // Старые нативные listeners:
            //   "echo-private:miner.{$minerId},.loading.started" => 'onLoadingStarted',
            //   "echo-private:miner.{$minerId},.excavator.notification" => 'onExcavatorNotification',
            //
            // Проблема: getListeners() строится ДО того, как $this->miner
            // успевает загрузиться при первом рендере → слушал канал miner.0 (мимо).
            // JS-подписка корректная, использует актуальный minerId.

            // refresh-miner-data обрабатывается через #[On] выше
        ];
    }

    // ==========================================
    // ЗАЯВКИ (ORDER)
    // ==========================================

    /**
     * Открыть модальное окно создания заявки.
     */
    public function openCreateOrderModal(): void
    {
        $this->editingOrderId = null; // Создание, не редактирование
        $this->reset(['newOrderContent', 'newOrderImage', 'newOrderSets']);
        $this->showCreateOrderModal = true;
    }

    public function closeCreateOrderModal(): void
    {
        $this->showCreateOrderModal = false;
        $this->editingOrderId = null;
        $this->reset(['newOrderContent', 'newOrderImage', 'newOrderSets']);
    }

    /**
     * Открыть модалку редактирования заявки (только для автора).
     * Закрывает модалку деталей и открывает модалку создания с заполненными данными.
     */
    public function editOrder(int $orderId): void
    {
        $order = \App\Models\Order::find($orderId);
        if (!$order) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Заявка не найдена']);
            return;
        }

        // Только автор может редактировать
        if ($order->user_id_req !== auth()->id() && auth()->user()?->role !== 'admin') {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Редактировать может только автор']);
            return;
        }

        // Заполняем поля формы
        $this->editingOrderId = $orderId;
        $this->newOrderContent = $order->content ?? '';
        $this->newOrderImage = null; // Фото не перезагружаем, оставляем старое
        $this->newOrderSets = $order->mashine?->sets?->pluck('id')?->toArray() ?? [];

        // Закрываем модалку деталей, открываем модалку редактирования
        $this->showOrderDetailsModal = false;
        $this->showCreateOrderModal = true;
    }

    /**
     * Сохранить заявку (создать новую или обновить существующую).
     */
    public function saveOrder(): void
    {
        if ($this->editingOrderId) {
            $this->updateOrder();
        } else {
            $this->createOrder();
        }
    }

    /**
     * Обновить существующую заявку.
     */
    public function updateOrder(): void
    {
        $order = \App\Models\Order::find($this->editingOrderId);
        if (!$order) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Заявка не найдена']);
            return;
        }

        // Только автор
        if ($order->user_id_req !== auth()->id() && auth()->user()?->role !== 'admin') {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Редактировать может только автор']);
            return;
        }

        $this->validate([
            'newOrderContent' => 'required|string|max:2000',
            'newOrderImage'   => 'nullable|image|mimes:jpg,jpeg,png,webp|max:5120',
        ]);

        // Обновляем текст
        $order->update(['content' => $this->newOrderContent]);

        // Если загружено новое фото — сохраняем
        if ($this->newOrderImage) {
            $imagePath = $this->newOrderImage->store('orders', 'public');
            $order->update(['image' => $imagePath]);
        }

        // Обновляем комплектацию — только позиции экскаваторного каталога
        // (раздельная комплектация: автомобильные не прилипают).
        $mashineId = Miner::where('id', $this->selectedMinerId)->value('mashine_id');
        if ($mashineId) {
            // Удаляем старые, добавляем новые
            \App\Models\MashineSet::where('mashine_id', $mashineId)->delete();
            $allowedSetIds = \App\Models\Set::ofType(
                \App\Models\Mashine::where('id', $mashineId)->value('type') ?: \App\Models\Mashine::TYPE_EXCAVATOR
            )->pluck('id')->all();
            foreach (array_intersect($this->newOrderSets ?? [], $allowedSetIds) as $setId) {
                \App\Models\MashineSet::firstOrCreate([
                    'mashine_id' => $mashineId,
                    'set_id'     => $setId,
                ]);
            }
        }

        $this->dispatch('notify', [
            'type'    => 'success',
            'message' => 'Заявка обновлена',
        ]);

        $this->closeCreateOrderModal();
    }

    /**
     * Создать новую заявку.
     * mashine_id = текущий экскаватор машиниста (из miner->mashine_id).
     * Используем selectedMinerId (простое число, не теряется в Livewire)
     * и прямой запрос к БД для получения mashine_id.
     */
    public function createOrder(): void
    {
        if (!$this->selectedMinerId) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Сначала выберите экскаватор']);
            return;
        }

        // Получаем mashine_id прямым запросом — НЕ через $this->miner,
        // потому что Livewire теряет модель при сериализации
        $mashineId = Miner::where('id', $this->selectedMinerId)->value('mashine_id');

        if (!$mashineId) {
            // Автоматически создаём карточку оборудования и привязываем к забою.
            // Тип задаём сразу: забой = экскаватор, иначе карточка без типа
            // получит автомобильную комплектацию в формах.
            $minerName = Miner::where('id', $this->selectedMinerId)->value('name_miner');
            $mashine = \App\Models\Mashine::create([
                'number' => $minerName ?? 'ЭКГ-' . $this->selectedMinerId,
                'type'   => \App\Models\Mashine::TYPE_EXCAVATOR,
            ]);
            Miner::where('id', $this->selectedMinerId)->update(['mashine_id' => $mashine->id]);
            $mashineId = $mashine->id;

            \Illuminate\Support\Facades\Log::info('Автосоздание mashine для забоя', [
                'miner_id' => $this->selectedMinerId,
                'mashine_id' => $mashineId,
            ]);
        }

        $this->validate([
            'newOrderContent' => 'required|string|max:2000',
            'newOrderSets'    => 'array',
            'newOrderSets.*'  => 'exists:sets,id',
            'newOrderImage'   => 'nullable|image|mimes:jpg,jpeg,png,webp|max:5120',
        ]);

        $currentCategory = \App\Models\Category::firstOrCreate(['title' => 'текущие']);

        $imagePath = null;
        if ($this->newOrderImage) {
            $imagePath = $this->newOrderImage->store('orders', 'public');
        }

        $order = \App\Models\Order::create([
            'content'     => $this->newOrderContent,
            'mashine_id'  => $mashineId,
            'category_id' => $currentCategory->id,
            'user_id_req' => auth()->id(),
            'image'       => $imagePath,
        ]);
        \App\Models\Order::logEvent($order, 'created', null, \App\Models\Order::STATUS_NEW, ['mashine_id' => $mashineId]);

        // Комплектация раздельная: сохраняем только позиции экскаваторного
        // каталога, даже если в запросе подсунули автомобильные.
        $allowedSetIds = \App\Models\Set::ofType(
            \App\Models\Mashine::where('id', $mashineId)->value('type') ?: \App\Models\Mashine::TYPE_EXCAVATOR
        )->pluck('id')->all();
        foreach (array_intersect($this->newOrderSets ?? [], $allowedSetIds) as $setId) {
            \App\Models\MashineSet::firstOrCreate([
                'mashine_id' => $mashineId,
                'set_id'     => $setId,
            ]);
        }

        $this->dispatch('notify', [
            'type'    => 'success',
            'message' => 'Заявка создана и направлена мастеру',
        ]);

        $this->closeCreateOrderModal();
    }

    public function viewOrder(int $orderId): void
    {
        $this->viewingOrderId = $orderId;
        $this->viewingOrder = \App\Models\Order::with(['category', 'mashine.sets', 'user', 'userExec', 'inspector'])
            ->find($orderId);
        $this->editOrderCategoryId = $this->viewingOrder?->category_id;
        $this->showOrderDetailsModal = true;
    }

    public function closeOrderDetailsModal(): void
    {
        $this->showOrderDetailsModal = false;
        $this->viewingOrderId = null;
        $this->viewingOrder = null;
        $this->editOrderCategoryId = null;
    }

    public function deleteOrder(int $orderId): void
    {
        $order = \App\Models\Order::find($orderId);
        if (!$order) return;

        if ($order->user_id_req !== auth()->id() && auth()->user()?->role !== 'admin') {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Удалить заявку может только её автор']);
            return;
        }

        $order->delete();
        \App\Models\Order::logEvent($order, 'deleted', $order->status, null, ['soft_delete' => true]);
        $this->dispatch('notify', ['type' => 'info', 'message' => 'Заявка удалена']);
        if ($this->viewingOrderId === $orderId) $this->closeOrderDetailsModal();
    }

    /**
     * Отметить заявку выполненной (легко устранимая — сразу, без осмотра).
     * По процессу это может сделать любой работник эксплуатирующего или
     * обслуживающего персонала; машинист действует по своему экскаватору.
     */
    public function completeOrder(int $orderId): void
    {
        $order = \App\Models\Order::find($orderId);
        if (!$order) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Заявка не найдена']);
            return;
        }

        if ($order->status === \App\Models\Order::STATUS_COMPLETED) {
            $this->dispatch('notify', ['type' => 'info', 'message' => 'Заявка уже выполнена']);
            return;
        }

        $oldStatus = $order->status;
        $order->update([
            'status'       => \App\Models\Order::STATUS_COMPLETED,
            'completed_at' => now(),
            'user_exec'    => auth()->id(),
        ]);
        // Категория «выполненные» — автоматически по статусу
        $order->syncWorkingCategory();
        \App\Models\Order::logEvent($order, 'completed', $oldStatus, \App\Models\Order::STATUS_COMPLETED, ['user_exec' => auth()->id()]);

        $this->dispatch('notify', ['type' => 'success', 'message' => 'Заявка отмечена как выполненная']);
        if ($this->viewingOrderId === $orderId) {
            $this->viewingOrder = \App\Models\Order::with(['category', 'mashine.sets', 'user', 'userExec', 'inspector'])
                ->find($orderId);
        }
    }

    public function toggleSet(int $mashineId, int $setId): void
    {
        $mashine = \App\Models\Mashine::find($mashineId);
        $set = \App\Models\Set::find($setId);

        // Кросс-типовая защита (как в панели мастера): позиция другого
        // типа техники — например, автомобильная на экскаваторе — не вешается.
        if (!$mashine || !$set || $set->type !== $mashine->type) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Позиция не подходит для этого типа техники']);
            return;
        }

        $existing = \App\Models\MashineSet::where('mashine_id', $mashineId)
            ->where('set_id', $setId)->first();

        if ($existing) {
            $existing->delete();
        } else {
            \App\Models\MashineSet::create(['mashine_id' => $mashineId, 'set_id' => $setId]);
        }

        if ($this->viewingOrderId) {
            $this->viewingOrder = \App\Models\Order::with(['category', 'mashine.sets', 'user', 'userExec', 'inspector'])
                ->find($this->viewingOrderId);
        }
    }

    public function render()
    {
        $categories = \App\Models\Category::all();
        $users = \App\Models\User::orderBy('name')->get();
        $allMashines = \App\Models\Mashine::orderBy('number')->get();

        $mashinesQuery = \App\Models\Mashine::with(['orders' => function($q) {
            $q->where('content', '!=', '')
              ->when($this->contentSearch, function($q) {
                  $q->where('content', 'like', '%' . $this->contentSearch . '%');
              })
              // 'current' = категория «текущие» (по названию), число = id категории
              ->when($this->categoryId === 'current', function($q) {
                  $q->where('category_id', \App\Models\Order::currentCategory()->id);
              })
              ->when($this->categoryId && $this->categoryId !== 'current', function($q) {
                  $q->where('category_id', $this->categoryId);
              })
              ->when($this->userId, function($q) {
                  // Автор заявки — поле user_id_req (user_id в orders нет)
                  $q->where('user_id_req', $this->userId);
              })
              ->when($this->createdAt, function($q) {
                  $q->whereDate('created_at', $this->createdAt);
              });
        }, 'sets']);

        // --- АВТОФИЛЬТР ПО ТЕКУЩЕМУ ЭКСКАВАТОРУ ---
        if ($this->miner && $this->miner->mashine_id) {
            $mashinesQuery->where('id', $this->miner->mashine_id);
        } else {
            $mashinesQuery->whereRaw('1=0');
        }

        $mashines = $mashinesQuery->get()->filter(function($mashine) {
            return $mashine->sets->isNotEmpty() || $mashine->orders->isNotEmpty();
        });

        $ordersCount = $mashines->sum(fn($m) => $m->orders->count());

        // Номер оборудования — вычисляем прямым запросом к БД по mashine_id.
        // НЕ используем связь $miner->mashine, потому что Livewire теряет её при сериализации.
        // mashine_id — это просто число, которое Livewire сохраняет надёжно.
        $minerMashineNumber = '—';
        if ($this->miner?->mashine_id) {
            $mashineNumber = \App\Models\Mashine::where('id', $this->miner->mashine_id)->value('number');
            if ($mashineNumber) {
                $minerMashineNumber = 'ЭКГ №' . $mashineNumber;
            }
        } elseif ($this->miner?->name_miner) {
            $minerMashineNumber = $this->miner->name_miner;
        }

        return view('livewire.excavator-panel', compact('mashines', 'ordersCount', 'categories', 'users', 'allMashines', 'minerMashineNumber'));
    }
}