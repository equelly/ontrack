<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Объём одного рейса грузовика данной модели (м³) — per-model, вместо
     * глобальной настройки truck_trip_volume_m3. У каждой модели свой объём
     * кузова (БелАЗ-75131 ≠ БелАЗ-75710). Дефолт 33.00 сохраняет поведение
     * до настройки каждой модели в AdminPanel → Настройки → «Объёмы сосудов».
     */
    public function up(): void
    {
        Schema::table('truck_models', function (Blueprint $table) {
            $table->decimal('volume_m3', 8, 2)->default(33.00)->after('load_capacity');
        });
    }

    public function down(): void
    {
        Schema::table('truck_models', function (Blueprint $table) {
            $table->dropColumn('volume_m3');
        });
    }
};
