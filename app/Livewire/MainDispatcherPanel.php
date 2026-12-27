<?php

namespace App\Livewire;

use App\Enums\Truck\TruckStatus;
use App\Models\Truck;
use App\Services\Demo\SimClock;
use App\Models\Miner;
use App\Models\Dump;
use App\Models\Zone;
use App\Models\TruckTrip;
use App\Models\MiningOrder;
use App\Models\SystemSetting;
use App\Events\DriverRouteUpdated;
use App\Events\ExcavatorNotification;
use App\Services\RouteAssignmentService;
use App\Services\RouteOptimizerService;
use App\Services\ZoneStatusService;
use App\Services\ShiftPlanningService;
use App\Services\EventLogger;
use Illuminate\Support\Facades\Log;
use Livewire\Component;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use App\Livewire\Traits\Dispatcher\WithAlerts;
use App\Livewire\Traits\Dispatcher\WithAnalytics;
use App\Livewire\Traits\Dispatcher\WithMiners;
use App\Livewire\Traits\Dispatcher\WithRoutes;
use App\Livewire\Traits\Dispatcher\WithSettings;
use App\Livewire\Traits\Dispatcher\WithTrucks;
use App\Livewire\Traits\Dispatcher\WithZones;
use App\Livewire\Traits\Dispatcher\WithDemoControl;
use App\Livewire\Traits\Dispatcher\WithComparisonControl;
use App\Livewire\Traits\Dispatcher\WithProcessEvents;
use App\Livewire\Traits\WithRequests;



#[Title('Панель диспетчера')]
class MainDispatcherPanel extends Component
{
    use WithAlerts, WithAnalytics, WithMiners, WithRoutes, WithSettings, WithTrucks, WithZones, WithDemoControl, WithComparisonControl, WithRequests, WithProcessEvents;

    // Dependency Injection сервисов
    protected RouteAssignmentService $routeService;
    protected RouteOptimizerService $optimizerService;
    protected ZoneStatusService $zoneStatusService;
    protected ShiftPlanningService $planningService;

    // ⚠️ Тяжёлые коллекции УБРАНЫ из public свойств — теперь getters:
    //   getTrucksProperty()     → в WithTrucks trait
    //   getMinersProperty()     → в WithMiners trait
    //   getDumpsProperty()      → в WithZones trait (Cache::remember 5мин)
    //   getZonesProperty()      → в WithZones trait
    //   getRocksProperty()      → в WithSettings trait (Cache::remember 1час)
    //   getOrdersProperty()     → в WithRoutes trait
    //   getBermZoneIdsProperty() → в WithTrucks trait
    //
    // Раньше loadData() делал ~26 SQL и сериализовал 6 коллекций в Livewire payload.
    // Теперь getters вычисляются ЛЕНИВО — только при обращении из render().

    public string $activeTab = 'trucksTab';
    public string $statsPeriod = 'shift';      // shift / today / week / month / year
    public string $statsShift = 'all';          // all / day / night
    public string $statsGrouping = 'by_miner';  // by_miner / by_truck / by_rock
    public ?int $statsMinerId = null;           // null = все экскаваторы

    // Фильтры аналитики проведённых ТО
    public string $maintenanceStatsPeriod = 'shift';      // shift / today / week / month / year
    public string $maintenanceStatsShift = 'all';          // all / day / night
    public string $maintenanceStatsGrouping = 'by_truck';  // by_truck / by_type / by_post / by_to_type
    public ?int $maintenanceStatsTruckId = null;           // null = все грузовики
    public string $maintenanceStatsTaskType = 'all';       // all / maintenance / fueling / tire_inflation / wheel_tightening

    // Назначение маршрута
    public ?int $selectedTruckId = null;
    public ?int $selectedMinerId = null;
    public ?int $selectedOrderId = null;
    public ?int $selectedZoneId = null;
    // Диспетчер взаимодействует со списками вкладки «Назначить» (фокус на <select>).
    // На это время фоновые обновления (poll + broadcasting) откладываются:
    // ре-рендер закрывает открытый <select> и сбрасывает выбор — выхватить
    // грузовик вручную невозможно. После blur данные догоняют при ближайшем
    // poll/событии, а selection проверяется на актуальность (см. pruneAssignSelection).
    public bool $assignSelectActive = false;

    // Флаг «выбранный самосвал уже загружен» для СТРУКТУРЫ вкладки «Назначить».
    // НЕ читать из blade живой isSelectedTruckLoaded(): это метод со свежим
    // DB-запросом на каждом рендере (включая «пустые» охраняемые) — как только
    // сим меняет статус выбранного самосвала (загрузился/поехал), рендер
    // перестраивает грид (селекты забоя/маршрута ↔ карточка «уже загружен»)
    // и морф сносит открытый <select>. Флаг фиксируется в момент выбора
    // (updatedSelectedTruckId), пересчитывается только на НЕохраняемых
    // фоновых обновлениях — после blur (см. refreshBackgroundData).
    public bool $selectedTruckIsLoaded = false;

    // Замороженная карточка «Грузовик уже загружен» (loaded_truck_info).
    // Геттер loaded_truck_info раньше делал СВЕЖИЙ DB-запрос на каждый
    // рендер: в демо-смене сим менял статус/рейс выбранного самосвала,
    // amber-блок над гридом появлялся/исчезал, а морф без wire:key
    // сопоставлял одноимённые div по позициям (lookahead выключен) —
    // грид с <select> «Самосвал» вытеснялся карточкой, селект «пропадал».
    // Карточка фиксируется в тех же трёх точках, что и флаг
    // selectedTruckIsLoaded: updatedSelectedTruckId, refreshBackgroundData
    // (после blur), pruneAssignSelection (расчёт — WithTrucks::
    // computeLoadedTruckInfo).
    public ?array $frozenLoadedTruckInfo = null;
    public $availableOrders = [];
    public $availableZones = [];
    public ?int $editOrderId = null;
    public ?int $editDumpId = null;
    public ?int $editRockId = null;
    public ?bool $editActive = null;
    public ?int $editWeight = null; // Вес маршрута
    public array $editDistances = []; // Расстояния от забоя до перегрузок

    // Создание нового маршрута
    public bool $showCreateRouteModal = false;
    public ?int $newOrderMinerId = null;
    public ?int $newOrderDumpId = null;
    public ?int $newOrderRockId = null;
    public ?float $newOrderDistanceKm = null;
    public int $newOrderWeight = 100;
    public ?int $forceStatusTruckId = null;
    public ?string $forceStatusNew = null;
    public ?int $editMinerStatusId = null;
    public ?string $editMinerStatusNew = null;
    public bool $showMinerWarning = false;
    public ?string $minerStatusWarning = null;
    public ?array $minerSafetyCheck = null;
    public string $pausePeriod = 'shift';
    public array $pauseTypes = [];
    public array $minerPauseTypes = []; // Фильтр по статусам забоев

    // Порода для загруженного грузовика
    public ?int $loadedTruckRockId = null;
    public array $alertFilters = [
        'type'     => [],  // truck_anomaly, productivity_drop, empty_run_high, zone_overflow, zone_volume_action, avg_distance_high, maintenance_predict
        'severity' => [],  // info, warning, critical
        'entity'   => [],  // truck, miner, zone, fleet
        'status'   => [],  // new, acknowledged (по умолчанию active = оба)
    ];
    public int $minerThreshold = 3;
    public int $zoneThreshold = 3;
    public int $fuelingPostsCount = 2;
    public int $maintenancePostsCount = 2;
    public int $tireServicePostsCount = 3;
    public int $to1IntervalHours = 250;
    public int $to2IntervalHours = 500;
    public float $emptyRunCoefficient = 0.5;
    public float $avgDistanceThreshold = 5.0;
    // Усреднение грузопотоков по качеству (K_q) — регуляторы диспетчера.
    public bool $qualityAveragingEnabled = true;
    public ?float $kqDeadzoneFraction = null; // null = по метрикам (per-metric dead_zone_pct)

    /** Модалка «Отчёт по смене». */
    public bool $showShiftReportModal = false;

    public function openShiftReportModal(): void
    {
        // Defence in depth: кнопка в Blade disabled, пока нет завершённого
        // ShiftReport, но прямой AJAX-вызов это не останавливает.
        if (!$this->latest_shift_report) {
            $this->dispatch('notify', [
                'type' => 'warning',
                'message' => 'Отчёт по смене доступен после прогона демо-смены.',
            ]);
            return;
        }
        $this->showShiftReportModal = true;
    }

    public function closeShiftReportModal(): void
    {
        $this->showShiftReportModal = false;
    }

    /** Последний завершённый отчёт по смене (для модалки диспетчера). */
    public function getLatestShiftReportProperty(): ?\App\Models\ShiftReport
    {
        return \App\Models\ShiftReport::latestCompleted();
    }

    public function boot(
        RouteAssignmentService $routeService,
        RouteOptimizerService $optimizerService,
        ZoneStatusService $zoneStatusService,
        ShiftPlanningService $planningService
    ) {
        $this->routeService = $routeService;
        $this->optimizerService = $optimizerService;
        $this->zoneStatusService = $zoneStatusService;
        $this->planningService = $planningService;
    }

    public function mount()
    {
        $this->loadData();
        $this->loadThresholds();
        $this->loadServicePostSettings();
        // zoneSharingThreshold убран — больше не используется (переход на зонный перебор)
        $this->avgDistanceThreshold = SystemSetting::getAvgDistanceThreshold();
        // Качество: тумблер + буфер читаются при mount (вкладка «Настройки»).
        $this->loadQualityAveragingSettings();
    }

    /**
     * Обработчик изменения порога адаптивной балансировки — сохраняет в БД.
     */
    public function updatedZoneSharingThreshold(int $value): void
    {
        SystemSetting::setZoneSharingThreshold($value);
        $this->dispatch('notify', [
            'type' => 'info',
            'message' => "Порог адаптивной балансировки: {$value}%. Применится при следующей оптимизации.",
        ]);
    }

    /**
     * Сброс кеша getters — БЕЗ SQL запросов!
     *
     * Раньше loadData() делал ~26 SQL и сериализовал 6 коллекций в Livewire payload.
     * Теперь — просто сбрасываем кеш getters. Данные вычисляются ЛЕНИВО
     * при первом обращении из render() (только для активной вкладки).
     *
     * Вызывается из:
     *   - mount() — при загрузке компонента
     *   - onRefreshData() — при получении broadcasting события
     */
    public function loadData(): void
    {
        // Сброс Livewire getter cache — без SQL!
        // Getters пересчитаются при следующем обращении из render()
        //
        // Livewire v3 кэширует computed (getFooProperty) ВНУТРИ snapshot компонента.
        // На Echo-refresh (refresh-dispatcher-data / onTruckUpdated) компонент
        // гидратируется из snapshot со СТЕЙЛЫМ кэшем всех getters. Без unset() обращение
        // $this->foo в render/blade вернёт кэшированное значение из прошлого request,
        // а не пересчитает — поэтому данные не обновляются без F5.
        // trucks/zones ниже всегда были в списке → они живые; analytics-getters раньше
        // НЕ сбрасывались → вкладка «Аналитика» стейлила до ручного обновления страницы.

        // Core-данные (trucks/zones-tab)
        unset($this->trucks);
        unset($this->miners);
        unset($this->minersWithDistances);
        unset($this->dumps);
        unset($this->zones);
        unset($this->rocks);
        unset($this->orders);
        unset($this->bermZoneIds);

        // Вкладка «Назначить»: free_trucks (список самосвалов со СТАРЫМИ
        // статусами в option-метках — свежевысвободившийся самосвал не
        // появлялся в списке до F5) и loaded_truck_info (карточка «Грузовик
        // уже загружен»). Зависят от trucks, но кэшируются в снапшоте
        // ОТДЕЛЬНО — unset($this->trucks) их не сбрасывает.
        unset($this->free_trucks);
        unset($this->loaded_truck_info);

        // Вкладка «Маршруты»: ordersGroupedByMiner строится ПОВЕРХ
        // ordersForManagement — оба кэшируются в снапшоте отдельно от
        // orders. Без сброса Echo-refresh (.truck-updated на каждом
        // назначении маршрута = момент пересчёта системных весов) морфит
        // вкладку со СТАРЫМИ weight/weight_source — бейдж веса не
        // зеленеет/не меняет число до F5.
        unset($this->ordersForManagement);
        unset($this->ordersGroupedByMiner);

        // Analytics-getters (WithAnalytics) — иначе KPI/графики/таблица скоростей
        // не обновляются на Echo-refresh при завершении рейсов в реальном времени.
        unset($this->analytics_trends);
        unset($this->route_speeds);
        unset($this->empty_run_stats);
        unset($this->pause_stats);
        unset($this->planned_distance_stats);
        unset($this->stats_by_period);
        unset($this->stats_period_label);
        unset($this->stats_totals);
        unset($this->stats_miners_list);
        unset($this->maintenance_stats_by_period);
        unset($this->maintenance_stats_period_label);
        unset($this->maintenance_stats_totals);
        unset($this->maintenance_stats_trucks_list);

        // Сигнал Alpine-компоненту analyticsCharts переинициализировать графики
        // со свежими данными. Слушатель x-on:analytics-refreshed.window в
        // _analytics-tab.blade.php → refreshCharts() → initCharts() читает свежий
        // #analytics-data (data-json div, морфится Livewire). Надёжнее morph-хука
        // (Livewire.hook('morphed') на Echo-refresh срабатывает не всегда).
        $this->dispatch('analytics-refreshed');
    }

    public function updatedSelectedMinerId(?int $value): void
    {
        $this->selectedOrderId = null;
        $this->selectedZoneId = null;
        $this->availableOrders = [];
        $this->availableZones = [];

        if ($value) {
            $miner = Miner::with('rocks')->find($value);
            $minerRock = $miner?->rocks?->first();

            if (!$minerRock) return;

            // Получаем маршруты с доступными зонами
            $orders = MiningOrder::with(['dump.zones.rocks'])
                ->where('miner_id', $value)
                ->where('active', true)
                ->get();

            $this->availableOrders = $orders->filter(function ($order) use ($minerRock) {
                // Проверяем есть ли доступные зоны для породы
                return $order->dump && $order->dump->zones->contains(function ($zone) use ($minerRock) {
                    return $zone->delivery
                        && $zone->volume < $zone->capacity
                        && $zone->rocks->contains('id', $minerRock->id);
                });
            })->map(fn($o) => [
                'id' => $o->id,
                'dump_name' => $o->dump?->name_dump,
                'distance' => $o->distance_km,
            ])->values()->toArray();
        }
    }

    public function updatedSelectedOrderId(?int $value): void
    {
        $this->selectedZoneId = null;
        $this->availableZones = [];

        if ($value && $this->selectedMinerId) {
            $miner = Miner::with('rocks')->find($this->selectedMinerId);
            $minerRock = $miner?->rocks?->first();
            $order = MiningOrder::with('dump.zones.rocks')->find($value);

            if ($minerRock && $order?->dump) {
                $this->availableZones = $order->dump->zones
                    ->filter(function ($zone) use ($minerRock) {
                        return $zone->delivery
                            && $zone->volume < $zone->capacity
                            && $zone->rocks->contains('id', $minerRock->id);
                    })
                    ->map(fn($z) => [
                        'id' => $z->id,
                        'name' => $z->name_zone,
                        'volume' => $z->volume,
                        'capacity' => $z->capacity,
                        'fill' => round($z->volume / $z->capacity * 100),
                    ])
                    ->sortBy('fill')
                    ->values()
                    ->toArray();
            }
        }
    }

    public function assignRoute(): void
    {
        $this->validate([
            'selectedTruckId' => 'required|exists:trucks,id',
        ]);

        $truck = Truck::find($this->selectedTruckId);

        if (!$truck) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Грузовик не найден']);
            return;
        }

        // Запрещаем назначать маршрут только сломанным грузовикам
        if ($truck->status === TruckStatus::Breakdown) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Самосвал в поломке']);
            return;
        }

        // Проверяем, загружен ли грузовик (нужна только зона)
        $isLoaded = in_array($truck->status, $this->getLoadedTruckStatuses());

        if ($isLoaded) {
            // === ГРУЗОВИК УЖЕ ЗАГРУЖЕН - только назначаем зону разгрузки ===
            $this->assignZoneToLoadedTruck($truck);
            return;
        }

        // === ОБЫЧНОЕ НАЗНАЧЕНИЕ МАРШРУТА ===
        $this->validate([
            'selectedOrderId' => 'required|exists:mining_orders,id',
        ]);

        $order = MiningOrder::find($this->selectedOrderId);
        $zone = $this->selectedZoneId ? Zone::find($this->selectedZoneId) : null;

        if (!$order) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Маршрут не найден']);
            return;
        }

        // Если грузовик уже имеет активный рейс - завершаем его
        $activeTrip = TruckTrip::where('truck_id', $truck->id)
            ->whereNull('completed_at')
            ->latest()
            ->first();

        if ($activeTrip) {
            $activeTrip->update(['completed_at' => SimClock::now()]);
        }

        if (!$zone) {
            // Выбираем зону автоматически по породе из заказа
            if ($order->rock_id) {
                $zone = $this->routeService->selectZoneForRock($order->dump_id, $order->rock_id);
            }
        }

        if (!$zone) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Нет доступной зоны для данного маршрута']);
            return;
        }

        try {
            $trip = TruckTrip::create([
                'truck_id' => $truck->id,
                'driver_id' => $truck->driver_id,
                'miner_id' => $order->miner_id,
                'dump_id' => $order->dump_id,
                'zone_id' => $zone->id,
                'mining_order_id' => $order->id,
                'started_at' => SimClock::now()
            ]);

            $truck->update([
                'status' => TruckStatus::ToMiner,
                'route_version' => $truck->route_version + 1,
                'current_load' => 0, // Сбрасываем загрузку
            ]);

            $order->update([
                'truck_id' => $truck->id,
                'zone_id' => $zone->id,
                'last_assigned_at' => now()
            ]);

            // Хронометраж: диспетчер НАЗНАЧИЛ маршрут вручную (в обход
            // авто-подбора) — кто, кого и куда отправил.
            EventLogger::log(
                entityType: 'truck',
                entityId: $truck->id,
                action: 'route_assigned',
                newValue: 'Забой ' . ($order->miner?->name_miner ?? '#' . $order->miner_id)
                    . ' → отвал ' . ($order->dump?->name_dump ?? '#' . $order->dump_id)
                    . ', зона ' . $zone->name_zone . ', порода ' . ($order->rock?->name_rock ?? '—') . ' (вручную)',
                context: [
                    'trip_id'   => $trip->id,
                    'driver_id' => $truck->driver_id,
                    'order_id'  => $order->id,
                    'rock'      => $order->rock?->name_rock,
                    'manual'    => true,
                ],
                entityLabel: 'Самосвал ' . ($truck->number ?: '#' . $truck->id),
                occurredAt: $trip->started_at,
            );

            event(new DriverRouteUpdated($truck, $order));

            // Уведомляем экскаваторщика о новом грузовике
            if ($order->miner_id) {
                event(new ExcavatorNotification(
                    $order->miner_id,
                    'truck_assigned',
                    [
                        'truck_id' => $truck->id,
                        'truck_number' => $truck->number,
                        'driver_name' => $truck->driver?->name,
                        'status' => 'to_miner',
                        'message' => "Самосвал {$truck->number} направляется к забою",
                    ]
                ));
            }

            $this->reset(['selectedTruckId', 'selectedMinerId', 'selectedOrderId', 'selectedZoneId']);
            $this->availableOrders = [];
            $this->availableZones = [];
            $this->loadData();

            $this->dispatch('notify', [
                'type' => 'success',
                'message' => "Маршрут назначен: {$truck->number} → {$order->miner?->name_miner} → {$zone->name_zone}",
            ]);

        } catch (\Exception $e) {
            $this->dispatch('notify', ['type' => 'error', 'message' => $e->getMessage()]);
        }
    }

    public function assignAllFree(): void
    {
        try {
            $count = $this->routeService->assignRoutesToAllFree();
            $this->loadData();
            $this->dispatch('notify', ['type' => 'success', 'message' => "Назначено маршрутов: {$count}"]);
        } catch (\Exception $e) {
            $this->dispatch('notify', ['type' => 'error', 'message' => $e->getMessage()]);
        }
    }

    /**
     * При изменении породы для загруженного грузовика
     */
    public function updatedLoadedTruckRockId(?int $value): void
    {
        if (!$value || !$this->selectedTruckId) {
            return;
        }

        $truck = Truck::with(['trips' => function ($q) {
            $q->whereNull('completed_at')->latest();
        }])->find($this->selectedTruckId);

        if (!$truck || !in_array($truck->status, $this->getLoadedTruckStatuses())) {
            return;
        }

        $trip = $truck->trips->first();
        if (!$trip) {
            return;
        }

        // Обновляем породу в рейсе
        $trip->update(['rock_id' => $value]);

        // Обновляем доступные зоны для новой породы - ищем на ВСЕХ отвалах
        $rock = \App\Models\Rock::find($value);

        if ($rock) {
            // Ищем зоны на всех отвалах
            $allZones = \App\Models\Zone::with(['dump', 'rocks'])
                ->where('delivery', true)
                ->whereRaw('volume < capacity')
                ->whereHas('rocks', function ($q) use ($rock) { $acceptable = \App\Services\RouteAssignmentService::getAcceptableRockNames($rock->name_rock); $q->whereIn('rocks.name_rock', $acceptable); })
                ->get();

            $this->availableZones = $allZones->map(fn($z) => [
                'id' => $z->id,
                'name' => $z->name_zone,
                'dump_name' => $z->dump?->name_dump,
                'volume' => $z->volume,
                'capacity' => $z->capacity,
                'fill' => round($z->volume / $z->capacity * 100),
            ])
            ->sortBy('fill')
            ->values()
            ->toArray();
        }

        // Сбрасываем выбранную зону
        $this->selectedZoneId = null;

        $this->dispatch('notify', [
            'type' => 'info',
            'message' => "Порода изменена на: {$rock?->name_rock}",
        ]);
    }

    /**
     * При выборе грузовика - автозаполнение для загруженных
     */
    public function updatedSelectedTruckId(?int $value): void
    {
        $this->selectedMinerId = null;
        $this->selectedOrderId = null;
        $this->selectedZoneId = null;
        $this->availableOrders = [];
        $this->availableZones = [];
        $this->loadedTruckRockId = null;

        if (!$value) {
            $this->selectedTruckIsLoaded = false;
            $this->frozenLoadedTruckInfo = null;
            return;
        }

        $truck = $this->trucks->firstWhere('id', $value);

        // Флаг «уже загружен» фиксируется В МОМЕНТ ВЫБОРА — из той же
        // коллекции trucks, что и автозаполнение ниже. Пока диспетчер
        // держит фокус на списках вкладки, флаг не меняется — структура
        // вкладки стабильна и открытый <select> не сносится морфом.
        $this->selectedTruckIsLoaded = $truck && in_array($truck->status, $this->getLoadedTruckStatuses());
        // Карточка фиксируется В МОМЕНТ ВЫБОРА вместе с флагом — иначе в
        // демо-смене живой расчёт на фоновых рендерах менял amber-блок
        // под морф (см. frozenLoadedTruckInfo выше).
        $this->frozenLoadedTruckInfo = $this->computeLoadedTruckInfo();

        // Если грузовик уже загружен - автозаполняем данные из текущего рейса
        if ($truck && in_array($truck->status, $this->getLoadedTruckStatuses())) {
            $trip = $truck->trips->first();

            if ($trip) {
                // Автозаполняем забой и маршрут из текущего рейса
                $this->selectedMinerId = $trip->miner_id;

                // Определяем породу: сначала из trip->rock, потом из miner->currentRock
                $rock = $trip->rock;
                if (!$rock && $trip->miner) {
                    $rock = $trip->miner->currentRock;
                }

                // Устанавливаем породу
                $this->loadedTruckRockId = $rock?->id;

                // Ищем зоны на ВСЕХ отвалах для данной породы
                if ($rock) {
                    $allZones = \App\Models\Zone::with(['dump', 'rocks'])
                        ->where('delivery', true)
                        ->whereRaw('volume < capacity')
                        ->whereHas('rocks', function ($q) use ($rock) { $acceptable = \App\Services\RouteAssignmentService::getAcceptableRockNames($rock->name_rock); $q->whereIn('rocks.name_rock', $acceptable); })
                        ->get();

                    $this->availableZones = $allZones->map(fn($z) => [
                        'id' => $z->id,
                        'name' => $z->name_zone,
                        'dump_name' => $z->dump?->name_dump,
                        'volume' => $z->volume,
                        'capacity' => $z->capacity,
                        'fill' => round($z->volume / $z->capacity * 100),
                    ])
                    ->sortBy('fill')
                    ->values()
                    ->toArray();
                }

                // Для загруженного грузовика маршрут уже определён
                if ($trip->mining_order_id) {
                    $this->selectedOrderId = $trip->mining_order_id;
                }
            }
        }
    }

    #[On('truck-status-changed')]
    public function onTruckStatusChanged(array $data): void
    {
        $this->refreshBackgroundData();
    }

    #[On('refresh-dispatcher-data')]
    public function onRefreshData(): void
    {
        $this->refreshBackgroundData();
    }

    /**
     * Фоновое обновление панели: wire:poll (страховка от недоступного
     * Reverb/очереди) и broadcasting-события (truck-status-changed,
     * refresh-dispatcher-data).
     *
     * Во время выбора самосвала на вкладке «Назначить» (assignSelectActive)
     * обновление ОТКЛАДЫВАЕТСЯ: re-render морфит <select> — браузер закрывает
     * открытый список и сбрасывает выбор, вручную выхватить грузовик
     * невозможно. В демо-смене статусы меняются каждые несколько секунд,
     * поэтому без этой защиты выбор срывался почти гарантированно.
     * После blur ближайший poll/событие догоняет данные.
     */
    protected function refreshBackgroundData(): void
    {
        if ($this->assignSelectActive) {
            return;
        }

        $this->loadData();
        $this->pruneAssignSelection();

        // Пересчёт замороженного флага «уже загружен» — только вне выбора
        // (после blur): самосвал мог загрузиться/выгрузиться, пока диспетчер
        // не взаимодействовал со списками.
        if ($this->selectedTruckId) {
            $this->selectedTruckIsLoaded = $this->isSelectedTruckLoaded();
            $this->frozenLoadedTruckInfo = $this->computeLoadedTruckInfo();
        }
    }

    /**
     * Выбранный самосвал стал недоступен для назначения (ушёл в поломку
     * или удалён) — сбрасываем выбор. Иначе <select> показывает «Выберите»,
     * а модель держит висячий selectedTruckId: кнопка «Назначить» активна,
     * но валидация отвергнет запрос только после отправки.
     */
    protected function pruneAssignSelection(): void
    {
        if (!$this->selectedTruckId) {
            return;
        }

        // free_trucks = все кроме поломки: загруженный (waiting_unloading/
        // transporting) самосвал остаётся в списке — работает сценарий
        // «только зона разгрузки». Выбор сбрасываем только на поломку/удаление.
        if (!$this->free_trucks->contains('id', $this->selectedTruckId)) {
            $this->reset(['selectedTruckId', 'selectedMinerId', 'selectedOrderId', 'selectedZoneId', 'loadedTruckRockId', 'selectedTruckIsLoaded', 'frozenLoadedTruckInfo']);
            $this->availableOrders = [];
            $this->availableZones = [];
        }
    }

    // =========================================
    // УПРАВЛЕНИЕ ВКЛАДКАМИ
    // =========================================

    public function setActiveTab(string $tab): void
    {
        $this->activeTab = $tab;

        // Обновляем данные при переключении на вкладку самосвалов
        if ($tab === 'trucksTab') {
            $this->loadData();
        }
    }

    /**
     * EVENT-DRIVEN: забой ОСТАНОВЛЕН.
     *
     * Что происходит:
     *   1. Деактивируем все MiningOrder этого забоя
     *   2. Самосвалы на маршрутах к этому забою → освобождаются
     *   3. Переназначаем свободные самосвалы (assignRoutesToAllFree)
     *   4. Если auto-режим → полная оптимизация (optimize)
     */
    protected function onMinerStopped(int $minerId): void
    {
        $miner = Miner::find($minerId);
        if (!$miner) return;

        Log::info('EVENT: забой остановлен — пересмотр маршрутов', [
            'miner_id'   => $minerId,
            'miner_name' => $miner->name_miner,
        ]);

        try {
            // 1. Деактивируем маршруты этого забоя
            $deactivated = MiningOrder::where('miner_id', $minerId)
                ->where('active', true)
                ->update(['active' => false]);

            Log::info('EVENT: деактивировано маршрутов', [
                'miner_id'    => $minerId,
                'deactivated' => $deactivated,
            ]);

            // 2. Освобождаем самосвалы, которые ехали к этому забою
            $trips = TruckTrip::whereNull('completed_at')
                ->where('miner_id', $minerId)
                ->get();

            foreach ($trips as $trip) {
                $trip->update([
                    'completed_at'  => now(),
                    'load_volume'   => 0,
                ]);
                $trip->truck->update(['status' => TruckStatus::Completed]);
            }

            // 3. Переназначаем свободные самосвалы
            app(RouteAssignmentService::class)->assignRoutesToAllFree();

            // 4. Если auto-режим → оптимизация
            if (SystemSetting::isManualMode() === false) {
                $optimizer = app(RouteOptimizerService::class);
                $optimizer->optimize();
            }

            // Уведомление диспетчеру
            $this->dispatch('notify', [
                'type' => 'info',
                'message' => "Маршруты забоя {$miner->name_miner} пересмотрены автоматически",
            ]);
        } catch (\Exception $e) {
            Log::error('EVENT: onMinerStopped failed', [
                'miner_id' => $minerId,
                'error'    => $e->getMessage(),
            ]);
        }
    }

    /**
     * EVENT-DRIVEN: забой ЗАПУЩЕН (вышел из ремонта/остановки).
     *
     * Что происходит:
     *   1. Создаём MiningOrder пары (забой → все отвалы, если их нет)
     *   2. Синхронизируем расстояния
     *   3. Если auto-режим → полная оптимизация (optimize)
     *   4. Переназначаем свободные самосвалы
     */
    protected function onMinerStarted(int $minerId): void
    {
        $miner = Miner::find($minerId);
        if (!$miner) return;

        Log::info('EVENT: забой запущен — создание пар + оптимизация', [
            'miner_id'   => $minerId,
            'miner_name' => $miner->name_miner,
        ]);

        try {
            // 1. Создаём пары (забой → все отвалы), если их ещё нет
            $dumps = Dump::all();
            $created = 0;
            foreach ($dumps as $dump) {
                $existing = MiningOrder::where('miner_id', $minerId)
                    ->where('dump_id', $dump->id)
                    ->exists();

                if (!$existing) {
                    // Берём расстояние из miner_dump_distances
                    $distance = \App\Models\MinerDumpDistance::where('miner_id', $minerId)
                        ->where('dump_id', $dump->id)
                        ->value('distance_km');

                    MiningOrder::create([
                        'miner_id'    => $minerId,
                        'dump_id'     => $dump->id,
                        'distance_km' => $distance,
                        'active'      => false, // станет active после optimize()
                        'weight'      => 100,
                    ]);
                    $created++;
                }
            }

            Log::info('EVENT: создано пар забой-отвал', [
                'miner_id'  => $minerId,
                'created'   => $created,
            ]);

            // 2. Если auto-режим → оптимизация
            if (SystemSetting::isManualMode() === false) {
                $optimizer = app(RouteOptimizerService::class);
                $optimizer->optimize();
            }

            // 3. Переназначаем свободные самосвалы
            app(RouteAssignmentService::class)->assignRoutesToAllFree();

            $this->dispatch('notify', [
                'type' => 'success',
                'message' => "Забой {$miner->name_miner} запущен. Маршруты пересмотрены" .
                    ($created > 0 ? " (создано пар: {$created})" : '') . ".",
            ]);
        } catch (\Exception $e) {
            Log::error('EVENT: onMinerStarted failed', [
                'miner_id' => $minerId,
                'error'    => $e->getMessage(),
            ]);
        }
    }

    /**
     * Ленивый рендер.
     *
     * ВНИМАНИЕ: диспетчер использует Alpine x-show для вкладок (все вкладки
     * в HTML одновременно). Поэтому передаём все данные.
     *
     * Getters — ЛЕНИВЫЕ: SQL только при обращении. Если вкладка скрыта
     * через x-show — её данные всё равно вычисляются (потому что HTML рендерится).
     *
     * TODO: перевести вкладки на @if($activeTab === 'xxx') + wire:click="setActiveTab"
     * (как у мастера) — тогда можно будет передавать только данные для активной вкладки.
     *
     * Даже так — это быстрее старого loadData():
     *   - loadData() делал 26 SQL ВСЕГДА (на каждый refresh)
     *   - Теперь getters кешируются Livewire + Cache::remember для rocks/dumps
     *   - Public свойства НЕ сериализуются (getters не в payload)
     */
    public function render()
    {
        $data = [
            'trucks'      => $this->trucks,
            'miners'      => $this->miners,
            'minerZoneReadiness' => $this->minerZoneReadiness,
            'dumps'       => $this->dumps,
            'zones'       => $this->zones,
            'rocks'       => $this->rocks,
            'orders'      => $this->orders,
            'bermZoneIds' => $this->bermZoneIds,
        ];

        // Вкладка «Заявки» — по образцу MasterPanel::render(): partial включается
        // через @if($activeTab === 'requestsTab'), поэтому геттеры WithRequests
        // (mashines/categories/users/allMashines/ordersCount) вычисляются ЛЕНИВО —
        // только когда вкладка активна, без SQL на остальных вкладках.
        if ($this->activeTab === 'requestsTab') {
            $data['mashines']    = $this->mashines;
            $data['categories']  = $this->categories;
            $data['users']       = $this->users;
            $data['allMashines'] = $this->allMashines;
            $data['ordersCount'] = $this->ordersCount;
        }

        return view('livewire.main-dispatcher-panel', $data);
    }
}