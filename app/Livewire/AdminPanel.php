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
use App\Models\Category;
use App\Models\Dump;
use App\Models\SystemSetting;
use App\Models\MinerStatus as MinerStatusModel;
use App\Domain\MinerStatus as MinerStatusFacade;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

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
    public string $statusCode = '';
    public string $statusLabel = '';
    public string $statusCategory = 'planned_delay';
    public string $statusBadgeColor = 'secondary';
    public string $statusTailwindBg = 'bg-slate-500';
    public string $statusIcon = '';
    public bool $statusIsProblem = false;
    public int $statusSortOrder = 0;
    public bool $showStatusModal = false;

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
            'route_activation_mode'          => SystemSetting::getRouteActivationMode(),
            'rounds_count'                   => SystemSetting::getRoundsCount(),
            'zone_sharing_threshold'         => SystemSetting::getZoneSharingThreshold(),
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
        ];
    }

    /**
     * Сохранить все настройки разом. Значения клампятся в сеттерах SystemSetting.
     */
    public function saveSettings(): void
    {
        $this->validate([
            'settings.route_activation_mode'          => 'required|in:auto,manual',
            'settings.rounds_count'                   => 'required|integer|min:1|max:5',
            'settings.zone_sharing_threshold'         => 'required|integer|min:0|max:100',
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
        ]);

        SystemSetting::setRouteActivationMode($this->settings['route_activation_mode']);
        SystemSetting::setRoundsCount((int) $this->settings['rounds_count']);
        SystemSetting::setZoneSharingThreshold((int) $this->settings['zone_sharing_threshold']);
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

        // Перезагружаем форму — чтобы показать значения, клёмпнутые сеттерами
        // (например, rounds_count=99 сохранится как 5, и поле отобразит 5).
        $this->loadSettings();

        $this->dispatch('notify', ['type' => 'success', 'message' => 'Настройки сохранены']);
    }

    // ==========================================
    // CRUD СПРАВОЧНИКОВ (Породы, Категории, Сервисная точка отвалов)
    // ==========================================

    public string $newRockName = '';
    public string $newCategoryTitle = '';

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
        if ($cat->orders()->exists()) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Нельзя удалить: есть заявки этой категории']);
            return;
        }
        $cat->delete();
        $this->dispatch('notify', ['type' => 'info', 'message' => 'Категория удалена']);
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
        $this->reset(['editStatusId', 'statusCode', 'statusLabel', 'statusCategory',
            'statusBadgeColor', 'statusTailwindBg', 'statusIcon', 'statusIsProblem', 'statusSortOrder']);
        $this->statusCategory = 'planned_delay';
        $this->statusBadgeColor = 'secondary';
        $this->statusTailwindBg = 'bg-slate-500';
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
        $this->statusCode = $row->code;
        $this->statusLabel = $row->label;
        $this->statusCategory = $row->category;
        $this->statusBadgeColor = $row->badge_color;
        $this->statusTailwindBg = $row->tailwind_bg;
        $this->statusIcon = $row->icon ?? '';
        $this->statusIsProblem = (bool) $row->is_problem;
        $this->statusSortOrder = (int) $row->sort_order;
        $this->showStatusModal = true;
    }

    public function closeStatusModal(): void
    {
        $this->showStatusModal = false;
        $this->reset(['editStatusId', 'statusCode', 'statusLabel', 'statusCategory',
            'statusBadgeColor', 'statusTailwindBg', 'statusIcon', 'statusIsProblem', 'statusSortOrder']);
    }

    public function saveMinerStatus(): void
    {
        $rules = [
            'statusLabel'      => 'required|string|max:100',
            'statusCategory'   => 'required|in:active,breakdown,planned_delay',
            'statusBadgeColor' => 'required|in:success,danger,warning,info,primary,secondary',
            'statusIcon'       => 'nullable|string|max:60',
            'statusIsProblem'  => 'boolean',
            'statusSortOrder'  => 'integer|min:0',
        ];

        if ($this->editStatusId) {
            // На редактировании code не меняем (на него завязан FK и история пауз).
            $rules['statusCode'] = 'required|string|max:50';
        } else {
            $rules['statusCode'] = 'required|string|max:50|regex:/^[a-z][a-z0-9_]*$/|unique:miner_statuses,code';
        }

        $this->validate($rules);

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
            'tailwind_bg'   => MinerStatusModel::BADGE_COLORS[$this->statusBadgeColor] ?? 'bg-slate-500',
            'icon'          => $this->statusIcon ?: null,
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
            $data['code'] = $this->statusCode;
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
                $data['dumps'] = Dump::orderBy('name_dump')->limit(50)->get();
                $data['refCounts'] = [
                    'rocks'        => Rock::count(),
                    'categories'   => Category::count(),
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

                // Остальные reference-таблицы — пока read-only (фаза 2).
                // Грузим только существующие, чтобы вкладка не падала на
                // ещё не созданных таблицах.
                $tables = ['truck_statuses', 'mining_order_statuses', 'truck_planned_task_types',
                    'dispatch_override_types', 'trip_pause_types', 'service_post_types', 'berm_request_statuses'];
                $data['statusTables'] = [];
                foreach ($tables as $table) {
                    if (Schema::hasTable($table)) {
                        $rows = \Illuminate\Support\Facades\DB::table($table)->orderBy('sort_order')->get();
                        $data['statusTables'][$table] = ['rows' => $rows, 'count' => $rows->count(), 'exists' => true];
                    } else {
                        $data['statusTables'][$table] = ['rows' => [], 'count' => 0, 'exists' => false];
                    }
                }
                break;
        }

        return view('livewire.admin-panel', $data);
    }
}