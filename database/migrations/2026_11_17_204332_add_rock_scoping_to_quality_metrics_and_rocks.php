<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Привязка показателей качества к породе (per-rock scoping).
 *
 * Теперь у каждой породы — свой набор показателей:
 *   - «руда» → fe, s
 *   - «руда_магнетитовая» → fe, fe_mag, s
 *   - «вскрыша» / «скальная вскрыша» → показателей нет (K_q ≡ 1)
 *
 * 1) rocks.quality_controlled (bool, default false) — мастер-переключатель:
 *    если false → порода не участвует в системе усреднения (K_q = 1),
 *    даже если у неё заведены строки метрик (например, на время пусконаладки).
 *
 * 2) quality_metrics.rock_id (FK → rocks, nullable) + unique(rock_id, key):
 *    определение показателя (direction/weight/sensitivity/dead_zone) принадлежит
 *    конкретной породе. Вскрыша просто не имеет строк.
 *
 * Бэкфилл: глобальные seed-строки fe/s (из миграции 100001, rock_id=NULL)
 * привязываются к породе «руда», если она есть в справочнике. Если «руды» ещё
 * нет — строки остаются с rock_id=NULL (игнорируются в рантайме, т.к. фасад
 * ищет по реальному rock_id; сидер пересоздаст их для «руды» позже).
 *
 * Почему НЕ добавляем zones.rock_id: у зон уже есть pivot rock_zone (зона ↔ много
 * пород), а target_quality ключуется по показателю (fe, s), не по породе.
 * Цель — свойство бленда зоны, а определение метрики — свойство породы рейса.
 */
return new class extends Migration
{
    public function up(): void
    {
        // 1) Мастер-переключатель на породе
        Schema::table('rocks', function (Blueprint $table) {
            $table->boolean('quality_controlled')->default(false)->after('name_rock');
        });

        // 2) Привязка метрики к породе
        Schema::table('quality_metrics', function (Blueprint $table) {
            $table->foreignId('rock_id')
                ->nullable()
                ->after('id')
                ->constrained('rocks')
                ->nullOnDelete();
        });

        // Бэкфилл: глобальные строки → породе «руда» (если она есть)
        $рудаId = DB::table('rocks')->where('name_rock', 'руда')->value('id');
        if ($рудаId) {
            DB::table('quality_metrics')->whereNull('rock_id')->update(['rock_id' => $рудаId]);
        }

        // Уникальность теперь по паре (rock_id, key): у каждой породы свой fe/s.
        // На PostgreSQL NULL-значения в unique-индексе не конфликтуют, поэтому
        // строки без rock_id (если «руды» не было) не помешают.
        Schema::table('quality_metrics', function (Blueprint $table) {
            $table->dropUnique('quality_metrics_key_unique');
        });
        Schema::table('quality_metrics', function (Blueprint $table) {
            $table->unique(['rock_id', 'key'], 'quality_metrics_rock_key_unique');
        });
    }

    public function down(): void
    {
        Schema::table('quality_metrics', function (Blueprint $table) {
            $table->dropUnique('quality_metrics_rock_key_unique');
            $table->unique('key', 'quality_metrics_key_unique');
            $table->dropForeign(['rock_id']);
            $table->dropColumn('rock_id');
        });
        Schema::table('rocks', function (Blueprint $table) {
            $table->dropColumn('quality_controlled');
        });
    }
};