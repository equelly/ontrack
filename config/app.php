<?php

use Illuminate\Support\Facades\Facade;
use Illuminate\Support\ServiceProvider;

return [

    /*
    |--------------------------------------------------------------------------
    | Application Name
    |--------------------------------------------------------------------------
    |
    | This value is the name of your application. This value is used when the
    | framework needs to place the application's name in a notification or
    | any other location as required by the application or its packages.
    |
    */

    'name' => env('APP_NAME', 'Laravel'),

    /*
    |--------------------------------------------------------------------------
    | Application Environment
    |--------------------------------------------------------------------------
    |
    | This value determines the "environment" your application is currently
    | running in. This may determine how you prefer to configure various
    | services the application utilizes. Set this in your ".env" file.
    |
    */

    'env' => env('APP_ENV', 'production'),

    /*
    |--------------------------------------------------------------------------
    | Application Debug Mode
    |--------------------------------------------------------------------------
    |
    | When your application is in debug mode, detailed error messages with
    | stack traces will be shown on every error that occurs within your
    | application. If disabled, a simple generic error page is shown.
    |
    */

    'debug' => (bool) env('APP_DEBUG', false),

    /*
    |--------------------------------------------------------------------------
    | Application URL
    |--------------------------------------------------------------------------
    |
    | This URL is used by the console to properly generate URLs when using
    | the Artisan command line tool. You should set this to the root of
    | your application so that it is used when running Artisan tasks.
    |
    */

    'url' => env('APP_URL', 'http://localhost'),

    'asset_url' => env('ASSET_URL'),

    /*
    |--------------------------------------------------------------------------
    | Application Timezone
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default timezone for your application, which
    | will be used by the PHP date and date-time functions. We have gone
    | ahead and set this to a sensible default for you out of the box.
    |
    */

    'timezone' => 'UTC',

    /*
    |--------------------------------------------------------------------------
    | Application Locale Configuration
    |--------------------------------------------------------------------------
    |
    | The application locale determines the default locale that will be used
    | by the translation service provider. You are free to set this value
    | to any of the locales which will be supported by the application.
    |
    */

    'locale' => 'ru',

    /*
    |--------------------------------------------------------------------------
    | Application Fallback Locale
    |--------------------------------------------------------------------------
    |
    | The fallback locale determines the locale to use when the current one
    | is not available. You may change the value to correspond to any of
    | the language folders that are provided through your application.
    |
    */

    'fallback_locale' => 'en',

    /*
    |--------------------------------------------------------------------------
    | Faker Locale
    |--------------------------------------------------------------------------
    |
    | This locale will be used by the Faker PHP library when generating fake
    | data for your database seeds. For example, this will be used to get
    | localized telephone numbers, street address information and more.
    |
    */

    'faker_locale' => 'en_US',

    /*
    |--------------------------------------------------------------------------
    | Encryption Key
    |--------------------------------------------------------------------------
    |
    | This key is used by the Illuminate encrypter service and should be set
    | to a random, 32 character string, otherwise these encrypted strings
    | will not be safe. Please do this before deploying an application!
    |
    */

    'key' => env('APP_KEY'),

    'cipher' => 'AES-256-CBC',

    /*
    |--------------------------------------------------------------------------
    | Maintenance Mode Driver
    |--------------------------------------------------------------------------
    |
    | These configuration options determine the driver used to determine and
    | manage Laravel's "maintenance mode" status. The "cache" driver will
    | allow maintenance mode to be controlled across multiple machines.
    |
    | Supported drivers: "file", "cache"
    |
    */

    'maintenance' => [
        'driver' => 'file',
        // 'store' => 'redis',
    ],

    /*
    |--------------------------------------------------------------------------
    | Autoloaded Service Providers
    |--------------------------------------------------------------------------
    |
    | The service providers listed here will be automatically loaded on the
    | request to your application. Feel free to add your own services to
    | this array to grant expanded functionality to your applications.
    |
    */

    'providers' => ServiceProvider::defaultProviders()->merge([
        /*
         * Package Service Providers...
         */

        /*
         * Application Service Providers...
         */
        App\Providers\AppServiceProvider::class,
        App\Providers\AuthServiceProvider::class,
        App\Providers\BroadcastServiceProvider::class,
        App\Providers\EventServiceProvider::class,
        App\Providers\RouteServiceProvider::class,
        App\Providers\InterventionImageProvider::class,
    ])->toArray(),

    /*
    |--------------------------------------------------------------------------
    | Class Aliases
    |--------------------------------------------------------------------------
    |
    | This array of class aliases will be registered when this application
    | is started. However, feel free to register as many as you wish as
    | the aliases are "lazy" loaded so they don't hinder performance.
    |
    */

    'aliases' => Facade::defaultAliases()->merge([
        // 'Example' => App\Facades\Example::class,
        'Image' => Intervention\Image\Facades\Image::class
    ])->toArray(),

    /*
    |--------------------------------------------------------------------------
    | Демо-режим
    |--------------------------------------------------------------------------
    | Флаг демонстрационного режима (APP_DEMO_MODE) — одна строка .env
    | переключает demo ↔ production:
    | 1. Главная страница (IndexController::index):
    |    • true  — ознакомительный лендинг (демо-стенд, gating-пароль);
    |    • false — страница входа как главная (гость → /login,
    |      залогиненный → свой АРМ через LoginController::redirectPath()).
    | 2. Кнопка «Запустить демо-смену» в отчёте диспетчера + запуск
    |    demo:reset / demo:run-shift из UI: local/demo → видна; production
    |    → скрыта @if в Blade, action-метод отказывает (defence in depth).
    | Artisan-команды остаются доступны вручную из консоли независимо от флага.
    */
    'demo_mode' => env('APP_DEMO_MODE', false),

    /*
    |--------------------------------------------------------------------------
    | Бинарник PHP-CLI для запуска artisan из веба
    |--------------------------------------------------------------------------
    | Запуск demo:reset / demo:run-shift из UI (WithDemoControl) поднимает
    | artisan в фоне. Под php-fpm PHP_BINARY указывает на бинарник FPM
    | (/usr/local/sbin/php-fpm), который НЕ умеет выполнять artisan (FPM —
    | FastCGI-сервер, не CLI) → команда молча умирает, UI говорит «запущено».
    | Здесь — явный путь к CLI-бинарнику; пусто → авто-разрешение в коде
    | (PHP_SAPI=cli → PHP_BINARY; иначе деривация bin/php из sbin/php-fpm,
    | финальный фолбэк 'php' через PATH — как supervisor-конфиги).
    | Для Docker (php:*-fpm-alpine): ARTISAN_PHP=/usr/local/bin/php.
    */
    'artisan_php' => env('ARTISAN_PHP'),

    /*
    |--------------------------------------------------------------------------
    | Пароль gate доступа к демо-стенду
    |--------------------------------------------------------------------------
    | Пароль для формы /stand/access — открывает блок 5 лендинга (демо-аккаунты).
    | Значение хранится в .env (EXPERT_GATE_PASSWORD), в код не попадает.
    | Сравнение через hash_equals (timing-safe) в StandAccess::access().
    */
    'expert_gate_password' => env('EXPERT_GATE_PASSWORD', ''),

];