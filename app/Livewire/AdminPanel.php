<?php

namespace App\Livewire;

use Livewire\Component;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use App\Models\User;
use App\Models\TruckModel;
use App\Models\MinerStatus as MinerStatusModel;
use App\Domain\MinerStatus as MinerStatusFacade;
use App\Models\Truck;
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

    public function setTab(string $tab): void
    {
        $this->activeTab = $tab;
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
     * Деактивация/активация статуса.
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