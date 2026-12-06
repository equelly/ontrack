<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Источник текущего веса маршрута для колонки «Вес» (WRR).
     *
     * base_weight   — опорный вес: 100 по умолчанию или значение, заданное
     *                диспетчером. Система корректирует ОТ НЕГО, а не от
     *                текущего weight, иначе поправка K_q накапливалась бы
     *                с каждым расчётом.
     * weight_source — кто установил ТЕКУЩИЙ вес:
     *   default — не трогали (weight=100, синий бейдж);
     *   system  — расчёт алгоритма base_weight × K_q (зелёный бейдж);
     *   manual  — закреплено диспетчером вручную (красный бейдж),
     *             алгоритм качества его не меняет.
     */
    public function up(): void
    {
        Schema::table('mining_orders', function (Blueprint $table) {
            $table->integer('base_weight')->default(100)->after('weight');
            $table->string('weight_source', 20)->default('default')->after('base_weight');
        });

        // Бэкфилл: уже заданный вес становится опорным; нестандартный вес
        // в существующих данных вводился только вручную → manual.
        DB::table('mining_orders')->update(['base_weight' => DB::raw('weight')]);
        DB::table('mining_orders')->where('weight', '!=', 100)->update(['weight_source' => 'manual']);
    }

    public function down(): void
    {
        Schema::table('mining_orders', function (Blueprint $table) {
            $table->dropColumn(['base_weight', 'weight_source']);
        });
    }
};
