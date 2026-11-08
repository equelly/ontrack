<?php

namespace App\Enums\Service;

/**
 * Тип сервисной точки (ServicePost) — где самосвалы обслуживаются.
 *
 * Нативный PostgreSQL ENUM тип `service_post_type`.
 *
 * Один отвал (Dump) может быть отмечен как сервисная точка.
 * Тип определяет какие операции проводятся на этой точке.
 */
enum ServicePostType: string
{
    case Fueling     = 'fueling';
    case Maintenance = 'maintenance';
    case TireService = 'tire_service';

    public function label(): string
    {
        return match ($this) {
            self::Fueling     => 'Заправка',
            self::Maintenance => 'Обслуживание',
            self::TireService => 'Шиномонтаж',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::Fueling     => 'fa-gas-pump',
            self::Maintenance => 'fa-wrench',
            self::TireService => 'fa-circle',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Fueling     => 'bg-amber-100 text-amber-700',
            self::Maintenance => 'bg-purple-100 text-purple-700',
            self::TireService => 'bg-blue-100 text-blue-700',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
