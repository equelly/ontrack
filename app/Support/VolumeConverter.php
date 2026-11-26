<?php

namespace App\Support;

use App\Models\SystemSetting;

/**
 * Единая точка конверсии объёмов: м³ ↔ вертушки ↔ рейсы грузовика.
 *
 * Архитектура (см. обсуждение «хранить объём в м³, вертушки на лету»):
 *
 *  ХРАНЕНИЕ (БД):  zones.volume / zones.capacity / dumps.delivered_volume
 *                  / mining_orders.planned_volume — всё в м³.
 *                  truck_trips.load_volume — масса в ТОННАХ (m_рейс для
 *                  QualityCalculator); в м³ конвертируется на границе записи.
 *
 *  НАСТРОЙКИ:      объёмы транспортных сосудов (вертушка, рейс грузовика) —
 *                  в system_settings, меняются через админку без правки кода.
 *
 *  ГРАНИЦА:        ввод вертушек → fromVertushki() → save м³;
 *                  вывод м³ → toVertushki() → «верт.» в UI;
 *                  рейс завершён (load_volume тонны) → tonsToM3() → increment м³.
 *
 * Никаких литералов 380 в коде вне этого класса. Если купили вертушки
 * побольше — меняем vertushka_volume_m3 в system_settings, всё пересчитывается.
 */
class VolumeConverter
{
    /** Фолбэк, если system_settings недоступен (fresh migrate, тесты без БД). */
    public const VERTUSHKA_M3_FALLBACK = 380.0;

    /** Фолбэк для объёма рейса грузовика (≈ полная загрузка БелАЗ-75131 рудой). */
    public const TRUCK_TRIP_M3_FALLBACK = 33.0;

    /** Фолбэк плотности породы (т/м³) — средняя горная масса, если у породы не задана. */
    public const DEFAULT_DENSITY_FALLBACK = 2.7;

    /**
     * Объём одной вертушки (ж.д. состав) в м³ — из system_settings.
     */
    public static function vertushkaM3(): float
    {
        try {
            return (float) SystemSetting::get('vertushka_volume_m3', self::VERTUSHKA_M3_FALLBACK);
        } catch (\Throwable) {
            return self::VERTUSHKA_M3_FALLBACK;
        }
    }

    /**
     * Объём одного рейса грузовика в м³ — из system_settings.
     * Используется для отображения «рейсов» там, где нужна такая единица.
     */
    public static function truckTripM3(): float
    {
        try {
            return (float) SystemSetting::get('truck_trip_volume_m3', self::TRUCK_TRIP_M3_FALLBACK);
        } catch (\Throwable) {
            return self::TRUCK_TRIP_M3_FALLBACK;
        }
    }

    /**
     * м³ → вертушки (для отображения). precision=1 даёт «0.3» вместо «0»
     * на малых объёмах; precision=0 — целые вертушки (для intdiv-стиля).
     */
    public static function toVertushki(float $m3, int $precision = 1): float
    {
        $v = self::vertushkaM3();
        if ($v <= 0) {
            return 0.0;
        }
        return round($m3 / $v, $precision);
    }

    /**
     * вертушки → м³ (для ввода/сохранения в БД).
     */
    public static function fromVertushki(float $vertushki): float
    {
        return $vertushki * self::vertushkaM3();
    }

    /**
     * Плотность породы по умолчанию (т/м³) — из system_settings.
     * Fallback для trips, у которых rock_id = null или rocks.density = null.
     * Типичная горная масса ≈ 2.7 т/м³.
     */
    public static function defaultDensity(): float
    {
        try {
            return (float) SystemSetting::get('default_rock_density', self::DEFAULT_DENSITY_FALLBACK);
        } catch (\Throwable) {
            return self::DEFAULT_DENSITY_FALLBACK;
        }
    }

    /**
     * тонны → м³ через плотность породы (т/м³). На границе записи объёма
     * хранения: increment zones.volume / delivered_volume из массы рейса.
     */
    public static function tonsToM3(float $tons, float $density): float
    {
        return $density > 0 ? $tons / $density : 0.0;
    }

    /**
     * Масса рейса (тонны, truck_trips.load_volume) → м³ через плотность породы.
     * Если $rockDensity = null (рейс без rock_id или rocks.density = null) —
     * берём default_rock_density. Зеркало инкремента TruckStatusService::onCompleted
     * (та же конверсия на границе записи), чтобы аналитика совпадала с
     * zones.volume / dumps.delivered_volume.
     */
    public static function tripLoadM3(float $loadVolume, ?float $rockDensity): float
    {
        $density = $rockDensity !== null ? $rockDensity : self::defaultDensity();

        return self::tonsToM3($loadVolume, $density);
    }
}
