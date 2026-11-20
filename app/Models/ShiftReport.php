<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * ShiftReport — итоговый отчёт по смене.
 *
 * Заполняется в конце demo:run-shift. Все агрегаты хранятся в JSONB-колонках
 * (totals/by_rock/by_dump/by_miner/by_truck/events_log), чтобы отчёт был
 * самодостаточным снимком смены и не зависел от дальнейших изменений БД.
 */
class ShiftReport extends Model
{
    protected $fillable = [
        'shift_date', 'started_at', 'ended_at', 'status',
        'totals', 'by_rock', 'by_dump', 'by_miner', 'by_truck', 'events_log',
    ];

    protected $casts = [
        'shift_date' => 'date',
        'started_at' => 'datetime',
        'ended_at'   => 'datetime',
        'totals'     => 'array',
        'by_rock'    => 'array',
        'by_dump'    => 'array',
        'by_miner'   => 'array',
        'by_truck'   => 'array',
        'events_log' => 'array',
    ];

    /** Последний завершённый отчёт (для модалки диспетчера). */
    public static function latestCompleted(): ?self
    {
        return static::where('status', 'completed')
            ->latest('ended_at')
            ->first();
    }
}