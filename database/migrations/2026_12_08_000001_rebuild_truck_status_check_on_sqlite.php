<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Восстановить полный список статусов самосвалов в trucks.status.
 *
 * ПРОБЛЕМА: на PostgreSQL/MySQL enum-миграции статусов (2026_01_17_…,
 * 2026_03_04_…, 2026_06_04_…) меняли тип колонки и расширяли список.
 * На SQLite enum(...)->change() тихо НЕ применяется (SQLite не умеет
 * ALTER COLUMN; Doctrine-путь для sqlite возвращает пустой diff) —
 * таблица навсегда оставалась со стартовым CHECK из CREATE-миграции
 * (5 статусов: free/loading/transporting/unloading/maintenance).
 * Любая запись 'to_miner'/'completed'/… падала:
 *   SQLSTATE[23000]: CHECK constraint failed: status
 *
 * ФИКС: пересобрать таблицу с полным CHECK-списком. SQLite — стандартный
 * table-rebuild (create → copy → drop → rename + индексы), pgsql/mysql —
 * обычный change() (там enum-change работает).
 *
 * Список статусов — объединение всех enum-миграций; источник истины —
 * App\Enums\Truck\TruckStatus.
 */
return new class extends Migration
{
    /** Полный список статусов (синхронизирован с App\Enums\Truck\TruckStatus). */
    private const ALL_STATUSES = [
        'free', 'to_miner', 'loading', 'transporting',
        'unloading', 'completed', 'delayed', 'breakdown',
        'maintenance', 'fueling', 'service', 'waiting_loading',
        'waiting_unloading',
    ];

    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->rebuildSqliteTrucks(self::ALL_STATUSES);
        } else {
            Schema::table("trucks", function (Blueprint $table) {
                $table->enum('status', self::ALL_STATUSES)->default('free')->change();
            });
        }
    }

    public function down(): void
    {
        // Откат к стартовому списку CREATE-миграции 2026_01_10.
        $original = ['free', 'loading', 'transporting', 'unloading', 'maintenance'];
        if (DB::getDriverName() === 'sqlite') {
            $this->rebuildSqliteTrucks($original);
        } else {
            Schema::table("trucks", function (Blueprint $table) use ($original) {
                $table->enum('status', $original)->default('free')->change();
            });
        }
    }

    /**
     * SQLite table-rebuild: пересоздать trucks с новым CHECK-списком,
     * сохранив данные и индексы. Шаги:
     *   1. Снимок DDL таблицы + список её индексов (до drop);
     *   2. CREATE trucks_rebuild_tmp: DDL с новым CHECK и новым именем;
     *   3. INSERT … SELECT (данные валидны — старые статусы входят в новый список);
     *   4. DROP trucks → RENAME;
     *   5. Пересоздать индексы из снимка (autoincrement-индексов нет — trucks без PK-склада).
     */
    private function rebuildSqliteTrucks(array $statuses): void
    {
        $row = DB::selectOne("SELECT sql FROM sqlite_master WHERE type='table' AND name='trucks'");
        if (!$row || !$row->sql) {
            return; // таблицы нет — nothing to do
        }
        $ddl = $row->sql;

        // Снимок индексов (sqlite_autoindex не имеет sql — пропускаем)
        $indexSqls = [];
        foreach (DB::select("SELECT name, sql FROM sqlite_master WHERE type='index' AND tbl_name='trucks' AND sql IS NOT NULL") as $idx) {
            $indexSqls[$idx->name] = $idx->sql;
        }

        $quoted = implode(', ', array_map(fn ($s) => "'" . $s . "'", $statuses));
        if (!preg_match('/check\s*\(\s*"status"\s*in\s*\(([^)]*)\)/i', $ddl, $m)) {
            // CHECK не найден (старая база с varchar без check) — ограничения
            // нет, все статусы уже валидны: пересборка не нужна.
            return;
        }
        $newDdl = preg_replace(
            '/check\s*\(\s*"status"\s*in\s*\([^)]*\)\)/i',
            'check ("status" in (' . $quoted . '))',
            $ddl,
            1,
        );

        DB::transaction(function () use ($newDdl, $indexSqls) {
            DB::statement('DROP TABLE IF EXISTS trucks_rebuild_tmp');
            DB::statement(str_ireplace('CREATE TABLE "trucks"', 'CREATE TABLE "trucks_rebuild_tmp"', $newDdl));
            DB::statement('INSERT INTO trucks_rebuild_tmp SELECT * FROM trucks');
            DB::statement('DROP TABLE trucks');
            DB::statement('ALTER TABLE trucks_rebuild_tmp RENAME TO trucks');

            // FK таблиц, ссылающихся на trucks, могли «отвалиться» после DROP:
            // sqlite PRAGMA foreign_keys по умолчанию OFF в Laravel — данные FK
            // колонок не трогаем, ссылки целы.

            // Пересоздаём индексы (имена из снимка, таблица снова "trucks")
            foreach ($indexSqls as $name => $sql) {
                DB::statement($sql);
            }
        });
    }
};
