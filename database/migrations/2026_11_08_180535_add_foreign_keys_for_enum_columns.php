<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\ConsoleOutput;

/**
 * Добавляет Foreign Key constraints на enum-колонки.
 *
 * Запускать ПОСЛЕ:
 *   1. ReferenceDataSeeder (заполняет справочники)
 *   2. 2026_11_08_110000_add_missing_enum_columns_safely (создаёт mining_orders.status и dispatch_overrides)
 *
 * Стратегия:
 *   1. Конвертация ENUM → VARCHAR (MySQL-specific) — если колонка имеет ENUM тип
 *   2. Выравнивание collation — обе колонки должны иметь ИДЕНТИЧНЫЙ collation
 *   3. Проверка orphaned values — если есть значения без соответствия в справочнике, FK пропускается
 *   4. Добавление FK constraint
 *
 * Безопасный down() — проверяет существование FK перед удалением.
 */
return new class extends Migration
{
    private function output(string $message, string $type = 'info'): void
    {
        $out = new ConsoleOutput();
        $style = match ($type) {
            'warn'    => 'comment',
            'error'   => 'error',
            default   => 'info',
        };
        $out->writeln("<{$style}>{$message}</{$style}>");
    }

    public function up(): void
    {
        $this->addForeignKey('trucks', 'status', 'truck_statuses', 'value');
        $this->addForeignKey('mining_orders', 'status', 'mining_order_statuses', 'value');
        $this->addForeignKey('truck_planned_tasks', 'task_type', 'truck_planned_task_types', 'value');
        $this->addForeignKey('dispatch_overrides', 'type', 'dispatch_override_types', 'value');
        $this->addForeignKey('trip_pauses', 'type', 'trip_pause_types', 'value');
        $this->addForeignKey('service_posts', 'type', 'service_post_types', 'value');
        $this->addForeignKey('berm_requests', 'status', 'berm_request_statuses', 'value');
    }

    public function down(): void
    {
        $this->dropForeignKeyIfExists('trucks', 'status');
        $this->dropForeignKeyIfExists('mining_orders', 'status');
        $this->dropForeignKeyIfExists('truck_planned_tasks', 'task_type');
        $this->dropForeignKeyIfExists('dispatch_overrides', 'type');
        $this->dropForeignKeyIfExists('trip_pauses', 'type');
        $this->dropForeignKeyIfExists('service_posts', 'type');
        $this->dropForeignKeyIfExists('berm_requests', 'status');
    }

    /**
     * Безопасно добавить FK constraint.
     */
    private function addForeignKey(string $table, string $column, string $refTable, string $refColumn): void
    {
        if (!Schema::hasColumn($table, $column)) {
            $this->output("  ⚠ Колонка {$table}.{$column} не существует — пропускаем FK", 'warn');
            return;
        }

        if (!Schema::hasTable($refTable)) {
            $this->output("  ⚠ Таблица {$refTable} не существует — пропускаем FK", 'warn');
            return;
        }

        // Шаг 1: Конвертация ENUM → VARCHAR (MySQL-specific)
        $this->convertEnumToVarchar($table, $column);

        // Шаг 2: Выровнять collation
        $this->alignCollation($table, $column, $refTable, $refColumn);

        // Шаг 3: Проверка orphaned values
        $orphanedValues = DB::table($table)
            ->whereNotNull($column)
            ->whereNotIn($column, fn ($q) => $q->select($refColumn)->from($refTable))
            ->select($column)
            ->distinct()
            ->pluck($column);

        if ($orphanedValues->isNotEmpty()) {
            $this->output(
                "  ⚠ НЕ добавлен FK {$table}.{$column} → {$refTable}.{$refColumn}\n" .
                "    Найдены значения без соответствия: " . $orphanedValues->implode(', '),
                'warn'
            );
            return;
        }

        // Шаг 4: Добавить FK
        try {
            Schema::table($table, function (Blueprint $t) use ($column, $refTable, $refColumn) {
                $t->foreign($column)
                    ->references($refColumn)
                    ->on($refTable)
                    ->onDelete('RESTRICT')
                    ->onUpdate('CASCADE');
            });
            $this->output("  ✓ FK: {$table}.{$column} → {$refTable}.{$refColumn}");
        } catch (\Throwable $e) {
            $this->output("  ⚠ Ошибка FK {$table}.{$column}: " . $e->getMessage(), 'warn');
        }
    }

    /**
     * Конвертировать MySQL ENUM в VARCHAR(50).
     */
    private function convertEnumToVarchar(string $table, string $column): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        $columnInfo = DB::selectOne("
            SELECT DATA_TYPE, COLUMN_DEFAULT, IS_NULLABLE
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = ?
              AND COLUMN_NAME = ?
        ", [$table, $column]);

        if (!$columnInfo) return;

        if (strtolower($columnInfo->DATA_TYPE) !== 'enum') return;

        $nullable = $columnInfo->IS_NULLABLE === 'YES' ? 'NULL' : 'NOT NULL';
        $defaultClause = '';
        if ($columnInfo->COLUMN_DEFAULT !== null) {
            $escaped = addslashes($columnInfo->COLUMN_DEFAULT);
            $defaultClause = "DEFAULT '{$escaped}'";
        }

        DB::statement("ALTER TABLE `{$table}` MODIFY `{$column}` VARCHAR(50) {$nullable} {$defaultClause}");
        $this->output("  ℹ Конвертирован ENUM → VARCHAR(50): {$table}.{$column}");
    }

    /**
     * Выровнять collation обеих колонок.
     */
    private function alignCollation(string $table, string $column, string $refTable, string $refColumn): void
    {
        if (DB::getDriverName() !== 'mysql') return;

        $refInfo = DB::selectOne("
            SELECT COLLATION_NAME, CHARACTER_SET_NAME
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = ?
              AND COLUMN_NAME = ?
        ", [$refTable, $refColumn]);

        if (!$refInfo || !$refInfo->COLLATION_NAME) return;

        $curInfo = DB::selectOne("
            SELECT COLLATION_NAME
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = ?
              AND COLUMN_NAME = ?
        ", [$table, $column]);

        if ($curInfo && $curInfo->COLLATION_NAME === $refInfo->COLLATION_NAME) return;

        $colInfo = DB::selectOne("
            SELECT COLUMN_DEFAULT, IS_NULLABLE
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = ?
              AND COLUMN_NAME = ?
        ", [$table, $column]);

        $nullable = $colInfo && $colInfo->IS_NULLABLE === 'YES' ? 'NULL' : 'NOT NULL';
        $defaultClause = '';
        if ($colInfo && $colInfo->COLUMN_DEFAULT !== null) {
            $escaped = addslashes($colInfo->COLUMN_DEFAULT);
            $defaultClause = "DEFAULT '{$escaped}'";
        }

        DB::statement(
            "ALTER TABLE `{$table}` MODIFY `{$column}` VARCHAR(50) " .
            "CHARACTER SET {$refInfo->CHARACTER_SET_NAME} COLLATE {$refInfo->COLLATION_NAME} " .
            "{$nullable} {$defaultClause}"
        );
        $this->output("  ℹ Выровнен collation {$table}.{$column} → {$refInfo->COLLATION_NAME}");
    }

    /**
     * Безопасно удалить FK constraint (для down()).
     */
    private function dropForeignKeyIfExists(string $table, string $column): void
    {
        if (!Schema::hasTable($table) || !Schema::hasColumn($table, $column)) {
            return;
        }

        if (DB::getDriverName() === 'mysql') {
            $foreignKeys = DB::select("
                SELECT CONSTRAINT_NAME
                FROM information_schema.KEY_COLUMN_USAGE
                WHERE TABLE_SCHEMA = DATABASE()
                  AND TABLE_NAME = ?
                  AND COLUMN_NAME = ?
                  AND REFERENCED_TABLE_NAME IS NOT NULL
            ", [$table, $column]);

            foreach ($foreignKeys as $fk) {
                try {
                    DB::statement("ALTER TABLE `{$table}` DROP FOREIGN KEY `{$fk->CONSTRAINT_NAME}`");
                } catch (\Throwable $e) {}
            }
        } else {
            try {
                Schema::table($table, fn (Blueprint $t) => $t->dropForeign([$column]));
            } catch (\Throwable $e) {}
        }
    }
};
