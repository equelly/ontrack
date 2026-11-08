<?php

namespace App\Enums\Berm;

/**
 * Статус запроса на обваловку зоны.
 *
 * Нативный PostgreSQL ENUM тип `berm_request_status`.
 *
 * Lifecycle:
 *   pending → in_progress → completed
 *                       └→ cancelled (ручная отмена)
 */
enum BermRequestStatus: string
{
    case Pending    = 'pending';
    case InProgress = 'in_progress';
    case Completed  = 'completed';
    case Cancelled  = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Pending    => 'В ожидании',
            self::InProgress => 'В работе',
            self::Completed  => 'Завершён',
            self::Cancelled  => 'Отменён',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Pending    => 'bg-amber-100 text-amber-700',
            self::InProgress => 'bg-blue-100 text-blue-700',
            self::Completed  => 'bg-emerald-100 text-emerald-700',
            self::Cancelled  => 'bg-red-100 text-red-700',
        };
    }

    /**
     * Активные статусы (запрос ещё не закрыт).
     */
    public static function activeCases(): array
    {
        return [self::Pending, self::InProgress];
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
