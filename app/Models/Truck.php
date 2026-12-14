<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Log;
use App\Enums\Truck\TruckStatus;

class Truck extends Model
{
    protected $fillable = [
        'number', 'brand', 'load_capacity',
        'driver_id', 'status', 'current_load', 'last_free_at', 'fuel_level', 'truck_model_id',
        'route_version', 'route_ack_version',
        'before_breakdown', 'pause_started_at',  // Для сохранения состояния при поломке/задержке
        'mileage', 'mileage_since_fuel',  // Пробег
        'moto_minutes', 'moto_minutes_since_to', 'last_to_type',  // Мото-часы
        'mashine_id',  // карточка оборудования (заявки водителя прикрепляются к ней)
    ];

    protected $casts = [
        // Жестко приводим ID к числам, чтобы Livewire не превращал модель в массив
        'id' => 'integer',
        'driver_id' => 'integer',
        'truck_model_id' => 'integer',
        'load_capacity' => 'decimal:2',
        'current_load' => 'decimal:2',
        'fuel_level' => 'decimal:1',  // литры топлива
        'last_free_at' => 'datetime',
        'pause_started_at' => 'datetime',
        // Статус — нативный PHP enum (TruckStatus).
        // В БД хранится как string (одно из case-значений).
        // В PHP — как TruckStatus enum объект.
        'status' => TruckStatus::class,
    ];

    protected $appends = ['fuelLiters', 'fuelPercent', 'fuelCapacity', 'fuelConsumption', 'fullName'];

    // ==========================================================
    // STATUS CONSTANTS — DEPRECATED, use App\Enums\Truck\TruckStatus
    // ==========================================================
    // Оставлены для backwards-compatibility. Будут удалены после
    // полной миграции кода на PHP enum.
    //
    // ВАЖНО: после добавления cast 'status' => TruckStatus::class,
    // $this->status — это TruckStatus enum, не string.
    // Сравнение $this->status === self::STATUS_FREE (string) — ВСЕГДА FALSE.
    // Используйте: $this->status === TruckStatus::Free
    //              или $this->status?->is(TruckStatus::Free)
    //              или $this->status?->value === self::STATUS_FREE
    const STATUS_FREE              = 'free';
    const STATUS_TO_MINER          = 'to_miner';
    const STATUS_LOADING           = 'loading';
    const STATUS_TRANSPORTING      = 'transporting';
    const STATUS_UNLOADING         = 'unloading';
    const STATUS_BREAKDOWN         = 'breakdown';
    const STATUS_MAINTENANCE       = 'maintenance';
    const STATUS_FUELING           = 'fueling';
    const STATUS_WAITING_LOADING   = 'waiting_loading';
    const STATUS_WAITING_UNLOADING = 'waiting_unloading';
    const STATUS_DELAYED           = 'delayed';
    const STATUS_COMPLETED         = 'completed';

    public function truckModel()
    {
        return $this->belongsTo(TruckModel::class);
    }

    public function trips()
    {
        return $this->hasMany(TruckTrip::class, 'truck_id');
    }

    public function plannedTasks()
    {
        return $this->hasMany(TruckPlannedTask::class);
    }

    public function driver()
    {
        return $this->belongsTo(User::class, 'driver_id');
    }

    public function currentTrip()
    {
        return $this->hasOne(TruckTrip::class)
            ->whereNull('completed_at')
            ->latest();
    }

    /**
     * Текущая задача на обслуживании (в процессе)
     */
    public function currentServiceTask()
    {
        return $this->hasOne(TruckPlannedTask::class)
            ->whereNotNull('started_at')
            ->where('completed', false)
            ->latest();
    }

    /**
     * Текущее местоположение самосвала (для расчёта холостого пробега).
     */
    public function getCurrentLocationDumpId(): ?int
    {
        $currentTrip = $this->currentTrip;
        if ($currentTrip && $currentTrip->dump_id) {
            return $currentTrip->dump_id;
        }

        $lastCompletedTrip = $this->trips()
            ->whereNotNull('completed_at')
            ->latest('completed_at')
            ->first();

        if ($lastCompletedTrip?->dump_id) {
            return $lastCompletedTrip->dump_id;
        }

        return \App\Models\Dump::getServicePointId();
    }

    public function isInParking(): bool
    {
        return $this->getCurrentLocationDumpId() === null;
    }

    // Геттеры для топлива
    public function getFuelCapacityAttribute()
    {
        return $this->truckModel?->fuel_capacity ?? 500;
    }

    public function getFuelConsumptionAttribute()
    {
        return $this->truckModel?->fuel_consumption ?? 25;
    }

    public function getFuelLitersAttribute()
    {
        return round($this->fuel_level, 1);
    }

    public function getFuelPercentAttribute()
    {
        $capacity = $this->fuel_capacity;
        if ($capacity <= 0) {
            return 0;
        }
        return round(($this->fuel_level / $capacity) * 100, 1);
    }

    public function getMotoHoursUntilEmptyAttribute(): float
    {
        $consumption = $this->fuel_consumption;
        if ($consumption <= 0) {
            return 0;
        }
        return round($this->fuel_level / $consumption, 1);
    }

    public function getFullNameAttribute()
    {
        return ($this->truckModel?->full_name ?? 'Неизвестная модель') . ' #' . $this->number;
    }

    public function getMotoHoursAttribute(): float
    {
        return round($this->moto_minutes / 60, 1);
    }

    public function getMotoHoursSinceToAttribute(): float
    {
        return round($this->moto_minutes_since_to / 60, 1);
    }

    public function getMileageKmAttribute(): string
    {
        return number_format($this->mileage, 0, ',', ' ') . ' км';
    }

    public function getMotoHoursSinceLastTO(): float
    {
        return $this->moto_hours_since_to;
    }

    public function miningOrders(): HasMany
    {
        return $this->hasMany(MiningOrder::class);
    }

    public function restrictions()
    {
        return $this->hasMany(TruckRestriction::class);
    }

    public function currentOrder()
    {
        return $this->hasOne(MiningOrder::class, 'truck_id')->where('active', true);
    }

    // ==========================================================
    // SCOPES — используют enum values для whereIn
    // ==========================================================

    /**
     * Свободные самосвалы (free или completed — ожидают назначения).
     */
    public function scopeFree($query)
    {
        return $query->whereIn('status', [
            TruckStatus::Free->value,
            TruckStatus::Completed->value,
        ]);
    }

    /**
     * Доступные для назначения (free или в процессе погрузки).
     */
    public function scopeAvailable($query)
    {
        return $query->whereIn('status', [
            TruckStatus::Free->value,
            TruckStatus::Loading->value,
        ]);
    }

    /**
     * Самосвалы в активной работе.
     */
    public function scopeInProgress($query)
    {
        return $query->whereIn('status', [
            TruckStatus::Loading->value,
            TruckStatus::Transporting->value,
            TruckStatus::Unloading->value,
        ]);
    }

    /**
     * Активные самосвалы (через TruckStatus::activeCases()).
     */
    public function scopeActive($query)
    {
        return $query->whereIn('status', array_column(TruckStatus::activeCases(), 'value'));
    }

    /**
     * Самосвалы с проблемами (поломка, задержка).
     */
    public function scopeWithProblems($query)
    {
        return $query->whereIn('status', array_column(TruckStatus::problemCases(), 'value'));
    }

    // ==========================================================
    // МЕТОДЫ СОСТОЯНИЯ — используют enum
    // ==========================================================

    /**
     * Самосвал свободен (free или completed).
     */
    public function isFree(): bool
    {
        return $this->status === TruckStatus::Free
            || $this->status === TruckStatus::Completed;
    }

    /**
     * Самосвал сломан.
     */
    public function isBreakdown(): bool
    {
        return $this->status === TruckStatus::Breakdown;
    }

    /**
     * Самосвал в активной работе.
     */
    public function isWorking(): bool
    {
        return $this->status !== null && $this->status->isActive();
    }

    /**
     * Назначить драйвера.
     */
    public function assignDriver(User $driver): self
    {
        $this->driver_id = $driver->id;
        $this->save();
        return $this;
    }

    /**
     * Изменить статус самосвала.
     *
     * @param TruckStatus|string $status — принимает enum или string value (backwards-compat)
     */
    public function markAs(TruckStatus|string $status): self
    {
        // Конвертация string → enum (для backwards compatibility)
        $enumStatus = is_string($status) ? TruckStatus::from($status) : $status;
        $this->status = $enumStatus;

        if ($enumStatus === TruckStatus::Free) {
            $this->current_load = 0;
            $this->last_free_at = now();
        }

        $this->save();
        return $this;
    }

    /**
     * Получить название статуса на русском.
     */
    public function getStatusLabel(): string
    {
        return $this->status?->label() ?? '—';
    }

    /**
     * Получить CSS-класс для бейджа статуса.
     */
    public function getStatusClass(): string
    {
        // Возвращаем как раньше ('success', 'warning', etc.) — для совместимости со старым CSS.
        // TruckStatus::color() возвращает Tailwind классы — можно использовать в новом UI.
        return match ($this->status) {
            TruckStatus::Free               => 'secondary',
            TruckStatus::Completed          => 'success',
            TruckStatus::ToMiner            => 'info',
            TruckStatus::Loading            => 'warning',
            TruckStatus::Transporting       => 'primary',
            TruckStatus::Unloading          => 'secondary',
            TruckStatus::Breakdown          => 'danger',
            TruckStatus::Maintenance        => 'warning',
            TruckStatus::Fueling            => 'info',
            TruckStatus::WaitingLoading     => 'warning',
            TruckStatus::WaitingUnloading   => 'danger',
            TruckStatus::Delayed            => 'warning',
            TruckStatus::Service            => 'warning',
            default => 'secondary',
        };
    }

    /**
     * Все статусы с названиями (для UI dropdowns).
     *
     * @return array<string, string> — [value => label]
     */
    public static function getAllStatuses(): array
    {
        return array_combine(
            array_column(TruckStatus::cases(), 'value'),
            array_map(fn ($s) => $s->label(), TruckStatus::cases())
        );
    }

    // связь с таблицей mashines для заявок
    public function mashine()
    {
        return $this->belongsTo(\App\Models\Mashine::class);
    }
}
