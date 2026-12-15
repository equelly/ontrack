<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Миграция: раздельная комплектация для экскаваторов и автомобилей.
 *
 * Проблема: в mashines лежат ОБА вида техники (экскаваторы ЭКГ-… из miners
 * и автомобили А001АА… из trucks), признака типа нет; каталог расходников
 * sets один → automobiles получают те же позиции комплектации, что и
 * экскаваторы.
 *
 * Решение:
 *   - mashines.type: 'excavator' | 'automobile' (по умолчанию excavator)
 *   - sets.type:     'excavator' | 'automobile' (по умолчанию excavator —
 *     существующие позиции считаем экскаваторными: именно экскаваторный
 *     список существует сейчас, автомобильный будет наполняться заново)
 *
 * Бэкфилл mashines.type по фактическим данным:
 *   - number совпадает с trucks.number       → 'automobile'
 *   - number совпадает с miners.name_miner   → 'excavator'
 *   - прочие (руками созданные)              → 'excavator' (безопасный
 *     дефолт: весь текущий UI подписывает технику как ЭКГ)
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('mashines', 'type')) {
            Schema::table('mashines', function (Blueprint $table) {
                $table->string('type', 20)->default('excavator')->after('number');
            });
        }

        if (!Schema::hasColumn('sets', 'type')) {
            Schema::table('sets', function (Blueprint $table) {
                $table->string('type', 20)->default('excavator')->after('name');
            });
        }

        // Бэкфилл типа техники. Таблицы trucks/miners могут отсутствовать
        // на совсем свежей базе — проверяем.
        if (Schema::hasTable('trucks')) {
            $truckNumbers = DB::table('trucks')->pluck('number')->filter()->all();
            if ($truckNumbers !== []) {
                DB::table('mashines')
                    ->whereIn('number', $truckNumbers)
                    ->update(['type' => 'automobile']);
            }
        }

        if (Schema::hasTable('miners')) {
            $minerNames = DB::table('miners')->pluck('name_miner')->filter()->all();
            if ($minerNames !== []) {
                DB::table('mashines')
                    ->whereIn('number', $minerNames)
                    ->update(['type' => 'excavator']);
            }
        }
    }

    public function down(): void
    {
        Schema::table('mashines', function (Blueprint $table) {
            if (Schema::hasColumn('mashines', 'type')) {
                $table->dropColumn('type');
            }
        });

        Schema::table('sets', function (Blueprint $table) {
            if (Schema::hasColumn('sets', 'type')) {
                $table->dropColumn('type');
            }
        });
    }
};
