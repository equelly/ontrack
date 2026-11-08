<?php

namespace App\Enums\Dispatch;

/**
 * Тип ручного переопределения диспетчера.
 *
 * Нативный PostgreSQL ENUM тип `dispatch_override_type`.
 *
 * - Hard: жёсткое переопределение — драйвер едет по указанному маршруту
 *   независимо от алгоритма. Сохраняется до ручной отмены.
 * - OneTime: одноразовое — после выполнения одного рейса отменяется.
 */
enum DispatchOverrideType: string
{
    case Hard    = 'hard';
    case OneTime = 'one_time';

    public function label(): string
    {
        return match ($this) {
            self::Hard    => 'Жёсткое',
            self::OneTime => 'Одноразовое',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Hard    => 'bg-red-100 text-red-700',
            self::OneTime => 'bg-amber-100 text-amber-700',
        };
    }

    public function isPersistent(): bool
    {
        return $this === self::Hard;
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
