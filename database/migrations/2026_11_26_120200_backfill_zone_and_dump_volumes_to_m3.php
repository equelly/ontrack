<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 2 — backfill: пересчёт zones.volume и dumps.delivered_volume в м³.
 *
 * До Phase 2 инкремент TruckStatusService::onCompleted писал в эти колонки
 * массу рейса (load_volume, ТОННЫ), хотя семантика колонок — м³. Теперь
 * инкремент делает tonsToM3(load_volume, rock.density). Эта миграция
 * пересчитывает СУЩЕСТВУЮЩИЕ значения из истории рейсов, чтобы storage
 * стал консистентным (м³) без пересоздания записей.
 *
 * accumulated_mass_t и current_accumulated НЕ трогаем — они корректны
 * (масса/качество в тоннах, mass-weighted). trips_count — счётчик, тоже корректен.
 *
 * Данные дев/фейковые (подтверждено) — пересчёт безопасен. Идемпотентен:
 * SET = вычисленное из truck_trips, не инкремент.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Плотность по умолчанию — из system_settings (миграция
        // 2026_11_26_120100 сеет 2.7), fallback 2.7 если настройки нет.
        $defaultDensity = (float) (
            DB::table('system_settings')->where('key', 'default_rock_density')->value('value')
            ?: 2.7
        );

        // zones.volume (м³) = SUM(завершённых рейсов: load_volume / density).
        // NULLIF(...,0) защищает от деления на ноль; COALESCE(r.density, ?) —
        // fallback для рейсов без rock_id или с rocks.density = null.
        //
        // Кросс-БД (PostgreSQL / MySQL / SQLite): БЕЗ алиаса целевой таблицы —
        // SQLite не допускает алиас в UPDATE; в SET колонка без префикса (PG
        // не принимает zones.volume, только volume). Ссылка zones.id в подзапросе
        // — корреляция к текущей обновляемой строке (подзапрос читает truck_trips/
        // rocks, не саму zones → нет конфликта «update + select from same table»).
        DB::statement("
            UPDATE zones
            SET volume = COALESCE(
                (SELECT SUM(tt.load_volume / NULLIF(COALESCE(r.density, ?), 0))
                 FROM truck_trips tt
                 LEFT JOIN rocks r ON r.id = tt.rock_id
                 WHERE tt.zone_id = zones.id
                   AND tt.completed_at IS NOT NULL
                   AND tt.load_volume IS NOT NULL
                   AND tt.load_volume > 0),
                0
            )
        ", [$defaultDensity]);

        // dumps.delivered_volume (м³) — аналогично, по dump_id.
        DB::statement("
            UPDATE dumps
            SET delivered_volume = COALESCE(
                (SELECT SUM(tt.load_volume / NULLIF(COALESCE(r.density, ?), 0))
                 FROM truck_trips tt
                 LEFT JOIN rocks r ON r.id = tt.rock_id
                 WHERE tt.dump_id = dumps.id
                   AND tt.completed_at IS NOT NULL
                   AND tt.load_volume IS NOT NULL
                   AND tt.load_volume > 0),
                0
            )
        ", [$defaultDensity]);
    }

    public function down(): void
    {
        // Невозможно обратить аналитически (исходные «тонны в м³-колонке»
        // утрачены). В дев-окружении достаточно откатить к migrate:fresh +
        // demo:prepare. Обнуляем, чтобы не оставить смешанных единиц.
        DB::table('zones')->update(['volume' => 0]);
        DB::table('dumps')->update(['delivered_volume' => 0]);
    }
};
