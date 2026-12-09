<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SystemSetting extends Model
{
    protected $fillable = [
        'key',
        'value',
        'description',
    ];

    /**
     * Получить значение настройки по ключу
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        $setting = static::where('key', $key)->first();
        
        return $setting ? $setting->value : $default;
    }

    /**
     * Установить значение настройки
     */
    public static function set(string $key, mixed $value, ?string $description = null): void
    {
        static::updateOrCreate(
            ['key' => $key],
            [
                'value' => $value,
                'description' => $description,
            ]
        );
    }

    /**
     * Режим активации маршрутов: auto или manual
     */
    public static function getRouteActivationMode(): string
    {
        return static::get('route_activation_mode', 'auto');
    }

    /**
     * Установить режим активации маршрутов
     */
    public static function setRouteActivationMode(string $mode): void
    {
        static::set('route_activation_mode', $mode);
    }

    /**
     * Количество раундов оптимизации маршрутов.
     *
     * Раунд 1 = основные маршруты (лучший отвал для каждого забоя)
     * Раунд 2+ = резервные маршруты (второй по качеству отвал и т.д.)
     *
     * Если основной маршрут недоступен (зона закрыта/переполнена/под обваловкой),
     * WRR автоматически переключится на резервный.
     */
    public static function getRoundsCount(): int
    {
        return (int) static::get('rounds_count', 2);
    }

    public static function setRoundsCount(int $count): void
    {
        // Ограничиваем разумными пределами: 1-5 раундов
        $count = max(1, min(5, $count));
        static::set('rounds_count', $count, 'Количество раундов оптимизации маршрутов (1-5)');
    }

    /**
     * Порог адаптивной балансировки (в процентах заполнения зоны).
     *
     * Если зона отвалa заполнена ≤ порога — разрешаем другим забоям
     * направлять туда самосвалы (минимизация расстояния перевозки).
     * Если > порога — оставляем эксклюзивный режим (один отвал — один забой),
     * чтобы избежать "жадного захвата" и обеспечить равномерное заполнение.
     *
     * По умолчанию 30% — означает, что почти пустая зона может обслуживать
     * несколько забоев одновременно, а заполненная — только один.
     */
    public static function getZoneSharingThreshold(): int
    {
        return (int) static::get('zone_sharing_threshold', 30);
    }

    public static function setZoneSharingThreshold(int $percent): void
    {
        // Ограничиваем 0-100%
        $percent = max(0, min(100, $percent));
        static::set('zone_sharing_threshold', $percent, 'Порог адаптивной балансировки зон (%)');
    }

    /**
     * Автоматический режим?
     */
    public static function isAutoMode(): bool
    {
        return static::getRouteActivationMode() === 'auto';
    }

    /**
     * Ручной режим?
     */
    public static function isManualMode(): bool
    {
        return static::getRouteActivationMode() === 'manual';
    }

    // ==========================================
    // ПОРОГИ ПЕРЕГРУЖЕННОСТИ
    // ==========================================

    /**
     * Порог ожидания на забое (сколько самосвалов в waiting_loading = перегрузка)
     */
    public static function getMinerOverloadThreshold(): int
    {
        return (int) static::get('miner_overload_threshold', 3);
    }

    /**
     * Установить порог ожидания на забое
     */
    public static function setMinerOverloadThreshold(int $threshold): void
    {
        static::set('miner_overload_threshold', $threshold, 'Порог ожидания на забое (самосвалов)');
    }

    /**
     * Порог ожидания на зоне разгрузки (сколько самосвалов в waiting_unloading = перегрузка)
     */
    public static function getZoneOverloadThreshold(): int
    {
        return (int) static::get('zone_overload_threshold', 3);
    }

    /**
     * Установить порог ожидания на зоне разгрузки
     */
    public static function setZoneOverloadThreshold(int $threshold): void
    {
        static::set('zone_overload_threshold', $threshold, 'Порог ожидания на зоне разгрузки (самосвалов)');
    }

    /**
     * Получить все настройки порогов
     */
    public static function getOverloadThresholds(): array
    {
        return [
            'miner_threshold' => static::getMinerOverloadThreshold(),
            'zone_threshold' => static::getZoneOverloadThreshold(),
        ];
    }

    /**
     * Установить все пороги разом
     */
    public static function setOverloadThresholds(int $minerThreshold, int $zoneThreshold): void
    {
        static::setMinerOverloadThreshold($minerThreshold);
        static::setZoneOverloadThreshold($zoneThreshold);
    }

    // ==========================================
    // НАСТРОЙКИ СЕРВИСНЫХ ПОСТОВ
    // ==========================================

    /**
     * Количество постов заправки
     */
    public static function getFuelingPostsCount(): int
    {
        return (int) static::get('fueling_posts_count', 2);
    }

    public static function setFuelingPostsCount(int $count): void
    {
        static::set('fueling_posts_count', $count, 'Количество постов заправки');
    }

    /**
     * Количество постов ТО
     */
    public static function getMaintenancePostsCount(): int
    {
        return (int) static::get('maintenance_posts_count', 2);
    }

    public static function setMaintenancePostsCount(int $count): void
    {
        static::set('maintenance_posts_count', $count, 'Количество постов техобслуживания');
    }

    /**
     * Количество постов шиномонтажа
     */
    public static function getTireServicePostsCount(): int
    {
        return (int) static::get('tire_service_posts_count', 3);
    }

    public static function setTireServicePostsCount(int $count): void
    {
        static::set('tire_service_posts_count', $count, 'Количество постов шиномонтажа');
    }

    /**
     * Интервал ТО-1 (в мото-часах)
     */
    public static function getTO1Interval(): int
    {
        return (int) static::get('to1_interval_hours', 250);
    }

    public static function setTO1Interval(int $hours): void
    {
        static::set('to1_interval_hours', $hours, 'Интервал ТО-1 (мото-часы)');
    }

    /**
     * Интервал ТО-2 (в мото-часах)
     */
    public static function getTO2Interval(): int
    {
        return (int) static::get('to2_interval_hours', 500);
    }

    public static function setTO2Interval(int $hours): void
    {
        static::set('to2_interval_hours', $hours, 'Интервал ТО-2 (мото-часы)');
    }

    /**
     * Коэффициент для пустых пробегов
     */
    public static function getEmptyRunCoefficient(): float
    {
        return (float) static::get('empty_run_coefficient', 0.5);
    }

    public static function setEmptyRunCoefficient(float $coefficient): void
    {
        static::set('empty_run_coefficient', $coefficient, 'Коэффициент для расчёта пустых пробегов');
    }

    /**
     * Порог среднего расстояния перевозки за смену (в км).
     *
     * Если фактическое среднее расстояние завершённых рейсов за смену
     * превышает этот порог — создаётся AiAlert типа avg_distance_high
     * с рекомендациями по отвалам.
     *
     * По умолчанию 5 км — типичное значение для карьеров с компактной
     * логистикой. Диспетчер может поменять через UI-слайдер.
     */
    public static function getAvgDistanceThreshold(): float
    {
        return (float) static::get('avg_distance_threshold', 5.0);
    }

    public static function setAvgDistanceThreshold(float $km): void
    {
        // Ограничиваем 1–50 км
        $km = max(1.0, min(50.0, $km));
        static::set('avg_distance_threshold', $km, 'Порог среднего расстояния перевозки за смену (км)');
    }

    /**
     * Получить все настройки сервисных постов
     */
    public static function getServicePostsSettings(): array
    {
        return [
            'fueling_posts_count' => static::getFuelingPostsCount(),
            'maintenance_posts_count' => static::getMaintenancePostsCount(),
            'tire_service_posts_count' => static::getTireServicePostsCount(),
            'to1_interval_hours' => static::getTO1Interval(),
            'to2_interval_hours' => static::getTO2Interval(),
            'empty_run_coefficient' => static::getEmptyRunCoefficient(),
        ];
    }

    /**
     * Установить все настройки сервисных постов
     */
    public static function setServicePostsSettings(array $settings): void
    {
        if (isset($settings['fueling_posts_count'])) {
            static::setFuelingPostsCount($settings['fueling_posts_count']);
        }
        if (isset($settings['maintenance_posts_count'])) {
            static::setMaintenancePostsCount($settings['maintenance_posts_count']);
        }
        if (isset($settings['tire_service_posts_count'])) {
            static::setTireServicePostsCount($settings['tire_service_posts_count']);
        }
        if (isset($settings['to1_interval_hours'])) {
            static::setTO1Interval($settings['to1_interval_hours']);
        }
        if (isset($settings['to2_interval_hours'])) {
            static::setTO2Interval($settings['to2_interval_hours']);
        }
        if (isset($settings['empty_run_coefficient'])) {
            static::setEmptyRunCoefficient($settings['empty_run_coefficient']);
        }
    }

    // ==========================================
    // БУФЕРЫ ОБСЛУЖИВАНИЯ
    // ==========================================

    /**
     * Буфер ТО (моточасы до наступления срока для отправки)
     */
    public static function getServiceToBufferHours(): int
    {
        return (int) static::get('service_to_buffer_hours', 20);
    }

    public static function setServiceToBufferHours(int $hours): void
    {
        static::set('service_to_buffer_hours', $hours, 'Буфер ТО (моточасы до наступления срока)');
    }

    /**
     * Буфер заправки (% остатка топлива для отправки)
     */
    public static function getServiceFuelingBufferPercent(): int
    {
        return (int) static::get('service_fueling_buffer_percent', 15);
    }

    public static function setServiceFuelingBufferPercent(int $percent): void
    {
        static::set('service_fueling_buffer_percent', $percent, 'Буфер заправки (% остатка топлива)');
    }

    /**
     * Получить все настройки буферов
     */
    public static function getServiceBuffers(): array
    {
        return [
            'to_buffer_hours' => static::getServiceToBufferHours(),
            'fueling_buffer_percent' => static::getServiceFuelingBufferPercent(),
        ];
    }

    /**
     * Установить все настройки буферов
     */
    public static function setServiceBuffers(int $toBufferHours, int $fuelingBufferPercent): void
    {
        static::setServiceToBufferHours($toBufferHours);
        static::setServiceFuelingBufferPercent($fuelingBufferPercent);
    }

    // ==========================================
    // ТРАНСПОРТНЫЕ СОСУДЫ (объёмы вертушки / рейса грузовика)
    // ==========================================
    //
    // Объёмы сосудов — операционный параметр, а не код: купили вертушки
    // побольше / наняли самосвал 10 м³ вместо 7 м³ — меняем здесь, в админке,
    // без релиза. Все объёмы в БД хранятся в м³; вертушки/рейсы считаются
    // на лету через App\Support\VolumeConverter, который читает эти настройки.

    /**
     * Объём одной вертушки (ж.д. состав) в м³.
     * По умолчанию 380 м³ — типовая вместимость состава.
     */
    public static function getVertushkaVolumeM3(): float
    {
        return (float) static::get('vertushka_volume_m3', 380.0);
    }

    public static function setVertushkaVolumeM3(float $m3): void
    {
        // Разумные пределы: 10–5000 м³ на состав
        $m3 = max(10.0, min(5000.0, $m3));
        static::set('vertushka_volume_m3', $m3, 'Объём одной вертушки (ж.д. состав), м³');
    }

    /**
     * Объём одного рейса грузовика в м³.
     * По умолчанию 33 м³ (≈ полная загрузка БелАЗ-75131 рудой плотности 2.7).
     */
    public static function getTruckTripVolumeM3(): float
    {
        return (float) static::get('truck_trip_volume_m3', 33.0);
    }

    public static function setTruckTripVolumeM3(float $m3): void
    {
        // Разумные пределы: 1–500 м³ на рейс
        $m3 = max(1.0, min(500.0, $m3));
        static::set('truck_trip_volume_m3', $m3, 'Объём одного рейса грузовика, м³');
    }

    /**
     * Получить все настройки транспортных сосудов.
     */
    public static function getTransportVessels(): array
    {
        return [
            'vertushka_volume_m3' => static::getVertushkaVolumeM3(),
            'truck_trip_volume_m3' => static::getTruckTripVolumeM3(),
        ];
    }

    /**
     * Установить все настройки транспортных сосудов разом.
     */
    public static function setTransportVessels(float $vertushkaM3, float $truckTripM3): void
    {
        static::setVertushkaVolumeM3($vertushkaM3);
        static::setTruckTripVolumeM3($truckTripM3);
    }

    // ==========================================
    // УСРЕДНЕНИЕ ГРУЗОПОТОКОВ ПО КАЧЕСТВУ (K_q)
    // ==========================================

    /**
     * Глобальный тумблер усреднения грузопотоков по качеству (K_q в WRR).
     *
     * false → RouteAssignmentService::effectiveWeight() сразу возвращает
     * базовый вес: K_q не считается, маршрутизация «как сегодня» — только
     * WRR по расстоянию/свободному объёму. Породы/метрики/зоны не трогаются,
     * усреднение A_c в зонах при разгрузках продолжается (данные для
     * отчётов копятся) — отключается только влияние качества на ВЕС.
     *
     * Это регулятор диспетчера «включить/выключить усреднение грузопотоков
     * по качеству» — общий выключатель поверх per-rock rocks.quality_controlled:
     * даже контролируемая порода не получает поправку K_q.
     */
    public static function isQualityAveragingEnabled(): bool
    {
        return (bool) filter_var(static::get('quality_averaging_enabled', true), FILTER_VALIDATE_BOOLEAN);
    }

    public static function setQualityAveragingEnabled(bool $enabled): void
    {
        static::set('quality_averaging_enabled', $enabled ? 'true' : 'false',
            'Усреднение грузопотоков по качеству (K_q в весе WRR) включено');
    }

    /**
     * Буферная величина K_q — мёртвая зона как ДОЛЯ коридора (0–1).
     *
     * Отклонение |A_c − T_c| внутри буфера не меняет вес (K_q = 1):
     * пока накопленное качество зоны в пределах buffer × corridor от цели,
     * система не перетягивает грузопотоки — запас на шум опробования.
     * 0.30 = 30% полуширины коридора (среднее по умолчанию).
     *
     * Перекрывает per-rock метрики: если задано и > 0 — используется
     * ЭТА доля для ВСЕХ показателей (глобальный буфер диспетчера);
     * null/'' → per-metric dead_zone_pct со fallback DEADZONE_FRACTION.
     */
    public static function getKqDeadzoneFraction(): ?float
    {
        $raw = static::get('kq_deadzone_fraction', null);
        if ($raw === null || $raw === '' || !is_numeric($raw)) {
            return null; // per-metric настройки метрик
        }
        return max(0.0, min(1.0, (float) $raw));
    }

    public static function setKqDeadzoneFraction(?float $fraction): void
    {
        if ($fraction === null) {
            static::set('kq_deadzone_fraction', '', 'Буфер K_q — доля коридора мёртвой зоны (пусто = по метрикам)');
            return;
        }
        // Разумные пределы: 0–1 (0 = реагировать на любое отклонение)
        $fraction = max(0.0, min(1.0, $fraction));
        static::set('kq_deadzone_fraction', (string) $fraction,
            'Буфер K_q — доля коридора мёртвой зоны (пусто = по метрикам)');
    }

    // ==========================================
    // ПЛОТНОСТЬ ПОРОДЫ ПО УМОЛЧАНИЮ
    // ==========================================
    //
    // Fallback для конверсии tons→м³ (VolumeConverter::tonsToM3) на инкременте
    // zones.volume / delivered_volume, когда у рейса нет rock_id или у породы
    // не задана density. Основной источник плотности — rocks.density (редактируется
    // в разделе «Породы»); эта настройка покрывает только редкие null-случаи.

    /**
     * Плотность породы по умолчанию (т/м³).
     * По умолчанию 2.7 — типичная объёмная плотность горной массы.
     */
    public static function getDefaultRockDensity(): float
    {
        return (float) static::get('default_rock_density', 2.7);
    }

    public static function setDefaultRockDensity(float $density): void
    {
        // Разумные пределы: 0.5–8 т/м³ (от угля до магнетитовой руды)
        $density = max(0.5, min(8.0, $density));
        static::set('default_rock_density', $density, 'Плотность породы по умолчанию (т/м³), fallback для tons→м³');
    }
}