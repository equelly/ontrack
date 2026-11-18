<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Колонки качества для miners / zones / truck_trips.
 *
 * Формат json-полей (см. App\Services\QualityCalculator):
 *
 *   miners.quality_params        : {"fe": 38.5, "s": 0.12}
 *      Содержание компонентов в забое (на сторону погрузки). Заполняется в админке
 *      или сидером; снапшотится в trip.quality_snapshot при погрузке.
 *
 *   zones.target_quality         : {"fe": {"min":33.5,"target":34.5,"max":35.5},
 *                                    "s":  {"max":0.5}}
 *      Целевой коридор компонентов для зоны. Если зона — вскрыша, поле null
 *      (K_q = 1, фича выключена для этой зоны).
 *
 *   zones.current_accumulated    : {"fe": {"value":33.0,"tons":1250.0},
 *                                    "s":  {"value":0.18,"tons":1250.0}}
 *      Накопленное средневзвешенное по каждому компоненту + масса. Пересчитывается
 *      в TruckStatusService::onCompleted через QualityCalculator::updateAccumulated.
 *
 *   zones.accumulated_mass_t     : decimal — суммарная накопленная масса руды в зоне, т.
 *
 *   truck_trips.quality_snapshot : {"fe": 38.5, "s": 0.12}
 *      Копия miner.quality_params на момент погрузки (ставится в
 *      ExcavatorController::completeLoading / ExcavatorPanel::completeLoading).
 *
 * Масса рейса (m_рейс) берётся из truck_trips.load_volume — в этой базе load_volume
 * уже хранится в ТОННАХ (см. сообщение «Объём: {$volume} т», fallback на load_capacity,
 * dump.delivered_volume в тоннах). Отдельная колонка density/weight_tons не нужна.
 */
return new class extends Migration
{
    public function up(): void
    {
        // miners: качество забоя
        Schema::table('miners', function (Blueprint $table) {
            $table->json('quality_params')->nullable()->after('current_rock_id');
        });

        // zones: целевой коридор + накопленное средневзвешенное + масса
        Schema::table('zones', function (Blueprint $table) {
            $table->json('target_quality')->nullable()->after('capacity');
            $table->json('current_accumulated')->nullable()->after('target_quality');
            $table->decimal('accumulated_mass_t', 12, 2)->default(0)->after('current_accumulated');
        });

        // truck_trips: снапшот качества на погрузке
        Schema::table('truck_trips', function (Blueprint $table) {
            $table->json('quality_snapshot')->nullable()->after('load_volume');
        });
    }

    public function down(): void
    {
        Schema::table('miners', function (Blueprint $table) {
            $table->dropColumn('quality_params');
        });
        Schema::table('zones', function (Blueprint $table) {
            $table->dropColumn(['target_quality', 'current_accumulated', 'accumulated_mass_t']);
        });
        Schema::table('truck_trips', function (Blueprint $table) {
            $table->dropColumn('quality_snapshot');
        });
    }
};