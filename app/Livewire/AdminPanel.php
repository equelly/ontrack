<?php

namespace App\Livewire;

use Livewire\Component;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use App\Models\User;
use App\Models\TruckModel;
use App\Models\Truck;
use App\Models\Miner;
use App\Models\ServicePost;
use App\Models\Rock;
use App\Models\Set;
use App\Models\Category;
use App\Models\Order;
use App\Models\Dump;
use App\Models\SystemSetting;
use App\Models\MinerStatus as MinerStatusModel;
use App\Domain\MinerStatus as MinerStatusFacade;
use App\Models\RockFallbackChain as RockFallbackChainModel;
use App\Domain\RockFallbackChain as RockFallbackChainFacade;
use App\Models\QualityMetric as QualityMetricModel;
use App\Domain\QualityMetrics as QualityMetricsFacade;
use App\Support\Translit;
use Illuminate\Support\Facades\Hash;

#[Layout('components.layouts.app')]
#[Title('Администрирование')]

class AdminPanel extends Component
{
    public string $activeTab = 'users';

    // === Форма пользователя ===
    public ?int $editUserId = null;
    public string $newUserName = '';
    public string $newUserEmail = '';
    public string $newUserPassword = '';
    public string $newUserRole = 'operational';
    public string $newUserPosition = 'driver';
    public bool $showUserModal = false;

    // === Форма модели оборудования ===
    public ?int $editModelId = null;
    public string $newModelBrand = '';
    public string $newModelModel = '';
    public string $newModelFullName = '';
    public int $newModelFuelCapacity = 600;
    public float $newModelFuelConsumption = 40;
    public float $newModelLoadCapacity = 90;
    public bool $showModelModal = false;

    // === Форма статуса забоя (CRUD miner_statuses) ===
    public ?int $editStatusId = null;
    public string $statusLabel = '';
    public string $statusCategory = 'planned_delay';
    public string $statusBadgeColor = 'secondary';
    public bool $statusIsProblem = false;
    public int $statusSortOrder = 0;
    public bool $showStatusModal = false;

    // === Форма цепочки fallback пород (CRUD rock_fallback_chains) ===
    public ?int $editFallbackId = null;
    public string $fallbackPrimaryRock = '';
    public string $fallbackRocksInput = '';   // одна порода на строку, по убыванию приоритета
    public bool $showFallbackModal = false;

    // === Форма показателя качества (CRUD quality_metrics, per-rock) ===
    public ?int $editQualityMetricId = null;
    public ?int $qmRockId = null;          // выбранная порода для управления показателями
    public string $qmKey = '';             // машинный ключ: fe, s, fe_mag, au
    public string $qmLabel = '';           // подпись: «Железо общее»
    public string $qmDirection = 'maximize'; // maximize | minimize
    public string $qmUnit = '%';
    public ?string $qmDefaultTarget = '';     // подсказка для новой зоны
    public ?string $qmDefaultTolerance = '1'; // полуширина коридора
    // Per-component настройка K_q
    public ?string $qmWeight = '1';        // важность при свёртке (Fe=3, S=1)
    public ?string $qmSensitivity = '0.5'; // α — коэффициент усиления (0.1..1.0)
    public ?string $qmDeadZone = '0.3';    // мёртвая зона как доля коридора
    public bool $showQualityMetricModal = false;

    // === Доступные роли и позиции ===
    public array $roles = [
        'operational' => 'Эксплуатационный',
        'maintenance' => 'Обслуживание',
        'admin' => 'Администратор',
    ];

    public array $positions = [
        'admin' => 'Администратор',
        'master' => 'Мастер',
        'dispatcher' => 'Диспетчер',
        'driver' => 'Водитель',
        'excavator_operator' => 'Машинист экскаватора',
        'mechanic' => 'Механик',
        'electric' => 'Электрик',
        'maintenance_dispatcher' => 'Диспетчер ТО',
    ];

    // === Системные настройки (SystemSetting) ===
    public array $settings = [];

    public function setTab(string $tab): void
    {
        $this->activeTab = $tab;
    }

    /**
     * Загрузить текущие значения настроек в $settings (для формы).
     * Вызывается лениво из render() при активной вкладке «Настройки»,
     * чтобы не делать 14 запросов к system_settings на каждом открытии админки.
     */
    public function loadSettings(): void
    {
        $this->settings = [
            'miner_overload_threshold'       => SystemSetting::getMinerOverloadThreshold(),
            'zone_overload_threshold'        => SystemSetting::getZoneOverloadThreshold(),
            'fueling_posts_count'            => SystemSetting::getFuelingPostsCount(),
            'maintenance_posts_count'        => SystemSetting::getMaintenancePostsCount(),
            'tire_service_posts_count'       => SystemSetting::getTireServicePostsCount(),
            'to1_interval_hours'             => SystemSetting::getTO1Interval(),
            'to2_interval_hours'             => SystemSetting::getTO2Interval(),
            'empty_run_coefficient'          => SystemSetting::getEmptyRunCoefficient(),
            'service_to_buffer_hours'        => SystemSetting::getServiceToBufferHours(),
            'service_fueling_buffer_percent' => SystemSetting::getServiceFuelingBufferPercent(),
            'avg_distance_threshold'         => SystemSetting::getAvgDistanceThreshold(),
            'vertushka_volume_m3'             => SystemSetting::getVertushkaVolumeM3(),
            'truck_trip_volume_m3'            => SystemSetting::getTruckTripVolumeM3(),
            'default_rock_density'            => SystemSetting::getDefaultRockDensity(),
        ];
    }

    /**
     * Сохранить все настройки разом. Значения клампятся в сеттерах SystemSetting.
     */
    public function saveSettings(): void
    {
        $this->validate([
            'settings.miner_overload_threshold'       => 'required|integer|min:1',
            'settings.zone_overload_threshold'        => 'required|integer|min:1',
            'settings.fueling_posts_count'            => 'required|integer|min:0',
            'settings.maintenance_posts_count'        => 'required|integer|min:0',
            'settings.tire_service_posts_count'       => 'required|integer|min:0',
            'settings.to1_interval_hours'             => 'required|integer|min:1',
            'settings.to2_interval_hours'             => 'required|integer|min:1',
            'settings.empty_run_coefficient'          => 'required|numeric|min:0|max:5',
            'settings.service_to_buffer_hours'        => 'required|integer|min:0',
            'settings.service_fueling_buffer_percent' => 'required|integer|min:0|max:100',
            'settings.avg_distance_threshold'         => 'required|numeric|min:1|max:50',
            'settings.vertushka_volume_m3'             => 'required|numeric|min:10|max:5000',
            'settings.truck_trip_volume_m3'            => 'required|numeric|min:1|max:500',
            'settings.default_rock_density'            => 'required|numeric|min:0.5|max:8',
        ]);

        SystemSetting::setMinerOverloadThreshold((int) $this->settings['miner_overload_threshold']);
        SystemSetting::setZoneOverloadThreshold((int) $this->settings['zone_overload_threshold']);
        SystemSetting::setFuelingPostsCount((int) $this->settings['fueling_posts_count']);
        SystemSetting::setMaintenancePostsCount((int) $this->settings['maintenance_posts_count']);
        SystemSetting::setTireServicePostsCount((int) $this->settings['tire_service_posts_count']);
        SystemSetting::setTO1Interval((int) $this->settings['to1_interval_hours']);
        SystemSetting::setTO2Interval((int) $this->settings['to2_interval_hours']);
        SystemSetting::setEmptyRunCoefficient((float) $this->settings['empty_run_coefficient']);
        SystemSetting::setServiceToBufferHours((int) $this->settings['service_to_buffer_hours']);
        SystemSetting::setServiceFuelingBufferPercent((int) $this->settings['service_fueling_buffer_percent']);
        SystemSetting::setAvgDistanceThreshold((float) $this->settings['avg_distance_threshold']);
        SystemSetting::setVertushkaVolumeM3((float) $this->settings['vertushka_volume_m3']);
        SystemSetting::setTruckTripVolumeM3((float) $this->settings['truck_trip_volume_m3']);
        SystemSetting::setDefaultRockDensity((float) $this->settings['default_rock_density']);

        // Перезагружаем форму — чтобы показать значения, клёмпнутые сеттерами.
        $this->loadSettings();

        $this->dispatch('notify', ['type' => 'success', 'message' => 'Настройки сохранены']);
    }

    // ==========================================
    // CRUD СПРАВОЧНИКОВ (Породы, Категории, Сервисная точка отвалов)
    // ==========================================

    public string $newRockName = '';
    public string $newCategoryTitle = '';
    public string $newSetName = '';

    /**
     * Тип позиций комплектации, с которым работает раздел «Расходники»:
     * каталог экскаватора и автомобиля РАЗДЕЛЬНЫЕ. Переключается
     * вкладками в карточке раздела.
     */
    public string $newSetType = Set::TYPE_EXCAVATOR;

    // --- Породы ---

    public function addRock(): void
    {
        $this->validate(['newRockName' => 'required|string|max:100']);
        Rock::create(['name_rock' => $this->newRockName]);
        $this->reset('newRockName');
        $this->dispatch('notify', ['type' => 'success', 'message' => 'Порода добавлена']);
    }

    public function updateRock(int $id, string $value): void
    {
        $value = trim($value);
        if ($value === '') {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Название породы не может быть пустым']);
            return;
        }
        $rock = Rock::find($id);
        if ($rock) {
            $rock->update(['name_rock' => mb_substr($value, 0, 100)]);
            $this->dispatch('notify', ['type' => 'success', 'message' => 'Порода обновлена']);
        }
    }

    public function deleteRock(int $id): void
    {
        $rock = Rock::find($id);
        if (!$rock) {
            return;
        }
        try {
            $rock->delete();
            $this->dispatch('notify', ['type' => 'info', 'message' => 'Порода удалена']);
        } catch (\Throwable $e) {
            $this->dispatch('notify', ['type' => 'error',
                'message' => 'Нельзя удалить: порода привязана к зонам или ограничениям самосвалов']);
        }
    }

    // --- Цепочки fallback пород (rock_fallback_chains) ---

    public function openCreateFallbackModal(): void
    {
        $this->reset(['editFallbackId', 'fallbackPrimaryRock', 'fallbackRocksInput']);
        $this->showFallbackModal = true;
    }

    public function openEditFallbackModal(int $id): void
    {
        $row = RockFallbackChainModel::find($id);
        if (!$row) {
            return;
        }
        $this->editFallbackId = $id;
        $this->fallbackPrimaryRock = $row->primary_rock;
        $this->fallbackRocksInput = is_array($row->fallback_rocks) ? implode("\n", $row->fallback_rocks) : '';
        $this->showFallbackModal = true;
    }

    public function closeFallbackModal(): void
    {
        $this->showFallbackModal = false;
        $this->reset(['editFallbackId', 'fallbackPrimaryRock', 'fallbackRocksInput']);
    }

    public function saveRockFallbackChain(): void
    {
        $uniqueRule = $this->editFallbackId
            ? 'required|string|max:100|unique:rock_fallback_chains,primary_rock,' . $this->editFallbackId
            : 'required|string|max:100|unique:rock_fallback_chains,primary_rock';

        $this->validate([
            'fallbackPrimaryRock' => $uniqueRule,
            'fallbackRocksInput'  => 'required|string',
        ]);

        // Парсим цепочку: одна порода на строку, по убыванию приоритета.
        $chain = collect(preg_split('/\r\n|\r|\n/', $this->fallbackRocksInput))
            ->map(fn ($line) => trim($line))
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (empty($chain)) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Укажите хотя бы одну породу в цепочке']);
            return;
        }

        // Все породы цепочки должны существовать в таблице rocks.
        $existing = Rock::whereIn('name_rock', $chain)->pluck('name_rock')->all();
        $unknown = array_diff($chain, $existing);
        if (!empty($unknown)) {
            $this->dispatch('notify', ['type' => 'error',
                'message' => 'Неизвестные породы в цепочке: ' . implode(', ', $unknown)]);
            return;
        }

        // Первая порода цепочки должна совпадать с исходной (по определению цепочки).
        if ($chain[0] !== $this->fallbackPrimaryRock) {
            $this->dispatch('notify', ['type' => 'error',
                'message' => 'Первая порода цепочки должна совпадать с исходной породой («' . $this->fallbackPrimaryRock . '»)']);
            return;
        }

        $data = [
            'primary_rock'   => $this->fallbackPrimaryRock,
            'fallback_rocks' => $chain,
        ];

        if ($this->editFallbackId) {
            $row = RockFallbackChainModel::find($this->editFallbackId);
            if (!$row) {
                $this->dispatch('notify', ['type' => 'error', 'message' => 'Цепочка не найдена']);
                return;
            }
            $row->update($data);
            $this->dispatch('notify', ['type' => 'success', 'message' => 'Цепочка обновлена']);
        } else {
            $data['is_active'] = true;
            RockFallbackChainModel::create($data);
            $this->dispatch('notify', ['type' => 'success', 'message' => 'Цепочка добавлена']);
        }

        // Сбрасываем кеш фасада, чтобы новые значения сразу были видны в рантайме.
        RockFallbackChainFacade::forgetCache();
        $this->closeFallbackModal();
    }

    public function toggleRockFallbackChainActive(int $id): void
    {
        $row = RockFallbackChainModel::find($id);
        if (!$row) {
            return;
        }
        $wasActive = (bool) $row->is_active;
        $row->update(['is_active' => !$wasActive]);
        RockFallbackChainFacade::forgetCache();
        $this->dispatch('notify', [
            'type'    => $wasActive ? 'success' : 'info',
            'message' => $wasActive
                ? "Цепочка для «{$row->primary_rock}» скрыта"
                : "Цепочка для «{$row->primary_rock}» активирована",
        ]);
    }

    public function deleteRockFallbackChain(int $id): void
    {
        $row = RockFallbackChainModel::find($id);
        if (!$row) {
            return;
        }
        $rock = $row->primary_rock;
        $row->delete();
        RockFallbackChainFacade::forgetCache();
        $this->dispatch('notify', ['type' => 'info', 'message' => "Цепочка для «{$rock}» удалена"]);
    }

    // --- Показатели качества (quality_metrics, per-rock) ---

    /**
     * Выбор породы в селекторе → показываем её показатели.
     */
    public function selectQualityRock(int $rockId): void
    {
        $this->qmRockId = $rockId;
    }

    /**
     * Мастер-переключатель rocks.quality_controlled: вкл/выкл участия породы
     * в системе усреднения. При выключении K_q = 1 даже если строки метрик есть.
     */
    public function toggleRockQualityControlled(int $rockId): void
    {
        $rock = Rock::find($rockId);
        if (!$rock) {
            return;
        }
        $was = (bool) $rock->quality_controlled;
        $rock->update(['quality_controlled' => !$was]);
        QualityMetricsFacade::forgetCache();
        $this->dispatch('notify', [
            'type'    => $was ? 'info' : 'success',
            'message' => $was
                ? "Контроль качества выключен для породы «{$rock->name_rock}»"
                : "Контроль качества включён для породы «{$rock->name_rock}»",
        ]);
    }

    public function openCreateQualityMetricModal(): void
    {
        if (!$this->qmRockId) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Сначала выберите породу']);
            return;
        }
        $this->reset([
            'editQualityMetricId', 'qmKey', 'qmLabel', 'qmDirection', 'qmUnit',
            'qmDefaultTarget', 'qmDefaultTolerance', 'qmWeight', 'qmSensitivity', 'qmDeadZone',
        ]);
        $this->qmDirection = 'maximize';
        $this->qmUnit = '%';
        $this->qmDefaultTolerance = '1';
        $this->qmWeight = '1';
        $this->qmSensitivity = '0.5';
        $this->qmDeadZone = '0.3';
        $this->showQualityMetricModal = true;
    }

    public function openEditQualityMetricModal(int $id): void
    {
        $row = QualityMetricModel::find($id);
        if (!$row) {
            return;
        }
        $this->editQualityMetricId = $id;
        $this->qmRockId = $row->rock_id;       // фиксируем селектор на породе показателя
        $this->qmKey = $row->key;
        $this->qmLabel = $row->label;
        $this->qmDirection = $row->direction;
        $this->qmUnit = $row->unit;
        $this->qmDefaultTarget = $row->default_target !== null ? (string) $row->default_target : '';
        $this->qmDefaultTolerance = (string) $row->default_tolerance;
        $this->qmWeight = (string) $row->weight;
        $this->qmSensitivity = (string) $row->sensitivity;
        $this->qmDeadZone = (string) $row->dead_zone_pct;
        $this->showQualityMetricModal = true;
    }

    public function closeQualityMetricModal(): void
    {
        $this->showQualityMetricModal = false;
        $this->reset([
            'editQualityMetricId', 'qmKey', 'qmLabel', 'qmDirection', 'qmUnit',
            'qmDefaultTarget', 'qmDefaultTolerance', 'qmWeight', 'qmSensitivity', 'qmDeadZone',
        ]);
    }

    public function saveQualityMetric(): void
    {
        if (!$this->qmRockId) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Выберите породу']);
            return;
        }

        // Уникальность по паре (rock_id, key) — у каждой породы свой fe/s.
        $ignore = $this->editQualityMetricId ?: 'NULL';
        $keyRule = 'required|string|max:40|regex:/^[a-z][a-z0-9_]*$/'
            . '|unique:quality_metrics,key,' . $ignore . ',id,rock_id,' . $this->qmRockId;

        $this->validate([
            'qmKey'              => $keyRule,
            'qmLabel'            => 'required|string|max:80',
            'qmDirection'        => 'required|in:maximize,minimize',
            'qmUnit'             => 'required|string|max:12',
            'qmDefaultTarget'    => 'nullable|numeric|min:0',
            'qmDefaultTolerance' => 'nullable|numeric|min:0',
            'qmWeight'           => 'nullable|numeric|min:0|max:100',
            'qmSensitivity'      => 'nullable|numeric|min:0.01|max:2',
            'qmDeadZone'         => 'nullable|numeric|min:0|max:1',
        ]);

        $data = [
            'rock_id'           => $this->qmRockId,
            'key'               => $this->qmKey,
            'label'             => $this->qmLabel,
            'direction'         => $this->qmDirection,
            'unit'              => $this->qmUnit,
            'default_target'    => $this->qmDefaultTarget !== '' ? (float) $this->qmDefaultTarget : null,
            'default_tolerance' => $this->qmDefaultTolerance !== '' ? (float) $this->qmDefaultTolerance : 1.0,
            'weight'            => $this->qmWeight !== '' ? (float) $this->qmWeight : 1.0,
            'sensitivity'       => $this->qmSensitivity !== '' ? (float) $this->qmSensitivity : 0.5,
            'dead_zone_pct'     => $this->qmDeadZone !== '' ? (float) $this->qmDeadZone : 0.3,
        ];

        if ($this->editQualityMetricId) {
            $row = QualityMetricModel::find($this->editQualityMetricId);
            if (!$row) {
                $this->dispatch('notify', ['type' => 'error', 'message' => 'Показатель не найден']);
                return;
            }
            $row->update($data);
            $this->dispatch('notify', ['type' => 'success', 'message' => 'Показатель обновлён']);
        } else {
            $data['is_active'] = true;
            $data['sort_order'] = (int) QualityMetricModel::max('sort_order') + 1;
            QualityMetricModel::create($data);
            $this->dispatch('notify', ['type' => 'success', 'message' => 'Показатель добавлен']);
        }

        QualityMetricsFacade::forgetCache();
        $this->closeQualityMetricModal();
    }

    public function toggleQualityMetricActive(int $id): void
    {
        $row = QualityMetricModel::find($id);
        if (!$row) {
            return;
        }
        $wasActive = (bool) $row->is_active;
        $row->update(['is_active' => !$wasActive]);
        QualityMetricsFacade::forgetCache();
        $this->dispatch('notify', [
            'type'    => $wasActive ? 'success' : 'info',
            'message' => $wasActive
                ? "Показатель «{$row->label}» скрыт"
                : "Показатель «{$row->label}» активирован",
        ]);
    }

    public function deleteQualityMetric(int $id): void
    {
        $row = QualityMetricModel::find($id);
        if (!$row) {
            return;
        }
        $label = $row->label;
        $row->delete();
        QualityMetricsFacade::forgetCache();
        $this->dispatch('notify', ['type' => 'info', 'message' => "Показатель «{$label}» удалён"]);
    }

    // --- Категории заявок ---

    public function addCategory(): void
    {
        $this->validate(['newCategoryTitle' => 'required|string|max:100']);
        Category::create(['title' => $this->newCategoryTitle]);
        $this->reset('newCategoryTitle');
        $this->dispatch('notify', ['type' => 'success', 'message' => 'Категория добавлена']);
    }

    public function updateCategory(int $id, string $value): void
    {
        $value = trim($value);
        if ($value === '') {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Название категории не может быть пустым']);
            return;
        }
        $cat = Category::find($id);
        if ($cat) {
            // Системные категории («текущие»/«выполненные»/«отклонено») —
            // часть жизненного цикла заявок: rename разорвал бы связку
            // статус ↔ категория (Order::categoryTitleForStatus).
            if (in_array($cat->title, Order::workingTitles(), true)) {
                $this->dispatch('notify', ['type' => 'error', 'message' => '«' . $cat->title . '» — системная категория жизненного цикла заявок, переименование запрещено']);
                return;
            }
            $cat->update(['title' => mb_substr($value, 0, 100)]);
            $this->dispatch('notify', ['type' => 'success', 'message' => 'Категория обновлена']);
        }
    }

    public function deleteCategory(int $id): void
    {
        $cat = Category::find($id);
        if (!$cat) {
            return;
        }
        // Системные категории удалять нельзя, даже пока в них нет заявок:
        // жизненный цикл заявок синхронизирует их по названию
        // (Order::syncWorkingCategory) — после удаления «текущих» первая
        // же заявка создала бы новую категорию на случайной позиции.
        if (in_array($cat->title, Order::workingTitles(), true)) {
            $this->dispatch('notify', ['type' => 'error', 'message' => '«' . $cat->title . '» — системная категория жизненного цикла заявок, удаление запрещено']);
            return;
        }
        if ($cat->orders()->exists()) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Нельзя удалить: есть заявки этой категории']);
            return;
        }
        $cat->delete();
        $this->dispatch('notify', ['type' => 'info', 'message' => 'Категория удалена']);
    }

    // --- Расходники / комплектация (CRUD sets) ---
    // У экскаваторов и автомобилей каталоги позиций РАЗДЕЛЬНЫЕ: каждый
    // расходник принадлежит одному типу (set.type), раздел показывает
    // позиции только активного типа (newSetType).

    public function setSetType(string $type): void
    {
        $this->newSetType = in_array($type, [Set::TYPE_EXCAVATOR, Set::TYPE_AUTOMOBILE], true)
            ? $type
            : Set::TYPE_EXCAVATOR;
        $this->reset('newSetName');
    }

    public function addSet(): void
    {
        $this->validate(['newSetName' => 'required|string|max:100']);
        $name = trim($this->newSetName);
        // Уникальность по имени ВНУТРИ типа (первый уникальный ключ —
        // имя+тип): одна и та же деталь может значиться и в комплектации
        // экскаватора, и в комплектации автомобиля.
        $set = Set::firstOrCreate(
            ['name' => $name, 'type' => $this->newSetType],
        );
        $this->reset('newSetName');
        $this->dispatch('notify', $set->wasRecentlyCreated
            ? ['type' => 'success', 'message' => 'Расходник добавлен (' . (Set::TYPE_LABELS[$this->newSetType] ?? '') . ')']
            : ['type' => 'info', 'message' => 'Такой расходник уже существует в этом списке']);
    }

    public function updateSet(int $id, string $value): void
    {
        $value = trim($value);
        if ($value === '') {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Название расходника не может быть пустым']);
            return;
        }
        $set = Set::find($id);
        if ($set) {
            $set->update(['name' => mb_substr($value, 0, 100)]);
            $this->dispatch('notify', ['type' => 'success', 'message' => 'Расходник обновлён']);
        }
    }

    public function deleteSet(int $id): void
    {
        $set = Set::find($id);
        if (!$set) {
            return;
        }
        // Не удаляем, если расходник привязан к оборудованию (mashine_sets) или пользователю (set_users).
        if ($set->mashines()->exists() || $set->users()->exists()) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Нельзя удалить: расходник привязан к оборудованию или пользователю']);
            return;
        }
        $set->delete();
        $this->dispatch('notify', ['type' => 'info', 'message' => 'Расходник удалён']);
    }

    // --- Сервисная точка (отвалы) ---
    // Перенесена из мастер-панели: назначение/снятие сервисной точки —
    // это конфигурация карьера, а не оперативная задача мастера.

    public function toggleDumpServicePoint(int $id): void
    {
        $dump = Dump::find($id);
        if (!$dump) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Отвал не найден']);
            return;
        }

        if ($dump->is_service_point) {
            $dump->is_service_point = false;
            $dump->save();
            \Illuminate\Support\Facades\Cache::forget('dump.service_point_id');
            $this->dispatch('notify', ['type' => 'info', 'message' => "«{$dump->name_dump}» больше не сервисная точка"]);
        } else {
            // markAsServicePoint() снимает флаг с остальных отвалов и сбрасывает кэш.
            $dump->markAsServicePoint();
            $this->dispatch('notify', ['type' => 'success',
                'message' => "«{$dump->name_dump}» — теперь сервисная точка. Стартовая для самосвалов без истории рейсов."]);
        }

        // Сбрасываем кэш мастер-панели, чтобы изменение отразилось и там.
        \Illuminate\Support\Facades\Cache::forget('master_panel.dumps');
    }

    // ==========================================
    // CRUD ПОЛЬЗОВАТЕЛЕЙ
    // ==========================================

    public function openCreateUserModal(): void
    {
        $this->reset(['editUserId', 'newUserName', 'newUserEmail', 'newUserPassword', 'newUserRole', 'newUserPosition']);
        $this->showUserModal = true;
    }

    public function openEditUserModal(int $userId): void
    {
        $user = User::find($userId);
        if (!$user) return;

        $this->editUserId = $userId;
        $this->newUserName = $user->name;
        $this->newUserEmail = $user->email;
        $this->newUserPassword = ''; // не показываем текущий пароль
        $this->newUserRole = $user->role;
        $this->newUserPosition = $user->position;
        $this->showUserModal = true;
    }

    public function closeUserModal(): void
    {
        $this->showUserModal = false;
        $this->reset(['editUserId', 'newUserName', 'newUserEmail', 'newUserPassword', 'newUserRole', 'newUserPosition']);
    }

    public function saveUser(): void
    {
        $this->validate([
            'newUserName' => 'required|string|max:255',
            'newUserEmail' => 'required|email|max:255',
            'newUserPassword' => $this->editUserId ? 'nullable|string|min:6' : 'required|string|min:6',
            'newUserRole' => 'required|in:operational,maintenance,admin',
            'newUserPosition' => 'required|string',
        ]);

        $data = [
            'name' => $this->newUserName,
            'email' => $this->newUserEmail,
            'role' => $this->newUserRole,
            'position' => $this->newUserPosition,
        ];

        if ($this->newUserPassword) {
            $data['password'] = Hash::make($this->newUserPassword);
        }

        if ($this->editUserId) {
            // Проверка уникальности email (исключая текущего)
            $exists = User::where('email', $this->newUserEmail)
                ->where('id', '!=', $this->editUserId)
                ->exists();
            if ($exists) {
                $this->dispatch('notify', ['type' => 'error', 'message' => 'Email уже занят']);
                return;
            }

            User::find($this->editUserId)->update($data);
            $this->dispatch('notify', ['type' => 'success', 'message' => 'Пользователь обновлён']);
        } else {
            // Проверка уникальности email
            if (User::where('email', $this->newUserEmail)->exists()) {
                $this->dispatch('notify', ['type' => 'error', 'message' => 'Email уже занят']);
                return;
            }

            User::create($data);
            $this->dispatch('notify', ['type' => 'success', 'message' => 'Пользователь создан']);
        }

        $this->closeUserModal();
    }

    public function deleteUser(int $userId): void
    {
        if ($userId === auth()->id()) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Нельзя удалить себя']);
            return;
        }

        $user = User::find($userId);
        if ($user) {
            $user->delete();
            $this->dispatch('notify', ['type' => 'info', 'message' => 'Пользователь удалён']);
        }
    }

    // ==========================================
    // CRUD МОДЕЛЕЙ ОБОРУДОВАНИЯ
    // ==========================================

    public function openCreateModelModal(): void
    {
        $this->reset(['editModelId', 'newModelBrand', 'newModelModel', 'newModelFullName',
            'newModelFuelCapacity', 'newModelFuelConsumption', 'newModelLoadCapacity']);
        $this->showModelModal = true;
    }

    public function openEditModelModal(int $modelId): void
    {
        $model = TruckModel::find($modelId);
        if (!$model) return;

        $this->editModelId = $modelId;
        $this->newModelBrand = $model->brand;
        $this->newModelModel = $model->model;
        $this->newModelFullName = $model->full_name ?? '';
        $this->newModelFuelCapacity = $model->fuel_capacity ?? 600;
        $this->newModelFuelConsumption = $model->fuel_consumption ?? 40;
        $this->newModelLoadCapacity = $model->load_capacity ?? 90;
        $this->showModelModal = true;
    }

    public function closeModelModal(): void
    {
        $this->showModelModal = false;
        $this->reset(['editModelId', 'newModelBrand', 'newModelModel', 'newModelFullName',
            'newModelFuelCapacity', 'newModelFuelConsumption', 'newModelLoadCapacity']);
    }

    public function saveModel(): void
    {
        $this->validate([
            'newModelBrand' => 'required|string|max:100',
            'newModelModel' => 'required|string|max:100',
            'newModelFullName' => 'required|string|max:200',
            'newModelFuelCapacity' => 'required|integer|min:1',
            'newModelFuelConsumption' => 'required|numeric|min:0.1',
            'newModelLoadCapacity' => 'required|numeric|min:1',
        ]);

        $data = [
            'brand' => $this->newModelBrand,
            'model' => $this->newModelModel,
            'full_name' => $this->newModelFullName,
            'fuel_capacity' => $this->newModelFuelCapacity,
            'fuel_consumption' => $this->newModelFuelConsumption,
            'load_capacity' => $this->newModelLoadCapacity,
        ];

        if ($this->editModelId) {
            TruckModel::find($this->editModelId)->update($data);
            $this->dispatch('notify', ['type' => 'success', 'message' => 'Модель обновлена']);
        } else {
            TruckModel::create($data);
            $this->dispatch('notify', ['type' => 'success', 'message' => 'Модель создана']);
        }

        $this->closeModelModal();
    }

    public function deleteModel(int $modelId): void
    {
        // Проверка — есть ли самосвалы этой модели
        $truckCount = Truck::where('truck_model_id', $modelId)->count();
        if ($truckCount > 0) {
            $this->dispatch('notify', ['type' => 'error', 'message' => "Нельзя удалить: привязано {$truckCount} самосвалов"]);
            return;
        }

        $model = TruckModel::find($modelId);
        if ($model) {
            $model->delete();
            $this->dispatch('notify', ['type' => 'info', 'message' => 'Модель удалена']);
        }
    }

    // ==========================================
    // CRUD СТАТУСОВ ЗАБОЯ (miner_statuses)
    // ==========================================

    public function openCreateStatusModal(): void
    {
        $this->reset(['editStatusId', 'statusLabel', 'statusCategory',
            'statusBadgeColor', 'statusIsProblem', 'statusSortOrder']);
        $this->statusCategory = 'planned_delay';
        $this->statusBadgeColor = 'secondary';
        $this->statusSortOrder = (int) MinerStatusModel::max('sort_order') + 1;
        $this->showStatusModal = true;
    }

    public function openEditStatusModal(int $id): void
    {
        $row = MinerStatusModel::find($id);
        if (!$row) {
            return;
        }

        $this->editStatusId = $id;
        $this->statusLabel = $row->label;
        $this->statusCategory = $row->category;
        $this->statusBadgeColor = $row->badge_color;
        $this->statusIsProblem = (bool) $row->is_problem;
        $this->statusSortOrder = (int) $row->sort_order;
        $this->showStatusModal = true;
    }

    public function closeStatusModal(): void
    {
        $this->showStatusModal = false;
        $this->reset(['editStatusId', 'statusLabel', 'statusCategory',
            'statusBadgeColor', 'statusIsProblem', 'statusSortOrder']);
    }

    public function saveMinerStatus(): void
    {
        $rules = [
            'statusLabel'      => 'required|string|max:100',
            'statusCategory'   => 'required|in:active,breakdown,planned_delay',
            'statusBadgeColor' => 'required|in:success,danger,warning,info,primary,secondary',
            'statusIsProblem'  => 'boolean',
            'statusSortOrder'  => 'integer|min:0',
        ];

        // Название статуса уникально: на нём генерируется машинный code,
        // дублей быть не должно. На редактировании исключаем текущую строку.
        $rules['statusLabel'] .= $this->editStatusId
            ? '|unique:miner_statuses,label,' . $this->editStatusId
            : '|unique:miner_statuses,label';

        // Машинный code админ не вводит — он генерируется из названия транслитом
        // (App\Support\Translit) при создании. При редактировании code не меняется
        // (на нём FK miners.status и история пауз).
        $this->validate($rules, [
            'statusLabel.unique' => 'Статус с таким названием уже существует.',
        ]);

        // Новые статусы — только плановая остановка. Категории «В работе» и «Поломка»
        // системные: их поведение (назначение самосвалов, жёсткое перенаправление,
        // предупреждение в экскаваторной панели) завязано на конкретные коды.
        if (!$this->editStatusId && $this->statusCategory !== 'planned_delay') {
            $this->dispatch('notify', ['type' => 'error',
                'message' => 'Новые статусы можно создавать только категории «Плановая остановка». «В работе» и «Поломка» — системные.']);
            return;
        }

        $data = [
            'label'         => $this->statusLabel,
            'badge_color'   => $this->statusBadgeColor,
            'is_problem'    => $this->statusIsProblem,
            'sort_order'    => $this->statusSortOrder,
        ];

        if ($this->editStatusId) {
            $row = MinerStatusModel::find($this->editStatusId);
            if (!$row) {
                $this->dispatch('notify', ['type' => 'error', 'message' => 'Статус не найден']);
                return;
            }
            // Категорию и code не меняем. is_assignable пересчитываем по текущей категории.
            $data['is_assignable'] = ($row->category === MinerStatusModel::CATEGORY_ACTIVE);
            $row->update($data);
            $this->dispatch('notify', ['type' => 'success', 'message' => 'Статус обновлён']);
        } else {
            // Генерируем машинный code из названия транслитом. Название уже
            // проверено на уникальность, но редкая коллизия транслита (два разных
            // названия дают одинаковый slug) возможна — ловим её отдельно.
            $code = Translit::code($this->statusLabel);
            if (MinerStatusModel::where('code', $code)->exists()) {
                $this->dispatch('notify', ['type' => 'error',
                    'message' => 'Не удалось создать статус: сгенерированный код «' . $code . '» уже занят. Измените название.']);
                return;
            }
            $data['code'] = $code;
            $data['category'] = $this->statusCategory; // 'planned_delay'
            $data['is_assignable'] = false;            // не active → нельзя назначать
            $data['is_active'] = true;
            $data['is_system'] = false;
            MinerStatusModel::create($data);
            $this->dispatch('notify', ['type' => 'success', 'message' => 'Статус добавлен']);
        }

        // Сбрасываем кеш фасада, чтобы новые значения сразу были видны в UI.
        MinerStatusFacade::forgetCache();
        $this->closeStatusModal();
    }

    /**
     * Деактивация/активация статуса (вариант А1).
     * Деактивированный статус остаётся в истории пауз, но недоступен для выбора
     * при смене статуса забоя. Системные статусы (active, breakdown) деактивировать нельзя.
     */
    public function toggleMinerStatusActive(int $id): void
    {
        $row = MinerStatusModel::find($id);
        if (!$row) {
            return;
        }

        if ($row->is_system && $row->is_active) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Системный статус нельзя деактивировать']);
            return;
        }

        $wasActive = (bool) $row->is_active;
        $row->update(['is_active' => !$wasActive]);
        MinerStatusFacade::forgetCache();

        $this->dispatch('notify', [
            'type' => $wasActive ? 'success' : 'info',
            'message' => $wasActive
                ? "Статус «{$row->label}» деактивирован"
                : "Статус «{$row->label}» активирован",
        ]);
    }

    public function render()
    {
        $data = [];

        switch ($this->activeTab) {
            case 'users':
                $data['users'] = User::orderBy('name')->get();
                break;
            case 'models':
                $data['truckModels'] = TruckModel::orderBy('brand')->orderBy('model')->get();
                break;
            case 'settings':
                // Значения грузятся в mount(); на случай смены вкладки без mount — подтянем.
                if (empty($this->settings)) {
                    $this->loadSettings();
                }
                break;
            case 'references':
                // Обзор справочников: сводные счётчики + таблицы каталогов.
                $data['rocks'] = Rock::orderBy('name_rock')->limit(50)->get();
                $data['categories'] = Category::orderBy('title')->limit(50)->get();
                $data['sets'] = Set::ofType($this->newSetType)->orderBy('name')->limit(50)->get();
                $data['dumps'] = Dump::orderBy('name_dump')->limit(50)->get();
                // Цепочки fallback пород — полный CRUD (как статусы забоя).
                // Устойчиво: если таблицы ещё нет — показываем дефолты + баннер «выполните migrate».
                try {
                    $data['rockFallbackChains'] = RockFallbackChainModel::orderBy('primary_rock')->orderBy('id')->get();
                    $data['rockFallbackChainsReady'] = true;
                } catch (\Throwable $e) {
                    $data['rockFallbackChains'] = RockFallbackChainModel::defaultRows();
                    $data['rockFallbackChainsReady'] = false;
                }
                // Показатели качества — per-rock: выбираем породу → её показатели.
                $data['qualityControlRocks'] = Rock::orderBy('name_rock')->get();
                $data['selectedQualityRock'] = $this->qmRockId ? Rock::find($this->qmRockId) : null;
                try {
                    if ($this->qmRockId) {
                        $data['qualityMetrics'] = QualityMetricModel::where('rock_id', $this->qmRockId)
                            ->orderBy('sort_order')->orderBy('id')->get();
                    } else {
                        $data['qualityMetrics'] = collect();
                    }
                    $data['qualityMetricsReady'] = true;
                } catch (\Throwable $e) {
                    $data['qualityMetrics'] = collect();
                    $data['qualityMetricsReady'] = false;
                }
                $data['refCounts'] = [
                    'rocks'        => Rock::count(),
                    'categories'   => Category::count(),
                    'sets'         => Set::count(),
                    'dumps'        => Dump::count(),
                    'truckModels'  => TruckModel::count(),
                    'miners'       => Miner::count(),
                    'trucks'       => Truck::count(),
                    'servicePosts' => ServicePost::count(),
                ];
                break;
            case 'statuses':
                // Главный справочник — статусы забоя (полный CRUD).
                // Устойчиво: если таблицы ещё нет (миграция не выполнена),
                // показываем дефолты + баннер «выполните migrate».
                try {
                    $data['minerStatuses'] = MinerStatusModel::orderBy('sort_order')
                        ->withCount('miners')->get();
                    $data['minerStatusesReady'] = true;
                } catch (\Throwable $e) {
                    $data['minerStatuses'] = MinerStatusModel::defaultRows();
                    $data['minerStatusesReady'] = false;
                }
                $data['statusCategories'] = MinerStatusModel::CATEGORIES;
                $data['badgeColors'] = MinerStatusModel::BADGE_COLORS;
                break;
        }

        return view('livewire.admin-panel', $data);
    }
}