<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Сеем дефолты объёмов транспортных сосудов в system_settings.
 *
 * Раньше объём вертушки (380 м³) был захардкожен литералом в 6 местах
 * (TruckStatusService::TRAIN_CAPACITY, $VERTUSHKA в dump-views, JS const,
 * DemoScenario 60*380, AnomalyDetectionService intdiv($v,380), master blade).
 * Теперь единственный источник правды — App\Support\VolumeConverter, который
 * читает эти настройки; литералы 380 из кода убраны.
 *
 * Менять объём вертушки/рейса теперь можно через админку (вкладка «Настройки»,
 * секция «Транспортные сосуды») — без правки кода и без миграции данных,
 * т.к. в БД объёмы хранятся в м³, а вертушки считаются на лету.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        DB::table('system_settings')->insertOrIgnore([
            [
                'key' => 'vertushka_volume_m3',
                'value' => '380',
                'description' => 'Объём одной вертушки (ж.д. состав), м³',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'key' => 'truck_trip_volume_m3',
                'value' => '33',
                'description' => 'Объём одного рейса грузовика, м³',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
    }

    public function down(): void
    {
        DB::table('system_settings')
            ->whereIn('key', ['vertushka_volume_m3', 'truck_trip_volume_m3'])
            ->delete();
    }
};
