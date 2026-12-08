<?php

namespace App\Services\Demo;

use App\Support\VolumeConverter;

/**
 * DemoScenario — единый источник данных демо-карьера для Минцифры.
 *
 * Описывает «мир» (породы, забои, перегрузки, зоны, самосвалы, расстояния,
 * качество) и таймлайн событий смены. Используется:
 *  - DemoSeeder (demo:prepare) — для засева справочников и начального состояния;
 *  - ShiftSimulator (demo:run-shift) — для расписания событий.
 *
 * Самосвалы привязаны к существующим моделям БелАЗ-75131 (90 т) / БелАЗ-75303 (136 т).
 * Смена 7:30→19:30 (720 мин), тик = 5 сим-минут → 144 тика.
 */
final class DemoScenario
{
    public const SHIFT_START = '07:30';
    public const SHIFT_END   = '19:30';
    public const TICK_MINUTES = 5;
    public const TOTAL_TICKS  = 144; // (19:30 - 07:30) / 5

    /**
     * Длительности фаз рейса — FALLBACK (сим-минуты), используются только если
     * у trip нет данных для расчёта по расстоянию/скорости. Основной расчёт —
     * в ShiftSimulator::phaseDurationMinutes() из distance_km / speed.
     */
    public const PHASE_MINUTES = [
        'to_miner'    => 10,
        'loading'     => 8,
        'transporting'=> 12,
        'unloading'   => 5,
    ];

    /** Скорости самосвалов (км/ч) для расчёта длительности фаз движения. */
    public const SPEED_LOADED_KMH = 20;   // гружёный БелАЗ по карьеру
    public const SPEED_EMPTY_KMH  = 30;   // порожний

    /** Длительность разгрузки (сим-минуты) — фиксированная. */
    public const UNLOADING_MINUTES = 4;

    /** Породы. quality_controlled=true → есть метрики. */
    public static function rocks(): array
    {
        return [
            ['name' => 'руда',      'quality_controlled' => true,  'density' => 3.5],
            ['name' => 'вскрыша',    'quality_controlled' => false, 'density' => 2.4],
            ['name' => 'песчаник',   'quality_controlled' => false, 'density' => 2.6],
            ['name' => 'известняк',  'quality_controlled' => true,  'density' => 2.7],
        ];
    }

    /** Метрики для известняка (руда засевает ReferenceDataSeeder: fe + s). */
    public static function limestoneMetrics(): array
    {
        return [
            ['key' => 'cao', 'label' => 'Оксид кальция (CaO)', 'direction' => 'maximize', 'unit' => '%',
             'default_target' => 54.0000, 'default_tolerance' => 3.0000, 'weight' => 1.0, 'sort_order' => 1],
            ['key' => 'mgo', 'label' => 'Оксид магния (MgO)',  'direction' => 'minimize', 'unit' => '%',
             'default_target' => 1.5000, 'default_tolerance' => 0.5000, 'weight' => 1.0, 'sort_order' => 2],
        ];
    }

    /** Модели самосвалов. */
    public static function truckModels(): array
    {
        return [
            ['brand' => 'БелАЗ', 'model' => '75131', 'full_name' => 'БелАЗ-75131',
             'fuel_capacity' => 600, 'fuel_consumption' => 40, 'load_capacity' => 90],
            ['brand' => 'БелАЗ', 'model' => '75303', 'full_name' => 'БелАЗ-75303',
             'fuel_capacity' => 800, 'fuel_consumption' => 55, 'load_capacity' => 136],
        ];
    }

    /**
     * Самосвалы (8). model — индекс в truckModels().
     * А004АЕ и В001ВВ — низкое топливо (38% / 42%), уйдут на заправку по ходу смены.
     */
    public static function trucks(): array
    {
        return [
            ['number' => 'А001АА', 'load_capacity' => 90,  'model' => 0, 'fuel' => 100],
            ['number' => 'А002АВ', 'load_capacity' => 136, 'model' => 1, 'fuel' => 100],
            ['number' => 'А003АС', 'load_capacity' => 90,  'model' => 0, 'fuel' => 100],
            ['number' => 'А004АЕ', 'load_capacity' => 136, 'model' => 1, 'fuel' => 38],   // → заправка 09:00
            ['number' => 'А005АН', 'load_capacity' => 90,  'model' => 0, 'fuel' => 100],
            ['number' => 'В001ВВ', 'load_capacity' => 136, 'model' => 1, 'fuel' => 42],   // → заправка 13:40
            ['number' => 'В002ВС', 'load_capacity' => 90,  'model' => 0, 'fuel' => 100],
            ['number' => 'В003ВЕ', 'load_capacity' => 136, 'model' => 1, 'fuel' => 100],
        ];
    }

    /** Забои (4). rock — имя породы. */
    public static function miners(): array
    {
        return [
            ['name' => 'ЭКГ-10', 'rock' => 'руда',     'capacity_per_trip' => 25, 'target_load_time' => 180],
            ['name' => 'ЭКГ-8И', 'rock' => 'песчаник', 'capacity_per_trip' => 18, 'target_load_time' => 150],
            ['name' => 'ЭКГ-5А', 'rock' => 'вскрыша',  'capacity_per_trip' => 10, 'target_load_time' => 120],
            ['name' => 'ЭКГ-12', 'rock' => 'известняк','capacity_per_trip' => 30, 'target_load_time' => 200],
        ];
    }

    /** Перегрузки (3). */
    public static function dumps(): array
    {
        return ['Перегрузка №1', 'Перегрузка №2', 'Перегрузка №3'];
    }

    /**
     * Зоны (7). dump — индекс в dumps(). delivery=false → зона закрыта, под обваловку.
     * capacity в м³: 60 «поездов» × vertushka_volume_m3 (VolumeConverter,
     * дефолт 380 м³) = 22 800 м³. Объём вертушки настраивается в админке.
     * zones.volume тоже хранится в м³ (инкремент TruckStatusService),
     * «вертушки» — только единица отображения в UI мастера.
     */
    public static function zones(): array
    {
        $v = VolumeConverter::vertushkaM3();
        $cap = 60 * $v;
        // fill = случайная доля capacity, кратная вертушке (естественная
        // единица накопления зоны: отгрузка/приёмка шла составами)
        $fill = function (float $min, float $max) use ($v, $cap): int {
            $frac = $min + \mt_rand(0, 10000) / 10000 * ($max - $min);
            return (int) \round($frac * $cap / $v) * $v; // целые вертушки
        };
        return [
            ['dump' => 0, 'name' => 'Зона 1', 'rock' => 'руда',     'capacity' => $cap, 'volume' => $fill(0.25, 0.45), 'delivery' => true],
            ['dump' => 0, 'name' => 'Зона 2', 'rock' => 'вскрыша',  'capacity' => $cap, 'volume' => $fill(0.15, 0.60), 'delivery' => false], // берм 11:15
            ['dump' => 0, 'name' => 'Зона 3', 'rock' => 'песчаник', 'capacity' => $cap, 'volume' => $fill(0.10, 0.55), 'delivery' => true],
            ['dump' => 1, 'name' => 'Зона 4', 'rock' => 'руда',     'capacity' => $cap, 'volume' => $fill(0.05, 0.15), 'delivery' => true],  // часто у пола → M1
            ['dump' => 1, 'name' => 'Зона 5', 'rock' => 'известняк','capacity' => $cap, 'volume' => $fill(0.25, 0.45), 'delivery' => true],  // приём известняка (ЭКГ-12); берм 15:40
            ['dump' => 1, 'name' => 'Зона 6', 'rock' => 'вскрыша',  'capacity' => $cap, 'volume' => $fill(0.75, 0.95), 'delivery' => true],  // у потолка → M2
            ['dump' => 2, 'name' => 'Зона 7', 'rock' => 'руда',     'capacity' => $cap, 'volume' => $fill(0.25, 0.45), 'delivery' => true],
        ];
    }

    /** Матрица расстояний забой→перегрузка (км), [miner][dump]. */
    public static function distances(): array
    {
        return [
            [1.2, 2.8, 4.1],  // ЭКГ-10
            [3.5, 1.5, 2.9],  // ЭКГ-8И
            [2.0, 3.3, 0.9],  // ЭКГ-5А
            [4.4, 2.2, 1.7],  // ЭКГ-12
        ];
    }

    /** Параметры качества забоя (F_c) по породам с метриками: [miner_index => [key => value]]. */
    public static function minerRockQuality(): array
    {
        return [
            0 => ['fe' => 33.8, 's' => 0.45],   // ЭКГ-10 (руда)
            3 => ['cao' => 53.0, 'mgo' => 1.3], // ЭКГ-12 (известняк)
        ];
    }

    /** Целевое качество зон с метриками: [zone_name => [key => target]]. */
    public static function zoneTargetQuality(): array
    {
        return [
            'Зона 1' => ['fe' => 34.5, 's' => 0.4],
            'Зона 4' => ['fe' => 34.5, 's' => 0.4],
            'Зона 7' => ['fe' => 34.5, 's' => 0.4],
            'Зона 5' => ['cao' => 54.0, 'mgo' => 1.5],
        ];
    }

    /**
     * Таймлайн событий смены. time — HH:MM (сим-время).
     * kind: miner_breakdown | miner_planned | miner_recover | truck_breakdown |
     *       truck_delay | truck_fueling | berm | ai_hourly
     */
    public static function events(): array
    {
        return [
            // --- AI-отчёты по часам (12) ---
            ['time' => '08:00', 'kind' => 'ai_hourly'],
            ['time' => '09:30', 'kind' => 'ai_hourly'],
            ['time' => '10:15', 'kind' => 'ai_hourly'],
            ['time' => '11:00', 'kind' => 'ai_hourly'],
            ['time' => '12:00', 'kind' => 'ai_hourly'],
            ['time' => '13:00', 'kind' => 'ai_hourly'],
            ['time' => '14:00', 'kind' => 'ai_hourly'],
            ['time' => '15:00', 'kind' => 'ai_hourly'],
            ['time' => '16:00', 'kind' => 'ai_hourly'],
            ['time' => '17:00', 'kind' => 'ai_hourly'],
            ['time' => '18:00', 'kind' => 'ai_hourly'],
            ['time' => '19:00', 'kind' => 'ai_hourly', 'final' => true],

            // --- Забои: 2 поломки + 2 плановых ТО + 2 плановые остановки (+ восстановления) ---
            ['time' => '08:45', 'kind' => 'miner_planned', 'miner' => 'ЭКГ-10', 'status' => 'maintenance',     'ends' => '10:00'],
            ['time' => '09:15', 'kind' => 'miner_breakdown', 'miner' => 'ЭКГ-8И', 'ends' => '12:45'],
            ['time' => '10:30', 'kind' => 'miner_planned', 'miner' => 'ЭКГ-5А', 'status' => 'access_setup',    'ends' => '11:45'],
            ['time' => '13:20', 'kind' => 'miner_breakdown', 'miner' => 'ЭКГ-12','ends' => '15:10'],
            ['time' => '14:30', 'kind' => 'miner_planned', 'miner' => 'ЭКГ-10', 'status' => 'maintenance',     'ends' => '16:30'],
            ['time' => '17:30', 'kind' => 'miner_planned', 'miner' => 'ЭКГ-8И', 'status' => 'face_dismantling', 'ends' => '18:20'],

            // --- Самосвалы: 2 поломки + 3 задержки + 2 заправки ---
            ['time' => '08:20', 'kind' => 'truck_delay',     'truck' => 'А003АС', 'reason' => 'road_works', 'duration' => 15],
            ['time' => '09:00', 'kind' => 'truck_fueling',    'truck' => 'А004АЕ', 'duration' => 20],
            ['time' => '10:20', 'kind' => 'truck_breakdown',  'truck' => 'А001АА', 'duration' => 50],
            ['time' => '12:30', 'kind' => 'truck_delay',      'truck' => 'А005АН', 'reason' => 'traffic',    'duration' => 12],
            ['time' => '13:40', 'kind' => 'truck_fueling',    'truck' => 'В001ВВ', 'duration' => 18],
            ['time' => '16:40', 'kind' => 'truck_breakdown',  'truck' => 'В002ВС', 'duration' => 62],
            ['time' => '17:15', 'kind' => 'truck_delay',      'truck' => 'А002АВ', 'reason' => 'weather',    'duration' => 18],

            // --- Обваловки (2) ---
            ['time' => '11:15', 'kind' => 'berm', 'zone' => 'Зона 2', 'trucks' => 5],
            ['time' => '15:40', 'kind' => 'berm', 'zone' => 'Зона 5', 'trucks' => 4],
        ];
    }
}