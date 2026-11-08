<?php

namespace App\Enums\Truck;

/**
 * Статус самосвала.
 *
 * Используется как нативный PostgreSQL ENUM тип `truck_status`.
 * В БД хранится строкой (одно из case-значений), в PHP — как backed enum.
 *
 * Изменения истории (миграции):
 *  - 2026_01_10 create: free, loading, transporting, unloading, maintenance
 *  - 2026_01_17 add_to_miner: + to_miner, completed, fueling, breakdown
 *  - 2026_01_17 add_in_service: + in_service (временно)
 *  - 2026_03_04 add_new_statuses: + waiting_loading, waiting_unloading, delayed; - in_service
 *  - 2026_06_04 fix_truck_status: + service
 *
 * Финальный список: 13 значений ниже.
 */
enum TruckStatus: string
{
    case Free               = 'free';
    case ToMiner            = 'to_miner';
    case Loading            = 'loading';
    case Transporting       = 'transporting';
    case Unloading          = 'unloading';
    case Completed          = 'completed';
    case Delayed            = 'delayed';
    case Breakdown          = 'breakdown';
    case Maintenance        = 'maintenance';
    case Fueling            = 'fueling';
    case Service            = 'service';
    case WaitingLoading     = 'waiting_loading';
    case WaitingUnloading   = 'waiting_unloading';

    /**
     * Человекочитаемая метка для UI.
     */
    public function label(): string
    {
        return match ($this) {
            self::Free               => 'Свободен',
            self::ToMiner            => 'Едет к забою',
            self::Loading            => 'Погрузка',
            self::Transporting       => 'Перевозка',
            self::Unloading          => 'Разгрузка',
            self::Completed          => 'Завершён',
            self::Delayed            => 'Задержка',
            self::Breakdown          => 'Поломка',
            self::Maintenance        => 'Обслуживание',
            self::Fueling            => 'Заправка',
            self::Service            => 'Сервис',
            self::WaitingLoading     => 'Ожидание погрузки',
            self::WaitingUnloading   => 'Ожидание разгрузки',
        };
    }

    /**
     * CSS-класс для бейджа статуса (Tailwind).
     */
    public function color(): string
    {
        return match ($this) {
            self::Free, self::Completed              => 'bg-emerald-100 text-emerald-700',
            self::ToMiner, self::Transporting        => 'bg-blue-100 text-blue-700',
            self::Loading, self::Unloading           => 'bg-amber-100 text-amber-700',
            self::Delayed, self::WaitingLoading,
            self::WaitingUnloading                   => 'bg-orange-100 text-orange-700',
            self::Breakdown                          => 'bg-red-100 text-red-700',
            self::Maintenance, self::Service,
            self::Fueling                            => 'bg-purple-100 text-purple-700',
        };
    }

    /**
     * Активные статусы (самосвал в работе).
     */
    public static function activeCases(): array
    {
        return [
            self::ToMiner,
            self::Loading,
            self::Transporting,
            self::Unloading,
            self::Delayed,
            self::WaitingLoading,
            self::WaitingUnloading,
        ];
    }

    /**
     * Проверка — активен ли самосвал (не свободен, не сломан, не на ТО).
     */
    public function isActive(): bool
    {
        return in_array($this, self::activeCases(), true);
    }

    /**
     * Статусы-проблемы (требуют внимания).
     */
    public static function problemCases(): array
    {
        return [self::Breakdown, self::Delayed];
    }

    /**
     * Значения enum для создания PG-типа (в порядке history-миграций).
     * Используется в миграции createEnumType().
     *
     * ВАЖНО: порядок важен для PostgreSQL —
     * ALTER TYPE ... ADD VALUE не может вставить значение
     * "раньше" существующего по сортировке.
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}