<?php

namespace App\Enums\Truck;

/**
 * Тип плановой задачи самосвала (обслуживание/заправка/...).
 *
 * Нативный PostgreSQL ENUM тип `truck_planned_task_type`.
 */
enum TruckPlannedTaskType: string
{
    case Maintenance       = 'maintenance';
    case Fueling           = 'fueling';
    case Inspection        = 'inspection';
    case TireInflation     = 'tire_inflation';
    case WheelTightening   = 'wheel_tightening';

    public function label(): string
    {
        return match ($this) {
            self::Maintenance       => 'Обслуживание (ТО)',
            self::Fueling           => 'Заправка',
            self::Inspection        => 'Осмотр',
            self::TireInflation     => 'Подкачка шин',
            self::WheelTightening   => 'Подтяжка колёс',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::Maintenance       => 'fa-wrench',
            self::Fueling           => 'fa-gas-pump',
            self::Inspection        => 'fa-search',
            self::TireInflation     => 'fa-circle',
            self::WheelTightening   => 'fa-cog',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
