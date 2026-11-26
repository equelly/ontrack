<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Сеем default_rock_density (т/м³) — fallback для конверсии tons→м³.
 *
 * Phase 2: инкремент zones.volume / dumps.delivered_volume теперь делает
 * VolumeConverter::tonsToM3($loadVolume, $trip->rock?->density ?? default).
 * Эта настройка покрывает рейсы без rock_id или с rocks.density = null.
 * Основной источник плотности — rocks.density (в разделе «Породы»).
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        DB::table('system_settings')->insertOrIgnore([
            [
                'key' => 'default_rock_density',
                'value' => '2.7',
                'description' => 'Плотность породы по умолчанию (т/м³), fallback для конверсии tons→м³',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
    }

    public function down(): void
    {
        DB::table('system_settings')
            ->where('key', 'default_rock_density')
            ->delete();
    }
};
