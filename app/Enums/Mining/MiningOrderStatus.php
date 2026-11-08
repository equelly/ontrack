<?php

namespace App\Enums\Mining;

/**
 * Статус наряда (MiningOrder) — заявки на перевозку Забой → Зона.
 *
 * Нативный PostgreSQL ENUM тип `mining_order_status`.
 */
enum MiningOrderStatus: string
{
    case Pending    = 'pending';
    case Loading    = 'loading';
    case InTransit  = 'in_transit';
    case Unloading  = 'unloading';
    case Completed  = 'completed';
    case Cancelled  = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Pending   => 'В ожидании',
            self::Loading   => 'Погрузка',
            self::InTransit => 'В пути',
            self::Unloading => 'Разгрузка',
            self::Completed => 'Завершён',
            self::Cancelled => 'Отменён',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Pending   => 'bg-slate-100 text-slate-700',
            self::Loading   => 'bg-amber-100 text-amber-700',
            self::InTransit => 'bg-blue-100 text-blue-700',
            self::Unloading => 'bg-cyan-100 text-cyan-700',
            self::Completed => 'bg-emerald-100 text-emerald-700',
            self::Cancelled => 'bg-red-100 text-red-700',
        };
    }

    /**
     * Активные статусы (наряд в работе).
     */
    public static function activeCases(): array
    {
        return [self::Loading, self::InTransit, self::Unloading];
    }

    public function isActive(): bool
    {
        return in_array($this, self::activeCases(), true);
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
