<?php

namespace App\Enums\Trip;

/**
 * Тип паузы самосвала.
 *
 * Хранится строкой + FK на справочник trip_pause_types (reference-таблица,
 * НЕ нативный PG ENUM). Справочник наполняется сеетером
 * ReferenceDataSeeder::seedTripPauseTypes из cases()/label()/color() этого
 * enum'а — поэтому новые кейсы автоматически попадают в БД после db:seed.
 *
 * Fueling / Maintenance — плановые остановки (заправка / ТО): пишутся с
 * truck_trip_id = null (простой ВНЕ рейса), стартуют из onPlannedStop.
 *
 * Используется в таблицах:
 *  - trip_pauses.type (главная таблица пауз)
 *  - truck_trips.pause_type (для текущей активной паузы)
 */
enum TripPauseType: string
{
    case Breakdown         = 'breakdown';
    case RoadWorks         = 'road_works';
    case WaitingLoading    = 'waiting_loading';
    case WaitingUnloading  = 'waiting_unloading';
    case Weather           = 'weather';
    case Traffic           = 'traffic';
    case Fueling           = 'fueling';
    case Maintenance       = 'maintenance';
    case Other             = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Breakdown         => 'Поломка',
            self::RoadWorks         => 'Дорожные работы',
            self::WaitingLoading    => 'Ожидание погрузки',
            self::WaitingUnloading  => 'Ожидание разгрузки',
            self::Weather           => 'Погода',
            self::Traffic           => 'Пробка',
            self::Fueling           => 'Заправка',
            self::Maintenance       => 'Обслуживание',
            self::Other             => 'Другое',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Breakdown         => 'bg-red-100 text-red-700',
            self::RoadWorks         => 'bg-orange-100 text-orange-700',
            self::WaitingLoading,
            self::WaitingUnloading  => 'bg-amber-100 text-amber-700',
            self::Weather           => 'bg-blue-100 text-blue-700',
            self::Traffic           => 'bg-purple-100 text-purple-700',
            self::Fueling           => 'bg-teal-100 text-teal-700',
            self::Maintenance       => 'bg-indigo-100 text-indigo-700',
            self::Other             => 'bg-slate-100 text-slate-700',
        };
    }

    /**
     * Паузы, которые требуют вмешательства мастера/диспетчера.
     */
    public static function criticalCases(): array
    {
        return [self::Breakdown, self::RoadWorks];
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}