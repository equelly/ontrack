<?php

namespace App\Livewire;

use App\Domain\TruckStatus;
use App\Enums\Truck\TruckPlannedTaskType;
use App\Enums\Truck\TruckStatus as TruckStatusEnum;
use App\Models\MiningOrder;
use App\Models\Truck;
use App\Models\TruckTrip;
use App\Models\TripPause;
use App\Models\Rock;
use App\Models\Zone;
use App\Models\TruckPlannedTask;
use App\Services\TruckStatusService;
use App\Services\RouteAssignmentService;
use App\Services\ServiceSchedulingService;
use App\Services\ShiftPlanningService;
use App\Exceptions\NoRouteAvailableException;
use App\Domain\RouteBlockReason;
use Illuminate\Support\Facades\DB;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use App\Livewire\Traits\Driver\WithAlerts;
use Livewire\Attributes\Locked; // для сохранения объектов в Livewire без превращения в массивы 


#[Layout('components.layouts.app')]
#[Title('Панель водителя')]

class DriverPanel extends Component
{
    use WithAlerts;
    use WithFileUploads;
    #[Locked] // Блокирует внутреннюю магию и защищает объект от превращения в массив
    public ?Truck $truck = null;
    public ?int $selectedTruckId = null;
    public array $trucks = [];
    public ?TruckTrip $currentTrip = null;
    public ?float $emptyRunKm = null; // Холостой пробег от текущего места до забоя (км), null = нет данных
    public ?TripPause $activePause = null;
    public array $stats = [
        'shift_name' => '-',
        'total_trips' => 0,
        'today_trips' => 0,
        'today_volume' => 0,
        'avg_speed' => '-',
    ];
    public $newLoadCapacity;
    public string $statusColor = 'secondary';
    public string $statusLabel = '';
    //данные для заявок
    public $contentSearch;
    // 'current' — сентинел категории «текущие» (дефолтный фильтр вкладки заявок)
    public $categoryId = 'current';
    public $userId;
    public $createdAt;
    public $mashineId;
    public $isSearchingRoute = false;
    public ?string $lastBlockReason = null; // последняя причина отказа (для дедупликации уведомлений)

    // Данные для таймера
    public ?string $tripStartedAt = null;
    public ?string $pauseStartedAt = null;
    public ?string $pauseType = null;
    public int $totalPauseSeconds = 0;

    // Топливо
    public $addedFuel;

    // Модальные окна
    public bool $showZoneModal = false;
    public bool $showDelayModal = false;
    public bool $showServiceModal = false;
    public string $delayReason = 'traffic';
    public int $delayMinutes = 15;
    public $availableZones = [];

    // Запрос на обслуживание
    public ?string $serviceType = null;
    public array $pendingServiceTasks = [];
    public array $serviceStats = [
        'mileage_since_fuel' => 0,
        'moto_hours_since_to' => 0,
        'fueling_threshold' => 0,
        'next_to_type' => 'TO-1',
    ];

    // Текущее обслуживание
    public ?array $currentServiceTask = null;
    // Запланированное обслуживание на смену
    public array $plannedShiftServices = [];

    // ==========================================
    // ЗАЯВКИ (перенос из легаси-CRUD на Livewire, по образцу ExcavatorPanel)
    // ==========================================
    public bool $showCreateOrderModal = false;
    public bool $showOrderDetailsModal = false;
    public ?int $viewingOrderId = null;
    public $viewingOrder = null;
    public string $newOrderContent = '';
    public $newOrderImage = null;
    public array $newOrderSets = [];
    // Фильтры вкладки заявок (categoryId/userId/mashineId/createdAt/contentSearch
    // объявлены выше, в блоке фильтров)


    public function mount(): void
    {
        $this->rocks = Rock::all()->toArray();
        $this->loadTrucks();
        
        // Try to get truck from session first
        $savedTruckId = session('selected_truck_id');
        if ($savedTruckId) {
            $this->selectedTruckId = (int) $savedTruckId;
            $this->selectTruck();
        } elseif (auth()->user()->truck_id) {
            // If no cookie, use the truck assigned to the user
            $this->selectedTruckId = auth()->user()->truck_id;
            $this->selectTruck();
        }
    }

    protected function loadTrucks(): void
    {
        $user = auth()->user();
        $driverId = $user->id;

        // В режиме разработки показываем все грузовики
        $allTrucks = Truck::with('driver')->orderBy('number')->get();

        $this->trucks = $allTrucks->map(function ($t) use ($driverId) {
            $isMine = $t->driver_id === $driverId;
            $isBreakdown = $t->status === TruckStatusEnum::Breakdown;
            $isFree = in_array($t->status, ['free', 'completed', 'breakdown']) || !$t->driver_id;

            return [
                'id' => $t->id,
                'number' => $t->number,
                'is_mine' => $isMine,
                'is_breakdown' => $isBreakdown,
                'is_free' => $isFree || $isMine,
                'driver_name' => $t->driver?->name,
            ];
        })->toArray();
    }

    public function selectTruck(): void
    {
        if (!$this->selectedTruckId) {
            return;
        }

        $this->truck = Truck::find($this->selectedTruckId);
        $this->newLoadCapacity = $this->truck->load_capacity;
        if ($this->truck) {
            // Адресность AI-алертов: у водителя один ТЕКУЩИЙ самосвал.
            // Прежние привязки (trucks.driver_id) отпускаем — иначе в колоколе
            // накапливались алерты всех самосвалов, которые водитель когда-либо
            // брал в селекторе («всё для всех»). Алерт привязан к машине:
            // его видит только текущий водитель этой машины.
            Truck::where('driver_id', auth()->id())
                ->where('id', '!=', $this->truck->id)
                ->update(['driver_id' => null]);

            // Привязываем выбранный грузовик к водителю, если он чужой/свободный
            if ($this->truck->driver_id !== auth()->id()) {
                $this->truck->update(['driver_id' => auth()->id()]);
            }

            // Синхронизируем isSearchingRoute с БД — это решает 2 проблемы:
            // 1. После перезагрузки страницы — если водитель был в ожидании,
            //    плашка "Идет ожидание..." снова появится (а не исчезнет).
            // 2. Плашка показывается ТОЛЬКО у того водителя, чей грузовик
            //    реально в режиме ожидания (trucks.is_searching_route=true).
            //    У других драйверов это поле false → плашки не будет.
            $this->isSearchingRoute = (bool) $this->truck->is_searching_route;

            $this->loadData();
            // Временно отключено - проверка запланированного обслуживания
            // $this->checkScheduledService();
            
            // Сохраняем в сессию
            session()->put('selected_truck_id', $this->selectedTruckId);

            $this->dispatch('truck-selected', ['truck_id' => $this->truck->id]);
        }
    }

    /**
     * Проверить запланированное обслуживание при начале смены
     */
    protected function checkScheduledService(): void
    {
        if (!$this->truck) {
            return;
        }

        $service = app(ServiceSchedulingService::class);

        // Планируем обслуживание на смену (если ещё не запланировано)
        $plannedTasks = $service->planServiceForShift($this->truck);

        // Показываем уведомление о запланированных задачах, но НЕ отправляем автоматически
        if (!empty($plannedTasks)) {
            $messages = [];
            foreach ($plannedTasks as $taskInfo) {
                $messages[] = $taskInfo['reason'];
            }
            
            $this->dispatch('notify', [
                'type' => 'info',
                'message' => 'Запланировано: ' . implode(', ', $messages),
            ]);
        }
    }

    protected function loadData(): void
    {
        if (!$this->truck) {
            return;
        }

        $this->truck->refresh();

        $this->currentTrip = TruckTrip::where('truck_id', $this->truck->id)
            ->whereNull('completed_at')
            ->with(['miner.rocks', 'dump', 'zone.rocks', 'miningOrder.rock', 'rock', 'pauses'])
            ->latest()
            ->first();

        // Расчёт холостого пробега (для отображения в карточке маршрута)
        // От текущего местоположения самосвала (предыдущая разгрузка) до забоя текущего trip
        $this->emptyRunKm = null;
        if ($this->currentTrip && $this->currentTrip->miner_id) {
            try {
                $routeService = app(\App\Services\RouteAssignmentService::class);
                $this->emptyRunKm = $routeService->calculateEmptyRun($this->truck, $this->currentTrip->miner_id);
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::error('DriverPanel: calculateEmptyRun failed: ' . $e->getMessage());
            }
        }

        // Находим активную паузу
        $this->activePause = null;
        if ($this->currentTrip) {
            $this->activePause = $this->currentTrip->pauses
                ->whereNull('ended_at')
                ->first();
        }

        // Данные для таймера
        $this->tripStartedAt = $this->currentTrip?->started_at?->toIso8601String();
        $this->pauseStartedAt = $this->activePause?->started_at?->toIso8601String();
        $this->pauseType = $this->activePause?->type?->value;

        // Считаем общее время пауз (завершённые + текущая)
        $this->totalPauseSeconds = $this->currentTrip?->getTotalPauseSeconds() ?? 0;

        $this->statusColor = TruckStatus::color($this->truck->status);
        $this->statusLabel = TruckStatus::label($this->truck->status);

        $this->stats = [
            'shift_name' => $this->getShiftName(),
            'today_trips' => TruckTrip::where('truck_id', $this->truck->id)
                ->whereNotNull('completed_at')
                ->whereDate('completed_at', today())
                ->count(),
            'today_volume' => TruckTrip::sumVolumeM3(
                TruckTrip::where('truck_id', $this->truck->id)
                    ->whereNotNull('completed_at')
                    ->whereDate('completed_at', today())
            ),
            'avg_speed' => $this->calculateAverageSpeed() ?? '-',
            // Отчёт по экскаваторам и породам за смену
            'trips_by_miner_rock' => $this->getTripsByMinerRock(),
            // Завершённое обслуживание за смену
            'completed_services' => $this->getCompletedServicesThisShift(),
        ];

        // Отправляем событие для перезапуска таймера
        $this->dispatch('restart-timer');

        // Загружаем данные по обслуживанию
        $this->loadServiceStats();

        // Загружаем текущую задачу обслуживания
        $this->loadCurrentServiceTask();
        
        // Загружаем запланированные ТО и заправку на смену
        $this->loadPlannedShiftServices();

    }

    /**
     * Загрузить текущую задачу обслуживания
     */
    protected function loadCurrentServiceTask(): void
    {
        if (!$this->truck) {
            $this->currentServiceTask = null;
            return;
        }

        $task = $this->truck->currentServiceTask()->with('servicePost')->first();

        if ($task) {
            $this->currentServiceTask = [
                'id' => $task->id,
                'type' => $task->getTypeLabel(),
                'post_name' => $task->servicePost?->name,
                'started_at' => $task->started_at?->format('H:i'),
                // ISO формат для JS-таймера (живой отсчёт времени)
                'started_at_raw' => $task->started_at?->toDateTimeString(),
                'duration' => $task->getDuration(),
            ];
        } else {
            $this->currentServiceTask = null;
        }
    }

    /**
     * Загрузить запланированные ТО и заправку на текущую смену
     */
    protected function loadPlannedShiftServices(): void
    {
        if (!$this->truck) {
            $this->plannedShiftServices = [];
            return;
        }

        $shiftPlanningService = app(ShiftPlanningService::class);
        $this->plannedShiftServices = $shiftPlanningService->getPlannedTasksInfo($this->truck);

    }

    protected function loadServiceStats(): void
    {
        if (!$this->truck) {
            return;
        }

        $service = app(ServiceSchedulingService::class);

        $this->serviceStats = [
            'mileage_since_fuel' => $this->truck->mileage_since_fuel ?? 0,
            'moto_hours_since_to' => round(($this->truck->moto_minutes_since_to ?? 0) / 60, 1),
            'fueling_threshold' => $service->calculateFuelingThreshold($this->truck),
            'next_to_type' => $service->getNextTOType($this->truck),
        ];

        // Загружаем запланированные задачи
        $this->pendingServiceTasks = $service->getPendingTasks($this->truck)
            ->map(fn($task) => [
                'id' => $task->id,
                'type' => $task->getTypeLabel(),
                'queue_position' => $task->queue_position,
                'started_at' => $task->started_at?->format('H:i'),
                'duration' => $task->getDuration(),
                'post_name' => $task->servicePost?->name,
            ])
            ->toArray();
    }

    protected function getShiftName(): string
    {
        $hour = now()->hour;
        $minute = now()->minute;
        
        // Дневная смена: 7:30 - 19:30
        // Ночная смена: 19:30 - 7:30
        
        // Проверяем дневную смену
        if ($hour > 7 && $hour < 19) {
            return 'Дневная (7:30-19:30)';
        }
        if ($hour === 7 && $minute >= 30) {
            return 'Дневная (7:30-19:30)';
        }
        if ($hour === 19 && $minute < 30) {
            return 'Дневная (7:30-19:30)';
        }
        
        // Остальное - ночная смена
        return 'Ночная (19:30-7:30)';
    }

    // =========================================
    // ДЕЙСТВИЯ ВОДИТЕЛЯ
    // =========================================

    public function assignRoute(): void
    {
        // === БЛОКИРОВКА ПО ТОПЛИВУ ===
        // Если топлива меньше чем на 3 рейса — НЕ назначаем новый маршрут.
        // Водитель должен сначала заправиться (кнопка «Запросить заправку»).
        // Это предотвращает ситуацию, когда самосвал получил маршрут и заглох
        // в пути из-за нехватки топлива.
        $fuelStats = $this->getFuelStatsProperty();
        if (($fuelStats['fuel_critical'] ?? false)) {
            $this->isSearchingRoute = false;
            $this->truck->update(['is_searching_route' => false]);
            $tripsLeft = (int) ($fuelStats['estimated_trips'] ?? 0);
            $this->dispatch('notify', [
                'type' => 'error',
                'message' => "Запрещено назначение маршрута: топлива осталось на {$tripsLeft} рейсов (нужно ≥ 3). Запросите заправку.",
            ]);
            return;
        }

        try {
            $routeService = app(RouteAssignmentService::class);
            $routeService->assignForTruck($this->truck);

            // Маршрут найден! Выключаем поиск.
            $this->isSearchingRoute = false;
            // Синхронизируем с БД — TruckStatusService будет знать кто не ждёт
            $this->truck->update(['is_searching_route' => false]);
            $this->loadData();

            // === НАПОМИНАНИЕ ПО ТОПЛИВУ ===
            // Если маршрут назначен успешно, но топлива < 5% — напоминаем водителю
            // что пора заправиться после этого рейса.
            if (($fuelStats['fuel_low_warning'] ?? false)) {
                $this->dispatch('notify', [
                    'type' => 'warning',
                    'message' => 'Внимание: остаток топлива меньше 5%. После рейса запросите заправку.',
                ]);
            }

            // NOTE: notify о назначении маршрута НЕ диспатчим здесь —
            // RouteAssignmentService::assignForTruck отправляет DriverRouteUpdated
            // через Echo, и onRouteUpdated() покажет toast "Назначен новый маршрут!".
            // Раньше тут был дубль (success + info) — теперь только один toast.

        } catch (NoRouteAvailableException $e) {
            // Точная причина, почему маршрута нет
            $wasSearching = $this->isSearchingRoute;
            $this->isSearchingRoute = true;
            // Синхронизируем с БД — TruckStatusService при завершении погрузки
            // найдёт всех is_searching_route=true и broadcast'ит им RouteAvailable
            $this->truck->update(['is_searching_route' => true]);

            // Формируем человекочитаемое сообщение для водителя
            $message = $this->buildDriverMessage($e->getDiagnostics());

            // Выводим уведомление только один раз (при первом переходе в режим ожидания)
            // или если причина изменилась
            if (!$wasSearching || ($this->lastBlockReason ?? '') !== $message) {
                $this->lastBlockReason = $message;
                $this->dispatch('notify', [
                    'type' => 'warning',
                    'message' => $message,
                ]);
            }
        } catch (\Exception $e) {
            // Системная ошибка (грузовик занят, БД недоступна и т.д.)
            $this->isSearchingRoute = false;
            $this->truck->update(['is_searching_route' => false]);
            $this->dispatch('notify', [
                'type' => 'error',
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Построить человекочитаемое сообщение для водителя из диагностики.
     *
     * Вместо абстрактного "Свободных маршрутов нет" показываем:
     * "Маршрутов нет: <причина>. <Что нужно сделать>"
     */
    private function buildDriverMessage(array $diagnostics): string
    {
        $primaryReason = $diagnostics['primary_reason'] ?? null;
        $summary = $diagnostics['summary'] ?? [];

        if (!$primaryReason) {
            return 'Свободных маршрутов нет. Ожидание доступности...';
        }

        $label = RouteBlockReason::label($primaryReason);
        $action = RouteBlockReason::action($primaryReason);
        $count = $summary[$primaryReason] ?? 0;

        // Пример вывода:
        // "Маршрутов нет: 8 забоев не работают. Дождитесь, пока мастер активирует забои."
        $prefix = match($primaryReason) {
            RouteBlockReason::MINER_NOT_WORKING    => $count . ' ' . $this->pluralize($count, ['забой не работает', 'забоя не работают', 'забоев не работают']),
            RouteBlockReason::MINER_INACTIVE       => $count . ' ' . $this->pluralize($count, ['забой выключен', 'забоя выключено', 'забоев выключено']),
            RouteBlockReason::NO_AVAILABLE_ZONES   => 'нет доступных зон разгрузки (на ' . $count . ' ' . $this->pluralize($count, ['маршруте', 'маршрутах', 'маршрутах']) . ')',
            RouteBlockReason::NO_CURRENT_ROCK      => $count . ' ' . $this->pluralize($count, ['забое не задана порода', 'забоях не задана порода', 'забоях не задана порода']),
            RouteBlockReason::MINER_OVERLOADED     => $count . ' ' . $this->pluralize($count, ['забой перегружен', 'забоя перегружены', 'забоев перегружено']),
            RouteBlockReason::ROCK_RESTRICTED      => 'порода запрещена для этого самосвала',
            RouteBlockReason::NO_ACTIVE_ORDERS     => 'нет активных маршрутов',
            default                                => $label,
        };

        return "Маршрутов нет: {$prefix}. {$action}";
    }

    /**
     * Склонение существительных по числу (1 забой / 2 забоя / 5 забоев).
     */
    private function pluralize(int $count, array $forms): string
    {
        $n = abs($count) % 100;
        $n1 = $n % 10;
        if ($n > 10 && $n < 20) return $forms[2];
        if ($n1 > 1 && $n1 < 5) return $forms[1];
        if ($n1 == 1) return $forms[0];
        return $forms[2];
    }

    // Слушатель WebSocket-события из канала 'routes'
    #[On('echo:routes,RoutesUpdated')]
    public function onRoutesUpdated()
    {
        // Если водитель в режиме ожидания, пробуем назначить маршрут снова!
        if ($this->isSearchingRoute) {
            $this->assignRoute();
        }
    }

    /**
     * Слушатель WebSocket-события RouteAvailable на канале driver.{truckId}.
     *
     * УСТАРЕВШИЙ — теперь не нужен. Process Manager (RouteAssignmentListener)
     * на сервере сам вызывает assignForTruck() для ждущих драйверов через queue.
     * DriverPanel получает только DriverRouteUpdated (broadcast) когда маршрут
     * уже назначен — стандартный путь через onRouteUpdated().
     *
     * Событие RouteAvailable удалено из Events/. Эта заглушка осталась для
     * совместимости — может быть удалена после проверки что Process Manager работает.
     */
    // #[On('echo-private:driver.{truck.id},.route.available')]
    // public function onRouteAvailable($event): void
    // {
    //     // DEPRECATED — см. RouteAssignmentOpportunity + RouteAssignmentListener
    //     // в app/Listeners/RouteAssignmentListener.php
    // }

    // Ручная отмена ожидания водителем
    public function stopSearchingRoute(): void
    {
        $this->isSearchingRoute = false;
        $this->truck->update(['is_searching_route' => false]);
        $this->dispatch('notify', [
            'type' => 'info',
            'message' => 'Ожидание маршрута отменено.',
        ]);
    }

    public function startLoading(): void
    {
        try {
            // Идемпотентность: если уже в статусе loading (машинист экскаватора
            // подтвердил прибытие через свою панель — для дублирования при плохой связи),
            // не вызываем changeStatus повторно, чтобы не получить "Переход loading → loading запрещён".
            // Просто обновляем UI и показываем информационный toast.
            if ($this->truck->status === TruckStatusEnum::Loading) {
                $this->loadData();
                $this->dispatch('notify', [
                    'type' => 'info',
                    'message' => 'Вы уже на погрузке — машинист экскаватора подтвердил прибытие.',
                ]);
                return;
            }

            // Страховка от ошибочного клика «прибыл на погрузку»: на одном забое
            // может грузиться только один самосвал (одна машина/ковш). Если по
            // этому забою уже кто-то в статусе loading — не пускаем, водитель
            // ждёт очереди; в «loading» его переведёт машинист (confirmArrival)
            // когда экскаватор освободится.
            $minerId = $this->currentTrip?->miner_id;
            if ($minerId) {
                $busyLoader = Truck::where('id', '!=', $this->truck->id)
                    ->where('status', TruckStatusEnum::Loading)
                    ->whereHas('trips', fn ($q) => $q
                        ->where('miner_id', $minerId)
                        ->whereNull('completed_at'))
                    ->exists();
                if ($busyLoader) {
                    $this->dispatch('notify', [
                        'type' => 'error',
                        'message' => 'На этом забое уже грузится другой самосвал — ожидайте своей очереди.',
                    ]);
                    return;
                }
            }

            $statusService = app(TruckStatusService::class);
            $statusService->changeStatus($this->truck, 'loading');
            $this->loadData();

            $this->dispatch('notify', [
                'type' => 'success',
                'message' => 'Вы прибыли на погрузку. Ожидайте.',
            ]);
        } catch (\Exception $e) {
            Log::error('Start loading failed', ['error' => $e->getMessage()]);
            $this->dispatch('notify', [
                'type' => 'error',
                'message' => $e->getMessage(),
            ]);
        }
    }

    public function startUnloading(): void
    {
        try {
            $statusService = app(TruckStatusService::class);
            $statusService->changeStatus($this->truck, 'unloading');
            $this->loadData();

            $this->dispatch('notify', [
                'type' => 'success',
                'message' => 'Прибыл на выгрузку',
            ]);
        } catch (\Exception $e) {
            Log::error('Start unloading failed', ['error' => $e->getMessage()]);
            $this->dispatch('notify', [
                'type' => 'error',
                'message' => $e->getMessage(),
            ]);
        }
    }

    public function completeTrip(): void
    {
        try {
            // 1. РАСЧЕТ И СПИСАНИЕ ТОПЛИВА ЗА РЕЙС
            if ($this->currentTrip && $this->truck && $this->truck->truckModel) {
                // Получаем расстояние из заявки (маршрута)
                $distance = (float) ($this->currentTrip->miningOrder->distance_km ?? 0);
                
                // Учитываем холостой пробег (коэф 0.5, итого 1.5)
                $totalDistance = $distance * 1.5;
                
                // Получаем расход топлива на 100 км (из модели грузовика)
                $fuelConsumption = (float) ($this->truck->truckModel->fuel_consumption ?? 0);
                
                if ($totalDistance > 0 && $fuelConsumption > 0) {
                    // Считаем израсходованные литры
                    $fuelUsed = ($totalDistance / 100) * $fuelConsumption;
                    
                    // Вычитаем из текущего уровня, не опускаемся ниже нуля
                    $this->truck->fuel_level = max(0, $this->truck->fuel_level - $fuelUsed);
                    $this->truck->save();
                }
            }

            // 2. СМЕНА СТАТУСА (Завершение рейса)
            $statusService = app(TruckStatusService::class);
            $statusService->changeStatus($this->truck, 'completed');
            
            // 3. ОБНОВЛЕНИЕ ДАННЫХ ПАНЕЛИ
            $this->loadData();

            // Проверяем, есть ли запланированные задачи обслуживания
            $this->checkPendingServiceTasks();

            // NOTE: notify НЕ диспатчим здесь — TruckStatusService::changeStatus('completed')
            // отправляет DriverRouteUpdated(action='route_completed') через Echo,
            // и onRouteUpdated() покажет toast "Рейс завершён!".
            // Раньше тут был дубль (success из completeTrip + success из onRouteUpdated).

        } catch (\Exception $e) {
            Log::error('Complete trip failed', ['error' => $e->getMessage()]);
            $this->dispatch('notify', [
                'type' => 'error',
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Проверить запланированные задачи обслуживания после завершения рейса
     */
    protected function checkPendingServiceTasks(): void
    {
        if (!$this->truck) {
            return;
        }

        $service = app(ServiceSchedulingService::class);

        // Получаем все незавершённые задачи без started_at (в очереди)
        $pendingTasks = TruckPlannedTask::where('truck_id', $this->truck->id)
            ->where('completed', false)
            ->whereNull('started_at')
            ->orderBy('queue_position')
            ->get();

        if ($pendingTasks->isEmpty()) {
            return;
        }

        // Берём первую задачу
        $nextTask = $pendingTasks->first();

        // Проверяем наличие свободного поста
        $freePost = $service->getFreePosts($nextTask->task_type)->first();

        if ($freePost) {
            // Есть свободный пост - отправляем на обслуживание
            $freePost->occupy($this->truck, $nextTask->getDuration());
            $nextTask->start($freePost->id);

            // Определяем статус
            $newStatus = match($nextTask->task_type) {
                TruckPlannedTaskType::Fueling => TruckStatusEnum::Fueling,
                TruckPlannedTaskType::Maintenance => TruckStatusEnum::Maintenance,
                default => 'service',
            };

            $this->truck->update(['status' => $newStatus]);
            $this->loadData();

            $taskLabel = $nextTask->getTypeLabel();
            $this->dispatch('notify', [
                'type' => 'warning',
                'message' => "Направление на {$taskLabel}. Пост: {$freePost->name}",
            ]);
        } else {
            // Посты заняты - уведомляем о позиции в очереди
            $taskLabel = $nextTask->getTypeLabel();
            $position = $nextTask->queue_position;
            $this->dispatch('notify', [
                'type' => 'info',
                'message' => "Запланировано: {$taskLabel}. Очередь: позиция {$position}",
            ]);
        }
    }

    public function goToStandby(): void
    {
        try {
            $statusService = app(TruckStatusService::class);
            $statusService->changeStatus($this->truck, 'free');
            $this->loadData();

            $this->dispatch('notify', [
                'type' => 'info',
                'message' => 'Вы ушли в отстой.',
            ]);
        } catch (\Exception $e) {
            Log::error('Go to standby failed', ['error' => $e->getMessage()]);
            $this->dispatch('notify', [
                'type' => 'error',
                'message' => $e->getMessage(),
            ]);
        }
    }

    public function reportBreakdown(): void
    {
        try {
            $statusService = app(TruckStatusService::class);
            $statusService->changeStatus($this->truck, 'breakdown');
            $this->loadData();

            // Toast «Поломка зарегистрирована. Маршрут сохранён.» приходит централизованно
            // через DriverRouteUpdated (broadcast) → onRouteUpdated() с type=error (красный).
            // Прямой dispatch('notify', warning) здесь убран — он давал дубль (жёлтый + красный).
        } catch (\Exception $e) {
            Log::error('Report breakdown failed', ['error' => $e->getMessage()]);
            $this->dispatch('notify', [
                'type' => 'error',
                'message' => $e->getMessage(),
            ]);
        }
    }

    public function resolveBreakdownContinue(): void
    {
        try {
            $statusService = app(TruckStatusService::class);
            $statusService->resolveBreakdown($this->truck, true);
            $this->loadData();

            $this->dispatch('notify', [
                'type' => 'success',
                'message' => 'Поломка устранена. Продолжайте маршрут.',
            ]);
        } catch (\Exception $e) {
            Log::error('Breakdown continue failed', ['error' => $e->getMessage()]);
            $this->dispatch('notify', [
                'type' => 'error',
                'message' => $e->getMessage(),
            ]);
        }
    }

    public function resolveBreakdownCancel(): void
    {
        try {
            $statusService = app(TruckStatusService::class);
            $statusService->resolveBreakdown($this->truck, false);
            $this->loadData();

            $this->dispatch('notify', [
                'type' => 'info',
                'message' => 'Маршрут сброшен. Самосвал остаётся в поломке до устранения неисправности.',
            ]);
        } catch (\Exception $e) {
            Log::error('Breakdown cancel failed', ['error' => $e->getMessage()]);
            $this->dispatch('notify', [
                'type' => 'error',
                'message' => $e->getMessage(),
            ]);
        }
    }

    public function resumeFromDelay(): void
    {
        try {
            $statusService = app(TruckStatusService::class);
            $statusService->resumeFromDelay($this->truck);
            $this->loadData();

            $this->dispatch('notify', [
                'type' => 'success',
                'message' => 'Задержка окончена. Продолжайте маршрут.',
            ]);
        } catch (\Exception $e) {
            Log::error('Resume from delay failed', ['error' => $e->getMessage()]);
            $this->dispatch('notify', [
                'type' => 'error',
                'message' => $e->getMessage(),
            ]);
        }
    }

    // =========================================
    // ЗАПРОСЫ НА ОБСЛУЖИВАНИЕ
    // =========================================

    public function openServiceModal(string $type): void
    {
        $this->serviceType = $type;
        $this->showServiceModal = true;
    }

    public function closeServiceModal(): void
    {
        $this->showServiceModal = false;
        $this->serviceType = null;
    }

    public function requestTireInflation(): void
    {
        $this->requestService(TruckPlannedTaskType::TireInflation);
    }

    public function requestWheelTightening(): void
    {
        $this->requestService(TruckPlannedTaskType::WheelTightening);
    }

    public function requestFueling(): void
    {
        $this->requestService(TruckPlannedTaskType::Fueling);
    }

    protected function requestService(TruckPlannedTaskType $taskType): void
    {
        try {
            $service = app(ServiceSchedulingService::class);
            $result = $service->handleDriverRequest($this->truck, $taskType);

            $this->loadData();
            $this->showServiceModal = false;

            $type = $result['success'] ? 'success' : 'info';
            $this->dispatch('notify', [
                'type' => $type,
                'message' => $result['message'],
            ]);

        } catch (\Exception $e) {
            Log::error('Service request failed', ['error' => $e->getMessage()]);
            $this->dispatch('notify', [
                'type' => 'error',
                'message' => 'Ошибка: ' . $e->getMessage(),
            ]);
        }
    }

    public function cancelServiceTask(int $taskId): void
    {
        try {
            $task = TruckPlannedTask::where('id', $taskId)
                ->where('truck_id', $this->truck->id)
                ->firstOrFail();

            $service = app(ServiceSchedulingService::class);
            $service->cancelTask($task);

            $this->loadData();

            $this->dispatch('notify', [
                'type' => 'info',
                'message' => 'Заявка отменена',
            ]);

        } catch (\Exception $e) {
            Log::error('Cancel service task failed', ['error' => $e->getMessage()]);
            $this->dispatch('notify', [
                'type' => 'error',
                'message' => 'Ошибка: ' . $e->getMessage(),
            ]);
        }
    }

    /**
     * Завершить текущее обслуживание
     */
    public function completeService(): void
    {
        try {
            $task = $this->truck->currentServiceTask()->first();

            if (!$task) {
                // Нет активной задачи обслуживания (демо-режим: статус fueling/
                // service/maintenance установлен без TruckPlannedTask, либо задача
                // уже закрыта). Кнопки «Завершить заправку» / «Завершить обслуживание»
                // / «Завершить ТО» из вкладки «Маршрут» должны штатно переводить
                // самосвал в «отстой» (free), а не ронять панель ошибкой.
                // releaseServiceStatusToFree() → TruckStatusService::changeStatus(free):
                // закрывает внерейсовую паузу (onFree), логирует хронометраж и
                // real-time уведомляет диспетчера (broadcast) — как при штатном завершении.
                $this->releaseServiceStatusToFree();
                $this->loadData();
                $this->dispatch('notify', [
                    'type'    => 'success',
                    'message' => 'Самосвал переведён в отстой',
                ]);
                return;
            }

            $service = app(ServiceSchedulingService::class);
            $service->completeService($task);

            $this->loadData();

            // Проверяем, есть ли ещё задачи в очереди для этого грузовика
            $this->checkAndStartNextService();

        } catch (\Exception $e) {
            Log::error('Complete service failed', ['error' => $e->getMessage()]);
            $this->dispatch('notify', [
                'type' => 'error',
                'message' => 'Ошибка: ' . $e->getMessage(),
            ]);
        }
    }

    /**
     * Перевод самосвала из сервисного статуса (fueling/service/maintenance)
     * в «отстой» (free), когда нет активной задачи обслуживания.
     *
     * Применяется в completeService() при отсутствии currentServiceTask (демо-режим,
     * задача уже закрыта, статус установлен без задачи) — чтобы кнопки завершения
     * сервисного статуса из вкладки «Маршрут» не роняли панель ошибкой
     * «Нет активной задачи обслуживания», а штатно переводили самосвал в отстой.
     *
     * Через TruckStatusService::changeStatus — с проверкой графа переходов
     * (fueling/service/maintenance → free разрешён), закрытием внерейсовой паузы
     * (onFree), логированием хронометража и real-time уведомлением диспетчера.
     * Идемпотентно: если самосвал уже не в сервисном статусе — no-op.
     */
    protected function releaseServiceStatusToFree(): void
    {
        $status = $this->truck->status;
        $statusValue = $status instanceof TruckStatusEnum ? $status->value : (string) $status;

        if (!in_array($statusValue, ['fueling', 'service', 'maintenance'], true)) {
            // Уже не в сервисном статусе — идемпотентно ничего не делаем.
            return;
        }

        app(TruckStatusService::class)->changeStatus($this->truck, TruckStatusEnum::Free);
    }

    /**
     * Проверить и начать следующее обслуживание из очереди
     */
    protected function checkAndStartNextService(): void
    {
        if (!$this->truck) {
            return;
        }

        $service = app(ServiceSchedulingService::class);

        // Получаем следующую задачу из очереди для этого грузовика
        $nextTask = TruckPlannedTask::where('truck_id', $this->truck->id)
            ->where('completed', false)
            ->whereNull('started_at')
            ->orderBy('queue_position')
            ->first();

        if (!$nextTask) {
            // Нет больше задач - грузовик свободен
            $this->dispatch('notify', [
                'type' => 'success',
                'message' => 'Обслуживание завершено! Запросите маршрут.',
            ]);
            return;
        }

        // Проверяем наличие свободного поста для следующей задачи
        $freePost = $service->getFreePosts($nextTask->task_type)->first();

        if ($freePost) {
            // Есть свободный пост - начинаем обслуживание
            $freePost->occupy($this->truck, $nextTask->getDuration());
            $nextTask->start($freePost->id);

            // Определяем статус
            $newStatus = match($nextTask->task_type) {
                TruckPlannedTaskType::Fueling => TruckStatusEnum::Fueling,
                TruckPlannedTaskType::Maintenance => TruckStatusEnum::Maintenance,
                default => 'service',
            };

            $this->truck->update(['status' => $newStatus]);
            $this->loadData();

            $taskLabel = $nextTask->getTypeLabel();
            $this->dispatch('notify', [
                'type' => 'warning',
                'message' => "Следующее обслуживание: {$taskLabel}. Пост: {$freePost->name}",
            ]);
        } else {
            // Нет свободных постов - остаёмся в очереди
            $taskLabel = $nextTask->getTypeLabel();
            $position = $nextTask->queue_position;
            $this->dispatch('notify', [
                'type' => 'info',
                'message' => "Обслуживание завершено! {$taskLabel} в очереди, позиция: {$position}",
            ]);
        }
    }

    // =========================================
    // МОДАЛЬНЫЕ ОКНА
    // =========================================

    public function openZoneModal(): void
    {
        $this->loadAvailableZones();
        $this->showZoneModal = true;
    }

    public function closeZoneModal(): void
    {
        $this->showZoneModal = false;
    }

    /**
     * Причины задержки, доступные водителю на ТЕКУЩЕМ этапе рейса.
     *
     * Этап погрузки (to_miner / waiting_loading / loading): только логически
     * верные причины — «Ожидание погрузки», «Погодные условия», «Другое».
     * «Пробки», «Дорожные работы» и «Очередь на выгрузку» к погрузке не
     * относятся и из списка убраны.
     *
     * Ход с грузом (transporting и далее): пробки, дорожные работы, очередь
     * на выгрузку, погодные условия, другое.
     *
     * @return array<string, string> value => label
     */
    public function delayReasons(): array
    {
        $all = [
            'traffic'           => 'Пробки',
            'road_works'        => 'Дорожные работы',
            'waiting_loading'   => 'Ожидание погрузки',
            'waiting_unloading' => 'Очередь на выгрузку',
            'weather'           => 'Погодные условия',
            'other'             => 'Другое',
        ];

        $status = $this->truck?->status;
        $statusValue = $status instanceof TruckStatusEnum ? $status->value : (string) $status;

        if (in_array($statusValue, ['to_miner', 'waiting_loading', 'loading'], true)) {
            // Этап погрузки
            return [
                'waiting_loading' => $all['waiting_loading'],
                'weather'         => $all['weather'],
                'other'           => $all['other'],
            ];
        }

        // Ход с грузом / выгрузка
        return [
            'traffic'           => $all['traffic'],
            'road_works'        => $all['road_works'],
            'waiting_unloading' => $all['waiting_unloading'],
            'weather'           => $all['weather'],
            'other'             => $all['other'],
        ];
    }

    /**
     * Причина задержки валидна для текущего этапа? Если нет (статус сменился
     * после открытия модалки, replay офлайн-очереди и т.п.) — подставляем
     * первую логически верную причину этапа.
     */
    protected function normalizeDelayReason(): void
    {
        $reasons = $this->delayReasons();
        if (!array_key_exists($this->delayReason, $reasons)) {
            $this->delayReason = (string) array_key_first($reasons);
        }
    }

    public function openDelayModal(): void
    {
        // Причина по умолчанию — первая логически верная на текущем этапе.
        // Прежний жёсткий сброс на «traffic» не годится: на этапе погрузки
        // «Пробки» в списке больше нет. Иначе после фильтрации опций по этапу
        // в селекте мог остаться скрытый, но формально выбранный вариант
        // (например, waiting_unloading, выбранный ранее в to_miner) —
        // и confirmDelay ушёл бы с ним.
        $this->normalizeDelayReason();
        $this->showDelayModal = true;
    }

    public function closeDelayModal(): void
    {
        $this->showDelayModal = false;
    }

    public function confirmDelay(): void
    {
        try {
            // Защита сервера: причина должна быть из списка текущего этапа
            $this->normalizeDelayReason();

            $statusService = app(TruckStatusService::class);
            $statusService->changeStatus($this->truck, 'delayed', [
                'reason' => $this->delayReason,
                'estimated_delay_minutes' => $this->delayMinutes,
            ]);

            $this->loadData();
            $this->showDelayModal = false;

            $this->dispatch('notify', [
                'type' => 'warning',
                'message' => 'Задержка зарегистрирована',
            ]);

        } catch (\Exception $e) {
            Log::error('Delay report failed', ['error' => $e->getMessage()]);
            $this->dispatch('notify', [
                'type' => 'error',
                'message' => $e->getMessage(),
            ]);
        }
    }

    public function selectZone(int $zoneId): void
    {
        try {
            $routeService = app(RouteAssignmentService::class);
            $routeService->reassignZone($this->truck, $zoneId);

            $this->loadData();
            $this->showZoneModal = false;

            $this->dispatch('notify', [
                'type' => 'success',
                'message' => 'Зона изменена!',
            ]);

        } catch (\Exception $e) {
            Log::error('Zone selection failed', ['error' => $e->getMessage()]);
            $this->dispatch('notify', [
                'type' => 'error',
                'message' => $e->getMessage(),
            ]);
        }
    }

    protected function loadAvailableZones(): void
    {
        if (!$this->currentTrip || !$this->currentTrip->miningOrder) {
            $this->availableZones = collect();
            return;
        }

        $rockId = $this->currentTrip->miningOrder->rock_id;
        $currentZoneId = $this->currentTrip->zone_id;

        $this->availableZones = Zone::where('delivery', true)
            ->whereHas('rocks', fn($q) => $q->where('rocks.id', $rockId))
            ->whereRaw('volume < capacity')
            ->where('id', '!=', $currentZoneId)
            ->with('dump', 'rocks')
            ->get()
            ->map(fn($zone) => [
                'id' => $zone->id,
                'name' => $zone->name_zone,
                'dump_name' => $zone->dump?->name_dump,
                'available_capacity' => $zone->capacity - $zone->volume,
            ]);
    }

    // =========================================
    // REAL-TIME EVENTS
    // =========================================

    #[On('truck-status-changed')]
    public function onTruckStatusChanged(array $data): void
    {
        // Смена статуса самосвала пришла извне (диспетчер принудительно,
        // симулятор демо и т.п.). DispatcherNotification вещает .truck-updated
        // на приватный канал truck.{id} при КАЖДОМ changeStatus — поэтому этот
        // обработчик покрывает и штатные, и force-смены для всех статусов.
        // Перечитываем самосвал и рейс из БД — отобразится актуальный статус,
        // таймер и паузы (loadData() делает $this->truck->refresh()).
        Log::info('Truck status changed (external)', $data);
        $this->loadData();
    }

    #[On('route-updated')]
    public function onRouteUpdated(array $data): void
    {
        Log::info('Route updated event', $data);

        if ($this->truck && isset($data['truck_id']) && $data['truck_id'] === $this->truck->id) {
            $this->loadData();

            // Определяем сообщение по типу действия
            $action = $data['action'] ?? 'route_assigned';

            // СИНХРОНИЗАЦИЯ с экскаваторщиком:
            // - 'miner_planned_stop' приходит из MinerStatusService::notifyTrucksOnPlannedStop()
            //   при плановой остановке забоя (maintenance / face_dismantling / access_setup / relocation).
            //   Грузовик НЕ перенаправляется — он доезжает и погружается.
            //   Водителю показываем info-сообщение с пояснением статуса забоя.
            // - 'route_reassigned' / 'loading_cancelled' / 'route_cancelled' / 'continue_to_unload'
            //   приходят из MinerStatusService::redirectTrucksOnBreakdown() при поломке забоя.
            //   У каждого действия есть готовый текст в $data['message'] от сервиса — берём его.
            $message = match ($action) {
                'route_assigned'      => 'Назначен новый маршрут!',
                'route_reassigned'    => $data['message'] ?? 'Маршрут изменён!',
                'route_completed'     => 'Рейс завершён!',
                'zone_reassigned'     => 'Зона изменена!',
                'berm_assigned'       => $data['message'] ?? 'Назначен на обваловку зоны',
                'miner_planned_stop'  => $data['message'] ?? 'Забой на плановой остановке. Продолжайте движение.',
                'continue_to_unload'  => $data['message'] ?? 'Следуйте на разгрузку.',
                'loading_cancelled'  => $data['message'] ?? 'Погрузка отменена. Ожидайте нового назначения.',
                'route_cancelled'     => $data['message'] ?? 'Маршрут отменён. Ожидайте нового назначения.',
                'breakdown'           => $data['message'] ?? 'Поломка зарегистрирована. Маршрут сохранён.',
                'planned_stop'        => $data['message'] ?? 'Плановая остановка самосвала.',
                default               => $data['message'] ?? 'Данные обновлены',
            };

            // Тип toast:
            // - success: успешное завершение/назначение
            // - warning: обваловка, плановая остановка забоя (привлекает внимание, но не блокирует)
            // - error: поломка, отмена маршрута/погрузки
            // - info: всё остальное
            $toastType = match ($action) {
                'route_assigned', 'route_completed'   => 'success',
                'berm_assigned', 'miner_planned_stop' => 'warning',
                'loading_cancelled', 'route_cancelled', 'breakdown' => 'error',
                default                                => 'info',
            };

            $this->dispatch('notify', [
                'type'    => $toastType,
                'message' => $message,
            ]);
        }
    }

    #[On('zone-changed')]
    public function onZoneChanged(): void
    {
        Log::info('Zone changed event');
        $this->loadData();
        $this->dispatch('notify', [
            'type' => 'info',
            'message' => 'Зона изменена!',
        ]);
    }

    #[On('loading-completed')]
    public function onLoadingCompleted(array $data): void
    {
        Log::info('Loading completed event', $data);
        $this->loadData();

        $message = 'Погрузка завершена! Можете отправляться.';
        if (isset($data['zone_changed']) && $data['zone_changed']) {
            $message = "Погрузка завершена. Место разгрузки изменено: {$data['new_dump']} - {$data['new_zone']}";
        }

        $this->dispatch('notify', [
            'type' => 'success',
            'message' => $message,
        ]);
    }

    // =========================================
    // СТАТИСТИКА
    // =========================================

    /**
     * Рассчитать среднюю скорость за смену (км/ч)
     * Средняя скорость = общее расстояние / общее время перевозки
     * Время перевозки = только время в статусе transporting (без разгрузки)
     */
    protected function calculateAverageSpeed(): ?float
    {
        if (!$this->truck) {
            return null;
        }

        // Получаем завершённые рейсы за сегодня с данными о времени перевозки
        $trips = TruckTrip::where('truck_id', $this->truck->id)
            ->whereNotNull('completed_at')
            ->whereDate('completed_at', today())
            ->whereNotNull('loaded_at')
            ->whereNotNull('unloading_started_at')
            ->with('miningOrder')
            ->get();

        if ($trips->isEmpty()) {
            return null;
        }

        $totalDistance = 0;
        $totalTransportingHours = 0;

        foreach ($trips as $trip) {
            // Расстояние из miningOrder
            $distance = $trip->miningOrder?->distance_km ?? 0;
            $totalDistance += $distance;

            // Время перевозки в часах
            $totalTransportingHours += $trip->getTransportingHours();
        }

        if ($totalTransportingHours <= 0) {
            return null;
        }

        return round($totalDistance / $totalTransportingHours, 1);
    }

    /**
     * Завершённое обслуживание за смену.
     * Возвращает массив задач с типом, временем начала/окончания, длительностью.
     */
    protected function getCompletedServicesThisShift(): array
    {
        if (!$this->truck) {
            return [];
        }

        $shiftStart = $this->getShiftStartForStats();

        $tasks = \App\Models\TruckPlannedTask::where('truck_id', $this->truck->id)
            ->where('completed', true)
            ->whereNotNull('completed_at')
            ->where('completed_at', '>=', $shiftStart)
            ->orderBy('completed_at', 'asc')
            ->with('servicePost')
            ->get();

        if ($tasks->isEmpty()) {
            return [];
        }

        return $tasks->map(fn($task) => [
            'type' => $task->getTypeLabel(),
            'started_at' => $task->started_at?->format('H:i'),
            'completed_at' => $task->completed_at?->format('H:i'),
            'duration_min' => $task->started_at && $task->completed_at
                ? round($task->started_at->diffInMinutes($task->completed_at))
                : $task->getDuration(),
            'post' => $task->servicePost?->name ?? '—',
        ])->toArray();
    }

    /**
     * Отчёт по экскаваторам и породам за смену.
     *
     * Группировка: экскаватор (miner) → отвал (dump) → порода (rock) → количество рейсов + объём.
     * Используется в вкладке "Статистика" — таблица под KPI-карточками.
     */
    protected function getTripsByMinerRock(): array
    {
        if (!$this->truck) {
            return [];
        }

        // Получаем смену
        $shiftStart = $this->getShiftStartForStats();

        // Завершённые рейсы за смену
        $trips = TruckTrip::where('truck_id', $this->truck->id)
            ->whereNotNull('completed_at')
            ->where('completed_at', '>=', $shiftStart)
            ->with(['miner', 'dump', 'rock'])
            ->get();

        if ($trips->isEmpty()) {
            return [];
        }

        // Группировка: miner → dump → rock
        $grouped = [];
        foreach ($trips as $trip) {
            $minerName = $trip->miner?->name_miner ?? '—';
            $dumpName = $trip->dump?->name_dump ?? $trip->miningOrder?->dump?->name_dump ?? '—';
            $rockName = $trip->rock?->name_rock ?? '—';

            $key = "{$minerName}|{$dumpName}|{$rockName}";

            if (!isset($grouped[$key])) {
                $grouped[$key] = [
                    'miner' => $minerName,
                    'dump' => $dumpName,
                    'rock' => $rockName,
                    'trips' => 0,
                    'volume' => 0,
                ];
            }

            $grouped[$key]['trips']++;
            $grouped[$key]['volume'] += $trip->volumeM3();
        }

        // Сортировка по экскаватору, потом по породе
        $result = array_values($grouped);
        usort($result, function ($a, $b) {
            return strcmp($a['miner'], $b['miner']) ?: strcmp($a['rock'], $b['rock']);
        });

        // Округляем объём
        foreach ($result as &$row) {
            $row['volume'] = round($row['volume'], 1);
        }

        return $result;
    }

    /**
     * Время начала смены для статистики.
     */
    protected function getShiftStartForStats(): \Carbon\Carbon
    {
        $now = now();
        $hour = $now->hour;

        if ($hour > 7 && $hour < 19) {
            return $now->copy()->setTime(7, 30, 0);
        } elseif ($hour === 7 && $now->minute >= 30) {
            return $now->copy()->setTime(7, 30, 0);
        } elseif ($hour === 19 && $now->minute < 30) {
            return $now->copy()->setTime(7, 30, 0);
        } elseif ($hour >= 19) {
            return $now->copy()->setTime(19, 30, 0);
        } else {
            return $now->copy()->subDay()->setTime(19, 30, 0);
        }
    }

    // =========================================
    // TRUCK RESTRICTIONS
    // =========================================

    public array $rocks = [];


    public function updateLoadCapacity()
    {
        $newCapacity = (float) $this->newLoadCapacity;
        $maxCapacity = $this->truck->truckModel->load_capacity ?? 9999;

        if ($newCapacity > $maxCapacity) {
            $this->dispatch('notify', ['type' => 'error', 'message' => "Превышен максимум: {$maxCapacity}"]);
            return;
        }

        // Прямой SQL-запрос, обходим Eloquent
        DB::table('trucks')->where('id', $this->truck->id)->update(['load_capacity' => $newCapacity]);

        // Обновляем модель в памяти Livewire
        $this->truck->refresh();
        $this->newLoadCapacity = $this->truck->load_capacity;

        $this->dispatch('notify', ['type' => 'success', 'message' => 'Грузоподъемность обновлена']);
    }

    public function toggleRockRestriction($rockId): void
    {
        try {
            $exists = $this->truck->restrictions()
                ->where('rock_id', $rockId)
                ->exists();
                
            if ($exists) {
                $this->truck->restrictions()
                    ->where('rock_id', $rockId)
                    ->delete();
                $message = 'Ограничение снято';
            } else {
                \App\Models\TruckRestriction::create([
                    'truck_id' => $this->truck->id,
                    'rock_id' => $rockId
                ]);
                $message = 'Ограничение добавлено';
                $this->truck->refresh();
            }
            
            $this->truck->refresh();
            
            $this->dispatch('notify', [
                'type' => 'success',
                'message' => $message,
            ]);
            
        } catch (\Exception $e) {
            $this->dispatch('notify', [
                'type' => 'error',
                'message' => $e->getMessage(),
            ]);
        }
    }

    public function getFuelStatsProperty()
    {
        if (!$this->truck) {
            return [
                'fuel_percent' => 0,
                'avg_distance' => 0,
                'total_trip_distance' => 0,
                'estimated_trips' => 0,
                'fuel_low_warning' => false, // < 5%
                'fuel_critical' => false,    // < 3 рейсов
            ];
        }
        // Подгружаем связь, если она была потеряна после refresh()
        $this->truck->load('truckModel');

        $fuelCapacity = $this->truck->truckModel->fuel_capacity ?? 0;
        $fuelLevel = (float) ($this->truck->fuel_level ?? 0);

        // Расчёт процента топлива (с защитой от деления на ноль)
        $fuel_percent = $fuelCapacity > 0 ? ($fuelLevel / $fuelCapacity) * 100 : 0;

        // Среднее расстояние рейса (по активным маршрутам)
        // Среднее расстояние рейса — multiple fallback sources:
        // 1. Активные MiningOrder с distance_km
        // 2. Завершённые truck_trips (this truck)
        // 3. miner_dump_distances (забой → отвал)
        // 4. Default 5 км (если нет никаких данных)
        $avg_distance = MiningOrder::where('active', true)
            ->whereNotNull('distance_km')
            ->where('distance_km', '>', 0)
            ->average('distance_km') ?? 0;


        if (!$avg_distance || $avg_distance <= 0) {
            // Fallback 1: среднее из завершённых рейсов этого самосвала
            $avg_distance = TruckTrip::where('truck_id', $this->truck->id)
                ->whereNotNull('completed_at')
                ->where('distance_km', '>', 0)
                ->average('distance_km');
        }

        if (!$avg_distance || $avg_distance <= 0) {
            // Fallback 2: среднее из miner_dump_distances
            $avg_distance = \App\Models\MinerDumpDistance::average('distance_km');
        }

        $avg_distance = $avg_distance && $avg_distance > 0 ? round((float) $avg_distance, 1) : 5.0;

        // Общее расстояние с учетом холостого хода (× 1.5)
        $total_trip_distance = $avg_distance * 1.5;

        // Расчёт количества рейсов, которые можно сделать на текущем топливе
        $estimated_trips = 0;
        $fuelConsumption = (float) ($this->truck->truckModel->fuel_consumption ?? 0);

        // Fallback для расхода топлива — если не задан в truckModel
        if ($fuelConsumption <= 0) {
            $fuelConsumption = 25.0; // default 25 л/100км (БелАЗ)
        }

        if ($avg_distance > 0 && $fuelConsumption > 0) {
            $trip_fuel_consumption = ($total_trip_distance / 100) * $fuelConsumption;
            $estimated_trips = $trip_fuel_consumption > 0
                ? (int) floor($fuelLevel / $trip_fuel_consumption)
                : 0;
        }

        return [
            'fuel_percent' => $fuel_percent,
            'avg_distance' => $avg_distance,
            'total_trip_distance' => $total_trip_distance,
            'estimated_trips' => $estimated_trips,

            // Предупреждения для водителя:
            // - fuel_low_warning = true если остаток топлива < 5% (напоминание «пора заправиться»)
            // - fuel_critical = true если топлива меньше чем на 3 рейса (запрет назначения новых маршрутов)
            'fuel_low_warning' => $fuelCapacity > 0 && $fuel_percent < 5.0,
            'fuel_critical'    => $estimated_trips < 3,
        ];
    }

    /**
     * Назначен ли текущий рейс на обваловку зоны.
     * Используется в UI для показа баннера «Обваловка» над маршрутом.
     */
    public function getIsBermAssignedProperty(): bool
    {
        if (!$this->currentTrip || !$this->currentTrip->zone_id) {
            return false;
        }

        try {
            $bermService = app(\App\Services\BermService::class);
            return $bermService->isZoneUnderBerm($this->currentTrip->zone_id);
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::warning('isBermAssigned check failed', ['error' => $e->getMessage()]);
            return false;
        }
    }

    public function updateFuelLevel()
    {
        if (!$this->truck || $this->truck->status !== TruckStatusEnum::Fueling) {
            return;
        }

        $this->validate([
            'addedFuel' => ['required', 'numeric', 'min:1', 
                'max:' . ($this->truck->truckModel->fuel_capacity - $this->truck->fuel_level)]
        ]);

        $this->truck->fuel_level += $this->addedFuel;
        $this->truck->save();

        $this->dispatch('notify', [
            'type' => 'success',
            'message' => "Добавлено {$this->addedFuel} литров. Текущий уровень: {$this->truck->fuel_level} л"
        ]);
            // Автоматически завершаем заправку и меняем статус грузовика
        $this->completeService();

        $this->addedFuel = null;
    }

    // ==========================================
    // ЗАЯВКИ: создание/просмотр/удаление (Livewire-замена легаси-CRUD)
    // mashine_id берём из карточки оборудования выбранного самосвала.
    // ==========================================

    public function openCreateOrderModal(): void
    {
        $this->reset(['newOrderContent', 'newOrderImage', 'newOrderSets']);
        $this->showCreateOrderModal = true;
    }

    public function closeCreateOrderModal(): void
    {
        $this->showCreateOrderModal = false;
        $this->reset(['newOrderContent', 'newOrderImage', 'newOrderSets']);
    }

    public function createOrder(): void
    {
        // mashine_id прямым запросом — Livewire не сохраняет модель Truck
        // между запросами надёжно, а selectedTruckId — простое число.
        $truck = Truck::find($this->selectedTruckId);
        $mashineId = $truck?->mashine_id;

        if ($truck && !$mashineId) {
            // У самосвала нет карточки оборудования — создаём и привязываем
            // (по образцу ExcavatorPanel::createOrder для экскаваторов),
            // иначе заявкам водителя не к чему прикрепиться.
            // Тип задаём сразу: самосвал = автомобиль, иначе карточка без
            // типа получит экскаваторную комплектацию в формах.
            $mashine = \App\Models\Mashine::create([
                'number' => 'Самосвал ' . $truck->number,
                'type'   => \App\Models\Mashine::TYPE_AUTOMOBILE,
            ]);
            $truck->update(['mashine_id' => $mashine->id]);
            $mashineId = $mashine->id;
        }

        if (!$mashineId) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Сначала выберите грузовик']);
            return;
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

        // Комплектация раздельная: сохраняем только позиции автомобильного
        // каталога, даже если в запросе подсунули экскаваторные.
        $allowedSetIds = \App\Models\Set::ofType(
            \App\Models\Mashine::where('id', $mashineId)->value('type') ?: \App\Models\Mashine::TYPE_AUTOMOBILE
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
        $this->showOrderDetailsModal = true;
    }

    public function closeOrderDetailsModal(): void
    {
        $this->showOrderDetailsModal = false;
        $this->viewingOrderId = null;
        $this->viewingOrder = null;
    }

    public function deleteOrder(int $orderId): void
    {
        $order = \App\Models\Order::find($orderId);
        if (!$order) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Заявка не найдена']);
            return;
        }

        if ($order->user_id_req !== auth()->id() && auth()->user()?->role !== 'admin') {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Удалить заявку может только её автор']);
            return;
        }

        $order->delete();
        \App\Models\Order::logEvent($order, 'deleted', $order->status, null, ['soft_delete' => true]);
        $this->dispatch('notify', ['type' => 'info', 'message' => 'Заявка удалена']);
        if ($this->viewingOrderId === $orderId) {
            $this->closeOrderDetailsModal();
        }
    }

    /**
     * Отметить заявку выполненной (легко устранимая — сразу, без осмотра).
     * По процессу это может сделать любой работник эксплуатирующего или
     * обслуживающего персонала; водитель действует по своему самосвалу.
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
        // типа техники — например, экскаваторная на автомобиле — не вешается.
        if (!$mashine || !$set || $set->type !== $mashine->type) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Позиция не подходит для этого типа техники']);
            return;
        }

        $existing = \App\Models\MashineSet::where('mashine_id', $mashineId)
            ->where('set_id', $setId)
            ->first();

        if ($existing) {
            $existing->delete();
        } else {
            \App\Models\MashineSet::create([
                'mashine_id' => $mashineId,
                'set_id'     => $setId,
            ]);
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

        // --- АВТОФИЛЬТР ПО ТЕКУЩЕМУ ГРУЗОВИКУ ---
        if ($this->truck && $this->truck->mashine_id) {
            $mashinesQuery->where('id', $this->truck->mashine_id);
        } else {
            // Если грузовик не выбран или не привязан к карточке оборудования
            $mashinesQuery->whereRaw('1=0');
        }

        $mashines = $mashinesQuery->get()->filter(function($mashine) {
            return $mashine->sets->isNotEmpty() || $mashine->orders->isNotEmpty();
        });

        $ordersCount = $mashines->sum(fn($m) => $m->orders->count());

        return view('livewire.driver-panel', compact('mashines', 'ordersCount', 'categories', 'users', 'allMashines'));
    }
}