<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Enums\Dispatch\DispatchOverrideType;

class DispatchOverride extends Model
{
    protected $fillable = [
        'truck_id',
        'mining_order_id',
        'type',
        'active',
        'used_at',
        'created_by'
    ];

    protected $casts = [
        // Тип переопределения — нативный PHP enum (DispatchOverrideType).
        // В БД хранится как string ('hard' или 'one_time').
        // В PHP — как DispatchOverrideType enum объект.
        // Сравнение $this->type === 'hard' (string) — ВСЕГДА FALSE.
        // Используйте: $this->type === DispatchOverrideType::Hard
        //              или $this->type?->isPersistent()
        'type' => DispatchOverrideType::class,
    ];

    // Грузовик
    public function truck()
    {
        return $this->belongsTo(Truck::class);
    }

    // Маршрут
    public function miningOrder()
    {
        return $this->belongsTo(MiningOrder::class);
    }

    // Диспетчер
    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

