<?php

namespace App\Providers;

use Carbon\Carbon;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\DB;
use App\Models\Miner;
use App\Models\Dump;
use App\Models\MinerDumpDistance;
use App\Observers\MinerObserver;
use App\Observers\DumpObserver;
use App\Observers\MinerDumpDistanceObserver;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Регистрация enum→string маппинга для Doctrine DBAL.
        // ВАЖНО: обёрнуто в try/catch. getDoctrineSchemaManager() открывает
        // РЕАЛЬНОЕ DB-соединение на каждом boot() — значит каждый artisan-
        // запрос (migrate, config:cache, key:generate) и каждый HTTP-запрос
        // зависит от доступности БД. При рестарте postgres или во время
        // сборки образа (composer install → package:discover → boot()) всё
        // падало бы с Doctrine\DBAL\Exception. Laravel 10+ не требует этого
        // маппинга для enum-колонок на PostgreSQL (native schema operations),
        // поэтому при ошибке просто пропускаем — функциональность не страдает.
        if (class_exists(\Doctrine\DBAL\Connection::class)) {
            try {
                $platform = DB::connection()->getDoctrineSchemaManager()->getDatabasePlatform();
                $platform->registerDoctrineTypeMapping('enum', 'string');
            } catch (\Throwable $e) {
                // DB недоступен или драйвер Doctrine не поддерживается — не критично.
            }
        }

                // Установка московского часового пояса
        date_default_timezone_set('Europe/Moscow');

        Carbon::setLocale('ru_RU');

        // Регистрация Observer для автоматического создания mining_orders
        Miner::observe(MinerObserver::class);
        Dump::observe(DumpObserver::class);
        MinerDumpDistance::observe(MinerDumpDistanceObserver::class);

        // === Глобальные alias'ы для PHP Enum классов ===
        // После этого enum'ы доступны в любом PHP коде и Blade шаблонах
        // БЕЗ @php use ... @endphp в каждом файле.
        //
        // Использование в Blade:
        //   @if($truck->status === TruckStatusEnum::Free)        ← без use!
        //   @if($berm->status === BermRequestStatusEnum::Pending)
        //
        // Суффикс "Enum" добавлен чтобы избежать конфликта имён:
        //   App\Domain\TruckStatus          (domain service, без суффикса)
        //   App\Enums\Truck\TruckStatus     (enum, alias = TruckStatusEnum)
        if (!class_exists('TruckStatusEnum')) {
            class_alias(\App\Enums\Truck\TruckStatus::class, 'TruckStatusEnum');
        }
        if (!class_exists('BermRequestStatusEnum')) {
            class_alias(\App\Enums\Berm\BermRequestStatus::class, 'BermRequestStatusEnum');
        }
        if (!class_exists('MiningOrderStatusEnum')) {
            class_alias(\App\Enums\Mining\MiningOrderStatus::class, 'MiningOrderStatusEnum');
        }
        if (!class_exists('TripPauseTypeEnum')) {
            class_alias(\App\Enums\Trip\TripPauseType::class, 'TripPauseTypeEnum');
        }
        if (!class_exists('ServicePostTypeEnum')) {
            class_alias(\App\Enums\Service\ServicePostType::class, 'ServicePostTypeEnum');
        }
        if (!class_exists('TruckPlannedTaskTypeEnum')) {
            class_alias(\App\Enums\Truck\TruckPlannedTaskType::class, 'TruckPlannedTaskTypeEnum');
        }
        if (!class_exists('DispatchOverrideTypeEnum')) {
            class_alias(\App\Enums\Dispatch\DispatchOverrideType::class, 'DispatchOverrideTypeEnum');
        }

        // ⚠️ УБРАНО: opcache_reset() — он сбрасывает кеш на каждый запрос,
        // что замедляет загрузку на 1-3 секунды (все PHP файлы заново компилируются).
        //
        // В local окружении OPcache и так проверяет timestamp файлов автоматически,
        // если в php.ini: opcache.validate_timestamps=1 (рекомендуется для dev).
        //
        // Если код не подхватывается после изменения — restart `php artisan serve`.
    }
}