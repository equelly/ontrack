<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Плановые остановки самосвала (заправка/ТО) — это простой ВНЕ рейса.
 *
 * Активного truck_trip в этот момент нет (заправка стартует из статуса
 * free/completed, см. ShiftSimulator::processPendingFueling), поэтому:
 *   1. trip_pauses.truck_trip_id → NULLable (заправка/ТО пишутся с null-рейсом);
 *   2. два новых типа паузы (fueling/maintenance) — в enum TripPauseType
 *      и в справочнике trip_pause_types (type уже VARCHAR после FK-миграции
 *      2026_11_08_084451 — колонку менять не нужно, только строки справочника).
 */
return new class extends Migration
{
    public function up(): void
    {
        // 1. Справочник типов (идемпотентно).
        foreach ([
            ['value' => 'fueling',     'label' => 'Заправка',     'color' => 'bg-teal-100 text-teal-700',     'sort_order' => 8],
            ['value' => 'maintenance', 'label' => 'Обслуживание', 'color' => 'bg-indigo-100 text-indigo-700', 'sort_order' => 9],
        ] as $row) {
            DB::table('trip_pause_types')->updateOrInsert(
                ['value' => $row['value']],
                [
                    'value'      => $row['value'],
                    'label'      => $row['label'],
                    'color'      => $row['color'],
                    'sort_order' => $row['sort_order'],
                    'is_active'  => true,
                ],
            );
        }

        // 2. truck_trip_id → nullable. MySQL: NULLability меняется и при живом
        // FK, но для надёжности FK пересоздаём по фактическому имени. Postgres:
        // DROP NOT NULL работает при живом FK; MySQL-синтаксис (бэктики,
        // MODIFY, DROP FOREIGN KEY) на pgsql — синтаксическая ошибка, поэтому
        // DDL разделяем по драйверу (паттерн 2026_11_08_084451).
        if (Schema::hasColumn('trip_pauses', 'truck_trip_id')) {
            if (DB::getDriverName() === 'mysql') {
                $fkName = null;
                foreach (Schema::getTableForeignKeys('trip_pauses') as $fk) {
                    if (in_array('truck_trip_id', $fk->getColumns(), true)) {
                        $fkName = $fk->getName();
                        break;
                    }
                }
                if ($fkName) {
                    DB::statement("ALTER TABLE `trip_pauses` DROP FOREIGN KEY `{$fkName}`");
                }
                DB::statement('ALTER TABLE `trip_pauses` MODIFY `truck_trip_id` BIGINT UNSIGNED NULL');
                Schema::table('trip_pauses', function (Blueprint $table) {
                    $table->foreign('truck_trip_id')->references('id')->on('truck_trips')->cascadeOnDelete();
                });
            } elseif (DB::getDriverName() === 'pgsql') {
                DB::statement('ALTER TABLE trip_pauses ALTER COLUMN truck_trip_id DROP NOT NULL');
            } else {
                // SQLite: ALTER COLUMN не поддерживается — change() с rebuild-механикой
                // Laravel (create new → copy → rename) делает колонку nullable.
                Schema::table('trip_pauses', function (Blueprint $table) {
                    $table->foreignId('truck_trip_id')->nullable()->change();
                });
            }
        }
    }

    public function down(): void
    {
        // Внерейсовые паузы не живут без nullable-колонки — удаляем их.
        DB::table('trip_pauses')->whereNull('truck_trip_id')->delete();
        DB::table('trip_pauses')->whereIn('type', ['fueling', 'maintenance'])->delete();
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE `trip_pauses` MODIFY `truck_trip_id` BIGINT UNSIGNED NOT NULL');
        } else {
            DB::statement('ALTER TABLE trip_pauses ALTER COLUMN truck_trip_id SET NOT NULL');
        }
        DB::table('trip_pause_types')->whereIn('value', ['fueling', 'maintenance'])->delete();
    }
};
